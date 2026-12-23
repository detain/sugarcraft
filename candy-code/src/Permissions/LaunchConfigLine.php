<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\HomeDirectory;

/**
 * What a shell line does to the `--config` file ({@see LaunchConfigFile}),
 * beyond whether it says the file's name.
 *
 * SAYING THE NAME IS NO HARM IN A LINE THAT ONLY READS ({@see onlyReads()}).
 * In any other line it is taken for a write: what a search or an `echo` prints
 * may be the operand of the next command (`ls | grep config.json | xargs rm`)
 * or a script that is run (`echo "rm config.json" > s; sh s`), and a line that
 * can write is not read closely enough here to know better.
 *
 * A LINE CAN ALSO REPLACE THE FILE WITHOUT NAMING IT ({@see mayCopyOver()}):
 * `cp other/config.json .`.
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

    /** Whether $command writes nothing at all, by the list `plan` mode goes by. */
    public static function onlyReads(string $command): bool
    {
        return ReadOnlyCommands::planAllows($command);
    }

    /**
     * Whether $command may put a file in the place of this one: it copies,
     * moves or links into a directory the file lies in, and a source has the
     * name in question, or it cannot be told what it is called.
     */
    public function mayCopyOver(string $command): bool
    {
        return $this->lineCopiesOver($command, [$this->root], false, self::DEPTH);
    }

    /**
     * @param list<string> $places where the line may start
     * @param bool $anywhere whether it may start in any other directory too
     */
    private function lineCopiesOver(string $command, array $places, bool $anywhere, int $depth): bool
    {
        $line = ShellWords::parse($command);
        foreach ($line->commands as $i => $words) {
            $flags = $line->expandable[$i] ?? [];
            $head = $this->commandAt($words);
            $name = basename($words[$head] ?? '');
            // `sh -c '…'`, and a script that is written and run in one line.
            foreach ($depth > 0 ? $words : [] as $word) {
                if (preg_match('/\s/', trim($word)) === 1 && $this->lineCopiesOver($word, $places, $anywhere, $depth - 1)) {
                    return true;
                }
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

        // What is run inside a substitution, in a text for a shell to read or
        // behind an open quote is not read above.
        return ($line->substitutions !== [] || !$line->complete || str_contains($command, '<<'))
            && $this->saysName($command)
            && preg_match('/(?<![\w.-])(?:' . implode('|', self::COPIES) . ')\s/', $command) === 1;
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
