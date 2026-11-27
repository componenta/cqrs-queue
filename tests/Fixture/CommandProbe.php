<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Throwable;

final class CommandProbe implements OperationHandlerInterface
{
    /** @var list<OperationInterface> */
    public array $operations = [];
    public ?Throwable $error = null;

    public function handle(OperationInterface $operation): OperationInterface
    {
        $this->operations[] = $operation;
        if ($this->error !== null) {
            throw $this->error;
        }
        return $operation->withResult(new OperationResult('handled'));
    }
}
