<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\Promise\PromiseInterface;

/** Asks the operator's directory about one person. */
interface AuthorizerInterface
{
    /**
     * Must settle within a bounded time and must not block the event loop. It
     * rejects, normally with an {@see AuthorizerException}, when the question could
     * not be answered; a person the directory does not know is an answer.
     *
     * @param null|string $pinnedAccount the account this person was matched to before
     *
     * @return PromiseInterface<AuthorizerAnswer>
     */
    public function authorize(PersonIdentity $person, ?string $pinnedAccount): PromiseInterface;

    /**
     * Ends the lookups that are running, at once: they and every later one reject with
     * {@see AuthorizerFailure::Stopped}. Does not wait, and may be called again.
     */
    public function close(): void;
}
