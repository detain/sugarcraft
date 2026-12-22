<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

/**
 * A turn that failed in another process, rebuilt from what that process said:
 * the forked worker's result frame, or a server's `turn.completed`. Only plain
 * data crosses either, so the exception that was thrown there is gone; its
 * message and its kind are what is left.
 */
final class WorkerFailureException extends \RuntimeException implements CarriesFailureKind
{
    public function __construct(string $message, private readonly ?ProviderFailureKind $kind = null)
    {
        parent::__construct($message);
    }

    public function failureKind(): ?ProviderFailureKind
    {
        return $this->kind;
    }
}
