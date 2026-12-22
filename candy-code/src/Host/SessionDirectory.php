<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

/**
 * Which project directory a stored session belongs to: its row's `cwd`,
 * resolved.
 *
 * WHY IT DECIDES WHERE A SESSION RUNS. Every candy-code of one user shares one
 * session database, so a process seeing a row says nothing about that row's
 * project. The directory the session was started in does — and a process only
 * holds the settings, trust answers and permission rules of its own root, so
 * running another directory's session there would edit the wrong project under
 * the wrong rules.
 *
 * A row that recorded no directory (written before the column existed, or
 * saved without one) belongs to whichever process is asked.
 */
final readonly class SessionDirectory
{
    /**
     * @param string|null $recorded the directory the row names, or null for none
     * @param string|null $path that directory resolved, or null when it is not there
     */
    private function __construct(
        public ?string $recorded,
        public ?string $path,
    ) {
    }

    /** @param array<string, mixed>|null $row a `sessions` row, or null for a session with none */
    public static function of(?array $row): self
    {
        $recorded = $row['cwd'] ?? null;
        if (!\is_string($recorded) || $recorded === '') {
            return new self(null, null);
        }
        $real = \realpath($recorded);

        return new self($recorded, $real !== false && \is_dir($real) ? $real : null);
    }

    /** Whether the row names a directory that no longer exists. */
    public function isMissing(): bool
    {
        return $this->recorded !== null && $this->path === null;
    }

    /**
     * Whether a process serving $root may run the session: it is $root's own,
     * or either side names no directory.
     */
    public function belongsTo(?string $root): bool
    {
        return $this->recorded === null || $root === null || $root === '' || ($this->path !== null && $this->path === (\realpath($root) ?: $root));
    }
}
