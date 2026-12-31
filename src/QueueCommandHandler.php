<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Command\CommandBusInterface;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Message;
use Componenta\Queue\MessageHandlerInterface;
use Componenta\Queue\ProcessingContext;
use InvalidArgumentException;
use LogicException;
use Override;

use function in_array;

/** Admits one known command, then uses the normal CQRS bus in trusted synchronous mode. */
final readonly class QueueCommandHandler implements MessageHandlerInterface
{
    public const string ATTR_ORIGINAL_OPERATION_ID = '__original_operation_id';
    public const string ATTR_PROCESSING_CONTEXT = '__queue_processing_context';

    /** @var array<string,mixed> */
    private array $trustedAttributes;

    /** @param array<array-key,mixed> $trustedAttributes Local worker configuration, never transported. */
    public function __construct(
        private CommandBusInterface $bus,
        private CommandRegistry $commands,
        private string $destination,
        array $trustedAttributes = [],
    ) {
        Names::destination($destination);
        $snapshot = [];
        foreach ($trustedAttributes as $name => $value) {
            $name = Names::attribute($name, true);
            if (in_array($name, [self::ATTR_ORIGINAL_OPERATION_ID, self::ATTR_PROCESSING_CONTEXT, EnqueueMiddleware::ATTR_EXECUTION_MODE], true)) {
                throw new InvalidArgumentException('The bridge owns original identity, execution mode and processing context attributes.');
            }
            $snapshot[$name] = $value;
        }
        $this->trustedAttributes = $snapshot;
    }

    #[Override]
    public function handle(Message $message, ProcessingContext $context): void
    {
        $registration = $this->commands->forType($message->type);
        if ($registration === null || $registration->destination !== $this->destination || $context->metadata->source !== $this->destination) {
            throw new PermanentMessageException('The command alias/schema is not admitted for this configured destination.');
        }
        // Complete context admission before invoking any application decoder/constructor.
        $attributes = $registration->context->decode($message->headers);
        try {
            $command = $registration->codec->decode($message->body);
        } catch (InvalidCommandPayloadException $error) {
            throw new PermanentMessageException('The registered command payload is invalid.', previous: $error);
        }
        if ($command::class !== $registration->commandClass) {
            throw new PermanentMessageException('The registered decoder returned an unexpected command type.');
        }
        $operation = $this->bus->dispatch($command, [
            ...$attributes,
            ...$this->trustedAttributes,
            self::ATTR_ORIGINAL_OPERATION_ID => $message->id,
            self::ATTR_PROCESSING_CONTEXT => $context,
            EnqueueMiddleware::ATTR_EXECUTION_MODE => ExecutionMode::SYNC,
        ]);
        if (!$operation->isCompleted) {
            throw new LogicException('Queued command dispatch returned without a completed CQRS result.');
        }
    }
}
