<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Lang;
use SugarCraft\Plugins\Host\AuthorizesSessions;

/** Why a guarded session does not do what somebody asked of it: a kind for the program, a sentence for the person. */
final class AccessRefusal
{
    private function __construct(
        public readonly string $kind,
        public readonly string $message,
    ) {
    }

    /** Nobody was named. */
    public static function required(): self
    {
        return new self(AuthorizesSessions::REQUIRED, Lang::t('host.access.required'));
    }

    /** The session does not know the authorization, or no longer. */
    public static function unknown(): self
    {
        return new self(AuthorizesSessions::UNKNOWN, Lang::t('host.access.unknown'));
    }

    /** Nobody could be authorized: that the session is guarded could not be stored. */
    public static function notGuarded(): self
    {
        return new self('session_not_guarded', Lang::t('host.access.not_guarded'));
    }

    /** The person's policy says no, for the reason $message gives. */
    public static function denied(string $message): self
    {
        return new self(AuthorizesSessions::DENIED, $message);
    }
}
