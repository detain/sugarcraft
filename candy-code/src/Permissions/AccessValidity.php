<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\ProcessContainment;

/**
 * Whether what a person was allowed still holds. Every gate made for them
 * carries it ({@see AccessScope}), so that work which goes on after their
 * rights were taken away, wherever it runs, is refused its next call.
 *
 * Much of that work runs in processes forked from the one that knows. They
 * share an open file with it and nothing else, so the word is given through
 * one: a file without a name, empty as long as the rights hold. It is told by
 * its size, which needs no room on the disk and no turn at the loop. Where it
 * cannot be read, the rights are over.
 */
final class AccessValidity
{
    private bool $over = false;

    /** @param resource $word */
    private function __construct(
        private $word,
    ) {
    }

    /** @throws \RuntimeException when nobody could be told that it is over */
    public static function new(): self
    {
        $word = @tmpfile();
        if ($word === false) {
            throw new \RuntimeException('there is no room for the file that says how long a permission holds');
        }
        @unlink((string) (stream_get_meta_data($word)['uri'] ?? ''));
        ProcessContainment::closeOnExec($word);

        return new self($word);
    }

    /** From now on nothing is allowed by it, in no process. */
    public function end(): void
    {
        $this->over = true;
        if (\is_resource($this->word)) {
            @ftruncate($this->word, 1);
        }
    }

    public function isOver(): bool
    {
        return $this->over = $this->over || !\is_resource($this->word) || (@fstat($this->word)['size'] ?? 1) !== 0;
    }
}
