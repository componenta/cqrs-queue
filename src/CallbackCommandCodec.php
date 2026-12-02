<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Closure;
use Override;

/** @template TCommand of object = object */
final readonly class CallbackCommandCodec implements CommandCodecInterface
{
    /** @var Closure(TCommand):string */
    private Closure $encoder;

    /** @var Closure(string):TCommand */
    private Closure $decoder;

    /**
     * The encoder accepts the application's registered command class.
     *
     * @param callable(TCommand):string $encode
     * @param callable(string):TCommand $decode
     */
    public function __construct(callable $encode, callable $decode)
    {
        $this->encoder = Closure::fromCallable($encode);
        $this->decoder = Closure::fromCallable($decode);
    }

    /** @param TCommand $command */
    #[Override]
    public function encode(object $command): string
    {
        return ($this->encoder)($command);
    }

    /** @return TCommand */
    #[Override]
    public function decode(string $payload): object
    {
        return ($this->decoder)($payload);
    }
}
