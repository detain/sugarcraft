<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use SugarCraft\Code\Tools\Sandbox\SandboxBackend;

/** A jail that only leaves a mark: what runs in it has `STUB_JAIL=on`. */
final class StubSandbox implements SandboxBackend
{
    /** @param string|null $refusal why the jail cannot start, or null */
    public function __construct(private readonly ?string $refusal = null)
    {
    }

    public function name(): string
    {
        return 'stub';
    }

    public function mode(): string
    {
        return self::MODE_ON;
    }

    public function resolvedBinary(): string
    {
        return '/usr/bin/env';
    }

    public function argv(string $writableRoot, bool $interactive = false, ?string $tmpDir = null, ?string $chdir = null, array $readOnlyBinds = [], array $writableBinds = []): array
    {
        return ['/usr/bin/env', 'STUB_JAIL=on'];
    }

    public function wrap(string $shellCommand, string $writableRoot, bool $interactive = false, ?string $tmpDir = null, ?string $chdir = null, array $readOnlyBinds = [], array $writableBinds = []): string
    {
        return "/usr/bin/env STUB_JAIL=on sh -c '" . str_replace("'", "'\\''", $shellCommand) . "'";
    }

    public function probe(\Closure $run): ?string
    {
        return $this->refusal;
    }

    public function refusalRemedy(): string
    {
        return 'nothing to install';
    }

    public function describe(string $writableRoot): string
    {
        return '';
    }
}
