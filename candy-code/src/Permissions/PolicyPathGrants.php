<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use InvalidArgumentException;

/**
 * The session's answers to the policy directory's questions.
 *
 * When the protect-files hook asks about a file under one of the policy
 * directories (the skills, commands, rules, agents and workflows trees and
 * the settings/MCP files), the human may answer for the REST OF THE SESSION
 * instead of once: this one file, or everything under the protected directory
 * that was named. Those answers live here and nowhere else — a policy grant is
 * NEVER persisted. {@see \SugarCraft\Code\Chat::persistPermissionGrants()}
 * writes the rule-based grants; this object is deliberately not part of that
 * store, and the /permissions command lists it under its own heading with
 * revocable numbering.
 *
 * WHY A SEPARATE UNIT. The remembered rule grants answer the GATE's question —
 * "may this command run" — and are pattern-matched command strings and tool
 * names. A policy answer is about a PATH, and its threat model is different:
 * it does not authorize commands, it stops the same protected file from
 * asking again inside the session that was told to stop asking. Keeping them
 * apart means an "always" on a Bash line can never widen what may touch a
 * policy file, and a directory answer can never silently allow a command the
 * gate would have asked about.
 *
 * Entries store ONE canonical spelling per grant: the file or directory path
 * as resolved by {@see \SugarCraft\Code\Tools\PathJail} — absolute, link-
 * followed, no "." or ".." segments. Canonical-only membership is the whole
 * safety property: a symlink planted from a granted directory into an
 * ungranted one spells (after resolution) the UNGRADED target, so it is not
 * covered, and a relative spelling can never match a grant it was not
 * issued for. The caller is expected to hand canonical paths in; this type
 * refuses anything else loudly rather than second-guessing it (a
 * non-canonical entry could be made to match something else later, which is
 * exactly the class of forgery the resolution rule forbids).
 *
 * Covers() works on canonical inputs only (same law): the ASK side
 * ({@see PolicyAskScope}) resolves before asking, so a covered verdict was
 * earned by the real target of the call, not by a spelling that looked like it.
 */
final readonly class PolicyPathGrants
{
    /**
     * @param list<array{kind:string,path:string}> $entries file and dir grants
     *        in answer order; every path canonical absolute, dir paths the
     *        directory itself (no trailing slash)
     */
    private function __construct(public array $entries)
    {
        foreach ($entries as $entry) {
            if ($entry['kind'] !== 'file' && $entry['kind'] !== 'dir') {
                throw new InvalidArgumentException('A policy grant is either a file or a directory.');
            }

            if ($entry['path'] === '' || $entry['path'][0] !== '/') {
                throw new InvalidArgumentException("A policy grant path must be absolute: {$entry['path']}");
            }

            // The canonical-only law, enforced: no '.'/'..' segments, no
            // trailing slash (root itself excepted), no doubled slashes.
            if (preg_match('#(^|/)\.{1,2}(/|$)#', $entry['path']) === 1
                || ($entry['path'] !== '/' && str_ends_with($entry['path'], '/'))
                || str_contains($entry['path'], '//')) {
                throw new InvalidArgumentException("A policy grant path must be canonical: {$entry['path']}");
            }
        }
    }

    /** @return self */
    public static function new(): self
    {
        return new self([]);
    }

    /**
     * Answer the question about THIS FILE for the session.
     *
     * Re-answering the same file is an identity — the grant set is what it
     * answers, not a log of how many times it was asked.
     */
    public function withFile(string $canonicalPath): self
    {
        foreach ($this->entries as $entry) {
            if ($entry['kind'] === 'file' && $entry['path'] === $canonicalPath) {
                return $this;
            }
        }

        return new self([...$this->entries, ['kind' => 'file', 'path' => $canonicalPath]]);
    }

    /**
     * Answer EVERYTHING UNDER the named protected directory for the session.
     *
     * The root itself counts as covered (a write to the directory path —
     * `mv x .candy-code/skills` style — is the same protected name), and so is
     * anything strictly below it. SIBLINGS whose names merely start with the
     * root's spelling are NOT covered: the boundary is the '/' separator, so
     * granting '.candy-code/workflows' never reaches '.candy-code/workflows-old'.
     */
    public function withDir(string $canonicalRoot): self
    {
        foreach ($this->entries as $entry) {
            if ($entry['kind'] === 'dir' && $entry['path'] === $canonicalRoot) {
                return $this;
            }
        }

        return new self([...$this->entries, ['kind' => 'dir', 'path' => $canonicalRoot]]);
    }

    /**
     * Record the answer a policy question took. Only an explicit `dir` scope
     * records the matched protected roots — the deliberate double-press, or
     * a wire answer that said `dir`. Any other scope records the question's
     * own files, and a question with no files (a glob-only one) records
     * NOTHING: a file answer must never fall through to a directory grant
     * the human was not asked for. Re-recording covered subjects stays an
     * identity, entry by entry.
     *
     * @param array{files?: list<string>, dirs?: list<string>} $subjects
     */
    public function withSubjects(array $subjects, string $scope): self
    {
        $policy = $this;
        $files = $subjects['files'] ?? [];
        if ($scope === 'dir') {
            foreach ($subjects['dirs'] ?? [] as $root) {
                $policy = $policy->withDir($root);
            }

            return $policy;
        }

        foreach ($files as $file) {
            // A path that is a directory by now is no file to answer for.
            if (!\is_dir($file)) {
                $policy = $policy->withFile($file);
            }
        }

        return $policy;
    }

    /** The live-verdict form of the same answer, recorded identically. */
    public function withScope(?PolicyAskScope $subjects, string $scope): self
    {
        return $this->withSubjects(['files' => $subjects?->files() ?? [], 'dirs' => $subjects?->roots() ?? []], $scope);
    }

    /**
     * Is the canonical path covered by any answer given so far?
     */
    public function covers(string $canonicalPath): bool
    {
        return $this->coversAsFile($canonicalPath) || $this->coveredByDirectory($canonicalPath);
    }

    /**
     * A DIRECTORY grant covering exactly $canonicalDir — the glob case, where
     * the question names no file and a file grant must not answer it.
     */
    public function coveredByDirectory(string $canonicalDir): bool
    {
        if ($canonicalDir === '' || $canonicalDir[0] !== '/') {
            return false;
        }

        foreach ($this->entries as $entry) {
            if ($entry['kind'] !== 'dir') {
                continue;
            }

            $root = $entry['path'];

            if ($canonicalDir === $root || $root === '/' || str_starts_with($canonicalDir, $root . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A FILE grant naming exactly this canonical path — never a directory:
     * a file answered before a `mkdir` made it one would otherwise answer
     * for everything later written inside it.
     */
    private function coversAsFile(string $canonicalPath): bool
    {
        if ($canonicalPath === '' || $canonicalPath[0] !== '/' || \is_dir($canonicalPath)) {
            return false;
        }

        foreach ($this->entries as $entry) {
            if ($entry['kind'] === 'file' && $entry['path'] === $canonicalPath) {
                return true;
            }
        }

        return false;
    }

    /** @return list<array{kind:string,path:string}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** Drop one grant by position (the /permissions revoke numbering). */
    public function without(int $index): self
    {
        if (!isset($this->entries[$index])) {
            throw new InvalidArgumentException("There is no policy grant number {$index}.");
        }

        $entries = $this->entries;
        unset($entries[$index]);

        return new self(array_values($entries));
    }

    public function isEmpty(): bool
    {
        return $this->entries === [];
    }
}
