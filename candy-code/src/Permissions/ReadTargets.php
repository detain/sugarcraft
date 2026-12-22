<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\HomeDirectory;

/**
 * Which files a read-only command opens, and whether every one of them is in
 * the project. The auto-allow of {@see ReadOnlyCommands} grants the reading of
 * the project and nothing else; `plan` withholds writes, not visibility, and
 * does not ask this class.
 *
 * Two questions, asked in turn:
 *
 * - WHICH WORDS ARE FILES. Mostly every word that is no option. A search or
 *   script tool takes its program first (`/foo/ {print}` is not a path), but
 *   only when no option gave it already: in `grep -e. /etc/passwd` the first
 *   operand is a file. An option can carry a path as well (`--file=/etc/x`,
 *   `-nf/etc/x`). A command line this class cannot read that way, or a script
 *   that can name files itself (sed's `r`, awk's `ARGV`, jq's `import`), opens
 *   files nobody has judged, and is refused.
 * - WHERE EACH ONE IS, once bash is done with the word: brace expansion makes
 *   other words, `~name` is another home directory, a glob can match `..`, and
 *   a link of the project can lead out of it ({@see ProjectLinks}). What a
 *   workflow run keeps of its stages counts as inside ({@see RunStageFiles}).
 */
final class ReadTargets
{
    /**
     * What a file name is replaced by when it must not be read: no project
     * holds it, and no real argument can.
     */
    public const OUTSIDE = '/' . ReadOnlyCommands::UNKNOWN;

    /** Commands that say where a link leads and do not go there. */
    private const READS_LINKS = ['readlink', 'realpath'];

    /** Commands that open no file, whatever their words say. */
    private const OPENS_NOTHING = [
        'basename', 'dirname', 'echo', 'false', 'free', 'id', 'nproc', 'printf', 'pwd', 'tr', 'true',
        'type', 'uname', 'uptime', 'whereis', 'which', 'whoami',
    ];

    /** Most words one brace expansion may make before the word is refused unread. */
    private const MAX_WORDS = 1_000;

    /** `jq` options by how many words follow them; a `true` second element makes the last one a file. */
    private const JQ_VALUED = [
        '--indent' => [1, false], '--arg' => [2, false], '--argjson' => [2, false],
        '--slurpfile' => [2, true], '--rawfile' => [2, true], '--argfile' => [2, true],
    ];

    private const JQ_FLAGS = [
        '--null-input', '--raw-input', '--slurp', '--compact-output', '--raw-output', '--raw-output0', '--join-output',
        '--ascii-output', '--sort-keys', '--color-output', '--monochrome-output', '--tab', '--unbuffered', '--stream',
        '--stream-errors', '--seq', '--exit-status', '--args', '--jsonargs',
    ];

    private function __construct()
    {
    }

    /** Whether $command opens the files its arguments name. */
    public static function opensFiles(string $command): bool
    {
        return !in_array($command, self::OPENS_NOTHING, true);
    }

    /**
     * Does $command, run with $args, open files of the project only?
     *
     * $flags says which words bash may still rewrite
     * ({@see ShellWords::$expandable}). A word with a brace in it is judged
     * both as it stands and as the words bash makes of it: the flag does not
     * say which character of the word was unquoted.
     *
     * @param list<string> $args
     * @param list<bool>   $flags
     * @param list<string> $directories where an earlier `cd` of the line led
     */
    public static function areInside(string $command, array $args, array $flags, ?string $root, array $directories): bool
    {
        if (!self::opensFiles($command)) {
            return self::pathsInside(self::words($args), $root, $directories, anchorsOnly: true);
        }
        $readings = [$args];
        $expanded = [];
        $rewritten = false;
        foreach ($args as $index => $arg) {
            $words = ($flags[$index] ?? true) && str_contains($arg, '{') ? self::expandBraces($arg) : [$arg];
            if ($words === null) {
                return false;
            }
            // Of a pattern bash takes for a glob, the second match is a file.
            foreach (preg_grep('/[*?\[]/', ($flags[$index] ?? true) ? $words : []) ?: [] as $glob) {
                if (in_array($command, ['grep', 'egrep', 'fgrep'], true) && $glob[0] !== '-' && !self::isInside($glob, $root, $directories)) {
                    return false;
                }
            }
            $rewritten = $rewritten || $words !== [$arg];
            array_push($expanded, ...$words);
        }
        if ($rewritten) {
            $readings[] = $expanded;
        }
        foreach ($readings as $reading) {
            $paths = self::paths($command, $reading);
            // git reads from its own repository, so there a glob is a pattern
            // and no other place. No revision starts with `~`: that is a home.
            if ($paths === null || ($command === 'git' && preg_grep('/^~/', $paths) !== []) || !self::pathsInside($paths, $root, $directories, anchorsOnly: $command === 'git')
                || !self::linksStayInside($command, $reading, $paths, $root, $directories)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Does git, run with $args, compare or search files wherever they are?
     * Everything else it looks up in its repository, whatever a name leads to.
     *
     * @param list<string> $args
     */
    public static function gitOpensFiles(array $args): bool
    {
        return in_array('diff', $args, true) || in_array('--no-index', $args, true);
    }

    /**
     * Does no link lead $command out of the project: neither one of $paths nor,
     * for a command told to follow the links it meets, one further down?
     *
     * @param list<string> $args
     * @param list<string> $paths
     * @param list<string> $directories
     */
    private static function linksStayInside(string $command, array $args, array $paths, ?string $root, array $directories): bool
    {
        if (in_array($command, self::READS_LINKS, true) || ($command === 'git' && !self::gitOpensFiles($args))) {
            return true;
        }
        $links = ProjectLinks::in($root, $directories);
        foreach ($paths as $path) {
            if ($path !== '' && $path !== '/dev/null' && !self::isRunFile($path) && $links->leadOut($path)) {
                return false;
            }
        }
        if (self::followsLinks($command, $args)) {
            foreach ($paths === [] ? ['.'] : $paths as $path) {
                if ($path !== '' && $path !== '/dev/null' && $links->anyBelow($path)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Is $command, walking a directory, told to follow the links in it?
     *
     * @param list<string> $args
     */
    private static function followsLinks(string $command, array $args): bool
    {
        $option = static fn (string $pattern): bool => preg_grep($pattern, $args) !== [];

        return match ($command) {
            'grep', 'egrep', 'fgrep' => ReadOnlyOptions::read('grep', $args)?->has('R', 'dereference-recursive') ?? true,
            'rg' => ReadOnlyOptions::read('rg', $args)?->has('L', 'follow') ?? true,
            'find' => $option('/^-(?:L|follow)$/'),
            'ls' => $option('/^-[A-Za-z0-9]*R|^--rec/') && $option('/^-[A-Za-z0-9]*[LH]|^--dereference/'),
            'du' => $option('/^-[A-Za-z0-9]*L|^--d/'),
            'diff' => $option('/^-[A-Za-z0-9]*r|^--rec/') && !in_array('--no-dereference', $args, true),
            default => false,
        };
    }

    /**
     * The values the words of a loop's list give its variable now, globs
     * matched, or null when they cannot be listed. A glob that matches nothing
     * stays as it is, so the words themselves are among them.
     *
     * @param list<string>|null $words
     * @param list<string>      $directories
     *
     * @return list<string>|null
     */
    public static function listWordNames(?array $words, bool $expandable, ?string $root, array $directories): ?array
    {
        $names = [];
        $links = ProjectLinks::in($root, $directories);
        foreach ($words ?? [null] as $word) {
            $expanded = $word === null ? null : ($expandable && str_contains($word, '{') ? self::expandBraces($word) : [$word]);
            if ($expanded === null) {
                return null;
            }
            foreach ([$word, ...$expanded] as $candidate) {
                $matches = $expandable ? $links->matches($candidate) : [$candidate];
                if ($matches === null) {
                    return null;
                }
                array_push($names, ...$matches);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Is the one path $path inside the project? `/dev/null` counts: there is
     * nothing in it.
     *
     * @param list<string> $directories
     */
    public static function isInside(string $path, ?string $root, array $directories): bool
    {
        return self::pathsInside([$path], $root, $directories, anchorsOnly: false)
            && ($path === '/dev/null' || self::isRunFile($path) || !ProjectLinks::in($root, $directories)->leadOut($path));
    }

    /**
     * Does $word hold a `$` bash replaces by something? $dollars are its live
     * ones ({@see ShellWords::$dollars}); one that starts no expansion
     * (`grep "x$" f`) is an ordinary character.
     *
     * @param list<array{0: int, 1: bool}> $dollars
     */
    public static function expands(string $word, array $dollars): bool
    {
        foreach ($dollars as [$offset]) {
            if (preg_match('/^[A-Za-z0-9_@*#?$!{(\[-]/', substr($word, $offset + 1)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The words bash makes of $word by brace expansion: `{a,b}/x` gives `a/x`
     * and `b/x`, `{1..3}` the numbers from 1 to 3. Null for a nested one, or
     * for more words than are worth judging.
     *
     * @return list<string>|null
     */
    public static function expandBraces(string $word): ?array
    {
        $done = [];
        $open = [$word];
        while ($open !== []) {
            $next = array_shift($open);
            if (preg_match('/^(.*?)\{([^{}]*)\}(.*)$/s', $next, $match) !== 1) {
                if (preg_match('/\{.*[,.].*\}/s', $next) === 1) {
                    return null;
                }
                $done[] = $next;
                continue;
            }
            [, $before, $body, $after] = $match;
            if (str_contains($before, '{')) {
                return null;
            }
            if (str_contains($body, ',')) {
                $parts = explode(',', $body);
            } elseif (preg_match('/^(?:(-?\d+)\.\.(-?\d+)|([A-Za-z])\.\.([A-Za-z]))(?:\.\.(-?\d+))?$/D', $body, $ends, PREG_UNMATCHED_AS_NULL) === 1) {
                $parts = $ends[1] !== null
                    ? self::numbers($ends[1], (string) $ends[2], $ends[5] ?? '1')
                    : self::letters((string) $ends[3], (string) $ends[4], $ends[5] ?? '1');
                if ($parts === null) {
                    return null;
                }
            } elseif (str_contains($body, '..') || preg_match('/(?:,|\.\.).*\}/s', $after) === 1) {
                // A sequence spelled in a way not read here, or `{x},y}`,
                // which is the two words `x}` and `y`.
                return null;
            } else {
                // Bash leaves `{x}` alone. The marks stand in for its braces
                // while the rest of the word is read.
                $parts = ["\x01" . $body . "\x02"];
            }
            foreach ($parts as $part) {
                $open[] = $before . $part . $after;
            }
            if (\count($open) + \count($done) > self::MAX_WORDS) {
                return null;
            }
        }

        return array_values(array_filter(
            array_map(static fn (string $w): string => strtr($w, "\x01\x02", '{}'), $done),
            static fn (string $w): bool => $w !== '',
        ));
    }

    /**
     * `{1..9}`, `{01..10}`, `{9..1..2}` as bash counts them; null for too many.
     *
     * @return non-empty-list<string>|null
     */
    private static function numbers(string $first, string $last, string $step): ?array
    {
        // Longer than any count worth judging, and maybe than an integer.
        if (max(\strlen($first), \strlen($last), \strlen($step)) > 15) {
            return null;
        }
        $width = preg_match('/^-?0\d/', $first) === 1 || preg_match('/^-?0\d/', $last) === 1
            ? max(\strlen($first), \strlen($last))
            : 0;
        $by = max(1, abs((int) $step));
        if (abs((int) $last - (int) $first) / $by >= self::MAX_WORDS) {
            return null;
        }

        return array_map(
            static fn (int $number): string => sprintf('%0' . $width . 'd', $number),
            range((int) $first, (int) $last, (int) $first <= (int) $last ? $by : -$by),
        );
    }

    /**
     * `{a..e}`, `{Z..T..2}`; null for one that runs through the punctuation
     * between the capitals and the small letters.
     *
     * @return non-empty-list<string>|null
     */
    private static function letters(string $first, string $last, string $step): ?array
    {
        if (ctype_upper($first) !== ctype_upper($last) || \strlen($step) > 15) {
            return null;
        }
        $numbers = self::numbers((string) \ord($first), (string) \ord($last), $step);

        return $numbers === null ? null : array_map(static fn (string $byte): string => \chr((int) $byte), $numbers);
    }

    /**
     * The files $command opens when it is run with $args, or null when that
     * cannot be told from its words.
     *
     * @param list<string> $args
     *
     * @return list<string>|null
     */
    private static function paths(string $command, array $args): ?array
    {
        switch ($command) {
            case 'grep':
            case 'egrep':
            case 'fgrep':
            case 'rg':
            case 'ag':
                $read = ReadOnlyOptions::read(in_array($command, ['rg', 'ag'], true) ? $command : 'grep', $args);
                if ($read === null) {
                    return null;
                }
                $patternIsOperand = !$read->has('e', 'f', 'regexp', 'file', 'files', 'type-list');

                return [
                    ...$read->values('f', 'file', 'exclude-from', 'ignore-file'),
                    ...($patternIsOperand ? array_slice($read->operands, 1) : $read->operands),
                ];
            case 'sort':
            case 'uniq':
            case 'tree':
            case 'file':
                return ReadOnlyOptions::read($command, $args)?->operands;
            case 'find':
                return ReadOnlyOptions::findPaths($args);
            case 'sed':
                return SedCommand::inputs($args);
            case 'awk':
            case 'gawk':
            case 'mawk':
                return AwkCommand::inputs($args);
            case 'jq':
                return self::jqPaths($args);
            case 'npm':
                return [];
            case 'git':
                // `-S/text`, `-G/regex` and `-L/regex/,+5:file` carry no path.
                return self::words(preg_grep('/^-[SGL]/', $args, PREG_GREP_INVERT) ?: []);
            case 'diff':
            case 'date':
                // A file attached to its option, which no link may lead away.
                $attached = $command === 'diff' ? '/^--(?:from|to)[a-z-]*=(.+)$/s' : '/^(?:-[fr]|--(?:file|reference)=)(.+)$/s';
                $files = array_map(static fn (string $arg): string => (string) preg_replace($attached, '$1', $arg), preg_grep($attached, $args) ?: []);

                return [...self::words($args), ...array_values($files)];
            case 'cut':
                // A delimiter may be `/`.
                return self::words(preg_grep('/^(?:-d.|--(?:output-)?delimiter=.*)$/su', $args, PREG_GREP_INVERT) ?: []);
            default:
                return self::words($args);
        }
    }

    /**
     * Every word of $args that can be a path: the operands, and the value an
     * option carries when it looks like one.
     *
     * @param array<int, string> $args
     *
     * @return list<string>
     */
    private static function words(array $args): array
    {
        $paths = [];
        $optionsEnded = false;
        foreach ($args as $arg) {
            if ($arg === '' || (!$optionsEnded && $arg === '--')) {
                $optionsEnded = $optionsEnded || $arg === '--';
                continue;
            }
            if ($optionsEnded || $arg[0] !== '-') {
                $paths[] = $arg;
                continue;
            }
            $carried = self::carriedPath($arg);
            if ($carried !== null) {
                $paths[] = $carried;
            }
        }

        return $paths;
    }

    /**
     * The path attached to an option word, or null. A long option attaches its
     * value with `=`; a short one glues it on, maybe behind other letters
     * (`-f/x`, `-nf/x`, `-f=/x`). Only a value that leads somewhere (absolute,
     * `~`, `$HOME`, or with `..`) is returned: `--color=auto` and `-n5` carry
     * nothing to judge.
     */
    private static function carriedPath(string $option): ?string
    {
        if (str_starts_with($option, '--')) {
            $eq = strpos($option, '=');
            $values = $eq === false ? [] : [substr($option, $eq + 1)];
        } else {
            $values = [substr($option, 2), preg_replace('/^-[A-Za-z0-9]*=?/', '', $option) ?? ''];
        }
        foreach ($values as $value) {
            $value = str_starts_with($value, '=') ? substr($value, 1) : $value;
            if ($value !== '' && ($value[0] === '/' || $value[0] === '~'
                || str_starts_with($value, '$HOME') || str_starts_with($value, '${HOME}')
                || self::windowsAnchored($value)
                || preg_match(self::dotDotPattern(), $value) === 1)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * `jq [OPTION…] PROGRAM [FILE…]`. The program can open files (`import`,
     * `include`) and dump the environment (`env`, `$ENV`).
     *
     * @param list<string> $args
     *
     * @return list<string>|null
     */
    private static function jqPaths(array $args): ?array
    {
        $operands = [];
        $files = [];
        $count = \count($args);
        for ($i = 0; $i < $count; ++$i) {
            $arg = $args[$i];
            if ($arg === '--') {
                array_push($operands, ...array_slice($args, $i + 1));
                break;
            }
            if ($arg === '-' || !str_starts_with($arg, '-')) {
                $operands[] = $arg;
                continue;
            }
            if (isset(self::JQ_VALUED[$arg])) {
                [$words, $isFile] = self::JQ_VALUED[$arg];
                $i += $words;
                if ($i >= $count) {
                    return null;
                }
                if ($isFile) {
                    $files[] = $args[$i];
                }
                continue;
            }
            if (!in_array($arg, self::JQ_FLAGS, true) && preg_match('/^-[nRscrjaSCMeh]+$/', $arg) !== 1) {
                return null;
            }
        }
        $program = array_shift($operands);
        if ($program !== null && preg_match('/' . ReadOnlyCommands::UNKNOWN . '|\$ENV|(?<![.\w"])(?:env|import|include)(?!\w)/', $program) === 1) {
            return null;
        }

        return [...$files, ...$operands];
    }

    /**
     * @param list<string> $paths
     * @param list<string> $directories where an earlier `cd` of the line led; with
     *        one, a `..` counts from a directory this class does not follow
     * @param bool         $anchorsOnly judge only where the text of a path
     *        leads, not what `~name` or a glob in it can become
     */
    private static function pathsInside(array $paths, ?string $root, array $directories, bool $anchorsOnly): bool
    {
        $root = $root === null || $root === '' ? null : rtrim($root, '/');
        // USERPROFILE stands in when HOME is unset (PowerShell, cmd.exe).
        $home = HomeDirectory::resolved();
        $home = \is_string($home) && $home !== '' ? rtrim($home, '/') : null;

        foreach ($paths as $path) {
            if ($path === '' || (!$anchorsOnly && $path === '/dev/null')) {
                continue;
            }
            if (!$anchorsOnly && ($path[0] === '~' || self::globMatchesParent($path))) {
                return false;
            }
            if (!$anchorsOnly && self::isRunFile($path)) {
                continue;
            }
            if (!self::operandInside($path, $root, $home, $directories)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is $path a file a workflow run keeps of its stages? The Read tool opens
     * those in every session, and a command stage is handed their paths.
     */
    private static function isRunFile(string $path): bool
    {
        return str_contains($path, '.stages') && RunStageFiles::ofThisUser()->holds($path);
    }

    /** Can a glob in $path match `..` (`.*`, `.?`)? Whether it does depends on the version of bash. */
    private static function globMatchesParent(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if (strpbrk($segment, '*?[') !== false && fnmatch(str_replace("\0", 'x', $segment), '..', FNM_PERIOD)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One path against the project: a path anchored elsewhere, `/etc/passwd`,
     * `~/x`, the whole home tree, is outside, and so is every anchored path
     * when the project is unknown. Bare names and relative paths resolve under
     * the shell's directory, and every `cd` of the line was shown to stay
     * inside. Only `..` can leave: refused unless it provably lands inside from
     * the starting directory, which an earlier `cd` makes unknown.
     *
     * @param list<string> $directories
     */
    private static function operandInside(string $arg, ?string $root, ?string $home, array $directories): bool
    {
        if (\DIRECTORY_SEPARATOR === '\\' && !self::windowsAnchored($arg) && str_contains($arg, '\\')) {
            if (\preg_match('#^\\\\+$#', $arg) === 1) {
                return true; // a lone `\` or `\\` is a delimiter (`cut -d'\'`), not a path
            }
            // Git Bash opens `/c/Users/me\.ssh` and `~\.ssh` with the backslash
            // as a separator, so judge them as their `/` spelling: the POSIX
            // arms below then see the anchor, the home and any `..`.
            $arg = str_replace('\\', '/', $arg);
        }
        $tilde = $arg === '~' || str_starts_with($arg, '~/')
            || $arg === '$HOME' || str_starts_with($arg, '$HOME/')
            || $arg === '${HOME}' || str_starts_with($arg, '${HOME}/');
        if ($tilde) {
            // The home directory is where every CLI parks its credentials;
            // the auto-allow never reads it unasked, dot-file or not.
            return false;
        }
        if (self::windowsAnchored($arg)) {
            return self::windowsOperandInside($arg, $root, $home);
        }
        $escaping = $arg === '..' || str_starts_with($arg, '../')
            || \preg_match('#(^|/)\.\.(/|$)#', $arg) === 1;
        if ($escaping) {
            // Lexically leaves (or passes through) a parent: judgeable
            // only from a known cwd, which a mid-chain `cd` invalidates.
            if ($root === null || $directories !== [] || !str_starts_with($arg, './')) {
                return false;
            }

            return self::normaliseInsideRoot($arg, $root) !== null;
        }
        if ($arg[0] !== '/') {
            // Relative operands resolve under the shell's directory, and
            // every `cd` this line passed already landed inside the
            // project, so a relative path without `..` cannot leave it.
            return true;
        }
        if ($root === null) {
            return false;
        }
        if ($home !== null && ($arg === $home || str_starts_with($arg, $home . '/'))) {
            return false;
        }
        if ($arg !== $root && !str_starts_with($arg, $root . '/')) {
            return false;
        }

        return self::normaliseInsideRoot($arg, $root) !== null;
    }

    /**
     * On a Windows host, a drive-letter (`C:/x`, `C:\x`, drive-relative `C:x`)
     * or backslash-rooted (`\x`, `\\server\share`) spelling. Git Bash and
     * cmd.exe both open these outside the shell's directory, so none of them
     * is "relative" even though none starts with `/`. A lone `\` or `\\` is
     * not a path (`cut -d'\'`, `awk -F'\\'`). Off Windows these are plain
     * names, and backslashes are regex and delimiter syntax, never separators.
     */
    private static function windowsAnchored(string $arg): bool
    {
        return \DIRECTORY_SEPARATOR === '\\'
            && (\preg_match('#^[A-Za-z]:#', $arg) === 1 || \preg_match('#^\\\\+[^\\\\]#', $arg) === 1);
    }

    /** A `..` segment; on Windows a backslash separates segments too. */
    private static function dotDotPattern(): string
    {
        return \DIRECTORY_SEPARATOR === '\\' ? '#(^|[/\\\\])\.\.([/\\\\]|$)#' : '#(^|/)\.\.(/|$)#';
    }

    /**
     * One Windows-spelled operand against the project jail. A backslash `..`
     * is refused outright (the exact cwd is not tracked, and the POSIX arm's
     * `./..` proof does not speak backslash). An anchored spelling must land
     * inside the root by {@see \SugarCraft\Core\Util\WindowsPath::within()} and outside the home
     * tree, mirroring the POSIX absolute arm; a drive-relative `C:x` never
     * normalises, so it is refused. A relative backslash path without `..`
     * stays inside, as a relative POSIX path does.
     */
    private static function windowsOperandInside(string $arg, ?string $root, ?string $home): bool
    {
        if (\preg_match(self::dotDotPattern(), $arg) === 1) {
            return false;
        }
        if ($root === null || !\SugarCraft\Core\Util\WindowsPath::isAbsolute($root)) {
            return false;
        }
        if ($home !== null && \SugarCraft\Core\Util\WindowsPath::isAbsolute($home) && \SugarCraft\Core\Util\WindowsPath::within($home, $arg) !== null) {
            return false;
        }

        return \SugarCraft\Core\Util\WindowsPath::within($root, $arg) !== null;
    }

    /**
     * $path with `.` and `..` segments collapsed lexically, kept only while it
     * stays inside $root — `./sub/../f` lands in the project, `../f` does not.
     */
    private static function normaliseInsideRoot(string $path, string $root): ?string
    {
        $absolute = $path[0] === '/';
        $stack = [];
        foreach (explode('/', $absolute ? substr($path, strlen($root)) : $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($stack === []) {
                    return null;
                }
                array_pop($stack);
                continue;
            }
            $stack[] = $segment;
        }

        return $absolute && $stack !== [] ? $root . '/' . implode('/', $stack) : ($absolute ? $root : implode('/', $stack));
    }
}
