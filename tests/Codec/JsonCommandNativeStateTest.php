<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Queue\Tests\Fixture\JsonCommandFixture;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\Queue\PublisherInterface;
use Componenta\CQRS\Queue\Attribute\Async;

class JsonNativeStorageBase extends SplObjectStorage
{
}

#[Async('codec.native')]
final class JsonNativeStorageCommand extends JsonNativeStorageBase
{
    public static int $constructions = 0;

    public function __construct(public int $id)
    {
        ++self::$constructions;
    }
}

it('rejects inherited native state before sending a JSON command', function (): void {
    JsonNativeStorageCommand::$constructions = 0;
    $command = new JsonNativeStorageCommand(7);
    $command[new stdClass()] = 'required-item';
    $publisher = $this->createMock(PublisherInterface::class);
    $publisher->expects($this->never())->method('publish');
    $handler = $this->createMock(OperationHandlerInterface::class);
    $handler->expects($this->never())->method('handle');
    $middleware = JsonCommandFixture::enqueue($command, $publisher);

    expect(fn () => $middleware->execute(Operation::create($command), $handler))
        ->toThrow(InvalidCommandPayloadException::class, 'SplObjectStorage');
    expect($command)->toHaveCount(1)
        ->and(JsonNativeStorageCommand::$constructions)->toBe(1);
});

it('rejects JSON reconstruction of native state before invoking the constructor', function (string $class, array $data): void {
    JsonNativeStorageCommand::$constructions = 0;
    $payload = json_encode(['__componenta_cqrs' => 1, 'data' => $data], JSON_THROW_ON_ERROR);

    expect(fn () => JsonCommandFixture::decode($payload, $class))
        ->toThrow(InvalidCommandPayloadException::class, 'SplObjectStorage');
    expect(JsonNativeStorageCommand::$constructions)->toBe(0);
})->with([
    'internal class' => [SplObjectStorage::class, []],
    'indirect internal ancestor' => [JsonNativeStorageCommand::class, ['id' => 7]],
]);

class JsonStoredStateBase extends stdClass
{
    public function __construct(public int $id)
    {
    }
}

final class JsonStoredStateChild extends JsonStoredStateBase
{
}

it('preserves public constructor state inherited through a stdClass ancestor', function (): void {
    $payload = JsonCommandFixture::encode(new JsonStoredStateChild(7));
    $restored = JsonCommandFixture::decode($payload, JsonStoredStateChild::class);

    expect($restored)->toBeInstanceOf(JsonStoredStateChild::class)
        ->and($restored->id)->toBe(7);
});
