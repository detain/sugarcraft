<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * A count that this process and every fork of it add to.
 *
 * A forked child's variables die with it, so a parent that wants to know how
 * often something happened in its children needs a place they share. That place
 * is one open file with no name: forks inherit it, nothing has to clean it up,
 * and an append of one byte needs no lock. It is closed on exec, so a program
 * a child starts never sees it.
 */
final class ForkTally
{
    /** @param resource|null $file null when no file could be opened: every count is then 0 */
    private function __construct(private readonly mixed $file, private readonly int $owner)
    {
    }

    /** Open one, before the forks that are to share it. */
    public static function new(): self
    {
        $path = @tempnam(sys_get_temp_dir(), 'candy_code_tally_');
        $file = $path === false ? false : @fopen($path, 'ae');
        if ($path !== false) {
            @unlink($path);
        }

        return new self($file === false ? null : $file, (int) getmypid());
    }

    /** Whether this process is a fork of the one that opened the tally. */
    public function inFork(): bool
    {
        return getmypid() !== $this->owner;
    }

    public function add(): void
    {
        if ($this->file !== null) {
            @fwrite($this->file, '.');
        }
    }

    public function count(): int
    {
        return $this->file === null ? 0 : (int) (fstat($this->file)['size'] ?? 0);
    }
}
