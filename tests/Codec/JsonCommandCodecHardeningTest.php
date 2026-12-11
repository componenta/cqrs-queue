<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\CQRS\Queue\Tests\Fixture\JsonCommandFixture;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;

final class JsonNonIdempotentCommand
{
    public int $id;

    public function __construct(int $id)
    {
        $this->id = $id + 1;
    }
}

final readonly class JsonNestedArrayCommand
{
    public function __construct(public array $data)
    {
    }
}

final readonly class JsonFloatCommand
{
    public function __construct(public float $value)
    {
    }
}

final readonly class JsonMixedNumericCommand
{
    public function __construct(public mixed $value)
    {
    }
}

final class JsonNumericMutatingCommand
{
    public mixed $value;

    public function __construct(mixed $value)
    {
        $this->value = (float) $value;
    }
}

final class JsonHydrationProbeCommand
{
    public static int $constructions = 0;

    public function __construct(public array $data)
    {
        ++self::$constructions;
    }
}

#[AllowDynamicProperties]
final class JsonDynamicStateCommand
{
    public function __construct(public int $id)
    {
    }
}

#[AllowDynamicProperties]
final class JsonDynamicHydrationCommand
{
    public function __construct(public int $id)
    {
        $this->runtimeState = 'created';
    }
}

class JsonInheritedPrivateStateBase
{
    private string $secret = 'hidden';
}

final class JsonInheritedPrivateStateCommand extends JsonInheritedPrivateStateBase
{
    public function __construct(public int $id)
    {
    }
}

it('binds the JSON codec to the registered command class', function (): void {
    $codec = new JsonCommandCodec(JsonNestedArrayCommand::class);

    expect(fn () => $codec->encode(new \stdClass()))->toThrow(InvalidCommandPayloadException::class, 'cannot encode')
        ->and(fn () => new JsonCommandCodec('UnknownCommand'))->toThrow(InvalidArgumentException::class);
});

it('preserves float wire types exactly including nested values', function (): void {
    $payload = JsonCommandFixture::encode(new JsonMixedNumericCommand([
        'top' => 1.0,
        'negative_zero' => -0.0,
    ]));
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $restored = JsonCommandFixture::decode($payload, JsonMixedNumericCommand::class);

    expect($decoded['data']['value']['top'])->toBeFloat()->toBe(1.0)
        ->and($decoded['data']['value']['negative_zero'])->toBeFloat()
        ->and(bin2hex(pack('E', $decoded['data']['value']['negative_zero'])))
        ->toBe(bin2hex(pack('E', -0.0)))
        ->and($restored->value['top'])->toBeFloat()->toBe(1.0)
        ->and(bin2hex(pack('E', $restored->value['negative_zero'])))
        ->toBe(bin2hex(pack('E', -0.0)));
});

it('fails closed when PHP JSON precision would change a float', function (): void {
    $previous = ini_get('serialize_precision');
    ini_set('serialize_precision', '2');

    try {
        expect(fn () => JsonCommandFixture::encode(
            new JsonMixedNumericCommand(1.23456789012345),
        ))->toThrow(InvalidCommandPayloadException::class, 'JSON encoding changed command state');
    } finally {
        if (is_string($previous)) {
            ini_set('serialize_precision', $previous);
        }
    }
});

it('rejects a JSON integer for a float constructor field', function (): void {
    $payload = json_encode([
        '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
        'data' => ['value' => 1],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => JsonCommandFixture::decode($payload, JsonFloatCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'must match float; int given');
});

it('rejects out-of-range JSON integers before PHP coerces them to float', function (): void {
    $outOfRange = (string) PHP_INT_MAX . '0';
    $payload = sprintf(
        '{"__componenta_cqrs":%d,"data":{"value":%s}}',
        JsonCommandCodec::FORMAT_VERSION,
        $outOfRange,
    );

    expect(fn () => JsonCommandFixture::decode(
        $payload,
        JsonMixedNumericCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'integer outside the PHP integer range');
});

it('rejects numeric type mutation for mixed constructor-backed state', function (): void {
    $payload = json_encode([
        '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
        'data' => ['value' => 1],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => JsonCommandFixture::decode(
        $payload,
        JsonNumericMutatingCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'changed constructor-backed field "value"');
});

it('rejects reconstruction that changes constructor-backed state', function (): void {
    $payload = JsonCommandFixture::encode(new JsonNonIdempotentCommand(1));

    expect(fn () => JsonCommandFixture::decode($payload, JsonNonIdempotentCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, 'changed constructor-backed field "id"');
});

it('rejects dynamic command state instead of silently dropping it', function (): void {
    $command = new JsonDynamicStateCommand(1);
    $command->runtimeState = 'producer-only';

    expect(fn () => JsonCommandFixture::encode($command))
        ->toThrow(InvalidCommandPayloadException::class, 'unsupported dynamic property(s): runtimeState');
});

it('rejects dynamic state created during command reconstruction', function (): void {
    $payload = json_encode([
        '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
        'data' => ['id' => 1],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => JsonCommandFixture::decode(
        $payload,
        JsonDynamicHydrationCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'unsupported dynamic property(s): runtimeState');
});

it('rejects inherited private command state on serialization and reconstruction', function (): void {

    expect(fn () => JsonCommandFixture::encode(new JsonInheritedPrivateStateCommand(1)))
        ->toThrow(InvalidCommandPayloadException::class, 'inherited private property')
        ->and(fn () => JsonCommandFixture::decode(
            json_encode([
                '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
                'data' => ['id' => 1],
            ], JSON_THROW_ON_ERROR),
            JsonInheritedPrivateStateCommand::class,
        ))->toThrow(InvalidCommandPayloadException::class, 'inherited private property');
});

it('rejects recursive arrays before unbounded recursion can exhaust the process', function (): void {
    $recursive = [];
    $recursive['self'] = &$recursive;

    expect(fn () => JsonCommandFixture::encode(new JsonNestedArrayCommand($recursive)))
        ->toThrow(InvalidCommandPayloadException::class, 'PHP reference');
});

it('rejects excessively deep arrays deterministically', function (): void {
    $nested = 'leaf';

    for ($i = 0; $i < 70; ++$i) {
        $nested = [$nested];
    }


    expect(fn () => JsonCommandFixture::encode(new JsonNestedArrayCommand($nested)))
        ->toThrow(InvalidCommandPayloadException::class, 'maximum JSON nesting depth');
});

it('rejects excessive payload nesting before command construction', function (): void {
    $nested = 'leaf';

    for ($i = 0; $i < 70; ++$i) {
        $nested = [$nested];
    }

    JsonHydrationProbeCommand::$constructions = 0;
    $payload = json_encode([
        '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
        'data' => ['data' => $nested],
    ], JSON_THROW_ON_ERROR);

    expect(fn () => JsonCommandFixture::decode(
        $payload,
        JsonHydrationProbeCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'maximum JSON nesting depth')
        ->and(JsonHydrationProbeCommand::$constructions)->toBe(0);
});
