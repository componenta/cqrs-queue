<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Benchmarks;

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Headers;
use Componenta\Queue\Message;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;
use Componenta\Queue\PublisherInterface;
use DateTimeImmutable;
use LogicException;
use PhpBench\Attributes as Bench;
use stdClass;

/** CPU boundary costs only: the publisher validates the wire but performs no persistence. */
#[Bench\BeforeMethods('setUp')]
final class BridgeBench
{
    private CommandBus $bus;
    private QueueCommandHandler $consumer;
    private BenchCommand $command;
    private stdClass $unregistered;
    private Message $message;
    private Message $rejected;
    private ProcessingContext $context;

    public function setUp(): void
    {
        $wire = new JsonMessageCodec(new MessageLimits(4_096, 16_384, 4_096, 8));
        $publisher = new readonly class ($wire) implements PublisherInterface {
            public function __construct(private JsonMessageCodec $codec)
            {
            }
            public function publish(Message $message, int $delayMilliseconds = 0): void
            {
                $this->codec->encode($message);
            }
        };
        $type = new MessageType('benchmark.command', 1);
        $registry = new CommandRegistry([new CommandRegistration(BenchCommand::class, $type, 'bench', new CallbackCommandCodec(
            static fn (BenchCommand $command): string => $command->payload,
            static fn (string $payload): object => new BenchCommand($payload),
        ), new ContextHeaders(['tenant' => 'tenant']))]);
        $terminal = new readonly class () implements OperationHandlerInterface {
            public function handle(OperationInterface $operation): OperationInterface
            {
                return $operation->withResult(new OperationResult(null));
            }
        };
        $this->command = new BenchCommand(str_repeat('x', 256));
        $this->unregistered = new stdClass();
        $this->message = new Message('original-id', $type, $this->command->payload, new Headers(['cqrs-format' => '1', 'cqrs-context-tenant' => 'tenant-a']));
        $this->rejected = new Message('original-id', $type, $this->command->payload, new Headers(['cqrs-format' => '1', 'cqrs-context-role' => 'admin']));
        $this->context = new ProcessingContext(new DeliveryMetadata('bench', 0, 1, CountAccuracy::Exact, new DateTimeImmutable('2026-11-27T12:00:00Z')), null);

        $this->verifyDispatch($registry, $publisher, $terminal);
        // Keep recording and retained messages out of the measured operations.
        $this->configureBus($registry, $publisher, $terminal);
    }

    private function configureBus(CommandRegistry $registry, PublisherInterface $publisher, OperationHandlerInterface $terminal): void
    {
        $this->bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['bench' => $publisher])]);
        $this->consumer = new QueueCommandHandler($this->bus, $registry, 'bench');
    }

    private function verifyDispatch(CommandRegistry $registry, PublisherInterface $publisher, OperationHandlerInterface $terminal): void
    {
        $publications = new class ($publisher) implements PublisherInterface {
            public array $messages = [];

            public function __construct(private PublisherInterface $publisher)
            {
            }

            public function publish(Message $message, int $delayMilliseconds = 0): void
            {
                $this->publisher->publish($message, $delayMilliseconds);
                $this->messages[] = [$message, $delayMilliseconds];
            }
        };
        $handled = new class ($terminal) implements OperationHandlerInterface {
            public array $operations = [];

            public function __construct(private OperationHandlerInterface $terminal)
            {
            }

            public function handle(OperationInterface $operation): OperationInterface
            {
                return $this->operations[] = $this->terminal->handle($operation);
            }
        };
        $this->configureBus($registry, $publications, $handled);

        $sync = $this->benchSynchronousUnregisteredCommand();
        if ($sync->command !== $this->unregistered || !$sync->isCompleted || $sync->result === null ||
            $sync->result->value !== null || $handled->operations !== [$sync] || $publications->messages !== []) {
            throw new LogicException('Expected exactly one completed synchronous operation with a null result value.');
        }

        $queued = $this->benchEnqueueAndWireValidation();
        if ($queued->command !== $this->command || $queued->result !== null || !EnqueueMiddleware::isAsync($queued) ||
            count($publications->messages) !== 1 || $handled->operations !== [$sync]) {
            throw new LogicException('Expected a single publication without local handling.');
        }
        [$message, $delay] = $publications->messages[0];
        if ($delay !== 0 || $message->id !== $queued->id->toString() || $message->type != $this->message->type ||
            $message->body !== str_repeat('x', 256) || $message->headers->values !== $this->message->headers->values) {
            throw new LogicException('Incorrect published command, context or delay.');
        }

        $this->benchAdmitDecodeAndSynchronousDispatch();
        if (count($publications->messages) !== 1 || count($handled->operations) !== 2) {
            throw new LogicException('Consumption must handle exactly one command without republishing.');
        }
        $consumed = $handled->operations[1];
        if (!$consumed->command instanceof BenchCommand || $consumed->command->payload !== str_repeat('x', 256) ||
            ($consumed->attributes['tenant'] ?? null) !== 'tenant-a' || !$consumed->isCompleted ||
            $consumed->result === null || $consumed->result->value !== null) {
            throw new LogicException('Incorrect decoded command, context or result.');
        }
    }

    public function benchSynchronousUnregisteredCommand(): OperationInterface
    {
        return $this->bus->dispatch($this->unregistered);
    }

    public function benchEnqueueAndWireValidation(): OperationInterface
    {
        return $this->bus->dispatch($this->command, ['tenant' => 'tenant-a']);
    }

    public function benchAdmitDecodeAndSynchronousDispatch(): void
    {
        $this->consumer->handle($this->message, $this->context);
    }

    public function benchRejectUnknownContextBeforeDecode(): void
    {
        try {
            $this->consumer->handle($this->rejected, $this->context);
        } catch (PermanentMessageException) {
            return;
        }
        throw new LogicException('The invalid-context benchmark must reject its message.');
    }
}
