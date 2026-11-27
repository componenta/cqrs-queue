<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class TestClock implements ClockInterface
{
    public function __construct(private DateTimeImmutable $time = new DateTimeImmutable('2026-11-27T12:00:00Z'))
    {
    }

    public function now(): DateTimeImmutable
    {
        return $this->time;
    }

    public function advance(int $milliseconds): void
    {
        $this->time = $this->time->modify('+' . $milliseconds . ' milliseconds');
    }
}
