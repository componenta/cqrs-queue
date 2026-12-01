<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\CQRS\Queue\Tests\Fixture\CommandProbe;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;
use Componenta\Queue\Testing\RecordingPublisher;

abstract class AbstractWelcomeMember
{
}

it('validates the destination class and delay in trusted command registrations', function (): void {
    $valid = bridgeRegistration();

    expect(fn () => new CommandRegistration(SendWelcome::class, $valid->type, '', $valid->codec))
        ->toThrow(InvalidArgumentException::class, 'Destination labels must be non-empty UTF-8')
        ->and(fn () => new CommandRegistration('UnregisteredWelcomeMember', $valid->type, 'mail', $valid->codec))
        ->toThrow(InvalidArgumentException::class, 'A command registration must name a known application class.')
        ->and(fn () => new CommandRegistration(AbstractWelcomeMember::class, $valid->type, 'mail', $valid->codec))
        ->toThrow(InvalidArgumentException::class, 'A command registration must name a concrete command class.')
        ->and(fn () => new CommandRegistration(SendWelcome::class, $valid->type, 'mail', $valid->codec, delayMilliseconds: -1))
        ->toThrow(InvalidArgumentException::class, 'The publication delay must be non-negative.');
});

it('reports inconsistent local context and publisher configuration before dispatch', function (): void {
    $registry = new CommandRegistry([bridgeRegistration()]);
    $bus = new CommandBus(new CommandProbe());

    expect(fn () => new ContextHeaders(['' => 'tenant']))
        ->toThrow(InvalidArgumentException::class, 'Context attribute names must be non-empty strings')
        ->and(fn () => new ContextHeaders(['tenant' => 'Tenant']))
        ->toThrow(InvalidArgumentException::class, 'Context wire suffixes must be lower-case ASCII identifiers')
        ->and(fn () => new ContextHeaders(['tenant' => 'tenant', 'account' => 'tenant']))
        ->toThrow(InvalidArgumentException::class, 'Two operation attributes cannot share a context header.')
        ->and(fn () => new EnqueueMiddleware($registry, ['mail' => new stdClass()]))
        ->toThrow(InvalidArgumentException::class, 'Publishers must map destination labels to PublisherInterface objects.')
        ->and(fn () => new QueueCommandHandler($bus, $registry, 'mail', [QueueCommandHandler::ATTR_PROCESSING_CONTEXT => null]))
        ->toThrow(InvalidArgumentException::class, 'The bridge owns original identity, execution mode and processing context attributes.');
});

it('preserves application encoding failures before attempting publication', function (): void {
    $valid = bridgeRegistration();
    $failure = new RuntimeException('The membership encoder could not load its template.');
    $registration = new CommandRegistration($valid->commandClass, $valid->type, $valid->destination, new CallbackCommandCodec(
        static fn (SendWelcome $command): string => throw $failure,
        static fn (string $body): SendWelcome => new SendWelcome($body),
    ));
    $terminal = new CommandProbe();
    $publisher = new RecordingPublisher(bridgeWireCodec(), 1);
    $bus = new CommandBus($terminal, [new EnqueueMiddleware(new CommandRegistry([$registration]), ['mail' => $publisher])]);

    $caught = null;
    try {
        $bus->dispatch(new SendWelcome('member-42'));
    } catch (Throwable $error) {
        $caught = $error;
    }

    expect($caught)->toBe($failure)
        ->and($publisher->records())->toBe([])
        ->and($terminal->operations)->toBe([]);
});
