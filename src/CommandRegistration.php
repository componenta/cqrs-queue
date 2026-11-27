<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\MessageType;
use InvalidArgumentException;
use ReflectionClass;

/** Registration is trusted application configuration, never reconstructed from message content. */
final readonly class CommandRegistration
{
    /** @var class-string */
    public string $commandClass;

    public function __construct(
        string $commandClass,
        public MessageType $type,
        public string $destination,
        public CommandCodecInterface $codec,
        public ContextHeaders $context = new ContextHeaders(),
        public int $delayMilliseconds = 0,
    ) {
        Names::destination($destination);
        if ($delayMilliseconds < 0) {
            throw new InvalidArgumentException('The publication delay must be non-negative.');
        }
        if (!class_exists($commandClass)) {
            throw new InvalidArgumentException('A command registration must name a known application class.');
        }
        $class = new ReflectionClass($commandClass);
        if ($class->isAbstract()) {
            throw new InvalidArgumentException('A command registration must name a concrete command class.');
        }
        $this->commandClass = $class->getName();
    }
}
