<?php

declare(strict_types=1);

namespace SugarCraft\Core\Msg;

use SugarCraft\Core\Msg;

/**
 * Dispatched when the runtime faults. One producer is the async-command
 * reject path ({@see \SugarCraft\Core\AsyncCmd}, whose `$onFailure`
 * closure replaces this channel); most producers are synchronous
 * refusals — input-decode overflow, a screen-stack message reaching a
 * root that owns no stack, suspend without the pcntl set, and
 * output-backlog overflow. Models must not read it as "the last async
 * job failed, retry".
 */
final readonly class ExceptionMsg implements Msg
{
    public function __construct(
        public \Throwable $exception,
    ) {
    }
}
