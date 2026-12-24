# Componenta CQRS Queue

[Русская документация](README.ru.md)

An explicit bridge from Componenta CQRS commands to Componenta Queue. The producer publishes a registered command as an immutable queue message. The consumer admits a known alias, schema and context, then executes the normal CQRS command bus synchronously. Queue owns delivery, leases, durable retry and failure storage.

## Requirements and release status

The package requires 64-bit PHP `^8.5.13`, `componenta/cqrs:^5.0.1`, `componenta/queue:^1.1` and `componenta/reflection:^3.1.2`. Install it from Packagist.

```sh
composer require componenta/cqrs-queue:^1.1
```

Reflection checks constructor types during encoding and decoding. The bridge has no direct dependency on App, a DI container, an ORM, a serializer, Console or the retired transport packages. Applications can combine it with `queue-app`, `queue-console` and a durable queue adapter.

## Register a command explicitly

A registration maps one exact application command class to a public alias/schema, destination and command codec. The codec handles the command body; the queue adapter's `MessageCodecInterface` handles the outer queue wire format and size limits. No PHP class name is read from the incoming message to select or autoload its command class.

```php
use Componenta\CQRS\Queue\CallbackCommandCodec;
use Componenta\CQRS\Queue\CommandRegistration;
use Componenta\CQRS\Queue\CommandRegistry;
use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\Queue\MessageType;

final readonly class WelcomeMember
{
    public function __construct(public string $memberId) {}
}

$commands = new CommandRegistry([
    new CommandRegistration(
        WelcomeMember::class,
        new MessageType('member.welcome', 1),
        'welcome',
        new CallbackCommandCodec(
            static fn (WelcomeMember $command): string => $command->memberId,
            static function (string $body): WelcomeMember {
                if ($body === '') {
                    throw new InvalidCommandPayloadException('A member ID is required.');
                }
                return new WelcomeMember($body);
            },
        ),
        new ContextHeaders(['tenant' => 'tenant', 'trace_id' => 'trace']),
        delayMilliseconds: 0,
    ),
]);
```

`CommandRegistry` rejects duplicate classes and duplicate alias/schema pairs. Class matching is exact, including the decoded object: subclasses do not implicitly inherit routes. A single registry cannot register the same DTO class for both schema 1 and schema 2. Use distinct versioned DTO classes and registrations, or an explicit drain/migration. Registrations are trusted application configuration, so checking a configured class may invoke the application autoloader.

`CallbackCommandCodec` pairs an encoder and decoder for one command type. Declare the command class as the encoder parameter and decoder return type so static analysis can check both callbacks.

The application codec must validate its body before constructing a command. Expected malformed input should raise `InvalidCommandPayloadException`; the consumer translates that decoding error to Queue's `PermanentMessageException`. Unexpected decoder errors and business-handler exceptions propagate unchanged. The bridge deliberately does not catch the payload exception around business execution, where it might describe a different failure.

## Compose the producer and consumer

Attach the middleware to a real CQRS bus with its normal synchronous terminal handler. Publishers are already configured for destinations; a destination is a label, not a connection string.

```php
use Componenta\CQRS\Command\CommandBus;
use Componenta\CQRS\Queue\EnqueueMiddleware;
use Componenta\CQRS\Queue\QueueCommandHandler;
use Componenta\Queue\Retry\NoRetryPolicy;
use Componenta\Queue\Worker;

// $terminal is the application's normal CQRS OperationHandlerInterface.
// $queue is a configured queue adapter; $wireCodec is its message codec.
$bus = new CommandBus($terminal, [
    new EnqueueMiddleware($commands, ['welcome' => $queue->publisher()]),
]);
$operation = $bus->dispatch(new WelcomeMember('member-42'), [
    'tenant' => 'example',
    'trace_id' => 'trace-123',
]);

$receiver = $queue->receiver();
try {
    $worker = new Worker(
        $receiver,
        $wireCodec,
        new QueueCommandHandler($bus, $commands, 'welcome'),
        new NoRetryPolicy(),
    );
    $result = $worker->processOne();
} finally {
    $receiver->close();
}
```

[examples/basic.php](examples/basic.php) is a complete runnable composition with the real CQRS `HandleCommandHandler`, Queue's in-memory adapter and a process-local demonstration effect. Run `php examples/basic.php` after installing dependencies. The example demonstrates the API; process-local memory does not provide production durability or durable business idempotency.

Successful enqueue returns the original operation ID with `ExecutionMode::ASYNC` and no result. It confirms publication under the configured publisher's contract, not completion of the business command. An unregistered command passes to the synchronous terminal unchanged. `QueryBus` is not intercepted: queries continue to return their normal synchronous results. There is no queued-query, reply-to or RPC API.

`EnqueueMiddleware::ATTR_DELAY_MILLISECONDS` accepts a non-negative integer override; otherwise the registration's delay is used. A trusted caller can set `EnqueueMiddleware::ATTR_EXECUTION_MODE` to the bridge's `ExecutionMode::SYNC`. Strings and the legacy transport's enum are not valid overrides.

The queue consumer always applies this typed synchronous override locally. It cannot be supplied through transported context. The same bus can therefore be used on both sides without re-enqueueing the received command. The synchronous pipeline must either throw or return an operation with a non-null `OperationResult`. The standard `HandleCommandHandler` satisfies this even when the business handler returns `null` or `void`. A deferred, uncompleted operation is an error and is not acknowledged.

After a normal dispatch through the bridge, `EnqueueMiddleware::isAsync($operation)` checks for the asynchronous mode and an incomplete operation. The producer's `$operation->isCompleted` stays false after worker execution. The worker runs a separate operation and carries the producer ID in `QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID`.

With `componenta/cqrs-app`, put `#[Async('member.welcome', destination: 'welcome')]` on a command in the application's discovery paths. Import `Componenta\CQRS\Queue\Attribute\Async`. Use the container's `CommandRegistry` for both `EnqueueMiddleware` and `QueueCommandHandler`. The attribute also accepts `schemaVersion`, `delayMilliseconds` and a custom codec service ID such as `codec: WelcomeCodec::class`. CQRS App selects the custom service first, then the actor codec for `ActorAwareInterface`, then JSON for other commands.

For standalone use, pass the codec and any per-command context mapping directly to `CommandRegistration::fromAttribute()`. This low-level API does not resolve services.

`JsonCommandCodec` binds one trusted constructor-backed command class. It
preserves the JSON types and rejects ambiguous reconstruction, PHP references,
unsupported property state and lossy serialization. Use a command-specific
codec for a different object or wire format. Policy provides
`ActorAwareCommandCodec` to rehydrate the current actor from a UUID and run
the ordinary authorization middleware on receipt.

Each JSON field supports up to 64 nested arrays. The envelope does not count toward this limit. For object fields, `self` and `parent` refer to the class declaring the constructor, even when a subclass inherits it.

## Context admission and identity

The consumer checks the exact alias/schema, configured destination and delivery source, then the entire bridge context, **before invoking the command decoder**. The versioned bridge header is `cqrs-format: 1`. `ContextHeaders(['tenant' => 'tenant'])` maps only the string-valued CQRS attribute `tenant` to `cqrs-context-tenant`. Missing optional values stay absent. Attribute names starting with `__`, duplicate wire names, non-string values and malformed UTF-8 are rejected. Wire suffixes are lower-case ASCII identifiers starting with a letter.

`ContextHeaders(['tenant' => 'tenant'], jsonAttributes: ['input' => 'input'])`
selects `cqrs-format: 2` and preserves JSON values for the allowlisted `input`
attribute. Configure both ends of a destination with the same mapping. Use a
separate destination or drain the existing one before changing its format.

Unknown `cqrs-*` headers are rejected, including forged runtime fields. Other queue headers are ignored by context mapping. The bridge does not automatically serialize the operation attributes, a result, a receipt, a container, a service object or credentials. Allowlisting a tenant label is not authorization: application middleware must still authenticate the producer and authorize the requested action before effects.

The optional fourth `QueueCommandHandler` argument contains trusted, local attributes. They override matching transported context; original identity, processing context and execution mode are reserved to the bridge. Configuration arrays are copied, including breaking external references to their top-level entries. Referenced service objects are not cloned; applications own their lifetimes and per-message scoping.

| Value | Meaning |
| --- | --- |
| Queue `Message::id` | Original producer operation ID; stable across delivery, retry and same-message recovery. |
| `QueueCommandHandler::ATTR_ORIGINAL_OPERATION_ID` | The same provenance ID supplied to the consumer CQRS operation. |
| Consumer `OperationInterface::id` | A newly created execution ID from the real CQRS operation factory on each dispatch. |
| `QueueCommandHandler::ATTR_PROCESSING_CONTEXT` | Current delivery metadata and the restricted optional lease capability. It has no acknowledgement or settlement methods. |

The bridge neither restores the old operation nor generates its own UUID. The CQRS factory owns fresh execution identity and timestamps. Queue owns retry and delivery counters.

## Recover an uncertain publication

Calling `dispatch()` again creates a new operation ID. That is a new publication, so it cannot safely recover an uncertain first call. `PublicationException` retains the exact immutable `originalMessage`, original delay, destination, classified `outcome` and original publisher error as `getPrevious()`.

```php
use Componenta\CQRS\Queue\Exception\PublicationException;

try {
    $bus->dispatch(new WelcomeMember('member-42'), ['tenant' => 'example']);
} catch (PublicationException $failure) {
    // After the application's recovery decision, reuse the exact publication.
    $publishers[$failure->destination]->publish(
        $failure->originalMessage,
        $failure->delayMilliseconds,
    );
}
```

The example shows the recovery primitive, not an automatic retry loop. `NotApplied` means the attempted publication is known not to have taken effect. `Indeterminate` means acceptance could have happened. Known Queue transport outcomes are preserved; unexpected publisher errors are conservatively indeterminate. Local validation and capability/conflict rejections are not applied. Preparation errors before invoking the publisher propagate directly because no publication has been attempted.

The returned asynchronous operation is prepared before invoking the publisher. If a custom `OperationInterface` implementation fails while deriving it, no publication occurs; successful publication is followed only by returning the already prepared operation.

Same-ID replay relies on the adapter's publication identity and retention contract. Reuse the same payload, headers, type and original delay; do not turn a duplicate/conflict into a new ID. This does not make arbitrary external business effects exactly once. Handlers still need application-level idempotency within their own effect boundary.

## Retry, failure and migration

Configure Queue `Worker` with the application retry policy. Durable redelivery is owned by that worker and the durable adapter. Avoid multiplying it with an unbounded local retry middleware in the CQRS bus. This bridge does not acknowledge, fail, renew or publish a replacement message from its command handler. Queue Worker preserves settlement uncertainty and original handling errors according to its own contract.

`queue-app` can wrap `QueueCommandHandler` in a message scope; `queue-console` can drive the worker and durable failure operations. The bridge has no dependency on either. Application source, prepared and warmed compositions should register the same explicit command mappings and trusted middleware.

Deploy Queue consumers and producers on new destinations. Stop publishing to
the former `cqrs-transport` destinations and keep their original consumers
running until ready, delayed and in-flight work has settled. Resolve or export
retained failures before removing those consumers and their storage. A schema
change requires a compatible registered decoder or an explicit migration. An
unknown schema is a permanent message failure.

To replace the former CQRS transport in a deployment, apply the following
changes in order.

1. Choose a stable Queue alias and schema for each command. Register the target
   destination, bound codec and context. Convert the previous delay in seconds
   to milliseconds. Use `jsonAttributes` on `ContextHeaders` for admitted
   arrays, integers, floats, booleans or null. Existing string context keeps
   format 1. Registrations with JSON fields use format 2, which requires a
   consumer configured with the same mappings.
2. Configure `queue:work` and the Queue adapter for the new destination.
   Carry over the handler's authorization, locking, retry and transaction
   order. Test identity and scope reset across deliveries before switching
   traffic.
3. Switch each producer once. Drain formerly queued, delayed and pending work
   with its existing worker. Handle failed records through an explicit replay
   decision. Retire the former worker and its transport dependencies once the
   destination is settled.

## Development

See [integration/development/README.md](integration/development/README.md) for the stable consumer fixture and CI commands. [docs/verification.md](docs/verification.md) records the observed TDD cycles, dependency evidence and bounded CPU benchmarks. Tests exercise real CQRS buses and Queue Worker, including uncertain-publication recovery, retry provenance, context rejection before decoding, query behavior and preservation of handler/settlement errors.
