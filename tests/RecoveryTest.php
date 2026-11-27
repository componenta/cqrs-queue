<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationFactoryInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\Exception\PublicationException;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Queue\Tests\Fixture\CommandProbe;
use Componenta\CQRS\Queue\Tests\Fixture\FailingDerivationOperation;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;
use Componenta\CQRS\Queue\Tests\Fixture\SettlementProbe;
use Componenta\CQRS\Queue\Tests\Fixture\TestClock;
use Componenta\Queue\Exception\IndeterminateOperationException;
use Componenta\Queue\Exception\ProcessingException;
use Componenta\Queue\Exception\TransportException;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\PublisherInterface;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Testing\RecordingPublisher;
use Componenta\Queue\Worker;

it('does not publish when preparing the returned asynchronous operation fails', function (): void {
    $failure = new RuntimeException('The operation could not be derived.');
    $factory = new class ($failure) implements OperationFactoryInterface {
        public function __construct(private Throwable $failure)
        {
        }

        public function create(object $command, array $attributes = []): OperationInterface
        {
            return new FailingDerivationOperation(Operation::create($command, $attributes), $this->failure);
        }
    };
    $publisher = new RecordingPublisher(bridgeWireCodec(), 1);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware(new CommandRegistry([bridgeRegistration()]), ['mail' => $publisher])], $factory);
    $caught = null;
    try {
        $bus->dispatch(new SendWelcome('member'));
    } catch (Throwable $error) {
        $caught = $error;
    }

    expect($caught)->toBe($failure)
        ->and($publisher->records())->toBe([])
        ->and($terminal->operations)->toBe([]);
});

it('recovers an accepted but unconfirmed publication using the exact retained message without a new CQRS dispatch', function (): void {
    $clock = new TestClock();
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('mail', $wire, $clock, 10_000, 5);
    $publisher = new class ($queue->publisher()) implements PublisherInterface {
        public int $calls = 0;
        public function __construct(private PublisherInterface $real)
        {
        }
        public function publish(Message $message, int $delayMilliseconds = 0): void
        {
            $this->real->publish($message, $delayMilliseconds);
            if (++$this->calls === 1) {
                throw new IndeterminateOperationException('Acceptance confirmation was lost.');
            }
        }
    };
    $registry = new CommandRegistry([bridgeRegistration(delay: 50)]);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['mail' => $publisher])]);
    $caught = null;
    try {
        $bus->dispatch(new SendWelcome('member'));
    } catch (PublicationException $error) {
        $caught = $error;
    }
    expect($caught)->toBeInstanceOf(PublicationException::class);

    $publisher->publish($caught->originalMessage, $caught->delayMilliseconds);
    $clock->advance(50);
    $receiver = $queue->receiver();
    $worker = new Worker($receiver, $wire, new QueueCommandHandler($bus, $registry, 'mail'), new NoRetryPolicy());

    expect($worker->processOne())->toBe(ProcessingResult::Acknowledged)
        ->and($terminal->operations)->toHaveCount(1)
        ->and($terminal->operations[0]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($caught->originalMessage->id)
        ->and($terminal->operations[0]->id->toString())->not->toBe($caught->originalMessage->id)
        ->and($publisher->calls)->toBe(2)
        ->and($receiver->receive())->toBeNull();
    $receiver->close();
});

it('preserves acknowledgement uncertainty after real CQRS handling without failing the message', function (): void {
    $wire = bridgeWireCodec();
    $transport = new SettlementProbe($wire->encode(new Message('original-1', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1']))));
    $failure = new IndeterminateOperationException('Acknowledgement outcome is unknown.');
    $transport->ackError = $failure;
    $terminal = new CommandProbe();
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration()]), 'mail');
    $worker = new Worker($transport, $wire, $handler, new NoRetryPolicy());
    $caught = null;
    try {
        $worker->processOne();
    } catch (IndeterminateOperationException $error) {
        $caught = $error;
    }

    expect($caught)->toBe($failure)
        ->and($terminal->operations)->toHaveCount(1)
        ->and($transport->calls)->toBe(['receive', 'acknowledge', 'close']);
});

it('preserves the original CQRS handler failure alongside failed failure capture', function (): void {
    $wire = bridgeWireCodec();
    $transport = new SettlementProbe($wire->encode(new Message('original-1', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1']))));
    $handlerFailure = new DomainException('The command handler failed.');
    $captureFailure = new TransportException('Failure storage did not accept the transition.');
    $transport->failError = $captureFailure;
    $terminal = new CommandProbe();
    $terminal->error = $handlerFailure;
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration()]), 'mail');
    $caught = null;
    try {
        (new Worker($transport, $wire, $handler, new NoRetryPolicy()))->processOne();
    } catch (ProcessingException $error) {
        $caught = $error;
    }

    expect($caught)->toBeInstanceOf(ProcessingException::class)
        ->and($caught->processingError)->toBe($handlerFailure)
        ->and($caught->infrastructureError)->toBe($captureFailure)
        ->and($caught->getPrevious())->toBe($captureFailure)
        ->and($transport->calls)->toBe(['receive', 'fail', 'close']);
});

it('does not acknowledge a queued command when the CQRS pipeline returns an uncompleted operation', function (): void {
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('mail', $wire, new TestClock(), 10_000, 5);
    $queue->publisher()->publish(new Message('original-1', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1'])));
    $terminal = new class () implements OperationHandlerInterface {
        public int $calls = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            return $operation;
        }
    };
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration()]), 'mail');

    expect((new Worker($queue->receiver(), $wire, $handler, new NoRetryPolicy()))->processOne())->toBe(ProcessingResult::Failed)
        ->and($terminal->calls)->toBe(1)
        ->and($queue->failures()->page(new FailureQuery(1))->items[0]->reason)->toBe(FailureReason::Handler);
});
