<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

/**
 * Teams did not say who somebody is, so they are not let in.
 *
 * The message is for the log and holds nothing about the person.
 */
final class MemberException extends \RuntimeException
{
    private function __construct(
        string $message,
        /** True when Teams could not be asked: worth another try, unlike an answer that will not do. */
        public readonly bool $unavailable,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function refused(string $why): self
    {
        return new self($why, false);
    }

    public static function unavailable(string $why, ?\Throwable $previous = null): self
    {
        return new self($why, true, $previous);
    }
}
