<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Internal;

use InvalidArgumentException;

use function preg_match;
use function str_starts_with;
use function trim;

/** @internal Shared configuration validation; no service resolution or I/O. */
final class Names
{
    public static function destination(string $name): void
    {
        if (trim($name) === '' || preg_match('//u', $name) !== 1 || preg_match('/\p{Cc}/u', $name) !== 0) {
            throw new InvalidArgumentException('Destination labels must be non-empty UTF-8 without control characters.');
        }
    }

    public static function attribute(mixed $name, bool $reservedAllowed = false): string
    {
        if (!is_string($name) || trim($name) === ''
            || preg_match('//u', $name) !== 1 || preg_match('/\p{Cc}/u', $name) !== 0
            || (!$reservedAllowed && str_starts_with($name, '__'))) {
            throw new InvalidArgumentException('Context attribute names must be non-empty strings; transported names cannot start with __.');
        }
        return $name;
    }
}
