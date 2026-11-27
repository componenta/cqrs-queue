<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

use Componenta\Queue\CountAccuracy;
use Componenta\Queue\DeliveryInterface;
use Componenta\Queue\DeliveryMetadata;
use Componenta\Queue\FailureDetails;
use Componenta\Queue\LeaseInterface;
use Componenta\Queue\RawMessage;
use Componenta\Queue\ReceiverInterface;
use DateTimeImmutable;
use Throwable;

final class SettlementProbe implements ReceiverInterface, DeliveryInterface
{
    /** @var list<string> */
    public array $calls = [];
    public ?Throwable $ackError = null;
    public ?Throwable $failError = null;

    public function __construct(private readonly RawMessage $message)
    {
    }

    public function receive(int $waitMilliseconds = 0): ?DeliveryInterface
    {
        $this->calls[] = 'receive';
        return $this;
    }
    public function close(): void
    {
        $this->calls[] = 'close';
    }
    public function raw(): RawMessage
    {
        return $this->message;
    }
    public function metadata(): DeliveryMetadata
    {
        return new DeliveryMetadata('mail', 0, 1, CountAccuracy::Exact, new DateTimeImmutable('2026-11-27T12:00:00Z'));
    }
    public function lease(): ?LeaseInterface
    {
        return null;
    }
    public function acknowledge(): void
    {
        $this->calls[] = 'acknowledge';
        if ($this->ackError !== null) {
            throw $this->ackError;
        }
    }
    public function retry(int $delayMilliseconds): void
    {
        $this->calls[] = 'retry';
    }
    public function fail(FailureDetails $failure): void
    {
        $this->calls[] = 'fail';
        if ($this->failError !== null) {
            throw $this->failError;
        }
    }
}
