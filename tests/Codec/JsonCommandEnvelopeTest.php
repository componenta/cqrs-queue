<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\CQRS\Queue\ObjectFieldCodecInterface;
use Componenta\CQRS\Queue\Tests\Fixture\SendWelcome;

it('rejects malformed envelopes and identifies unknown fields before construction', function (string $payload, string $reason): void {
    $codec = new JsonCommandCodec(SendWelcome::class);

    expect(fn () => $codec->decode($payload))->toThrow(InvalidCommandPayloadException::class, $reason);
})->with([
    'broken JSON' => ['{', 'Failed to decode JSON: Syntax error'],
    'scalar root' => ['true', 'expected a JSON object'],
    'unknown version' => ['{"__componenta_cqrs":7,"data":{}}', 'Unsupported command payload version "7".'],
    'structured version' => ['{"__componenta_cqrs":[],"data":{}}', 'Unsupported command payload version "array".'],
    'extra key' => ['{"__componenta_cqrs":1,"data":{},"extra":0}', 'Invalid versioned command payload envelope.'],
    'missing data' => ['{"__componenta_cqrs":1,"other":{}}', 'Invalid versioned command payload envelope.'],
    'list of fields' => ['{"__componenta_cqrs":1,"data":["mail"]}', 'Invalid versioned command payload envelope.'],
    'extra fields' => ['{"__componenta_cqrs":1,"data":{"recipient":"mail","id":1,"extra":2}}', 'unknown field(s): id, extra.'],
    'nested overflow' => ['{"__componenta_cqrs":1,"data":{"recipient":[9223372036854775808,0]}}', 'integer outside the PHP integer range'],
]);

it('validates object field mappings against the command before calling the field codec', function (): void {
    $field = new class implements ObjectFieldCodecInterface {
        public function encode(object $value): mixed
        {
            throw new LogicException('Unexpected field encoding.');
        }

        public function decode(mixed $value): object
        {
            throw new LogicException('Unexpected field decoding.');
        }
    };
    $command = new SendWelcome('alice');
    $unknown = new JsonCommandCodec(SendWelcome::class, ['owner' => $field]);
    $scalar = new JsonCommandCodec(SendWelcome::class, ['recipient' => $field]);

    expect(fn () => new JsonCommandCodec(SendWelcome::class, version: 0))
        ->toThrow(InvalidArgumentException::class, 'positive version')
        ->and(fn () => new JsonCommandCodec(SendWelcome::class, [$field]))
        ->toThrow(InvalidArgumentException::class, 'mapped by constructor field name')
        ->and(fn () => new JsonCommandCodec(SendWelcome::class, ['' => $field]))
        ->toThrow(InvalidArgumentException::class, 'mapped by constructor field name')
        ->and(fn () => new JsonCommandCodec(SendWelcome::class, ['recipient' => new stdClass()]))
        ->toThrow(InvalidArgumentException::class, 'mapped by constructor field name')
        ->and(fn () => $unknown->encode($command))
        ->toThrow(InvalidCommandPayloadException::class, "Object field 'owner' must be a constructor-backed property.")
        ->and(fn () => $scalar->encode($command))
        ->toThrow(InvalidCommandPayloadException::class, "Command field 'recipient' must be an object.");
});
