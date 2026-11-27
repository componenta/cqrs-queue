<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\Queue\MessageType;
use InvalidArgumentException;

/** Exact class and alias/schema indexes; lookup never loads a class named by a message. */
final readonly class CommandRegistry
{
    /** @var array<class-string,CommandRegistration> */
    private array $byClass;

    /** @var array<string,array<int,CommandRegistration>> */
    private array $byType;

    /** @param iterable<CommandRegistration> $registrations */
    public function __construct(iterable $registrations)
    {
        $classes = [];
        $types = [];
        foreach ($registrations as $value) {
            $registration = self::registration($value);
            if (isset($classes[$registration->commandClass])) {
                throw new InvalidArgumentException('A command class must have one unambiguous publication registration.');
            }
            if (isset($types[$registration->type->name][$registration->type->schemaVersion])) {
                throw new InvalidArgumentException('A command alias/schema pair is already registered.');
            }
            $classes[$registration->commandClass] = $registration;
            $types[$registration->type->name][$registration->type->schemaVersion] = $registration;
        }
        $this->byClass = $classes;
        $this->byType = $types;
    }

    public function forCommand(object $command): ?CommandRegistration
    {
        return $this->byClass[$command::class] ?? null;
    }

    public function forType(MessageType $type): ?CommandRegistration
    {
        return $this->byType[$type->name][$type->schemaVersion] ?? null;
    }

    private static function registration(mixed $value): CommandRegistration
    {
        if (!$value instanceof CommandRegistration) {
            throw new InvalidArgumentException('The command registry accepts only CommandRegistration values.');
        }
        return $value;
    }
}
