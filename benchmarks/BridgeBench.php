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
        $this->bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['bench' => $publisher])]);
        $this->consumer = new QueueCommandHandler($this->bus, $registry, 'bench');
        $this->command = new BenchCommand(str_repeat('x', 256));
        $this->unregistered = new stdClass();
        $this->message = new Message('original-id', $type, $this->command->payload, new Headers(['cqrs-format' => '1', 'cqrs-context-tenant' => 'tenant-a']));
        $this->rejected = new Message('original-id', $type, $this->command->payload, new Headers(['cqrs-format' => '1', 'cqrs-context-role' => 'admin']));
        $this->context = new ProcessingContext(new DeliveryMetadata('bench', 0, 1, CountAccuracy::Exact, new DateTimeImmutable('2026-11-27T12:00:00Z')), null);
    }

    public function benchSynchronousUnregisteredCommand(): void
    {
        $this->bus->dispatch($this->unregistered);
    }

    public function benchEnqueueAndWireValidation(): void
    {
        $this->bus->dispatch($this->command, ['tenant' => 'tenant-a']);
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
