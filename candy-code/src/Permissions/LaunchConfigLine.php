<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

/**
 * Whether a shell line that says the name of the `--config` file means that
 * file ({@see LaunchConfigFile}).
 *
 * The name of a file in the project is often an ordinary one: `config.json`.
 * `cd other && cat config.json` reads another file of that name, and `echo
 * changed config.json` touches none. {@see leavesAlone()} knows such a line,
 * and only one it can read to the end: every word is literal, the directory of
 * every command is certain, and no word leads to the file or to a directory it
 * lies in. Any other line that names the file is taken to mean it.
 */
final readonly class LaunchConfigLine
{
    /** Commands that change what the rest of the line does, or run words as a line of their own. */
    private const OPAQUE = [
        'pushd', 'popd', 'eval', 'source', '.', 'exec', 'builtin', 'command', 'alias', 'unalias', 'enable', 'trap', 'function',
        'shopt', 'set', 'export', 'declare', 'typeset', 'if', 'then', 'else', 'elif', 'fi', 'for', 'while', 'until', 'do', 'done',
        'case', 'esac', 'select', 'coproc', 'time', '{', '}', '!', '[[', '((',
    ];

    private const PRINTS = ['echo', 'printf'];

    /** Their first operand is what they look for, and they write no file. */
    private const SEARCHES = ['grep', 'egrep', 'fgrep', 'rg'];

    /** @param list<string> $files the file and the links to it, absolute */
    private function __construct(private array $files, private string $root) {}

    public static function of(LaunchConfigFile $config, string $projectRoot): self
    {
        $files = [];
        foreach ($config->paths as $path) {
            $files[] = $path;
            $files[] = PolicyAskScope::canonical($path, $projectRoot, false) ?? $path;
        }

        return new self(array_values(array_unique($files)), rtrim($projectRoot, '/'));
    }

    /** Whether $command certainly does not touch the file, whatever names it says. */
    public function leavesAlone(string $command): bool
    {
        $line = ShellWords::parse($command);
        if (!$line->complete || $line->substitutions !== [] || $line->parameterExpansions !== []
            || array_diff($line->operators, ['&&', '||', '|', ';', "\n"]) !== []
            || getenv('CDPATH') !== false || str_contains($command, 'CDPATH')) {
            return false;
        }

        // Where the command runs for certain: the directory the last `cd` of
        // this chain of `&&` went to. After it, any directory seen so far.
        $here = $this->root;
        $seen = [$this->root];
        $before = null;
        foreach ($line->commands as $i => $words) {
            $after = $line->terminators[$i] ?? null;
            $head = $words[0] ?? '';
            if (\in_array(true, $line->expandable[$i] ?? [], true) || \in_array($head, self::OPAQUE, true)
                || preg_match('/^\w+(?:\[.*\])?\+?=/', $head) === 1) {
                return false;
            }
            $places = $here === null ? $seen : [$here];
            foreach ($line->redirections as $redirection) {
                if ($redirection['command'] === $i
                    && (str_starts_with($redirection['op'], '<<') || $this->reaches((string) $redirection['target'], $places))) {
                    return false;
                }
            }
            foreach ($this->pathWords($words, $after) as $word) {
                if ($this->reaches($word, $places, !\in_array($head, self::SEARCHES, true))) {
                    return false;
                }
            }

            if ($head === 'cd') {
                $to = $words[1] ?? '';
                if (\count($words) !== 2 || preg_match('#^[\w./][\w./-]*$#', $to) !== 1) {
                    return false;
                }
                // As the shell goes there: `..` leaves a link by the way it came.
                $moved = array_map(static fn (string $place): string => self::lexical($to[0] === '/' ? $to : $place . '/' . $to), $places);
                $seen = array_values(array_unique([...$seen, ...$moved]));
                // In a pipe it moves only itself, and after `||` it may not run.
                $here = \count($moved) === 1 && $after === '&&' && !\in_array($before, ['|', '||'], true) ? $moved[0] : null;
            } elseif (!\in_array($after, ['&&', '|', null], true) && \count($seen) > 1) {
                $here = null;
            }
            $before = $after;
        }

        return true;
    }

    /**
     * The words of a command that may be a path for it: not what it prints
     * (unless another command reads that), what it looks for, or a message.
     *
     * @param list<string> $words
     * @return list<string>
     */
    private function pathWords(array $words, ?string $after): array
    {
        $head = array_shift($words) ?? '';
        if ($head === 'cd') {
            return [];
        }
        if (\in_array($head, self::PRINTS, true) && $after !== '|') {
            return [];
        }
        if (\in_array($head, self::SEARCHES, true)) {
            foreach ($words as $i => $word) {
                if (preg_match('/^(?:-\w*[ef]|--(?:regexp|file|pre)\b)/', $word) === 1) {
                    break;
                }
                if (!str_starts_with($word, '-')) {
                    unset($words[$i]);
                    break;
                }
            }
        }
        if ($head === 'git' && ($words[0] ?? '') === 'commit') {
            foreach ($words as $i => $word) {
                if (\in_array($word, ['-m', '-am', '--message'], true)) {
                    unset($words[$i + 1]);
                } elseif (str_starts_with($word, '--message=')) {
                    unset($words[$i]);
                }
            }
        }

        return [$head, ...array_values($words)];
    }

    /**
     * Whether $word, said in one of $places, may lead to the file: it is the
     * file, a directory it lies in ($directories), or no plain path and says
     * the file's name.
     *
     * @param list<string> $places
     */
    private function reaches(string $word, array $places, bool $directories = true): bool
    {
        if (str_contains($word, '~')) {
            return true;
        }
        $plain = preg_match('#^[\w./][\w./-]*$#', $word) === 1;
        $forms = [$word];
        if (str_contains($word, '=')) {
            $forms[] = substr($word, (int) strpos($word, '=') + 1);
        }
        for ($k = 2; $word !== '' && $word[0] === '-' && $k <= min(4, \strlen($word) - 1); $k++) {
            $forms[] = substr($word, $k);
        }
        foreach ($this->files as $file) {
            if (!$plain && str_contains($word, basename($file))) {
                return true;
            }
            foreach ($forms as $form) {
                foreach ($form === '' ? [] : $places as $place) {
                    $path = $form[0] === '/' ? $form : $place . '/' . $form;
                    $real = PolicyAskScope::canonical($path, $this->root, false);
                    if ($real === null || $real === $file || ($directories && str_starts_with($file, rtrim($real, '/') . '/'))) {
                        return true;
                    }
                }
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
