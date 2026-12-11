<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;

/** Converts one configured object field to and from a JSON-compatible representation. */
interface ObjectFieldCodecInterface
{
    /** Returns the field's JSON data. */
    public function encode(object $value): mixed;

    /** @throws InvalidCommandPayloadException When the reference cannot produce a valid field value. */
    public function decode(mixed $value): object;
}
