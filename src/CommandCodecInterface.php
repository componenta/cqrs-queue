<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;

/** A trusted codec registered for one known command type; it never selects a class from wire input. */
interface CommandCodecInterface
{
    /** Encodes an instance of the command class paired with this codec. */
    public function encode(object $command): string;

    /** @throws InvalidCommandPayloadException When the payload is expected malformed/unsupported input. */
    public function decode(string $payload): object;
}
