<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Tests\Fixture;

final readonly class SendWelcome
{
    public function __construct(public string $recipient)
    {
    }
}
