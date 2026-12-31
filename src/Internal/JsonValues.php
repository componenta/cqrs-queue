<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Internal;

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use JsonException;

use function preg_match;

/** @internal Lossless JSON values shared by command payloads and operation context. */
final class JsonValues
{
    private const int MAX_NESTING_DEPTH = 64;

    /** @param int<1, 2147483647> $depth */
    public static function decode(string $payload, int $depth = 512): mixed
    {
        try {
            $value = json_decode($payload, true, $depth, JSON_THROW_ON_ERROR);
            $integers = json_decode($payload, true, $depth, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $error) {
            throw new InvalidCommandPayloadException('Failed to decode JSON: ' . $error->getMessage(), previous: $error);
        }

        if (self::containsOutOfRangeJsonInteger($value, $integers)) {
            throw new InvalidCommandPayloadException('JSON contains an integer outside the PHP integer range.');
        }

        return $value;
    }

    public static function assertSupported(mixed $value, string $path, int $depth = 0): void
    {
        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidCommandPayloadException("JSON field '{$path}' must contain a finite float.");
            }

            return;
        }

        if (is_array($value)) {
            if ($depth >= self::MAX_NESTING_DEPTH) {
                throw new InvalidCommandPayloadException(sprintf(
                    'JSON field "%s" exceeds the maximum JSON nesting depth of %d.',
                    $path,
                    self::MAX_NESTING_DEPTH,
                ));
            }

            foreach ($value as $key => $item) {
                if (\ReflectionReference::fromArrayElement($value, $key) !== null) {
                    throw new InvalidCommandPayloadException(sprintf(
                        'JSON field "%s.%s" contains a PHP reference; configure a custom serializer.',
                        $path,
                        $key,
                    ));
                }
                self::assertSupported($item, $path . '.' . $key, $depth + 1);
            }

            return;
        }

        throw new InvalidCommandPayloadException(sprintf(
            'JSON field "%s" contains unsupported value of type %s; configure a custom serializer.',
            $path,
            get_debug_type($value),
        ));
    }

    public static function equivalent(mixed $expected, mixed $actual, int $depth = 0): bool
    {
        if ($depth > self::MAX_NESTING_DEPTH) {
            return false;
        }

        if (is_float($expected) || is_float($actual)) {
            return is_float($expected)
                && is_float($actual)
                && pack('E', $expected) === pack('E', $actual);
        }

        if (is_array($expected) && is_array($actual)) {
            if (array_keys($expected) !== array_keys($actual) || key($expected) !== key($actual)) {
                return false;
            }

            foreach ($expected as $key => $value) {
                if (!self::equivalent($value, $actual[$key], $depth + 1)) {
                    return false;
                }
            }

            // Equal keys and values do not imply the same next integer index.
            // Probe copies; an occupied PHP_INT_MAX makes appending impossible
            // for both arrays, so no probe is needed in that case.
            if (array_key_exists(PHP_INT_MAX, $expected)) {
                return true;
            }
            $expected[] = null;
            $actual[] = null;
            return array_key_last($expected) === array_key_last($actual);
        }

        return $expected === $actual;
    }

    private static function containsOutOfRangeJsonInteger(mixed $decoded, mixed $bigIntegerAware): bool
    {
        $stack = [[$decoded, $bigIntegerAware]];

        while ($stack !== []) {
            [$value, $aware] = array_pop($stack);

            if (is_float($value)
                && is_string($aware)
                && preg_match('/^-?[0-9]+$/D', $aware) === 1
            ) {
                return true;
            }

            if (!is_array($value)) {
                if (is_array($aware)) {
                    return true;
                }
                continue;
            }

            if (!is_array($aware) || array_keys($value) !== array_keys($aware)) {
                return true;
            }

            foreach ($value as $key => $nested) {
                $stack[] = [$nested, $aware[$key]];
            }
        }

        return false;
    }
}
