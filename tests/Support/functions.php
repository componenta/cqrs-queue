<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingContext;

function bridgeWireCodec(): JsonMessageCodec
{
    return new JsonMessageCodec(new MessageLimits(4_096, 16_384, 4_096, 8));
}

function bridgeRegistration(?object $probe = null, int $delay = 0, string $destination = 'mail'): CommandRegistration
{
    return new CommandRegistration(
        SendWelcome::class,
        new MessageType('account.welcome', 1),
        $destination,
        new CallbackCommandCodec(
            static fn (SendWelcome $command): string => $command->recipient,
            static function (string $payload) use ($probe): SendWelcome {
                if ($probe !== null) {
                    ++$probe->decodes;
                }
                if ($payload === '') {
                    throw new InvalidCommandPayloadException('A recipient is required.');
                }
                return new SendWelcome($payload);
            },
        ),
        new ContextHeaders(['tenant' => 'tenant', 'trace_id' => 'trace']),
        $delay,
    );
}

function bridgeContext(string $source = 'mail'): ProcessingContext
{
    return new ProcessingContext(new DeliveryMetadata($source, 0, 1, CountAccuracy::Exact, new DateTimeImmutable('2026-11-27T12:00:00Z')), null);
}
