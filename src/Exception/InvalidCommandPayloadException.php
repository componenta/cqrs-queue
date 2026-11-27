<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Exception;

/** A registered codec's expected malformed/unsupported input; unexpected errors keep their own type. */
final class InvalidCommandPayloadException extends \RuntimeException
{
}
