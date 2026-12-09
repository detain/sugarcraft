<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * One recorded attempt against the native fallback chain: which mechanism,
 * the argv that ran it, and whether it succeeded.
 *
 * The chain NEVER throws; it reports. Empty argv lists are not constructable
 * through the factory (a mechanism-less attempt is a bug, not a finding), so
 * downstream consumers can always trust mechanism() to be the basename of
 * argv[0] as recorded.
 */
final class Attempt
{
    /**
     * @param list<string> $argv
     */
    private function __construct(
        private readonly string $mechanism,
        private readonly array $argv,
        private readonly bool $succeeded
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public static function new(string $mechanism, array $argv, bool $succeeded): self
    {
        if ($argv === [] || $argv[0] === '') {
            throw new \InvalidArgumentException('an attempt must carry the argv that ran');
        }

        return new self($mechanism, $argv, $succeeded);
    }

    /**
     * The short name callers reason about (the tool's basename, e.g. 'pbcopy').
     */
    public function mechanism(): string
    {
        return $this->mechanism;
    }

    /**
     * @return list<string>
     */
    public function argv(): array
    {
        return $this->argv;
    }

    public function succeeded(): bool
    {
        return $this->succeeded;
    }
}
