<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\HomeDirectory;

/**
 * What a shell line does to the `--config` file ({@see LaunchConfigFile}),
 * beyond whether it says the file's name.
 *
 * SAYING THE NAME IS NO HARM IN A LINE THAT ONLY READS, or adds to git's index
 * ({@see onlyReads()}).
 * In any other line it is taken for a write: what a search or an `echo` prints
 * may be the operand of the next command (`ls | grep config.json | xargs rm`)
 * or a script that is run (`echo "rm config.json" > s; sh s`), and a line that
 * can write is not read closely enough here to know better.
 *
 * A LINE CAN ALSO CHANGE THE FILE WITHOUT SAYING ITS NAME ({@see mayReach()}):
 * `cp other/config.json .` puts another one there, and `sed -i s/a/b/ *.json`
 * says it with a wildcard. What no line shows, such as what an archive holds or
 * what a checkout brings, is not found here; docs/PERMISSIONS.md lists it.
 */
final readonly class LaunchConfigLine
{
    /** Commands that put their sources into a directory. */
    private const COPIES = ['cp', 'mv', 'install', 'ln', 'rsync', 'scp'];

    /** What may stand in front of another command, which is then looked for behind it. */
    private const LEADS = [
        'sudo', 'doas', 'env', 'command', 'builtin', 'exec', 'nohup', 'setsid', 'nice', 'ionice', 'time', 'timeout', 'stdbuf', 'busybox',
        'xargs', 'parallel', 'find', 'fd', 'git', 'if', 'then', 'else', 'elif', 'while', 'until', 'do', '{', '!',
    ];

    /** Commands that find files by a pattern of their own, which is quoted from the shell. */
    private const FINDERS = ['find', 'fd', 'fdfind', 'git', 'rg'];

    /** Options whose value names what is left out, by their whole name: `--ignore-case` takes none. */
    private const LEAVE_OUT = ['exclude', 'exclude-dir', 'ignore', 'ignore-dir', 'ignore-pattern'];

    /** A shell that is started, as a word of a line: what is written or fed there may be what it runs. */
    private const RUNS_A_SHELL = '/(?<![\w.-])(?:sh|bash|dash|zsh|ksh|ash|eval|source)(?![\w.-])/';

    /** What `find` hands to a command it runs for one file. */
    private const A_FILE = './found';

    /** What a wildcard is taken to stand for: more than one, since `uniq IN OUT` writes the second, and an option may take the first. */
    private const FILES = './found ./found2 ./found3';

    /** Lines in lines are read this far. */
    private const DEPTH = 4;

    /**
     * @param list<string> $files the file and the links to it, absolute
     * @param list<string> $names the last name of each
     */
    private function __construct(private array $files, private array $names, private string $root) {}

    public static function of(LaunchConfigFile $config, string $projectRoot): self
    {
        $files = [];
        foreach ($config->paths as $path) {
            $files[] = $path;
            $files[] = PolicyAskScope::canonical($path, $projectRoot, false) ?? $path;
        }
        $files = array_values(array_unique($files));

        return new self($files, array_values(array_unique(array_map(basename(...), $files))), rtrim($projectRoot, '/'));
    }

    /**
     * Whether $command leaves the file as it is: it writes nothing at all, by
     * the list `plan` mode goes by, or only into git's index (`git add`). The
     * list does not take what a wildcard may turn into an option, nor what
     * `find` runs; here both are looked at once more ({@see spelledOut()}).
     */
    public function onlyReads(string $command): bool
    {
        if (ReadOnlyCommands::planAllows($command)) {
            return true;
        }
        $spelled = $this->spelledOut($command);

        return $spelled !== null && ($spelled === '' || ReadOnlyCommands::planAllows($spelled));
    }

    /**
     * $command for that list: without a `git add`, files in the place of each
     * wildcard, and what `find -exec` runs as a command of its own. A
     * substitution that only reads becomes a `*`: what it prints may be an
     * option, and the list takes a `*` only where no option could write. Null
     * when it cannot be told.
     */
    private function spelledOut(string $command): ?string
    {
        $line = ShellWords::parse($command);
        if (!$line->complete || $line->parameterExpansions !== []
            || array_filter($line->redirections, static fn (array $to): bool => ShellWords::linesIn((string) ($to['target'] ?? '')) !== []) !== []
            || array_filter($line->redirections, static fn (array $to): bool => !ShellWords::isInertRedirection($to)) !== []) {
            return null;
        }
        $commands = [];
        foreach ($line->commands as $i => $words) {
            $flags = $line->expandable[$i] ?? [];
            // A `!`, or an `if`, runs what stands behind it.
            while (\in_array($words[0] ?? '', ['!', 'if', 'then', 'elif', 'else', 'fi', 'while', 'until', 'do', 'done'], true)) {
                array_shift($words);
                array_shift($flags);
                if ($words === []) {
                    continue 2;
                }
            }
            if ($words === [] || \in_array($words[0], ['cd', 'pushd'], true)) {
                return null; // a wildcard behind it may stand for a file that is named like an option
            }
            if (\array_slice($words, 0, 2) === ['git', 'add']) {
                continue;
            }
            $said = [];
            foreach ($words as $k => $word) {
                $inner = ($flags[$k] ?? false) ? ShellWords::linesIn($word) : [];
                if ($inner !== []) {
                    if (array_filter($inner, fn (string $run): bool => !$this->onlyReads($run)) !== []) {
                        return null;
                    }
                    $said[] = '*';
                } elseif (($flags[$k] ?? false) && $word !== '{}') {
                    if (preg_match('#^[\w./*?\[][\w./*?\[\]-]*$#', $word) !== 1) {
                        return null;
                    }
                    $said[] = strpbrk($word, '*?[') === false ? $word : self::FILES;
                } else {
                    $said[] = escapeshellarg($word);
                }
            }
            if ($words[0] !== 'find') {
                $commands[] = implode(' ', $said);
                continue;
            }
            $find = [];
            for ($k = 0, $n = \count($words); $k < $n; $k++) {
                if ($words[$k] !== '-exec' && $words[$k] !== '-execdir') {
                    $find[] = $said[$k];
                    continue;
                }
                $run = [];
                while (++$k < $n && $words[$k] !== ';' && !($words[$k] === '+' && $words[$k - 1] === '{}')) {
                    $run[] = $words[$k] === '{}' && ($words[$k + 1] ?? '') === '+' ? self::FILES : (str_contains($words[$k], '{}') ? escapeshellarg(str_replace('{}', self::A_FILE, $words[$k])) : $said[$k]);
                }
                if ($k >= $n || $run === []) {
                    return null;
                }
                $commands[] = implode(' ', $run);
            }
            $commands[] = implode(' ', $find);
        }
        // `*.json` can also stand for an option, when a file is named like one.
        if (preg_match('/[*?\[]/', $command) === 1) {
            foreach (@scandir($this->root) ?: ['-'] as $file) {
                if ($file[0] === '-') {
                    return null;
                }
            }
        }

        return implode('; ', $commands);
    }

    /**
     * Whether $command, which does not say the name, may still change this
     * file. It copies, moves or links into a directory the file lies in, and a
     * source has the name in question, or it cannot be told what it is called.
     * Or it does not only read, and a wildcard in it stands for the name, also
     * the one it writes its output to (`> conf*.json`).
     */
    public function mayReach(string $command): bool
    {
        return !$this->onlyReads($command)
            && $this->lineReaches($command, [$this->root], false, self::DEPTH, preg_match(self::RUNS_A_SHELL, $command) === 1);
    }

    /**
     * @param list<string> $places where the line may start
     * @param bool $anywhere whether it may start in any other directory too
     * @param bool $runs whether a text in the line may be run, and is not only one
     */
    private function lineReaches(string $command, array $places, bool $anywhere, int $depth, bool $runs): bool
    {
        // A shell reads its lines from a here-document as well.
        foreach ($depth > 0 && $runs ? self::fedTexts($command) : [] as $text) {
            if ($this->lineReaches($text, $places, $anywhere, $depth - 1, true)) {
                return true;
            }
        }
        $line = ShellWords::parse($command);
        foreach ($line->commands as $i => $words) {
            $flags = $line->expandable[$i] ?? [];
            $head = $this->commandAt($words);
            $name = basename($words[$head] ?? '');
            // `sh -c '…'`, and a script that is written and run in one line.
            foreach ($depth > 0 ? $words : [] as $word) {
                if ($word !== $command && preg_match('/\s/', trim($word)) === 1 && $this->lineReaches($word, $places, $anywhere, $depth - 1, $runs)) {
                    return true;
                }
            }
            if ($this->wildcardStandsForIt($words, $flags, $places, $anywhere, $runs || $depth === self::DEPTH)) {
                return true;
            }
            if ($name === 'cd' || $name === 'pushd') {
                $to = $words[$head + 1] ?? '~';
                $to = $this->expanded($to);
                if (self::isUnknown($to, $flags[$head + 1] ?? false) || $to[0] === '-') {
                    $anywhere = true;
                    continue;
                }
                // It may not have happened, so what was true before may be still.
                foreach ($places as $place) {
                    $places[] = self::lexical($to[0] === '/' ? $to : $place . '/' . $to);
                }
                $places = array_slice(array_values(array_unique($places)), 0, 64);
            } elseif (\in_array($name, self::COPIES, true)) {
                $elsewhere = $anywhere || preg_grep('/^(?:-\w*C|--chdir)/', array_slice($words, 0, $head)) !== [];
                $fed = array_intersect(['xargs', 'parallel'], array_slice($words, 0, $head)) !== [];
                if ($this->copies($name, array_slice($words, $head + 1), array_slice($flags, $head + 1), $places, $elsewhere, $fed)) {
                    return true;
                }
            }
        }

        // bash puts the name in where one file alone matches.
        foreach ($runs || $depth === self::DEPTH ? $line->redirections : [] as $to) {
            $target = (string) ($to['target'] ?? '');
            if (!str_starts_with($to['op'], '<<') && !ShellWords::isInertRedirection($to) && preg_match('/[*?\[{]/', $target) === 1) {
                foreach (self::alternatives($this->expanded($target)) as $pattern) {
                    if ($this->isMatched($pattern, $places, $anywhere)) {
                        return true;
                    }
                }
            }
        }

        // What a substitution runs, in a here-document too, is a line like this one.
        $texts = [...self::fedTexts($command, expanded: true), ...array_map(static fn (array $to): string => (string) ($to['target'] ?? ''), $line->redirections)];
        foreach ($line->commands as $i => $words) {
            array_push($texts, ...array_filter($words, static fn (int $k): bool => $line->expandable[$i][$k] ?? false, ARRAY_FILTER_USE_KEY));
        }
        foreach (array_merge(...array_map(ShellWords::linesIn(...), $texts)) as $run) {
            if ($depth === 0 ? preg_match('/[*?\[{]/', $run) === 1 : $this->lineReaches($run, $places, $anywhere, $depth - 1, $runs || $depth === self::DEPTH)) {
                return true;
            }
        }

        // What is in a text for a shell to read or behind an open quote is not
        // read above.
        return ($line->substitutions !== [] || !$line->complete || str_contains($command, '<<'))
            && $this->saysName($command)
            && preg_match('/(?<![\w.-])(?:' . implode('|', self::COPIES) . ')\s/', $command) === 1;
    }

    /**
     * What $command feeds as a text of its own: here-documents and
     * here-strings, or only the here-documents in which bash runs what is $expanded.
     *
     * @return list<string>
     */
    private static function fedTexts(string $command, bool $expanded = false): array
    {
        preg_match_all('/(?<!<)<<-?[ \t]*([\'"\\\\]?)(\w+)\1[^\n]*\n(.*?)(?:\n[ \t]*\2[ \t]*(?=\n|$)|\z)/s', $command, $documents);
        if ($expanded) {
            return array_values(array_filter($documents[3], static fn (int $i): bool => $documents[1][$i] === '', ARRAY_FILTER_USE_KEY));
        }
        preg_match_all('/<<<[ \t]*(?:\'([^\']*)\'|"([^"]*)")/', $command, $strings, PREG_SET_ORDER);

        return [...$documents[3], ...array_map(static fn (array $string): string => $string[2] ?? $string[1], $strings)];
    }

    /**
     * Whether a wildcard among $words matches the file: one the shell puts the
     * names in for, or one a command that finds files is given.
     *
     * @param list<string> $words
     * @param list<bool> $flags for each of them, whether bash may still rewrite it
     * @param list<string> $places where the command may run
     * @param bool $anywhere whether it may run in any other directory too
     * @param bool $sure whether this is a command, and not only a text that may be one
     */
    private function wildcardStandsForIt(array $words, array $flags, array $places, bool $anywhere, bool $sure): bool
    {
        $finds = array_intersect(array_map(basename(...), $words), self::FINDERS) !== [];
        // Git can also list just what it was told to leave out (`ls-files -i`).
        $git = \in_array('git', array_map(basename(...), $words), true);
        $starts = self::findStarts($words);
        foreach ($words as $k => $word) {
            $before = $words[$k - 1] ?? '';
            $quoted = !($flags[$k] ?? false);
            if (preg_match('/^--([\w-]+)=(.+)$/s', $word, $option) === 1) {
                // `--include='*.json'`, and not `--exclude`.
                if (!$git && \in_array($option[1], self::LEAVE_OUT, true)) {
                    continue;
                }
                $word = $option[2];
                $quoted = true;
            } elseif ($quoted && !$finds) {
                continue;
            }
            // An unquoted one may be more names than the option takes, and `--ignore` alone may be short for another.
            if (preg_match('/[*?\[{]/', str_replace('{}', '', $word)) !== 1
                || ($quoted && !$git && \in_array($before, ['--exclude', '--exclude-dir'], true)) || $this->isLeftOut($words, $k)) {
                continue;
            }
            $word = str_replace('{}', '*', $word); // whatever is put in there
            foreach (self::alternatives($this->expanded($word)) as $pattern) {
                // A bare `*` in a text is most often no wildcard.
                if (!$sure && preg_match('/[A-Za-z0-9]/', basename($pattern)) !== 1) {
                    continue;
                }
                if ($quoted ? $this->isFound($pattern, $starts, $places, $anywhere) : $this->isMatched($pattern, $places, $anywhere)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether word $k is the pattern of a test that `find` negates: `! -name
     * '*.json'`. The `!` of the shell, in front of a command, says nothing
     * about its files. Neither does one behind which `find` still comes to
     * what it leaves out: a second `!`, a bracket, or another way with `-o`.
     *
     * @param list<string> $words
     */
    private function isLeftOut(array $words, int $k): bool
    {
        if (!\in_array($words[$k - 2] ?? '', ['!', '-not'], true) || preg_match('/^-(?:i?name|i?path|i?wholename|i?regex|i?lname)$/', $words[$k - 1]) !== 1) {
            return false;
        }
        $find = 0;
        while (preg_match('/^(?:-|\w+\+?=)/', $words[$find] ?? '') === 1 || (\in_array($words[$find] ?? '', self::LEADS, true) && $words[$find] !== 'find')) {
            $find++;
        }

        return basename($words[$find] ?? '') === 'find' && $find < $k - 2
            && preg_grep('/^-(?:exec|ok)/', array_slice($words, $find, $k - $find)) === []
            && !\in_array($words[$k - 3] ?? '', ['!', '-not'], true)
            && array_intersect(['(', '-o', '-or', ','], $words) === [];
    }

    /** @param list<string> $places */
    private function isMatched(string $pattern, array $places, bool $anywhere): bool
    {
        $last = basename($pattern);
        // In a directory nobody knows, everything that ends in `/*` would match.
        if (($anywhere || str_contains(\dirname($pattern), '$')) && preg_match('/[A-Za-z0-9]/', $last) === 1
            && array_filter($this->names, static fn (string $name): bool => fnmatch($last, $name, FNM_PERIOD)) !== []) {
            return true;
        }
        if (str_contains($pattern, '**/') && $this->isMatched(str_replace('**/', '', $pattern), $places, false)) {
            return true; // no directory between is one of what it stands for
        }
        $flags = str_contains($pattern, '**') ? 0 : FNM_PATHNAME | FNM_PERIOD;
        foreach ($places as $place) {
            $path = self::lexical(($pattern[0] ?? '') === '/' ? $pattern : $place . '/' . $pattern);
            foreach ($this->files as $file) {
                // `rm -r con*` takes what is below along.
                for ($at = $file; \strlen($at) > 1; $at = \dirname($at)) {
                    if (fnmatch($path, $at, $flags)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Whether a command that looks through $starts by $pattern finds the file.
     *
     * @param list<string> $starts
     * @param list<string> $places
     */
    private function isFound(string $pattern, array $starts, array $places, bool $anywhere): bool
    {
        foreach ($this->files as $file) {
            foreach ($starts as $start) {
                $start = $this->expanded($start);
                $unknown = $anywhere || self::isUnknown($start, true);
                foreach ($places as $place) {
                    $directory = self::lexical(str_starts_with($start, '/') ? $start : $place . '/' . $start);
                    $real = rtrim(PolicyAskScope::canonical($directory, $this->root, false) ?? $directory, '/');
                    if (($unknown || str_starts_with($file, $real . '/'))
                        && (array_filter([basename($file), './' . substr($file, \strlen($real) + 1), substr($file, \strlen($real) + 1)], static fn (string $name): bool => fnmatch($pattern, $name, FNM_CASEFOLD)) !== [])) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * The directories `find` looks through; the one it runs in for any other command.
     *
     * @param list<string> $words
     *
     * @return non-empty-list<string>
     */
    private static function findStarts(array $words): array
    {
        $starts = [];
        $at = array_search('find', array_map(basename(...), $words), true);
        foreach ($at === false ? [] : array_slice($words, $at + 1) as $word) {
            if ($word === '' || preg_match('/^(?:-(?![HLP]$)|[(!])/', $word) === 1) {
                break;
            }
            if ($word[0] !== '-') {
                $starts[] = $word;
            }
        }

        return $starts === [] ? ['.'] : $starts;
    }

    /**
     * What the braces in $pattern stand for: `{a,b}.json` is `a.json` and `b.json`.
     *
     * @return list<string>
     */
    private static function alternatives(string $pattern): array
    {
        $patterns = [$pattern];
        for ($i = 0; $i < 6 && \count($patterns) < 64; $i++) {
            $next = [];
            foreach ($patterns as $one) {
                if (preg_match('/^(.*?)\{([^{}]*,[^{}]*)\}(.*)$/s', $one, $m) !== 1) {
                    $next[] = $one;
                    continue;
                }
                foreach (explode(',', $m[2]) as $part) {
                    $next[] = $m[1] . $part . $m[3];
                }
            }
            if ($next === $patterns) {
                break;
            }
            $patterns = $next;
        }

        return $patterns;
    }

    /**
     * Where the command proper of $words is: behind assignments, and behind
     * what runs another command, where one of ours stands there.
     *
     * @param list<string> $words
     */
    private function commandAt(array $words): int
    {
        $at = 0;
        while (isset($words[$at]) && preg_match('/^\w+\+?=/', $words[$at]) === 1) {
            $at++;
        }
        if (!\in_array(basename($words[$at] ?? ''), self::LEADS, true)) {
            return $at;
        }
        foreach (array_slice($words, $at + 1, null, true) as $k => $word) {
            if (\in_array(basename($word), [...self::COPIES, 'cd', 'pushd'], true)) {
                return $k;
            }
        }

        return $at;
    }

    /**
     * @param list<string> $words the arguments of $command
     * @param list<bool> $flags for each of them, whether bash may still rewrite it
     * @param list<string> $places where the command may run
     * @param bool $anywhere whether it may run in any other directory too
     * @param bool $fed whether more arguments come from its input
     */
    private function copies(string $command, array $words, array $flags, array $places, bool $anywhere, bool $fed): bool
    {
        $sources = [];
        $target = null;
        $contents = false;
        $options = true;
        for ($k = 0; $k < \count($words); $k++) {
            $word = $words[$k];
            $flag = $flags[$k] ?? false;
            if ($word === ';' || $word === '+') {
                break; // the end of `find -exec`
            }
            if ($options && $word === '--') {
                $options = false;
            } elseif ($options && preg_match('/^--t[a-z-]*(?:=(.*))?$/s', $word, $m) === 1 && $command !== 'rsync') {
                $target = isset($m[1]) ? [$m[1], $flag] : [$words[++$k] ?? '', $flags[$k] ?? false];
            } elseif ($options && !\in_array($command, ['rsync', 'scp'], true) && preg_match('/^-[a-su-zA-RT-Z]*t(.*)$/s', $word, $m) === 1) {
                $target = $m[1] !== '' ? [$m[1], $flag] : [$words[++$k] ?? '', $flags[$k] ?? false];
            } elseif ($options && $word !== '-' && str_starts_with($word, '-')) {
                // `-T`: the target is a name, so a directory gets what is in the source.
                $contents = $contents || preg_match('/^(?:-\w*T|--no-t)/', $word) === 1;
            } else {
                $sources[] = [$word, $flag];
            }
        }
        if ($fed) {
            $sources[] = ['{}', true];
        }
        if ($target === null) {
            $target = \count($sources) > 1 ? ($fed ? $sources[\count($sources) - 2] : end($sources)) : ($command === 'ln' ? ['.', false] : null);
            if ($target === null) {
                return false;
            }
        }

        [$directory, $rewritten] = $target;
        $directory = $this->expanded($directory);
        if ($anywhere || self::isUnknown($directory, $rewritten)) {
            // It may lead there: too common a line to refuse for that alone.
            return array_filter($sources, fn (array $source): bool => $this->saysName($source[0]) && $source !== $target) !== [];
        }
        foreach ($places as $place) {
            $path = $directory[0] === '/' ? $directory : $place . '/' . $directory;
            $real = PolicyAskScope::canonical($path, $this->root, false) ?? self::lexical($path);
            foreach ($this->files as $file) {
                if (!str_starts_with($file, rtrim($real, '/') . '/')) {
                    continue;
                }
                // What a source must be called to land on the file, or on a directory above it.
                $wanted = explode('/', ltrim(substr($file, \strlen(rtrim($real, '/'))), '/'))[0];
                foreach ($sources as $source) {
                    if ($source === $target) {
                        continue;
                    }
                    $path = $this->expanded($source[0]);
                    $last = basename(preg_replace('/^[^\/]*:/', '', $path) ?? $path);
                    if ($contents || self::isUnknown($path, $source[1]) || $last === $wanted || \in_array($last, ['.', '..', ''], true)
                        || ($command === 'rsync' && str_ends_with($path, '/'))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** $word with the two directories the shell knows put in, where they stand at its start. */
    private function expanded(string $word): string
    {
        $home = HomeDirectory::resolved();
        if ($home !== null) {
            $word = preg_replace_callback('#^(?:~|\$HOME|\$\{HOME\})(?=/|$)#', static fn (): string => rtrim($home, '/'), $word) ?? $word;
        }

        return preg_replace('#^\$(?:PWD|\{PWD\})(?=/|$)#', '.', $word) ?? $word;
    }

    /** Whether $word is not yet what the command will get. */
    private static function isUnknown(string $word, bool $rewritten): bool
    {
        return $word === '' || str_contains($word, '{}') || str_starts_with($word, '~')
            || ($rewritten && preg_match('/[$`*?\[{]/', $word) === 1);
    }

    private function saysName(string $text): bool
    {
        foreach ($this->names as $name) {
            if (preg_match('/(?<![\w.-])' . preg_quote($name, '/') . '(?![\w.-])/', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** $path, which is absolute, without its `.` and `..`. */
    private static function lexical(string $path): string
    {
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '' && $segment !== '.') {
                $kept[] = $segment;
            }
        }

        return '/' . implode('/', $kept);
    }
}
