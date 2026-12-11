<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Attribute;

use Attribute;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\MessageType;
use InvalidArgumentException;

/** Declares a command's message type, destination and minimum delay. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Async
{
    public MessageType $type;

    public function __construct(
        string $name,
        int $schemaVersion = 1,
        public string $destination = 'default',
        public int $delayMilliseconds = 0,
    ) {
        $this->type = new MessageType($name, $schemaVersion);
        Names::destination($destination);
        if ($delayMilliseconds < 0) {
            throw new InvalidArgumentException('The publication delay must be non-negative.');
        }
    }
}
