<?php

declare(strict_types=1);

namespace SugarCraft\CodeTime\Ignore;

use SugarCraft\Ignore\IgnoreRules;

/**
 * Loads a `.sugartrackignore` (or `.sugartrackallow`) and answers path
 * verdicts through the sugar-ignore engine (P3-9c: the hand-rolled fnmatch
 * matcher is deleted; this class is now app POLICY only, never a matcher).
 *
 * Matching is gitignore-standard: a bare name matches at any depth UNDER the
 * ignore file's directory, a pattern containing a slash is anchored to that
 * directory, a trailing " /" marks a directory-only rule whose whole subtree
 * is skipped, and a leading "!" re-includes with later-rule-wins precedence.
 * Paths outside the ignore file's directory are outside its jurisdiction and
 * are never ignored by it — the old matcher's loose any-suffix leg over-
 * matched exactly there, which this consolidation corrects.
 *
 * The size ceiling and the fail-closed read below stay because the file
 * lives inside a cloned repository: a multi-gigabyte planted
 * ".sugartrackignore" is attacker-controlled memory-DoS on every push of an
 * opt-out feature, and an ignore file that exists but cannot be read must
 * never be assumed empty — tracking with the opt-out in an unknown state is
 * the failure mode the file exists to prevent, so the load throws and the
 * CLI reports it rather than proceeding.
 */
final class IgnoreFile
{
    /** Hard ceiling on rule-file size (1 MiB of lines is generous). */
    public const MAX_IGNORE_BYTES = 1_048_576;

    /**
     * Behavioural probes for the wholesale canary (see hasWholesalePattern).
     *
     * Deliberately diverse: a one-character name (kills minimum-length
     * tokens), two letters, distinct first characters across the lower,
     * upper and digit families (kills character-class anchors), a path with
     * a separator, a path with a dot, and a two-level path (kill
     * suffix/extension and subtree claims that never had to see one). Only
     * patterns free of any such anchor match every probe — and those are
     * exactly the ones that erase a project.
     */
    private const WHOLESALE_PROBES = ['a', 'zq', '9x', 'Zf', 'a/b', 'a.b', 'a/b/c'];

    /** @param list<string> $patterns active rule lines (comments and blanks removed) */
    private function __construct(
        private readonly IgnoreRules $rules,
        private readonly string $rulePath,
        private readonly string $basePath,
        private readonly array $patterns,
    ) {}

    /**
     * Load rules from a file.
     *
     * Lines starting with # are treated as comments and ignored.
     * Empty lines are also skipped.
     *
     * @throws \RuntimeException if the file exceeds self::MAX_IGNORE_BYTES,
     *         or exists but cannot be read — the opt-out is never assumed
     *         empty, because a silently unreadable ignore file would track
     *         exactly the files its author asked to protect.
     */
    public static function load(string $path, string $label = 'ignore file'): self
    {
        if (!file_exists($path)) {
            return self::empty();
        }

        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_IGNORE_BYTES) {
            throw new IgnoreFileTooLargeException($path, $size, self::MAX_IGNORE_BYTES, $label);
        }

        // is_file() would be the blunt test, but on Linux file() against a
        // DIRECTORY succeeds and yields an empty array — a plant standing
        // where the opt-out file should be must not fail open on that
        // accident, so a directory is routed through the same refusal.
        $lines = is_dir($path) ? false : @file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new \RuntimeException(
                $label . ' ' . $path . ' could not be read — refusing to track with it in an unknown state',
            );
        }

        $lines = array_map('trim', $lines);
        $patterns = array_values(array_filter(
            $lines,
            static fn(string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));

        // The engine takes the FILE, not our filtered lines: it owns comment,
        // negation and escaping grammar. The path is realpath'd so the rule
        // directory and every matched candidate speak the same lexical form
        // (matches() below resolves candidates the same way).
        $real = realpath($path) ?: $path;

        return new self(
            IgnoreRules::fromPaths([$real => implode("\n", $patterns) . "\n"]),
            $real,
            dirname($real),
            $patterns,
        );
    }

    /** A rule set that ignores nothing — the "no ignore file found" shape. */
    public static function empty(): self
    {
        return new self(IgnoreRules::new(), '', '', []);
    }

    /** Number of active patterns (comments and blank lines excluded). */
    public function patternCount(): int
    {
        return count($this->patterns);
    }

    /**
     * True when the path is ignored (or, for an allow file consulted first
     * by the CLI, rescued) by this rule set.
     *
     * The candidate is resolved to an absolute lexical path against $cwd
     * before the engine sees it: the engine is pure-string, so a relative
     * push ("debug.log") must be absolutized identically to the realpath'd
     * rule directory or the jurisdiction scoping can never line up.
     */
    public function matches(string $path, string|false|null $cwd = null): bool
    {
        return $this->rules->isIgnored(self::resolve($path, $cwd), false);
    }

    /**
     * True when some rule is wholesale — it ignores EVERY path the matcher
     * is ever consulted about.
     *
     * Detection asks the engine itself: each rule line, loaded alone, must
     * swallow every behavioural probe placed under the rule file's
     * directory. A pattern with a name, prefix, suffix, extension or
     * separator anchor always spares at least one probe, so only patterns
     * that erase a project flag; the subtree probe ("a/b/c") also catches
     * directory-only rules whose ancestor leg zeroes every push (a rule of
     * two stars, or a bare directory wildcard). Over-flagging a
     * pathological class that happens to cover all the
     * probes is the accepted trade — the loud lane still records, it only
     * records noisily.
     *
     * The file lives inside tracked repositories, so this is the shape of
     * "repo content as untrusted input to the tracking tool": a checked-in
     * ".sugartrackignore" containing a bare "*" silently erases the whole
     * project's recorded time. The CLI routes that skip to STDERR with the
     * file path, pattern count and project so the notice is hard to miss.
     */
    public function hasWholesalePattern(): bool
    {
        if ($this->rulePath === '' || $this->basePath === '') {
            return false;
        }

        foreach ($this->patterns as $line) {
            $single = IgnoreRules::fromPaths([$this->rulePath => $line . "\n"]);
            $swallowsEveryProbe = true;
            foreach (self::WHOLESALE_PROBES as $probe) {
                if (!$single->isIgnored($this->basePath . '/' . $probe, false)) {
                    $swallowsEveryProbe = false;
                    break;
                }
            }
            if ($swallowsEveryProbe) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lexically absolutize a candidate path: relative names resolve against
     * $cwd (falling back to the process cwd — if neither is knowable the
     * path stays relative and simply lands outside every rule directory,
     * which is the fail-honest shape), then "." and ".." segments collapse
     * without ever popping past the root.
     */
    private static function resolve(string $path, string|false|null $cwd): string
    {
        if ($path === '') {
            return '/';
        }

        if (!str_starts_with($path, '/')) {
            $base = \is_string($cwd) && $cwd !== '' ? $cwd : (\getcwd() ?: '');
            $path = $base === '' ? $path : $base . '/' . $path;
        }

        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return '/' . implode('/', $parts);
    }
}
