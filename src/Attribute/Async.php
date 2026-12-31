<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Attribute;

use Attribute;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\MessageType;
use InvalidArgumentException;

use function trim;

/** Declares a command's message type, destination, minimum delay and optional codec service. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Async
{
    public MessageType $type;

    /** @param string|null $codec DI service ID of a CommandCodecInterface, usually its class name. */
    public function __construct(
        string $name,
        int $schemaVersion = 1,
        public string $destination = 'default',
        public int $delayMilliseconds = 0,
        public ?string $codec = null,
    ) {
        $this->type = new MessageType($name, $schemaVersion);
        Names::destination($destination);
        if ($delayMilliseconds < 0) {
            throw new InvalidArgumentException('The publication delay must be non-negative.');
        }
        if ($codec !== null && trim($codec) === '') {
            throw new InvalidArgumentException('The command codec service ID must not be blank.');
        }
    }
}
