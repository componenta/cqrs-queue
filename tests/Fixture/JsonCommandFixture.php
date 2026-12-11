<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\Queue\PublisherInterface;

final class JsonCommandFixture
{
    public static function encode(object $command): string
    {
        return (new JsonCommandCodec($command::class))->encode($command);
    }

    public static function decode(string $payload, string $commandClass): object
    {
        return (new JsonCommandCodec($commandClass))->decode($payload);
    }

    public static function enqueue(object $command, PublisherInterface $publisher): EnqueueMiddleware
    {
        $registration = CommandRegistration::fromAttribute($command::class, new JsonCommandCodec($command::class));

        return new EnqueueMiddleware(new CommandRegistry([$registration]), [$registration->destination => $publisher]);
    }
}
