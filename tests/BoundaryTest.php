<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Queue\Tests\Fixture\CommandProbe;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;
use Componenta\CQRS\Queue\Tests\Fixture\TestClock;
use Componenta\Queue\Exception\InvalidMessageException;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\Message;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Testing\RecordingPublisher;
use Componenta\Queue\Worker;

it('publishes and consumes a numeric destination label without losing its identity', function (): void {
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('123', $wire, new TestClock(), leaseMilliseconds: 30_000, maxDeliveries: 3);
    $registry = new CommandRegistry([bridgeRegistration(destination: '123')]);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($registry, ['123' => $queue->publisher()])]);
    $original = $bus->dispatch(new SendWelcome('member'));
    $receiver = $queue->receiver();
    try {
        $worker = new Worker($receiver, $wire, new QueueCommandHandler($bus, $registry, '123'), new NoRetryPolicy());
        expect($worker->processOne())->toBe(ProcessingResult::Acknowledged)
            ->and($terminal->operations)->toHaveCount(1)
            ->and($terminal->operations[0]->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($original->id->toString())
            ->and($terminal->operations[0]->attributes[QueueCommandHandler::ATTR_PROCESSING_CONTEXT]->metadata->source)->toBe('123');
    } finally {
        $receiver->close();
    }
});

it('rejects duplicate aliases and ambiguous command classes at registration', function (): void {
    $first = bridgeRegistration();
    $sameClass = new CommandRegistration(SendWelcome::class, new MessageType('account.welcome', 2), 'mail', $first->codec);
    $sameType = new CommandRegistration(stdClass::class, $first->type, 'mail', new CallbackCommandCodec(static fn (): string => '', static fn (): object => new stdClass()));

    expect(fn () => new CommandRegistry([$first, $sameClass]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new CommandRegistry([$first, $sameType]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new CommandRegistry([new stdClass()]))->toThrow(InvalidArgumentException::class);
});

it('takes configuration snapshots instead of retaining mutable array references', function (): void {
    $suffix = 'tenant';
    $mapping = ['tenant' => &$suffix];
    $context = new ContextHeaders($mapping);
    $registration = bridgeRegistration();
    $registrations = [&$registration];
    $registry = new CommandRegistry($registrations);
    $publisher = new RecordingPublisher(bridgeWireCodec(), 3);
    $originalPublisher = $publisher;
    $publishers = ['mail' => &$publisher];
    $middleware = new EnqueueMiddleware($registry, $publishers);
    $workerName = 'worker-one';
    $trusted = ['worker' => &$workerName];
    $terminal = new CommandProbe();
    $handler = new QueueCommandHandler(new CommandBus($terminal), $registry, 'mail', $trusted);

    $suffix = 'changed';
    $registration = new CommandRegistration(stdClass::class, new MessageType('another.type', 1), 'elsewhere', new CallbackCommandCodec(static fn (): string => '', static fn (): object => new stdClass()));
    $publisher = new RecordingPublisher(bridgeWireCodec(), 3);
    $workerName = 'worker-two';
    (new CommandBus(new CommandProbe(), [$middleware]))->dispatch(new SendWelcome('member'));
    $handler->handle($originalPublisher->records()[0]->message, bridgeContext());

    expect($context->encode(['tenant' => 'team'])->values)->toBe(['cqrs-format' => '1', 'cqrs-context-tenant' => 'team'])
        ->and($publisher->records())->toBe([])
        ->and($originalPublisher->records())->toHaveCount(1)
        ->and($terminal->operations[0]->attributes['worker'])->toBe('worker-one');
});

it('rejects reserved invalid and ambiguous context names in trusted configuration', function (array $mapping): void {
    expect(fn () => new ContextHeaders($mapping))->toThrow(InvalidArgumentException::class);
})->with([
    'reserved attribute' => [['__execution_mode' => 'mode']],
    'numeric attribute' => [[1 => 'number']],
    'empty attribute' => [['' => 'empty']],
    'control attribute' => [["tenant\0id" => 'tenant']],
    'uppercase suffix' => [['tenant' => 'Tenant']],
    'non-string suffix' => [['tenant' => 1]],
    'duplicate suffix' => [['tenant' => 'same', 'user' => 'same']],
]);

it('validates all admitted outbound context before encoding or publishing a command', function (mixed $value): void {
    $encodes = 0;
    $registration = new CommandRegistration(SendWelcome::class, new MessageType('account.welcome', 1), 'mail', new CallbackCommandCodec(
        static function () use (&$encodes): string {
            ++$encodes;
            return 'member';
        },
        static fn (string $payload): object => new SendWelcome($payload),
    ), new ContextHeaders(['tenant' => 'tenant']));
    $publisher = new RecordingPublisher(bridgeWireCodec(), 2);
    $bus = new CommandBus(new CommandProbe(), [new EnqueueMiddleware(new CommandRegistry([$registration]), ['mail' => $publisher])]);

    expect(fn () => $bus->dispatch(new SendWelcome('member'), ['tenant' => $value]))->toThrow(InvalidArgumentException::class)
        ->and($encodes)->toBe(0)
        ->and($publisher->records())->toBe([]);
})->with([
    'integer' => [1],
    'null' => [null],
    'object' => [new stdClass()],
    'nested array' => [['tenant']],
]);

it('rejects malformed UTF-8 outbound context without calling the publisher', function (): void {
    $publisher = new RecordingPublisher(bridgeWireCodec(), 2);
    $bus = new CommandBus(new CommandProbe(), [new EnqueueMiddleware(new CommandRegistry([bridgeRegistration()]), ['mail' => $publisher])]);
    expect(fn () => $bus->dispatch(new SendWelcome('member'), ['tenant' => "\xff"]))->toThrow(InvalidMessageException::class)
        ->and($publisher->records())->toBe([]);
});

it('refuses a valid command registered for a different destination before decoding', function (): void {
    $probe = (object) ['decodes' => 0];
    $handler = new QueueCommandHandler(new CommandBus(new CommandProbe()), new CommandRegistry([bridgeRegistration($probe)]), 'other');
    expect(fn () => $handler->handle(new Message('id', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1'])), bridgeContext('other')))->toThrow(PermanentMessageException::class)
        ->and($probe->decodes)->toBe(0);
});

it('rejects a wrong decoder result and preserves an unexpected decoder failure', function (): void {
    $error = new RuntimeException('Codec service failed.');
    $message = new Message('id', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1']));
    $terminal = new CommandProbe();
    foreach ([static fn (): object => new stdClass(), static fn (): object => throw $error] as $index => $decode) {
        $registration = new CommandRegistration(SendWelcome::class, $message->type, 'mail', new CallbackCommandCodec(static fn (): string => '', $decode));
        $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([$registration]), 'mail');
        $caught = null;
        try {
            $handler->handle($message, bridgeContext());
        } catch (Throwable $failure) {
            $caught = $failure;
        }
        if ($index === 0) {
            expect($caught)->toBeInstanceOf(PermanentMessageException::class);
        } else {
            expect($caught)->toBe($error);
        }
    }
    expect($terminal->operations)->toBe([]);
});

it('does not confuse a business-handler payload exception with a command decoding failure', function (): void {
    $terminal = new CommandProbe();
    $failure = new InvalidCommandPayloadException('The business handler uses this exception too.');
    $terminal->error = $failure;
    $handler = new QueueCommandHandler(new CommandBus($terminal), new CommandRegistry([bridgeRegistration()]), 'mail');
    $caught = null;
    try {
        $handler->handle(new Message('id', new MessageType('account.welcome', 1), 'member', new Headers(['cqrs-format' => '1'])), bridgeContext());
    } catch (Throwable $error) {
        $caught = $error;
    }
    expect($caught)->toBe($failure)->and($terminal->operations)->toHaveCount(1);
});
