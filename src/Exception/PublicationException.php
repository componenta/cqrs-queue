<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue\Exception;

use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\Exception\TransportException;
use Componenta\Queue\Message;
use Componenta\Queue\OperationOutcome;
use InvalidArgumentException;
use Throwable;

/** Recover through the configured publisher with this exact publication, never by redispatching the command. */
final class PublicationException extends TransportException
{
    public function __construct(
        public readonly Message $originalMessage,
        public readonly int $delayMilliseconds,
        public readonly string $destination,
        OperationOutcome $outcome,
        Throwable $previous,
    ) {
        Names::destination($destination);
        if ($delayMilliseconds < 0) {
            throw new InvalidArgumentException('The original publication delay must be non-negative.');
        }
        parent::__construct('The command publication was not confirmed; inspect its classified outcome and retained publication.', $outcome, $previous);
    }
}
