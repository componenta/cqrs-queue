<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

/** Trusted in-process control; never accepted from transported context. */
enum ExecutionMode: string
{
    case SYNC = 'sync';
    case ASYNC = 'async';
}
