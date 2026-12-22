<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

/**
 * An exception that already knows its {@see ProviderFailureKind}, because it
 * stands for a failure that was classified somewhere the exception did not come
 * from: an `isError` response, or a turn that failed in the worker process.
 */
interface CarriesFailureKind
{
    public function failureKind(): ?ProviderFailureKind;
}
