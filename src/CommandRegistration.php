<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\MessageType;
use InvalidArgumentException;
use ReflectionClass;

use function class_exists;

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

    public static function fromAttribute(
        string $commandClass,
        CommandCodecInterface $codec,
        ContextHeaders $context = new ContextHeaders(),
    ): self {
        if (!class_exists($commandClass)) {
            throw new InvalidArgumentException('A command registration must name a known application class.');
        }

        $class = new ReflectionClass($commandClass);
        $attributes = $class->getAttributes(Async::class);
        if (count($attributes) !== 1) {
            throw new InvalidArgumentException('An attributed command must declare exactly one Async attribute.');
        }

        $async = $attributes[0]->newInstance();

        return new self($class->getName(), $async->type, $async->destination, $codec, $context, $async->delayMilliseconds);
    }
}
