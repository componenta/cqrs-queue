<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Exception\OperationAlreadyCompletedException;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationFactory;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Query\HandleQuery;
use Componenta\CQRS\Query\Locator\QueryHandlerLocatorInterface;
use Componenta\CQRS\Query\QueryBus;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\Exception\PublicationException;
use Componenta\CQRS\Queue\ExecutionMode;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Queue\Tests\Fixture\CommandProbe;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;
use Componenta\CQRS\Queue\Tests\Fixture\TestClock;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\Exception\IndeterminateOperationException;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Exception\TransportException;
use Componenta\Queue\FailureQuery;
use Componenta\Queue\FailureReason;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\OperationOutcome;
use Componenta\Queue\ProcessingContext;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\PublisherInterface;
use Componenta\Queue\Retry\ExponentialBackoff;
use Componenta\Queue\Retry\LimitedRetryPolicy;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Testing\RecordingPublisher;
use Componenta\Queue\Worker;

it('defers a registered command through the real CQRS bus with original identity and allowed context', function (): void {
    $publisher = new RecordingPublisher(bridgeWireCodec(), 4);
    $terminal = new CommandProbe();
    $registry = new CommandRegistry([bridgeRegistration(delay: 150)]);
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['mail' => $publisher])]);
    $command = new SendWelcome('member@example.test');

    $operation = $bus->dispatch($command, ['tenant' => 'team-a', 'trace_id' => 'trace-1', 'password' => 'secret', '__internal' => new stdClass()]);

    $record = $publisher->records()[0];
    expect($terminal->operations)->toBe([])
        ->and($operation->result)->toBeNull()
        ->and($operation->isCompleted)->toBeFalse()
        ->and(EnqueueMiddleware::isAsync($operation))->toBeTrue()
        ->and(EnqueueMiddleware::isAsync(Operation::create($command)))->toBeFalse()
        ->and(EnqueueMiddleware::isAsync($operation->withResult(new OperationResult(null))))->toBeFalse()
        ->and($operation->command)->toBe($command)
        ->and($operation->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE])->toBe(ExecutionMode::ASYNC)
        ->and($record->message->id)->toBe($operation->id->toString())
        ->and($record->message->type)->toEqual(new MessageType('account.welcome', 1))
        ->and($record->message->body)->toBe('member@example.test')
        ->and($record->message->headers->values)->toBe(['cqrs-format' => '1', 'cqrs-context-tenant' => 'team-a', 'cqrs-context-trace' => 'trace-1'])
        ->and($record->delayMilliseconds)->toBe(150);
});

it('consumes with trusted synchronous execution and a fresh real CQRS operation without enqueue recursion', function (): void {
    $clock = new TestClock();
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('mail', $wire, $clock, 10_000, 5);
    $registry = new CommandRegistry([bridgeRegistration()]);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['mail' => $queue->publisher()])], new OperationFactory($clock));
    $original = $bus->dispatch(new SendWelcome('member@example.test'), ['tenant' => 'team-a']);
    $clock->advance(500);
    $handler = new QueueCommandHandler($bus, $registry, 'mail', ['worker' => 'mail-1', 'tenant' => 'trusted-team']);
    $receiver = $queue->receiver();

    $result = (new Worker($receiver, $wire, $handler, new NoRetryPolicy()))->processOne();

    expect($result)->toBe(ProcessingResult::Acknowledged)
        ->and($terminal->operations)->toHaveCount(1)
        ->and($terminal->operations[0]->id->toString())->not->toBe($original->id->toString())
        ->and($terminal->operations[0]->createdAt)->toEqual($clock->now())
        ->and($terminal->operations[0]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
        ->and($terminal->operations[0]->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE])->toBe(ExecutionMode::SYNC)
        ->and($terminal->operations[0]->attributes['tenant'])->toBe('trusted-team')
        ->and($terminal->operations[0]->attributes['worker'])->toBe('mail-1')
        ->and($terminal->operations[0]->attributes[QueueCommandHandler::ATTR_PROCESSING_CONTEXT])->toBeInstanceOf(ProcessingContext::class)
        ->and($receiver->receive())->toBeNull();
    $receiver->close();
});

it('uses the real CQRS terminal handler and callable invoker for an admitted command', function (): void {
    $seen = [];
    $locator = new class ($seen) implements CommandHandlerLocatorInterface {
        public array $seen = [];
        public function __construct(array $seen)
        {
            $this->seen = $seen;
        }
        public function locateFor(object $command): callable
        {
            return function (SendWelcome $command): void {
                $this->seen[] = $command->recipient;
            };
        }
    };
    $bus = new CommandBus(new HandleCommandHandler($locator));
    $registry = new CommandRegistry([bridgeRegistration()]);

    (new QueueCommandHandler($bus, $registry, 'mail'))->handle(new Message('original-1', new MessageType('account.welcome', 1), 'member@example.test', new Headers(['cqrs-format' => '1'])), bridgeContext());

    expect($locator->seen)->toBe(['member@example.test']);
});

it('keeps unregistered commands and actual CQRS queries synchronous', function (): void {
    $publisher = new RecordingPublisher(bridgeWireCodec(), 4);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware(new CommandRegistry([bridgeRegistration()]), ['mail' => $publisher])]);
    $command = new stdClass();
    $operation = $bus->dispatch($command, ['context' => 'unchanged']);
    $locator = new class () implements QueryHandlerLocatorInterface {
        public function locateFor(object $query): callable
        {
            return static fn (object $query): int => 42;
        }
    };

    expect($operation->result?->value)->toBe('handled')
        ->and($operation->isCompleted)->toBeTrue()
        ->and(EnqueueMiddleware::isAsync($operation))->toBeFalse()
        ->and($terminal->operations[0]->command)->toBe($command)
        ->and($terminal->operations[0]->attributes)->toBe(['context' => 'unchanged'])
        ->and((new QueryBus(new HandleQuery($locator)))->handle(new stdClass()))->toBe(42)
        ->and($publisher->records())->toBe([]);
});

it('honors only a typed trusted sync override and validates a per-dispatch delay', function (): void {
    $publisher = new RecordingPublisher(bridgeWireCodec(), 4);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware(new CommandRegistry([bridgeRegistration()]), ['mail' => $publisher])]);
    $sync = $bus->dispatch(new SendWelcome('sync'), [EnqueueMiddleware::ATTR_EXECUTION_MODE => ExecutionMode::SYNC]);
    $bus->dispatch(new SendWelcome('later'), [EnqueueMiddleware::ATTR_DELAY_MILLISECONDS => 700]);

    expect($sync->result?->value)->toBe('handled')
        ->and($sync->isCompleted)->toBeTrue()
        ->and(EnqueueMiddleware::isAsync($sync))->toBeFalse()
        ->and($terminal->operations)->toHaveCount(1)
        ->and($publisher->records())->toHaveCount(1)
        ->and($publisher->records()[0]->delayMilliseconds)->toBe(700);
    foreach ([-1, '100', 1.5, null, true] as $delay) {
        expect(fn () => $bus->dispatch(new SendWelcome('invalid'), [EnqueueMiddleware::ATTR_DELAY_MILLISECONDS => $delay]))->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => $bus->dispatch(new SendWelcome('invalid'), [EnqueueMiddleware::ATTR_EXECUTION_MODE => 'sync']))->toThrow(InvalidArgumentException::class);
    expect($publisher->records())->toHaveCount(1);
});

it('preserves exact publication recovery data and classifies transport outcomes without redispatch', function (Throwable $cause, OperationOutcome $outcome, int $delay = 80): void {
    $publisher = new class ($cause) implements PublisherInterface {
        public array $messages = [];
        public function __construct(private Throwable $cause)
        {
        }
        public function publish(Message $message, int $delayMilliseconds = 0): void
        {
            $this->messages[] = [$message, $delayMilliseconds];
            throw $this->cause;
        }
    };
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware(new CommandRegistry([bridgeRegistration(delay: $delay)]), ['mail' => $publisher])]);
    $caught = null;
    try {
        $bus->dispatch(new SendWelcome('secret-recipient'));
    } catch (PublicationException $error) {
        $caught = $error;
    }

    expect($caught)->toBeInstanceOf(PublicationException::class)
        ->and($caught->originalMessage)->toBe($publisher->messages[0][0])
        ->and($caught->delayMilliseconds)->toBe($delay)
        ->and($caught->destination)->toBe('mail')
        ->and($caught->outcome)->toBe($outcome)
        ->and($caught->getPrevious())->toBe($cause)
        ->and($caught->getMessage())->not->toContain('secret-recipient')
        ->and($publisher->messages)->toHaveCount(1)
        ->and($terminal->operations)->toBe([]);
})->with([
    'unsupported publication' => [new \Componenta\Queue\Exception\UnsupportedFeatureException('Unsupported.'), OperationOutcome::NotApplied, 0],
    'conflicting publication' => [new \Componenta\Queue\Exception\MessageConflictException('Conflict.'), OperationOutcome::NotApplied],
    'proven not applied' => [new TransportException('Not accepted.'), OperationOutcome::NotApplied],
    'local rejection' => [new InvalidArgumentException('This publisher does not accept the requested delay.'), OperationOutcome::NotApplied],
    'unknown confirmation' => [new IndeterminateOperationException('Unknown.'), OperationOutcome::Indeterminate],
    'unexpected publisher error' => [new RuntimeException('Publisher broke.'), OperationOutcome::Indeterminate],
]);

it('rejects aliases schemas destinations and forged context before invoking the registered command decoder', function (MessageType $type, array $headers, string $source): void {
    $probe = (object) ['decodes' => 0];
    $terminal = new CommandProbe();
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration($probe)]), 'mail');
    class_exists(PermanentMessageException::class);
    $autoloads = [];
    $autoload = static function (string $class) use (&$autoloads): void {
        $autoloads[] = $class;
    };
    spl_autoload_register($autoload);
    try {
        expect(fn () => $handler->handle(new Message('original-1', $type, 'some-untrusted-class-name', new Headers($headers)), bridgeContext($source)))->toThrow(PermanentMessageException::class);
    } finally {
        spl_autoload_unregister($autoload);
    }
    expect($probe->decodes)->toBe(0)->and($terminal->operations)->toBe([])->and($autoloads)->toBe([]);
})->with([
    'unknown alias' => [new MessageType('unknown.command', 1), ['cqrs-format' => '1'], 'mail'],
    'unknown schema' => [new MessageType('account.welcome', 2), ['cqrs-format' => '1'], 'mail'],
    'wrong source' => [new MessageType('account.welcome', 1), ['cqrs-format' => '1'], 'other'],
    'missing bridge version' => [new MessageType('account.welcome', 1), [], 'mail'],
    'unknown bridge version' => [new MessageType('account.welcome', 1), ['cqrs-format' => '2'], 'mail'],
    'unregistered context' => [new MessageType('account.welcome', 1), ['cqrs-format' => '1', 'cqrs-context-role' => 'admin'], 'mail'],
    'runtime field' => [new MessageType('account.welcome', 1), ['cqrs-format' => '1', 'cqrs-context-__execution_mode' => 'async'], 'mail'],
    'unknown bridge header' => [new MessageType('account.welcome', 1), ['cqrs-format' => '1', 'cqrs-execution-mode' => 'sync'], 'mail'],
]);

it('preserves publication identity and creates fresh CQRS execution identity for each durable retry', function (): void {
    $clock = new TestClock();
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('mail', $wire, $clock, 10_000, 5);
    $registry = new CommandRegistry([bridgeRegistration()]);
    $terminal = new CommandProbe();
    $terminal->error = new RuntimeException('Temporary handler failure.');
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['mail' => $queue->publisher()])], new OperationFactory($clock));
    $original = $bus->dispatch(new SendWelcome('member'));
    $worker = new Worker($queue->receiver(), $wire, new QueueCommandHandler($bus, $registry, 'mail'), new LimitedRetryPolicy(1, static fn (): bool => true, new ExponentialBackoff(0, 0)));

    expect($worker->processOne())->toBe(ProcessingResult::RetryScheduled);
    $terminal->error = null;
    $clock->advance(1);
    expect($worker->processOne())->toBe(ProcessingResult::Acknowledged);
    $operations = $terminal->operations;
    expect($operations)->toHaveCount(2)
        ->and($operations[0]->id->toString())->not->toBe($operations[1]->id->toString())
        ->and($operations[0]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
        ->and($operations[1]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
        ->and($operations[1]->attributes[QueueCommandHandler::ATTR_PROCESSING_CONTEXT]->metadata->retryCount)->toBe(1);
});

it('routes malformed command payloads to permanent failure without executing a handler', function (): void {
    $clock = new TestClock();
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('mail', $wire, $clock, 10_000, 5);
    $queue->publisher()->publish(new Message('malformed-1', new MessageType('account.welcome', 1), '', new Headers(['cqrs-format' => '1'])));
    $terminal = new CommandProbe();
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration()]), 'mail');
    $policyCalls = 0;
    $policy = new LimitedRetryPolicy(2, static function () use (&$policyCalls): bool {
        ++$policyCalls;
        return true;
    }, new ExponentialBackoff(0, 0));

    expect((new Worker($queue->receiver(), $wire, $handler, $policy))->processOne())->toBe(ProcessingResult::Failed)
        ->and($terminal->operations)->toBe([])
        ->and($policyCalls)->toBe(0)
        ->and($queue->failures()->page(new FailureQuery(1))->items[0]->reason)->toBe(FailureReason::Rejected);
});

it('never publishes an already completed operation', function (): void {
    $publisher = new RecordingPublisher(bridgeWireCodec(), 2);
    $middleware = new EnqueueMiddleware(new CommandRegistry([bridgeRegistration()]), ['mail' => $publisher]);
    $operation = Operation::create(new SendWelcome('member'))->withResult(new OperationResult(null));

    expect(fn () => $middleware->execute($operation, new CommandProbe()))->toThrow(OperationAlreadyCompletedException::class)
        ->and($publisher->records())->toBe([]);
});
