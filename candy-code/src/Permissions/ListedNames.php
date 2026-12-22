<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

/**
 * The names a `while read NAME` loop is given when the pipeline in front of it
 * lists files of the project: `grep -l x src/* | while read -r f; do head -3
 * "$f"; done` runs unasked (user decision 2026-10-11).
 *
 * WHERE THE NAMES COME FROM decides. A command that prints the names of files
 * it found below the project's directories can only name files of the project.
 * Text out of a file, a message, a command this class does not know, or a
 * known one told to print anything beside names (`grep -c`, `find -printf`)
 * can name any path, and is null here: a question.
 *
 * Then the names themselves are looked at, all the command could print rather
 * than the ones it will. They are null as well when
 *
 * - one is a link out of the project, for a command that lists links (`find`
 *   without `-type f`, `ls`, `git ls-files`; `grep -r` and `rg` leave them out);
 * - `read` would make another name of one: it cuts blanks off the ends (unless
 *   `IFS=`), drops backslashes (without `-r`), and a line break makes two. The
 *   directories ` /etc` of a hostile repository would else be `/etc`;
 * - one starts with `-` and would be an option to the command that gets it.
 *
 * When there are more files than {@see ProjectLinks::MAX_ENTRIES}, a command
 * that lists no links is judged by the names git tracks: those are the ones a
 * stranger's repository could choose. They also stand for the names of a `git
 * diff`, which can add one that only an older commit had.
 */
final class ListedNames
{
    /** More names than this are not kept to be tried in a longer word (`"src/$f"`). */
    private const MAX_KEPT = 5_000;

    private const LS_FLAGS = '/^(?:-[1AatrShdpUcuGfkHLv]+|--(?:all|almost-all|directory|reverse|group-directories-first|color=(?:never|auto)|sort=\w+))$/D';

    /** The options that leave a `git` listing one of names, for {@see CommandOptions::read()}. */
    private const GIT_LISTINGS = [
        'ls-files' => [
            'flags' => 'cmdo', 'valued' => 'x',
            'long' => 'cached modified deleted others exclude-standard full-name deduplicate error-unmatch', 'longValued' => 'exclude',
        ],
        'diff' => [
            'flags' => 'Rwb', 'optional' => 'MC',
            'long' => 'name-only cached staged relative merge-base no-renames no-color no-ext-diff ignore-all-space ignore-space-change',
            'longValued' => 'diff-filter', 'longOptional' => 'find-renames ignore-submodules',
        ],
        'grep' => [
            'flags' => 'lLEFGPivwIr', 'valued' => 'e',
            'long' => 'files-with-matches files-without-match name-only cached full-name extended-regexp fixed-strings perl-regexp'
                . ' basic-regexp ignore-case invert-match word-regexp and or not all-match',
        ],
        'ls-tree' => ['flags' => 'rtd', 'long' => 'name-only name-status full-name full-tree'],
    ];

    /**
     * @param ?list<string> $names   every name the loop can be given, or null when there are too many to keep
     * @param bool          $splits bash would split or glob one of them where it is not quoted
     */
    private function __construct(
        public readonly ?array $names,
        public readonly bool $splits,
    ) {}

    /**
     * What a loop reads, or null when that is anything but names of files in
     * the project. The caller has shown that the first command of $feed reads
     * only inside it.
     *
     * @param non-empty-list<array{words: list<string>, flags: list<bool>}> $feed the pipeline in front of the loop
     * @param array<string, mixed>                                         $loop a `while` node of {@see ShellCompound::parse()}
     * @param array<int|string, string>                                    $directories see {@see ProjectLinks::in()}
     */
    public static function from(array $feed, array $loop, ?string $root, array $directories): ?self
    {
        foreach (array_slice($feed, 1) as $filter) {
            // A glob in its words could give it a file to read instead.
            if (in_array(true, $filter['flags'], true) || !self::keepsLines($filter['words'][0], array_slice($filter['words'], 1))) {
                return null;
            }
        }
        $read = $loop['read']['words'];
        $splitAt = str_starts_with($read[0], 'IFS=') ? substr($read[0], 4) : null;
        // Of two names the second starts anywhere in the line.
        if (\count($loop['vars']) !== 1 || !in_array($splitAt, [null, '', "\n"], true)) {
            return null;
        }
        $words = [];
        $globs = [];
        foreach ($feed[0]['words'] as $w => $word) {
            $expands = $feed[0]['flags'][$w] ?? true;
            $expanded = $expands && str_contains($word, '{') ? ReadTargets::expandBraces($word) : [$word];
            if ($expanded === null) {
                return null;
            }
            array_push($globs, ...($expands ? preg_grep('/[*?\[]/', $expanded) : []));
            array_push($words, ...$expanded);
        }
        $links = ProjectLinks::in($root, $directories);
        $command = array_shift($words);
        $listsLinks = !in_array($command, ['grep', 'egrep', 'fgrep', 'rg', 'ag'], true);
        $tooMany = false;
        $names = $command === 'git'
            ? self::gitNames($words, $links, $listsLinks)
            : self::treeNames((string) $command, $words, $globs, $links, $listsLinks, $tooMany);
        if ($names === null && $tooMany && !$listsLinks) {
            $names = self::tracked($links->starts(), []);
        }
        $changed = '/^-|\n' . ($splitAt === null ? '|^[ \t]|[ \t]$' : '') . (in_array('-r', $read, true) ? '' : '|\\\\') . '/D';
        if ($names === null || preg_grep($changed, $names) !== []) {
            return null;
        }
        foreach (preg_grep('#(?:^|/)\.\.(?:/|$)#', $names) as $name) {
            if (!ReadTargets::isInside($name, $root, $directories)) {
                return null;
            }
        }
        if ($links->anyLeadsOut($names, $listsLinks)) {
            return null;
        }
        $keep = !$tooMany && \count($names) <= self::MAX_KEPT;

        return new self($keep ? $names : null, $tooMany || preg_grep('/[\s*?\[]/', $names) !== []);
    }

    /**
     * Does $command hand on whole lines of its input and nothing else?
     *
     * @param list<string> $args
     */
    private static function keepsLines(string $command, array $args): bool
    {
        switch ($command) {
            case 'cat':
                return $args === [] || $args === ['-'];
            case 'head':
            case 'tail':
                // Not `-c`, which cuts a name in the middle.
                return preg_match('/^(?:-n ?[+-]?\d+|-\d+|--lines=[+-]?\d+)?$/D', implode(' ', $args)) === 1;
            case 'sort':
            case 'uniq':
                $read = ReadOnlyOptions::read($command, $args);

                return $read !== null && $read->operands === []
                    && !$read->has('z', 'zero-terminated', 'c', 'C', 'count', 'check', 'debug', 'group', 'all-repeated', 'D');
            case 'grep':
            case 'egrep':
            case 'fgrep':
                $read = ReadOnlyOptions::read('grep', $args);

                return $read !== null && \count($read->operands) === ($read->has('e', 'f', 'regexp', 'file') ? 0 : 1)
                    && self::isPlain($read) && !$read->has(
                        ...['o', 'only-matching', 'n', 'line-number', 'b', 'byte-offset', 'H', 'with-filename', 'T', 'initial-tab', 'group-separator'],
                        ...['r', 'R', 'recursive', 'dereference-recursive', 'd', 'directories', 'l', 'L', 'files-with-matches', 'files-without-match'],
                    );
            default:
                return false;
        }
    }

    /**
     * Does a search print its names one to a line, with no count, color or
     * other text? The options were read from a list of allowed ones
     * ({@see ReadOnlyOptions}); these are those of them that add something.
     */
    private static function isPlain(CommandOptions $read): bool
    {
        return !$read->has(
            ...['c', 'count', 'count-matches', 'z', 'Z', '0', 'null', 'null-data', 'label', 'json', 'stats', 'replace', 'path-separator'],
            ...['type-list', 'p', 'pretty', 'colors'],
        ) && array_diff($read->values('color', 'colour'), ['auto', 'never']) === []
            && !in_array(['color', null], $read->options, true);
    }

    /**
     * Names out of a directory tree.
     *
     * @param list<string> $args
     * @param list<string> $globs      those of $args bash puts file names in the place of
     * @param bool         $listsLinks set to whether one of the names can be a link the command came upon
     * @param bool         $tooMany    set when there are more files than are looked at
     *
     * @return list<string>|null
     */
    private static function treeNames(string $command, array $args, array $globs, ProjectLinks $links, bool &$listsLinks, bool &$tooMany): ?array
    {
        $depth = null;
        $follow = false;
        $wanted = null;
        switch ($command) {
            case 'grep':
            case 'egrep':
            case 'fgrep':
            case 'rg':
            case 'ag':
                $isRg = $command === 'rg';
                $read = ReadOnlyOptions::read($isRg || $command === 'ag' ? $command : 'grep', $args);
                // `-L` of rg follows links and lists nothing.
                $lists = $isRg ? ['l', 'files-with-matches', 'files-without-match', 'files']
                    : ['l', 'L', 'files-with-matches', 'files-without-match', 'files-without-matches'];
                if ($read === null || !$read->has(...$lists) || !self::isPlain($read) || ($isRg && $read->has('r'))) {
                    return null;
                }
                $hasPattern = $read->has('e', 'f', 'regexp', 'file') || ($isRg && $read->has('files'));
                $operands = $hasPattern ? $read->operands : array_slice($read->operands, 1);
                $follow = $isRg ? $read->has('L', 'follow') : $read->has('R', 'dereference-recursive');
                $recursive = $isRg || $command === 'ag' || $follow || $read->has('r', 'recursive', 'd', 'directories');
                if ($operands === []) {
                    $operands = $recursive ? [''] : [];
                }
                // `grep -l x*` searches for the first match, in the others.
                $operands = array_values(array_unique([...$operands, ...$globs]));
                $depth = $recursive ? null : 0;
                break;
            case 'find':
                $operands = ReadOnlyOptions::findPaths($args);
                if ($operands === null || array_intersect($args, ['-ls', '-print0', '-printf']) !== []) {
                    return null;
                }
                $operands = $operands === [] ? ['.'] : $operands;
                $follow = array_intersect($args, ['-L', '-follow']) !== [];
                // Given twice, the last one counts; the deepest is enough here.
                foreach (array_keys($args, '-maxdepth', true) as $at) {
                    $depth = max($depth ?? 0, ctype_digit($args[$at + 1] ?? '') ? (int) $args[$at + 1] : \PHP_INT_MAX);
                }
                $wanted = self::findWants($args);
                $listsLinks = $follow || $wanted === null || array_diff(array_column($wanted, 'type'), ['f', 'd']) !== [];
                break;
            case 'ls':
                $operands = [];
                $options = '';
                foreach ($args as $w => $arg) {
                    if ($arg === '--') {
                        array_push($operands, ...array_slice($args, $w + 1));
                        break;
                    }
                    if (!str_starts_with($arg, '-')) {
                        $operands[] = $arg;
                    } elseif (preg_match(self::LS_FLAGS, $arg) === 1) {
                        $options .= str_starts_with($arg, '--') ? ['--all' => 'a', '--almost-all' => 'A', '--directory' => 'd'][$arg] ?? '' : $arg;
                    } else {
                        return null;
                    }
                }

                return self::lsNames($operands === [] ? ['.'] : $operands, $options, $links, $tooMany);
            default:
                return null;
        }
        $names = [];
        foreach ($operands as $operand) {
            $matches = $operand === '' ? [''] : $links->matches($operand);
            foreach ($matches ?? [] as $match) {
                $below = $links->below($match, $follow, $listsLinks, $depth);
                if ($below === null) {
                    $matches = null;
                    break;
                }
                array_push($names, ...($match === '' ? [] : [$match]), ...$below);
            }
            if ($matches === null) {
                $tooMany = true;

                return null;
            }
        }
        if ($wanted === null) {
            return $names;
        }

        return array_values(array_filter($names, static function (string $name) use ($wanted): bool {
            foreach ($wanted as $one) {
                if ($one['name'] === null || fnmatch($one['name'], basename($name), FNM_CASEFOLD)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * What a `find` line prints, as alternatives of a `-name` and a `-type`
     * each, or null when its expression has parentheses or a comma. A test
     * that is not read, or negated, leaves more names than will be printed.
     *
     * @param list<string> $args
     *
     * @return list<array{name: ?string, type: ?string}>|null
     */
    private static function findWants(array $args): ?array
    {
        if (array_intersect($args, ['(', ')', ',']) !== []) {
            return null;
        }
        $prints = in_array('-print', $args, true);
        $wanted = [];
        $one = ['name' => null, 'type' => null];
        $printed = false;
        $count = \count($args);
        for ($i = 0; $i <= $count; ++$i) {
            $arg = $args[$i] ?? '-o';
            if ($arg === '-o' || $arg === '-or') {
                if ($printed || !$prints) {
                    $wanted[] = $one;
                }
                $one = ['name' => null, 'type' => null];
                $printed = false;
            } elseif ($arg === '-print') {
                $printed = true;
            } elseif ($arg === '!' || $arg === '-not') {
                $negated = $args[$i + 1] ?? '';
                if (!in_array($negated, ['!', '-not', '-print'], true)) {
                    $i += ReadOnlyOptions::findTakesValue($negated) ? 2 : 1;
                }
            } elseif (ReadOnlyOptions::findTakesValue($arg)) {
                ++$i;
                if (in_array($arg, ['-name', '-iname', '-type'], true) && !$printed) {
                    $one[$arg === '-type' ? 'type' : 'name'] ??= $args[$i] ?? '';
                }
            }
        }

        return $wanted;
    }

    /**
     * What `ls` prints: the operands that are no directory, the entries of the
     * others without their directory, and a title over each when there are several.
     *
     * @param list<string> $operands
     *
     * @return list<string>|null
     */
    private static function lsNames(array $operands, string $options, ProjectLinks $links, bool &$tooMany): ?array
    {
        $names = strpbrk($options, 'af') !== false && !str_contains($options, 'd') ? ['.', '..'] : [];
        foreach ($operands as $operand) {
            $matches = $links->matches($operand);
            foreach ($matches ?? [] as $match) {
                $entries = str_contains($options, 'd') ? [] : $links->below($match, false, true, 1);
                if ($entries === null) {
                    $matches = null;
                    break;
                }
                if ($match !== '.' || str_contains($options, 'd')) {
                    array_push($names, $match, $match . ':');
                }
                foreach (array_map(basename(...), $entries) as $entry) {
                    if ($entry[0] !== '.' || strpbrk($options, 'aAf') !== false) {
                        $names[] = $entry;
                    }
                }
            }
            if ($matches === null) {
                $tooMany = true;

                return null;
            }
        }

        if (str_contains($options, 'p')) {
            array_push($names, ...array_map(static fn (string $name): string => $name . '/', $names));
        }

        return array_values(array_unique($names));
    }

    /**
     * What a `git` listing prints: names git tracks, from the top of the
     * repository or from here. A name with a line break in it is quoted.
     *
     * @param list<string> $args
     * @param bool         $listsLinks set to whether one of the names can be a link
     *
     * @return list<string>|null
     */
    private static function gitNames(array $args, ProjectLinks $links, bool &$listsLinks): ?array
    {
        while (in_array($args[0] ?? '', ['--no-pager', '-P'], true)) {
            array_shift($args);
        }
        $subcommand = array_shift($args) ?? '';
        $dashes = array_search('--', $args, true);
        $paths = $dashes === false ? [] : array_slice($args, $dashes + 1);
        $read = isset(self::GIT_LISTINGS[$subcommand])
            ? CommandOptions::read($dashes === false ? $args : array_slice($args, 0, $dashes), self::GIT_LISTINGS[$subcommand])
            : null;
        $lists = match ($subcommand) {
            'ls-files' => true,
            'diff' => $read?->has('name-only'),
            'grep' => $read?->has('l', 'L', 'files-with-matches', 'files-without-match', 'name-only'),
            default => $read?->has('name-only', 'name-status'),
        };
        if ($read === null || $lists !== true) {
            return null;
        }
        if ($subcommand === 'ls-files') {
            array_push($paths, ...$read->operands);
        }
        // git searches no link, and prints the name of none it did not search.
        $listsLinks = $subcommand !== 'grep';
        $names = self::tracked($links->starts(), $subcommand === 'grep' ? [] : $paths);
        if ($names !== null && $read->has('o', 'others')) {
            $others = $links->below('', false, true, null);
            $names = $others === null ? null : [...$names, ...$others];
        }

        return $names;
    }

    /**
     * The names tracked in the repositories $directories are in, both ways git
     * prints them: from the top, and from the directory.
     *
     * @param list<string> $directories
     * @param list<string> $paths       only these, when they are plain names or globs
     *
     * @return list<string>|null
     */
    private static function tracked(array $directories, array $paths): ?array
    {
        if (preg_grep('#^[:/]|(?:^|/)\.\.?(?:/|$)#', $paths) !== []) {
            $paths = [];
        }
        $names = [];
        foreach ($directories as $directory) {
            $index = GitIndex::above($directory);
            if ($index === null) {
                return null;
            }
            $prefix = ltrim(substr($directory, \strlen($index['top'])) . '/', '/');
            foreach ($index['names'] as $name) {
                $here = $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, \strlen($prefix)) : null;
                if ($paths === [] || self::isUnder($here ?? $name, $paths)) {
                    array_push($names, $name, ...($here === null ? [] : [$here]));
                }
            }
        }

        return array_values(array_unique($names));
    }

    /** @param list<string> $paths */
    private static function isUnder(string $name, array $paths): bool
    {
        foreach ($paths as $path) {
            $path = rtrim($path, '/');
            if ($name === $path || str_starts_with($name, $path . '/') || fnmatch($path, $name) || fnmatch($path . '/*', $name)) {
                return true;
            }
        }

        return false;
    }
}
