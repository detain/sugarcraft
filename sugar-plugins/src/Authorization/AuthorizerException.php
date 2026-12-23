<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * A lookup that gave no answer.
 *
 * The message holds the reason and at most a status number. What the authorizer
 * printed is left out, because an operator's program may print anything.
 */
final class AuthorizerException extends \RuntimeException
{
    public function __construct(public readonly AuthorizerFailure $failure, ?int $status = null)
    {
        parent::__construct($failure->describe() . ($status === null ? '' : " (status {$status})"));
    }
}
