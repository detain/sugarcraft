<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

/**
 * What a failed provider call asks of the user, which is what decides the hint
 * under the error row.
 *
 * Decided from the status or the server's own error type where the failure is
 * still in hand, and carried from there as a value
 * ({@see CompleteResponse::$errorKind}, {@see CarriesFailureKind},
 * {@see \SugarCraft\Code\Message::$errorKind}): the text of a provider's
 * message is never read for it. A failure nothing classified has no kind, and
 * its row keeps the plain retry hint.
 */
enum ProviderFailureKind: string
{
    /** 401 or 403: the credential is missing, wrong or not allowed this. */
    case Access = 'access';

    /** The prompt did not fit the model's context window. */
    case Overflow = 'overflow';

    /** 408, 429 or 5xx: the server may take the same request later. */
    case Busy = 'busy';

    /** Any other 4xx: this model or server does not take this request. */
    case Request = 'request';

    /** The lang key of the hint that closes such a failure's row. */
    public function hintKey(): string
    {
        return match ($this) {
            self::Access => 'tui.chat.error_hint.access',
            self::Overflow => 'tui.chat.error_hint.overflow',
            self::Busy => 'tui.chat.error_hint.busy',
            self::Request => 'tui.chat.error_hint.request',
        };
    }

    /** The kind an HTTP status names, or null for one that is no failure. */
    public static function fromStatus(int $status): ?self
    {
        return match (true) {
            $status === 401, $status === 403 => self::Access,
            $status === 413 => self::Overflow,
            TransientFailure::statusIsTransient($status) => self::Busy,
            $status >= 400 && $status < 500 => self::Request,
            default => null,
        };
    }

    /**
     * The kind of a thrown failure. The first link of the `getPrevious()` chain
     * that knows decides, because providers wrap the informative exception.
     */
    public static function of(\Throwable $failure): ?self
    {
        for ($link = $failure, $depth = 0; $link !== null && $depth < 10; $link = $link->getPrevious(), ++$depth) {
            if ($link instanceof CarriesFailureKind) {
                return $link->failureKind();
            }
        }

        if (ContextOverflow::matches($failure)) {
            return self::Overflow;
        }

        for ($link = $failure, $depth = 0; $link !== null && $depth < 10; $link = $link->getPrevious(), ++$depth) {
            $status = $link instanceof ProviderStreamException
                ? $link->serverCode
                : TransientFailure::statusCode($link);
            if ($status !== null) {
                return self::fromStatus($status);
            }
        }

        return null;
    }

    /**
     * The kind of an Anthropic error object, which arrives as data inside a 200
     * and so has only its `type` to go by.
     */
    public static function ofAnthropicError(mixed $error): ?self
    {
        if (ContextOverflow::errorObjectOverflows($error)) {
            return self::Overflow;
        }

        return match (is_array($error) ? ($error['type'] ?? null) : null) {
            'authentication_error', 'permission_error' => self::Access,
            'invalid_request_error', 'not_found_error' => self::Request,
            default => TransientFailure::anthropicErrorIsTransient($error) ? self::Busy : null,
        };
    }
}
