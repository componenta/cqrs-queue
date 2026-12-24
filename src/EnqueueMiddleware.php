<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Command\Exception\OperationAlreadyCompletedException;
use Componenta\CQRS\Command\Middleware\MiddlewareInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Queue\Exception\PublicationException;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\Exception\MessageConflictException;
use Componenta\Queue\Exception\TransportException;
use Componenta\Queue\Exception\UnsupportedFeatureException;
use Componenta\Queue\Message;
use Componenta\Queue\OperationOutcome;
use Componenta\Queue\PublisherInterface;
use InvalidArgumentException;
use Override;
use Throwable;

final readonly class EnqueueMiddleware implements MiddlewareInterface
{
    public const string ATTR_EXECUTION_MODE = '__execution_mode';
    public const string ATTR_DELAY_MILLISECONDS = '__queue_delay_milliseconds';

    /** @var array<string,PublisherInterface> */
    private array $publishers;

    /** @param array<array-key,mixed> $publishers Destination label => already configured publisher. */
    public function __construct(private CommandRegistry $commands, array $publishers)
    {
        $snapshot = [];
        foreach ($publishers as $destination => $publisher) {
            if (!$publisher instanceof PublisherInterface) {
                throw new InvalidArgumentException('Publishers must map destination labels to PublisherInterface objects.');
            }
            // PHP converts canonical integer-string array keys, such as '123', into integers.
            $destination = (string) $destination;
            Names::destination($destination);
            $snapshot[$destination] = $publisher;
        }
        $this->publishers = $snapshot;
    }

    #[Override]
    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        if (array_key_exists(self::ATTR_EXECUTION_MODE, $operation->attributes)) {
            $mode = $operation->attributes[self::ATTR_EXECUTION_MODE];
            if (!$mode instanceof ExecutionMode) {
                throw new InvalidArgumentException('The trusted execution override must be an ExecutionMode value.');
            }
            if ($mode === ExecutionMode::SYNC) {
                return $handler->handle($operation);
            }
        }
        $registration = $this->commands->forCommand($operation->command);
        if ($registration === null) {
            return $handler->handle($operation);
        }
        if ($operation->isCompleted) {
            throw new OperationAlreadyCompletedException('An already completed command cannot be published.');
        }
        $publisher = $this->publishers[$registration->destination] ?? throw new InvalidArgumentException('No publisher is configured for the registered command destination.');
        $delay = array_key_exists(self::ATTR_DELAY_MILLISECONDS, $operation->attributes)
            ? $operation->attributes[self::ATTR_DELAY_MILLISECONDS]
            : $registration->delayMilliseconds;
        if (!is_int($delay) || $delay < 0) {
            throw new InvalidArgumentException('The publication delay override must be a non-negative integer.');
        }
        $headers = $registration->context->encode($operation->attributes);
        $message = new Message(
            $operation->id->toString(),
            $registration->type,
            $registration->codec->encode($operation->command),
            $headers,
        );
        // Custom operation implementations may fail while deriving the return value.
        $queuedOperation = $operation->withAttribute(self::ATTR_EXECUTION_MODE, ExecutionMode::ASYNC);
        try {
            $publisher->publish($message, $delay);
        } catch (Throwable $error) {
            throw new PublicationException($message, $delay, $registration->destination, self::outcome($error), $error);
        }
        return $queuedOperation;
    }

    private static function outcome(Throwable $error): OperationOutcome
    {
        if ($error instanceof TransportException) {
            return $error->outcome;
        }
        if ($error instanceof InvalidArgumentException || $error instanceof UnsupportedFeatureException || $error instanceof MessageConflictException) {
            return OperationOutcome::NotApplied;
        }
        return OperationOutcome::Indeterminate;
    }

    public static function isAsync(OperationInterface $operation): bool
    {
        return !$operation->isCompleted
            && ($operation->attributes[self::ATTR_EXECUTION_MODE] ?? null) === ExecutionMode::ASYNC;
    }
}
