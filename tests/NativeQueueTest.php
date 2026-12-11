<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\OperationFactory;
use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\ExecutionMode;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Queue\Tests\Fixture\CommandProbe;
use Componenta\CQRS\Queue\Tests\Fixture\TestClock;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Headers;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;

#[Async('report.rebuild', schemaVersion: 2, destination: 'reports', delayMilliseconds: 250)]
final readonly class RebuildReport
{
    public function __construct(public int $reportId)
    {
    }
}

it('delivers an attributed command with its lossless typed context after the configured delay', function (): void {
    $clock = new TestClock();
    $wire = bridgeWireCodec();
    $queue = new InMemoryQueue('reports', $wire, $clock, 10_000, 5);
    $context = new ContextHeaders(['tenant' => 'tenant'], jsonAttributes: ['result' => 'fields']);
    $registration = CommandRegistration::fromAttribute(RebuildReport::class, new JsonCommandCodec(RebuildReport::class), $context);
    $commands = new CommandRegistry([$registration]);
    $terminal = new CommandProbe();
    $bus = new CommandBus($terminal, [new EnqueueMiddleware($commands, ['reports' => $queue->publisher()])], new OperationFactory($clock));
    $receiver = $queue->receiver();
    $worker = new Worker($receiver, $wire, new QueueCommandHandler($bus, $commands, 'reports'), new NoRetryPolicy());

    $result = ['total' => PHP_INT_MAX, 'signedZero' => -0.0, 'ok' => false, 'note' => null];
    $operation = $bus->dispatch(new RebuildReport(42), ['tenant' => 'team-a', 'result' => $result, 'unlisted' => 'ignored']);

    expect($registration->type->name)->toBe('report.rebuild')
        ->and($registration->type->schemaVersion)->toBe(2)
        ->and($terminal->operations)->toBe([])
        ->and($worker->processOne())->toBe(ProcessingResult::Idle);
    $clock->advance(249);
    expect($worker->processOne())->toBe(ProcessingResult::Idle);
    $clock->advance(1);
    expect($worker->processOne())->toBe(ProcessingResult::Acknowledged)
        ->and($worker->processOne())->toBe(ProcessingResult::Idle)
        ->and($terminal->operations)->toHaveCount(1);

    $restored = $terminal->operations[0];
    expect($restored->command->reportId)->toBe(42)
        ->and($restored->attributes['tenant'])->toBe('team-a')
        ->and($restored->attributes['result'])->toBe($result)
        ->and(pack('E', $restored->attributes['result']['signedZero']))->toBe(pack('E', -0.0))
        ->and($restored->attributes)->not->toHaveKey('unlisted')
        ->and($restored->attributes[EnqueueMiddleware::ATTR_EXECUTION_MODE])->toBe(ExecutionMode::SYNC)
        ->and($restored->attributes[QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID])->toBe($operation->id->toString());
    $receiver->close();
});

it('keeps the existing string format and rejects an unnegotiated typed context', function (): void {
    $strings = new ContextHeaders(['count' => 'amount']);
    $typed = new ContextHeaders(jsonAttributes: ['count' => 'amount']);

    expect($strings->encode(['count' => '42'])->values)->toBe(['cqrs-format' => '1', 'cqrs-context-amount' => '42'])
        ->and($typed->encode(['count' => 42])->values)->toBe(['cqrs-format' => '2', 'cqrs-context-amount' => '42'])
        ->and(fn () => $strings->decode($typed->encode(['count' => 42])))->toThrow(PermanentMessageException::class, 'bridge format')
        ->and(fn () => $typed->decode($strings->encode(['count' => '42'])))->toThrow(PermanentMessageException::class, 'bridge format');
});

it('rejects invalid numbers and reserved attributes in the JSON context profile', function (): void {
    $context = new ContextHeaders(jsonAttributes: ['typed' => 'value']);
    $oversizedInteger = (string) PHP_INT_MAX . '0';

    expect(fn () => $context->decode(new Headers(['cqrs-format' => '2', 'cqrs-context-value' => $oversizedInteger])))
        ->toThrow(PermanentMessageException::class, 'invalid JSON operation context')
        ->and(fn () => new ContextHeaders(jsonAttributes: ['__execution_mode' => 'mode']))
        ->toThrow(InvalidArgumentException::class, 'cannot start with __')
        ->and(fn () => $context->encode(['typed' => INF]))
        ->toThrow(InvalidArgumentException::class, 'Cannot encode JSON operation context.');
});
