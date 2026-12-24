<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Internal;

use Componenta\CQRS\Queue\Attribute\Async;
use Componenta\CQRS\Queue\CommandRegistration;
use InvalidArgumentException;

/** @internal Shared by CQRS App at build time and the queue registry at runtime. */
final class CommandTypes
{
    /**
     * @template T of Async|CommandRegistration
     * @param array<class-string,T> $commands
     * @return array<string,array<int,T>>
     */
    public static function index(array $commands): array
    {
        $types = [];
        foreach ($commands as $command) {
            $type = $command->type;
            if (isset($types[$type->name][$type->schemaVersion])) {
                throw new InvalidArgumentException(sprintf(
                    'A command alias/schema pair is already registered: %s/%d.',
                    $type->name,
                    $type->schemaVersion,
                ));
            }
            $types[$type->name][$type->schemaVersion] = $command;
        }

        return $types;
    }
}
