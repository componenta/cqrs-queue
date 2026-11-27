<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Benchmarks;

final readonly class BenchCommand
{
    public function __construct(public string $payload)
    {
    }
}
