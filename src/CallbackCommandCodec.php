<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Closure;
use Override;

final readonly class CallbackCommandCodec implements CommandCodecInterface
{
    /** @var Closure(object):string */
    private Closure $encoder;

    /** @var Closure(string):object */
    private Closure $decoder;

    /**
     * @param callable(object):string $encode
     * @param callable(string):object $decode
     */
    public function __construct(callable $encode, callable $decode)
    {
        $this->encoder = Closure::fromCallable($encode);
        $this->decoder = Closure::fromCallable($decode);
    }

    #[Override]
    public function encode(object $command): string
    {
        return ($this->encoder)($command);
    }

    #[Override]
    public function decode(string $payload): object
    {
        return ($this->decoder)($payload);
    }
}
