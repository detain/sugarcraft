<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The bounds one `type: command` stage or map step sets for itself: how long
 * it may take, where it runs and how often it may run again.
 *
 * One reader for the loader, the PHP builder and the engine, so a value one of
 * them refuses is never accepted by another.
 *
 * `retries` HAS NO DEFAULT BUT ZERO. A command may push, send or delete, and
 * the engine cannot tell; running it twice is the author's statement that it
 * is safe to, and nothing else (no setting, no pool default) makes it.
 */
final class CommandOptions
{
    /** The keys, in the order the docs and refusals list them. */
    public const KEYS = ['timeout', 'cwd', 'retries'];

    /**
     * @param ?int $timeout seconds one attempt may take; null for whatever the stage has left
     * @param ?string $cwd a directory inside the project root, still a template; null for the root
     * @param int $retries how often a failed command runs again
     */
    private function __construct(
        public readonly ?int $timeout = null,
        public readonly ?string $cwd = null,
        public readonly int $retries = 0,
    ) {}

    /**
     * The options among the keys of a stage or step declaration; keys that are
     * not {@see KEYS} are the caller's business.
     *
     * @param array<array-key, mixed> $declaration
     * @throws \InvalidArgumentException naming the key and what it accepts
     */
    public static function fromDeclaration(array $declaration): self
    {
        $timeout = null;
        if (array_key_exists('timeout', $declaration)) {
            $timeout = self::wholeNumber($declaration['timeout']);
            if ($timeout === null || $timeout < 1) {
                throw self::refused('timeout', 'a whole number of seconds, 1 or more', $declaration['timeout']);
            }
        }

        $cwd = null;
        if (array_key_exists('cwd', $declaration)) {
            $cwd = $declaration['cwd'];
            if (!is_string($cwd) || trim($cwd) === '' || str_contains($cwd, "\0")) {
                throw self::refused('cwd', 'the path of a directory inside the project root', $cwd);
            }
        }

        $retries = 0;
        if (array_key_exists('retries', $declaration)) {
            $retries = self::wholeNumber($declaration['retries']);
            if ($retries === null || $retries < 0) {
                throw self::refused('retries', 'a whole number, 0 (never run it again) or more', $declaration['retries']);
            }
        }

        return new self($timeout, $cwd, $retries);
    }

    /**
     * The keys to store on a stage or step: only what was asked for, so a
     * declaration without options keeps the identity it had before they existed.
     *
     * @return array{timeout?: int, cwd?: string, retries?: int}
     */
    public function toDeclaration(): array
    {
        return ($this->timeout !== null ? ['timeout' => $this->timeout] : [])
            + ($this->cwd !== null ? ['cwd' => $this->cwd] : [])
            + ($this->retries > 0 ? ['retries' => $this->retries] : []);
    }

    /** A quoted `"30"` counts, as it does for a task's own `timeout:`. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^-?\d{1,18}$/D', trim($value)) === 1) {
            return (int) trim($value);
        }

        return is_int($value) ? $value : null;
    }

    private static function refused(string $key, string $accepted, mixed $got): \InvalidArgumentException
    {
        $shown = match (true) {
            is_int($got) => (string) $got,
            is_string($got) => '"' . addcslashes($got, "\0..\37\"") . '"',
            default => get_debug_type($got),
        };

        return new \InvalidArgumentException("\"{$key}\" must be {$accepted}, got {$shown}");
    }
}
