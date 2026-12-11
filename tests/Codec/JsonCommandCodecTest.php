<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\JsonCommandCodec;
use Componenta\CQRS\Queue\Tests\Fixture\JsonCommandFixture;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;

final readonly class JsonRoundTripCommand
{
    /** @param list<string> $tags */
    public function __construct(public int $id, public array $tags = [])
    {
    }
}

final class JsonStaticPropertyCommand
{
    public static string $global = 'must-not-leak';

    public function __construct(public int $id)
    {
    }
}

final class JsonHookedPropertyCommand
{
    public static int $reads = 0;

    public string $value {
        get {
            ++self::$reads;

            return 'computed';
        }
    }

    public function __construct(string $value)
    {
    }
}

final readonly class JsonObjectPropertyCommand
{
    public function __construct(public DateTimeImmutable $at)
    {
    }
}

final readonly class JsonPrivateStateCommand
{
    public function __construct(private string $secret)
    {
    }
}

final class JsonVariadicCommand
{
    /** @var list<string> */
    public array $values;

    public function __construct(string ...$values)
    {
        $this->values = $values;
    }
}

final readonly class JsonStrictTypesCommand
{
    public function __construct(
        public int $id,
        public float $ratio,
        public string|bool|null $label,
    ) {
    }
}

final readonly class JsonNullableNamedTypesCommand
{
    public function __construct(public ?string $label, public ?DateTimeImmutable $at)
    {
    }
}

final readonly class JsonLiteralTypeCommand
{
    public function __construct(public true $enabled, public false $disabled)
    {
    }
}

final class JsonCallableParameterCommand
{
    public mixed $callback;

    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }
}

final class JsonCallableUnionCommand
{
    public mixed $callback;

    public function __construct(callable|string $callback)
    {
        $this->callback = $callback;
    }
}

final class JsonClosureParameterCommand
{
    public mixed $callback;

    public function __construct(?Closure $callback)
    {
        $this->callback = $callback;
    }
}

final readonly class JsonStringCapabilityNameCommand
{
    public function __construct(public string $callback)
    {
    }
}

final class JsonCallableTarget
{
    public static function run(): void
    {
    }
}

/** @param array<string, mixed> $data */
function jsonSerializerPayload(array $data): string
{
    return json_encode([
        '__componenta_cqrs' => JsonCommandCodec::FORMAT_VERSION,
        'data' => $data,
    ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
}

it('round-trips supported constructor-backed JSON values with the current versioned envelope', function (): void {
    $command = new JsonRoundTripCommand(7, ['one', 'two']);
    $payload = JsonCommandFixture::encode($command);
    $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
    $roundTrip = JsonCommandFixture::decode($payload, JsonRoundTripCommand::class);
    $reordered = JsonCommandFixture::decode(
        '{"data":{"id":9,"tags":[]},"__componenta_cqrs":1}',
        JsonRoundTripCommand::class,
    );

    expect($decoded)->toBe([
        '__componenta_cqrs' => 1,
        'data' => ['id' => 7, 'tags' => ['one', 'two']],
    ])->and($roundTrip)->toEqual($command)
        ->and($reordered)->toEqual(new JsonRoundTripCommand(9));
});

it('rejects unversioned payloads instead of keeping a legacy wire path', function (): void {
    expect(fn () => JsonCommandFixture::decode(
        '{"id":8,"tags":[]}',
        JsonRoundTripCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'must use the versioned envelope');
});

it('ignores public static properties instead of leaking them into payloads', function (): void {
    $payload = JsonCommandFixture::encode(new JsonStaticPropertyCommand(9));

    expect(json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['data'])->toBe(['id' => 9]);
});

it('rejects hooked properties without invoking their getters', function (): void {
    JsonHookedPropertyCommand::$reads = 0;

    expect(fn () => JsonCommandFixture::encode(new JsonHookedPropertyCommand('input')))
        ->toThrow(InvalidCommandPayloadException::class, 'hooked or virtual property')
        ->and(JsonHookedPropertyCommand::$reads)->toBe(0);
});

it('validates decoded fields with exact JSON scalar types before reflection instantiation', function (): void {
    $command = JsonCommandFixture::decode(jsonSerializerPayload([
        'id' => 12,
        'ratio' => 3.0,
        'label' => null,
    ]), JsonStrictTypesCommand::class);
    $literal = JsonCommandFixture::decode(jsonSerializerPayload([
        'enabled' => true,
        'disabled' => false,
    ]), JsonLiteralTypeCommand::class);

    expect($command)->toEqual(new JsonStrictTypesCommand(12, 3.0, null))
        ->and($literal)->toEqual(new JsonLiteralTypeCommand(true, false));
});

it('accepts null for nullable named scalar and class constructor types', function (): void {
    $command = JsonCommandFixture::decode(jsonSerializerPayload([
        'label' => null,
        'at' => null,
    ]), JsonNullableNamedTypesCommand::class);

    expect($command)->toEqual(new JsonNullableNamedTypesCommand(null, null));
});

it('rejects scalar coercion, invalid union members, and non-nullable null', function (array $data, string $message): void {
    expect(fn () => JsonCommandFixture::decode(
        jsonSerializerPayload($data),
        JsonStrictTypesCommand::class,
    ))->toThrow(InvalidCommandPayloadException::class, $message);
})->with([
    [['id' => '12', 'ratio' => 3.0, 'label' => null], 'must match int; string given'],
    [['id' => 12, 'ratio' => 3.0, 'label' => 1], 'must match string|bool|null; int given'],
    [['id' => 12, 'ratio' => true, 'label' => null], 'must match float; bool given'],
    [['id' => null, 'ratio' => 3.0, 'label' => null], 'must match int; null given'],
]);

it('rejects executable capability types before inspecting transported values', function (Closure $operation): void {
    expect($operation)->toThrow(
        InvalidCommandPayloadException::class,
        'does not support executable callable constructor parameter',
    );
})->with([
    'serialize callable' => [
        fn () => JsonCommandFixture::encode(
            new JsonCallableParameterCommand('strlen'),
        ),
    ],
    'callable string' => [
        fn () => JsonCommandFixture::decode(
            jsonSerializerPayload(['callback' => 'system']),
            JsonCallableParameterCommand::class,
        ),
    ],
    'callable array' => [
        fn () => JsonCommandFixture::decode(
            jsonSerializerPayload([
                'callback' => [JsonCallableTarget::class, 'run'],
            ]),
            JsonCallableParameterCommand::class,
        ),
    ],
    'union containing callable' => [
        fn () => JsonCommandFixture::decode(
            jsonSerializerPayload(['callback' => 'safe']),
            JsonCallableUnionCommand::class,
        ),
    ],
    'nullable Closure' => [
        fn () => JsonCommandFixture::decode(
            jsonSerializerPayload(['callback' => null]),
            JsonClosureParameterCommand::class,
        ),
    ],
]);

it('keeps executable-looking text as ordinary data for string fields', function (): void {
    $command = JsonCommandFixture::decode(
        jsonSerializerPayload(['callback' => 'system']),
        JsonStringCapabilityNameCommand::class,
    );

    expect($command)->toEqual(new JsonStringCapabilityNameCommand('system'));
});

it('fails fast for unsupported command shapes and unknown payload fields', function (Closure $operation, string $message): void {
    expect($operation)->toThrow(InvalidCommandPayloadException::class, $message);
})->with([
    [fn () => JsonCommandFixture::encode(new JsonObjectPropertyCommand(new DateTimeImmutable())), 'configure a custom serializer'],
    [fn () => JsonCommandFixture::encode(new JsonPrivateStateCommand('secret')), 'to be public'],
    [fn () => JsonCommandFixture::encode(new JsonVariadicCommand('a', 'b')), 'variadic or by-reference'],
    [fn () => JsonCommandFixture::decode(
        jsonSerializerPayload(['id' => 1, 'tags' => [], 'static' => 'leak']),
        JsonRoundTripCommand::class,
    ), 'unknown field'],
]);


it('restores missing optional constructor fields and rejects missing required fields', function (): void {
    expect(JsonCommandFixture::decode(jsonSerializerPayload(['id' => 7]), JsonRoundTripCommand::class))
        ->toEqual(new JsonRoundTripCommand(7, []))
        ->and(fn () => JsonCommandFixture::decode(jsonSerializerPayload(['tags' => []]), JsonRoundTripCommand::class))
        ->toThrow(InvalidCommandPayloadException::class, "Missing required parameter 'id'");
});

it('validates an absent field default before calling the constructor', function (): void {
    JsonDefaultObjectProbe::$constructions = 0;
    expect(fn () => JsonCommandFixture::decode(
        jsonSerializerPayload([]),
        JsonDefaultObjectProbe::class,
    ))->toThrow(InvalidCommandPayloadException::class, 'unsupported value');
    expect(JsonDefaultObjectProbe::$constructions)->toBe(0);
});

final class JsonDefaultObjectProbe
{
    public static int $constructions = 0;
    public function __construct(public object $data = new stdClass())
    {
        ++self::$constructions;
    }
}
