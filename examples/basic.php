<?php

declare(strict_types=1);

use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Command\Locator\CommandHandlerLocatorInterface;
use Componenta\CQRS\Command\Middleware\HandleCommandHandler;
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\Queue\Codec\JsonMessageCodec;
use Componenta\Queue\InMemory\InMemoryQueue;
use Componenta\Queue\MessageLimits;
use Componenta\Queue\MessageType;
use Componenta\Queue\ProcessingResult;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;
use Psr\Clock\ClockInterface;

$root = dirname(__DIR__);
$explicit = getenv('CQRS_QUEUE_AUTOLOAD');
require $explicit === false
    ? (is_file($root . '/vendor/autoload.php') ? $root . '/vendor/autoload.php' : $root . '/integration/development/vendor/autoload.php')
    : $explicit;

final readonly class WelcomeMember
{
    public function __construct(public string $memberId)
    {
    }
}

$clock = new class () implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
};
$wire = new JsonMessageCodec(new MessageLimits(4_096, 16_384, 4_096, 8));
$queue = new InMemoryQueue('welcome', $wire, $clock, leaseMilliseconds: 30_000, maxDeliveries: 3);
$registry = new CommandRegistry([
    new CommandRegistration(
        WelcomeMember::class,
        new MessageType('member.welcome', 1),
        'welcome',
        new CallbackCommandCodec(
            static fn (WelcomeMember $command): string => $command->memberId,
            static function (string $payload): WelcomeMember {
                if ($payload === '') {
                    throw new InvalidCommandPayloadException('A member ID is required.');
                }
                return new WelcomeMember($payload);
            },
        ),
        new ContextHeaders(['tenant' => 'tenant']),
    ),
]);
$locator = new class () implements CommandHandlerLocatorInterface {
    /** @var array<string,true> Process-local demonstration of an idempotent effect. */
    public array $welcomed = [];

    public function locateFor(object $command): callable
    {
        return function (WelcomeMember $command): void {
            $this->welcomed[$command->memberId] = true;
        };
    }
};
$bus = new CommandBus(new HandleCommandHandler($locator), [new EnqueueMiddleware($registry, ['welcome' => $queue->publisher()])]);
$operation = $bus->dispatch(new WelcomeMember('member-42'), ['tenant' => 'example']);
$receiver = $queue->receiver();
try {
    $worker = new Worker($receiver, $wire, new QueueCommandHandler($bus, $registry, 'welcome'), new NoRetryPolicy());
    $result = $worker->processOne();
    if ($result !== ProcessingResult::Acknowledged || count($locator->welcomed) !== 1) {
        throw new RuntimeException('The example did not complete its one command.');
    }
    printf("Original operation: %s\nQueue result: %s\nBusiness effects: %d\n", $operation->id->toString(), $result->value, count($locator->welcomed));
} finally {
    $receiver->close();
}
