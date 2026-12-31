<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\JsonCommandCodec;

final class MissingCommandField
{
    public function __construct(string $value)
    {
    }
}

final class ExtraCommandField
{
    public bool $sent = false;
}

final class UninitializedCommandField
{
    public string $value;

    public function __construct(string $value)
    {
    }
}

it('rejects unrepresentable state on both sides of the JSON boundary', function (object $command, string $reason): void {
    $codec = new JsonCommandCodec($command::class);
    expect(fn () => $codec->encode($command))->toThrow(InvalidCommandPayloadException::class, $reason)
        ->and(fn () => $codec->decode('{"__componenta_cqrs":1,"data":{"value":"x"}}'))
        ->toThrow(InvalidCommandPayloadException::class, $reason);
})->with([
    'discarded argument' => [new MissingCommandField('x'), 'must have a matching public stored property'],
    'extra stored field' => [new ExtraCommandField(), 'is not represented by a constructor parameter'],
]);

it('reports unrepresentable state when a constructor leaves a typed property unset', function (): void {
    $codec = new JsonCommandCodec(UninitializedCommandField::class);

    expect(fn () => $codec->encode(new UninitializedCommandField('x')))
        ->toThrow(InvalidCommandPayloadException::class, "Command property 'value' is not initialized.")
        ->and(fn () => $codec->decode('{"__componenta_cqrs":1,"data":{"value":"x"}}'))
        ->toThrow(InvalidCommandPayloadException::class, 'left constructor-backed field "value" uninitialized');
});

final readonly class CheckedCommandField
{
    public function __construct(public int|string $value)
    {
        if ($value === '') {
            throw new DomainException('An empty value is not permitted.');
        }
    }
}

it('keeps underlying causes for codec failures and preserves valid union fields', function (): void {
    $codec = new JsonCommandCodec(CheckedCommandField::class);

    expect($codec->decode($codec->encode(new CheckedCommandField(0)))->value)->toBe(0)
        ->and(fn () => $codec->encode(new CheckedCommandField("\xff")))
        ->toThrow(function (InvalidCommandPayloadException $error): void {
            expect($error->getMessage())->toContain('Failed to serialize command')
                ->and($error->getPrevious())->toBeInstanceOf(JsonException::class);
        })
        ->and(fn () => $codec->decode('{"__componenta_cqrs":1,"data":{"value":""}}'))
        ->toThrow(function (InvalidCommandPayloadException $error): void {
            expect($error->getMessage())->toContain('Failed to instantiate command')
                ->and($error->getPrevious())->toBeInstanceOf(DomainException::class);
        });
});

final readonly class NestedCommandField
{
    public function __construct(public array $items)
    {
    }
}

it('counts JSON command nesting per field and retains maximum integer keys', function (): void {
    $codec = new JsonCommandCodec(NestedCommandField::class);
    $items = [PHP_INT_MAX => -0.0];
    for ($i = 1; $i < 64; ++$i) {
        $items = [$items];
    }

    $payload = $codec->encode(new NestedCommandField($items));
    expect($codec->decode($payload)->items)->toBe($items)
        ->and(fn () => $codec->encode(new NestedCommandField([$items])))
        ->toThrow(InvalidCommandPayloadException::class, 'exceeds the maximum JSON nesting depth of 64');
});
