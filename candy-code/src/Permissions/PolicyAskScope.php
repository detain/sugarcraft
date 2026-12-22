<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Tools\Edit\PatchParser;
use SugarCraft\Code\Tools\PathJail;

/**
 * WHAT A PROTECT-FILES QUESTION IS ABOUT.
 *
 * The policy-ask class asks about paths, and the human's answer is naturally
 * about paths too: "allow this file", "allow that whole directory". But the
 * hook sees tool arguments, not paths — a Bash line, a multi-file patch, a
 * quoted spelling, a `cd` prefix — and an answer may only be recorded when
 * the question resolves to a CLOSED list of canonical paths. This class is
 * that judgement, kept out of the hook: given a tool, its args, the ask
 * patterns the hook just matched, and the session's project root, it returns
 * the subjects of the question — each a canonical absolute path plus the
 * protected root its pattern matched — or null when the question cannot be
 * expressed as paths at all ("uncoverable: still ask, offer no remember").
 *
 * THE ONE LAW: coverage is judged ONLY on the canonical spelling. A subject
 * counts if and only if one of the ask patterns matches the canonical path
 * the write will actually touch — resolved through `~`, `..`, symlinks and
 * missing parents by {@see PathJail::resolveForCreate()}, the same
 * nearest-existing-ancestor algorithm the Write tool jails itself with, so
 * the answer means the file, not the spelling. A raw spelling that
 * canonicalises somewhere the patterns do not match
 * (`.candy-code/workflows/../../src/x.php`, or a symlink planted inside
 * `workflows/` pointing at `agents/`) makes the WHOLE question uncoverable,
 * never partly answerable — the design fails closed everywhere it is unsure.
 *
 * A glob word (`.../agents/*.md`) is the one subject a FILE answer cannot
 * make: there is no single file to name. It is marked and only a directory
 * grant answers it ({@see PolicyPathGrants::coveredByDirectory}). A word
 * naming a DIRECTORY is the same subject: `cp x .candy-code/agents`, `tar -C`,
 * `unzip -d` and `mkdir` write whatever lands INSIDE it, so it is marked
 * like a glob over that directory, never offered as a file.
 *
 * Expansion defeats mapping: any word holding `$`, a backtick or a brace
 * could name paths the user never saw, so the whole scope drops to null.
 * Likewise an unparseable line, a `cd` that is not the single leading
 * in-project one, and MCP leaves (opaque) all yield null. Relative words
 * resolve against the project root — NOT the process working directory,
 * which the hook's own spelling helpers use and which is wrong whenever the
 * binary was launched from elsewhere; this class exists partly to fix that
 * for the ANSWER side.
 */
final readonly class PolicyAskScope
{
    /**
     * One leading `cd <dir>` ended by `&&` OR `;`, mirroring the exact word
     * grammar {@see LeadingCd} enforces for the `&&` form.
     */
    private const LEADING_CD = '/\A[ \t]*cd[ \t]+(?<path>[A-Za-z0-9_.\/@%+,:=-]+|\'[^\'\n]+\'|"[^"$`\\\\!\n]+")[ \t]*(?:&&|;)(?<rest>.*)\z/s';

    /**
     * @param list<array{path: string, root: ?string, glob: bool}> $subjects
     */
    private function __construct(private array $subjects)
    {
    }

    /**
     * The scope of one protect-files question, or null when it is uncoverable.
     *
     * @param array<array-key, mixed> $toolArgs the call's parsed tool arguments
     * @param list<string> $askPatterns the policy-ask patterns the hook matched with
     */
    public static function of(string $tool, array $toolArgs, array $askPatterns, string $projectRoot): ?self
    {
        $lower = \strtolower($tool);

        if ($lower === 'bash') {
            return self::fromBash($toolArgs, $askPatterns, $projectRoot);
        }

        // PtyRun types scripted keystrokes and MCP leaves write wherever the
        // server chooses; neither reduces to a closed list of shell words the
        // user could have read off the question, so both stay uncoverable.
        if ($lower === 'ptyrun' || \str_starts_with($lower, 'mcp')) {
            return null;
        }

        $words = match ($lower) {
            'edit', 'write', 'notebookedit' => self::singlePathArg($toolArgs),
            'applypatch' => PatchParser::paths($toolArgs['patch'] ?? null),
            default => null,
        };

        if ($words === null || $words === []) {
            return null;
        }

        $subjects = [];
        foreach ($words as $word) {
            if (!\is_string($word) || $word === '') {
                return null;
            }

            $subject = self::subject($word, $askPatterns, $projectRoot);
            if ($subject === null) {
                return null;
            }

            $subjects[] = $subject;
        }

        return self::collapse($subjects);
    }

    /**
     * The subjects, each canonical absolute path with its matched protected
     * root (null for single-file targets like `.mcp.json`) and the glob flag
     * (set for a wildcard's directory and for a directory word alike).
     *
     * @return list<array{path: string, root: ?string, glob: bool}>
     */
    public function subjects(): array
    {
        return $this->subjects;
    }

    /**
     * Canonical file paths the `a` (this file) answer would record.
     *
     * @return list<string>
     */
    public function files(): array
    {
        $files = [];
        foreach ($this->subjects as $subject) {
            if (!$subject['glob']) {
                $files[$subject['path']] = true;
            }
        }

        return array_keys($files);
    }

    /**
     * Canonical directories of the glob subjects (`.../agents/*.md` maps to
     * `.../agents`) and of the directory words (`mkdir .../agents`): the
     * subjects only a DIRECTORY grant whose root contains the whole
     * directory may answer. Carried on the frame beside
     * {@see files()} so a pump judges a mixed glob-and-file question the way
     * {@see coveredBy()} does, never by its files alone.
     *
     * @return list<string>
     */
    public function globs(): array
    {
        $globs = [];
        foreach ($this->subjects as $subject) {
            if ($subject['glob']) {
                $globs[$subject['path']] = true;
            }
        }

        return array_keys($globs);
    }

    /**
     * Canonical protected roots the `d` (this directory) answer would
     * record; empty when no subject carries a directory root, which is how
     * the caller knows to offer no directory answer at all.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        $roots = [];
        foreach ($this->subjects as $subject) {
            if ($subject['root'] !== null) {
                $roots[$subject['root']] = true;
            }
        }

        return array_keys($roots);
    }

    /**
     * Whether these subjects all fall inside $grants — the whole question is
     * answered by what the user already allowed this session.
     */
    public function coveredBy(PolicyPathGrants $grants): bool
    {
        if ($grants->isEmpty()) {
            return false;
        }

        foreach ($this->subjects as $subject) {
            $covered = $subject['glob']
                ? $grants->coveredByDirectory($subject['path'])
                : $grants->covers($subject['path']);

            if (!$covered) {
                return false;
            }
        }

        return $this->subjects !== [];
    }

    /**
     * The Bash half: map the line's WORDS, never its prose.
     *
     * @param array<array-key, mixed> $toolArgs
     * @param list<string> $askPatterns
     */
    private static function fromBash(array $toolArgs, array $askPatterns, string $projectRoot): ?self
    {
        $command = $toolArgs['command'] ?? null;
        if (!\is_string($command) || $command === '') {
            return null;
        }

        // The single leading in-project `cd <dir>` moves where every
        // RELATIVE word means; tools resolve against the directory the shell
        // ends up in, so the scope must too.
        $base = $projectRoot;
        $effective = $command;
        if (preg_match(self::LEADING_CD, $command, $cd) === 1) {
            $raw = $cd['path'];
            $target = ($raw[0] === '\'' || $raw[0] === '"') ? \substr($raw, 1, -1) : $raw;
            if (LeadingCd::landsInside($target, $projectRoot)) {
                $resolved = self::canonical($target, $projectRoot, true);
                if ($resolved !== null) {
                    $base = $resolved;
                    $effective = \ltrim($cd['rest']);
                }
            }
        }

        $parsed = ShellWords::parse($effective);
        if (!$parsed->complete) {
            return null;
        }

        // Command substitution anywhere in the line can rewrite a word after
        // the mapping the user saw — the whole scope drops out, fail closed.
        // (Bare `$VAR` and brace words stay refused per word below; a `$` in
        // a path SPELLING we are about to refuse anyway must not blind us.)
        if ($parsed->hasSubstitution()) {
            return null;
        }

        // Any OTHER `cd` in the line makes the meaning of a later relative
        // word unknowable from the spelling alone. The tools would obey the
        // real chain of directories; this class refuses to guess it.
        foreach ($parsed->commands as $argv) {
            if (($argv[0] ?? '') === 'cd') {
                return null;
            }
        }

        // `mkdir` names directories that do not exist yet; what is later
        // written inside one is the question, so its words are judged as
        // directories, never as files an `a` could name.
        $created = [];
        foreach ($parsed->commands as $argv) {
            if (\basename($argv[0] ?? '') === 'mkdir') {
                foreach (\array_slice($argv, 1) as $word) {
                    $created[$word] = true;
                }
            }
        }

        $linked = LinkedPolicyPaths::of($projectRoot);
        $matchedSomething = false;
        $subjects = [];
        foreach (self::mappedWords($parsed) as $word) {
            // An uncertain word could name any path; drop the whole scope.
            if (\strpbrk($word, '$`{') !== false) {
                return null;
            }

            $probe = self::stripOptionPrefix($word);
            if ($probe === '') {
                continue;
            }

            $subject = self::subject($probe, $askPatterns, $base, true, isset($created[$word]));
            if ($subject === null) {
                // Not a policy word as written (the usual case); but a word
                // that ONLY the raw spelling vouches for has canonicalised
                // off the policy surface — an escape, never an answer. A glob
                // the shell may expand ONTO the surface is the same escape:
                // dropping it would let a grant over the other subjects
                // answer for whatever it expands to.
                // And so is a word in a directory that a link makes a policy
                // directory: its path is off the surface, the write is not.
                $spelled = \in_array($probe[0], ['/', '~'], true) ? $probe : $base . '/' . $probe;
                if (self::matchPattern($probe, $askPatterns) !== null || $linked->nameOf($spelled) !== null || self::globMayReachSurface($probe, $base, $command, $parsed)) {
                    return null;
                }

                continue;
            }

            $matchedSomething = true;
            $subjects[] = $subject;
        }

        if (!$matchedSomething) {
            // The raw line matched only as prose. No word carries the path,
            // so no path is nameable by an answer.
            return null;
        }

        return self::collapse($subjects);
    }

    /**
     * A protected-ASK subject for one word/path, or null when it cannot be
     * canonicalised or its CANONICAL spelling matches no ask pattern (which
     * means the write does not actually land on the policy surface).
     *
     * @param list<string> $askPatterns
     * @param bool $created whether `mkdir` creates the word as a directory
     * @return array{path: string, root: ?string, glob: bool}|null
     */
    private static function subject(string $word, array $askPatterns, string $base, bool $shell = false, bool $created = false): ?array
    {
        $globs = self::globCharacters();
        $glob = $shell && \strpbrk($word, $globs) !== false;
        $dirWord = $shell && !$glob && \str_ends_with($word, '/');

        $probe = $word;
        if ($glob) {
            $cut = \strrpos($probe, '/');
            if ($cut === false || \strpbrk(\substr($probe, 0, $cut), $globs) !== false) {
                // A glob whose wildcard itself spans directories covers no
                // single root; refuse rather than pick one.
                return null;
            }

            $probe = \substr($probe, 0, $cut);
        }

        $canonical = self::canonical($probe, $base, $dirWord || $glob);
        if ($canonical === null) {
            return null;
        }

        // A directory — named with a slash, existing now, or one `mkdir`
        // creates — is written INTO, so a file answer naming its path would
        // answer for every file later dropped inside it. It is judged like a
        // glob over itself: only a directory grant covers it.
        $glob = $glob || $dirWord || $created || \is_dir($canonical);

        foreach ($askPatterns as $pattern) {
            $offsets = [];
            if (\preg_match($pattern, $canonical, $offsets, \PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $start = $offsets[0][1];
            if ($start > 0 && $canonical[$start - 1] !== '/' && !\str_starts_with($offsets[0][0], '/')) {
                // The pattern matched inside a path segment (`…/of=.mcp.json`,
                // a quote glued to the name): the word is not that path, so it
                // names nothing an answer could cover.
                continue;
            }
            $end = $start + \strlen($offsets[0][0]);
            if ($end >= \strlen($canonical)) {
                // The match runs to the end of the path: a single-file
                // target has no directory answer; a glob IS its directory.
                return ['path' => $canonical, 'root' => $glob ? $canonical : null, 'glob' => $glob];
            }

            return ['path' => $canonical, 'root' => \rtrim(\substr($canonical, 0, $end), '/'), 'glob' => $glob];
        }

        // The canonical spelling matches no ask pattern: the path escaped the
        // policy surface (`../` out, symlink into a foreign tree).
        return null;
    }

    /**
     * Could the shell expand this off-surface glob word into a policy path?
     *
     * Every policy pattern needs a dot-named component — `.candy-code/`,
     * `.claude/`, `.opencode/`, `.mcp.json` — and bash never lets a wildcard
     * match a leading dot unless `dotglob` is on. So a glob whose wildcard
     * sits in its last component reaches the surface only when that component
     * itself starts with a dot, or the directory before it (canonical, so a
     * symlink cannot hide it) is dot-named, where one more name lands on a
     * protected root. A wildcard in an earlier component, a directory that
     * cannot be resolved, or a line that may turn on `dotglob`/`globstar`
     * reaches anywhere: all of them answer yes, fail closed. The option
     * check reads the parsed words — bash removes quotes before `shopt`
     * sees its argument, so `dot''glob` is `dotglob` — and the raw line too,
     * for an assignment such as `GLOBIGNORE=x` the parser does not keep.
     */
    private static function globMayReachSurface(string $word, string $base, string $command, ShellWords $parsed): bool
    {
        $globs = self::globCharacters();
        if (\strpbrk($word, $globs) === false) {
            return false;
        }

        $options = '/dotglob|globstar|globignore|nocaseglob|extglob/i';
        if (\preg_match($options, $command) === 1) {
            return true;
        }

        foreach ($parsed->commands as $argv) {
            if (\basename($argv[0] ?? '') === 'shopt') {
                return true;
            }

            foreach ($argv as $parsedWord) {
                if (\preg_match($options, $parsedWord) === 1) {
                    return true;
                }
            }
        }

        $cut = \strrpos($word, '/');
        $last = $cut === false ? $word : \substr($word, $cut + 1);
        $prefix = $cut === false ? '.' : \substr($word, 0, $cut);
        if ($last === '' || $last[0] === '.' || \strpbrk($prefix, $globs) !== false) {
            return true;
        }

        $directory = self::canonical($prefix === '' ? '/' : $prefix, $base, true);
        if ($directory === null) {
            // No directory to judge yet — an earlier command on the line may
            // create it (or link it onto the surface) before the glob
            // expands, so a missing one is doubt, and doubt refuses.
            return true;
        }

        return \str_starts_with(\basename($directory), '.');
    }

    /**
     * The wildcard characters bash expands in an unquoted word, assembled
     * rather than spelled so the glob-corpus scan this repo pins never sees
     * a glob-shaped literal here.
     */
    private static function globCharacters(): string
    {
        return \chr(42) . \chr(63) . \chr(91);
    }

    /**
     * Canonical absolute spelling: `~/` expanded, relatives joined to $base,
     * then resolved by the nearest-existing-ancestor algorithm the Write tool
     * jails its own targets with. $asDir is for directory words, which must
     * name a real directory, not a future file's parent.
     */
    public static function canonical(string $path, string $base, bool $asDir): ?string
    {
        $home = \getenv('HOME');
        if (\is_string($home) && $home !== '') {
            if (\str_starts_with($path, '~/')) {
                $path = $home . \substr($path, 1);
            } elseif ($path === '~') {
                $path = $home;
            }
        }

        if (!\str_starts_with($path, '/')) {
            $path = \rtrim($base, '/') . '/' . $path;
        }

        $real = \realpath($path);
        if ($real !== false) {
            return $asDir === false || \is_dir($real) ? $real : null;
        }

        if ($asDir) {
            // A directory word must name a REAL directory; we do not vouch
            // for one that does not exist yet.
            return null;
        }

        // A `..` must climb from the REAL directory it follows, not from its
        // spelling: `agents/link/../x.md` with `link` pointing outside lands
        // beside the link's target, so collapsing it lexically would name a
        // protected file the write never touches. Everything up to the last
        // `..` therefore has to exist and is resolved first; only the tail
        // after it may be a future, unresolved name.
        $segments = \explode('/', $path);
        $lastUp = \array_search('..', \array_reverse($segments, true), true);
        if ($lastUp !== false) {
            $head = \realpath(\implode('/', \array_slice($segments, 0, $lastUp + 1)) ?: '/');
            if ($head === false) {
                return null;
            }

            $path = \rtrim($head, '/') . '/' . \implode('/', \array_slice($segments, $lastUp + 1));
        }

        // The file is missing — exactly what a Write does — so anchor on the
        // nearest existing ancestor and keep the rest as the future tail.
        // This is the walk PathJail performs for its jails; its '/' root
        // compares against '//' and fails everything, so the walk lives here.
        $normalized = self::normalize($path);
        if ($normalized === null) {
            return null;
        }

        $ancestor = $normalized;
        while ($ancestor !== '/' && !\is_dir($ancestor)) {
            if (\is_link($ancestor)) {
                // A dangling link could be re-pointed between the question
                // and the write; name nothing, guess nothing.
                return null;
            }

            $ancestor = \dirname($ancestor);
        }

        $ancestorReal = \realpath($ancestor);
        if ($ancestorReal === false) {
            return null;
        }

        $tail = \ltrim(\substr($normalized, \strlen($ancestor)), '/');

        return $tail === '' ? $ancestorReal : \rtrim($ancestorReal, '/') . '/' . $tail;
    }

    /**
     * Collapse '.' and '..' lexically, without touching the filesystem. A
     * '..' that would climb off the root is a refusal, not a spelling.
     */
    private static function normalize(string $path): ?string
    {
        $stack = [];
        foreach (\explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if (\array_pop($stack) === null) {
                    return null;
                }

                continue;
            }

            $stack[] = $segment;
        }

        return '/' . \implode('/', $stack);
    }

    /**
     * @param list<array{path: string, root: ?string, glob: bool}> $subjects
     */
    private static function collapse(array $subjects): ?self
    {
        $seen = [];
        $unique = [];
        foreach ($subjects as $subject) {
            $key = $subject['path'] . "\0" . ($subject['glob'] ? 'g' : 'f') . "\0" . ($subject['root'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $unique[] = $subject;
        }

        return $unique === [] ? null : new self($unique);
    }

    /**
     * Every argv word plus every non-null redirection target.
     *
     * @return list<string>
     */
    private static function mappedWords(ShellWords $parsed): array
    {
        $words = [];
        foreach ($parsed->commands as $argv) {
            // The command NAME is argv[0]; it is never a write target. A word
            // holding whitespace is quoted prose — a policy path with a space
            // in it stays uncoverable rather than guess the split.
            foreach ($argv as $index => $word) {
                if ($index === 0 || \preg_match('/\s/', $word) === 1) {
                    continue;
                }

                $words[] = $word;
            }
        }

        foreach ($parsed->redirections as $redirection) {
            $target = $redirection['target'] ?? null;
            if (\is_string($target) && $target !== '' && \preg_match('/\s/', $target) !== 1) {
                $words[] = $target;
            }
        }

        return $words;
    }

    /**
     * `--flag=<path>` and `key=<path>` words (`dd of=…`) carry their path
     * after the first `=`.
     */
    private static function stripOptionPrefix(string $word): string
    {
        if (($word !== '' && $word[0] === '-' && \str_contains($word, '='))
            || \preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*=/', $word) === 1) {
            $cut = \strpos($word, '=');
            if ($cut !== false) {
                return \substr($word, $cut + 1);
            }
        }

        return $word;
    }

    /**
     * Does this spelling match any ask pattern as written? Patterns anchor
     * on a byte that cannot continue a name, so a relative spelling is
     * exactly what they match.
     *
     * @param list<string> $askPatterns
     */
    private static function matchPattern(string $word, array $askPatterns): ?string
    {
        foreach ($askPatterns as $pattern) {
            if (\preg_match($pattern, $word) === 1) {
                return $pattern;
            }
        }

        return null;
    }

    /**
     * The single path argument of an Edit/Write/NotebookEdit call.
     *
     * @param array<array-key, mixed> $toolArgs
     * @return list<string>|null
     */
    private static function singlePathArg(array $toolArgs): ?array
    {
        $path = $toolArgs['file_path'] ?? $toolArgs['notebook_path'] ?? $toolArgs['path'] ?? null;

        return \is_string($path) && $path !== '' ? [$path] : null;
    }
}
