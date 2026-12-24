<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\Identity\UuidInterface;
use DateTimeImmutable;
use Throwable;

/** Injects a failure at the public immutable operation-derivation boundary. */
final class FailingDerivationOperation implements OperationInterface
{
    public UuidInterface $id {
        get => $this->inner->id;
    }

    public DateTimeImmutable $createdAt {
        get => $this->inner->createdAt;
    }

    public ?OperationResult $result {
        get => $this->inner->result;
    }

    public bool $isCompleted {
        get => $this->inner->isCompleted;
    }

    public object $command {
        get => $this->inner->command;
    }

    /** @var array<string,mixed> */
    public array $attributes {
        get => $this->inner->attributes;
    }

    public function __construct(private readonly OperationInterface $inner, private readonly Throwable $failure)
    {
    }

    public function withResult(OperationResult $result): OperationInterface
    {
        return $this->inner->withResult($result);
    }

    public function withAttributes(array $attributes): OperationInterface
    {
        return $this->inner->withAttributes($attributes);
    }

    public function withAttribute(string $name, mixed $value): OperationInterface
    {
        throw $this->failure;
    }

    public function withoutAttribute(string $name): OperationInterface
    {
        return $this->inner->withoutAttribute($name);
    }
}
