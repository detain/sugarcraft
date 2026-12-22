<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Whether the words of a command stage start the program their author means,
 * and what to write when they do not.
 *
 * `command:` is a list of words handed to a program as they are. Nothing in it
 * is read by a shell, so a whole line in one word is the name of no program,
 * and a `|`, a `>` or a `~/` is an argument like any other: the first fails,
 * the others run something else than what is written.
 */
final class CommandStart
{
    private const OPERATOR = '/^(?:\|\|?|&&?|;|[012]?>{1,2}(?:&[012]|.+)?|<{1,3}|&>.*)$/';

    /** What only a shell gives a meaning. */
    private const SHELL_ONLY = '/[|&;<>$`"\'\\\\*?()#~]/';

    /** Programs that are given such words on purpose. */
    private const TAKES_OPERATORS = ['find', 'expr', 'test', '[', 'xargs', 'echo', 'printf', 'grep', 'egrep', 'rg', 'awk', 'jq'];

    private const TAKES_DOLLARS = ['echo', 'printf', 'grep', 'egrep', 'rg', 'awk', 'sed', 'perl', 'jq', 'envsubst', 'git'];

    private const SHELL_WORDS = ['cd', 'source', '.', 'export', 'set', 'eval', 'alias', 'ulimit', 'umask', 'if', 'for', 'while'];

    private function __construct() {}

    /**
     * What is wrong with $command and what to write instead, or null.
     *
     * @param array<array-key, mixed> $command the declaration of a command stage or step
     * @param ?string $root null when nothing is known of where it runs: its words alone are judged
     * @param bool $mayBeMade whether an earlier stage could still write a program or a directory
     */
    public static function problem(array $command, ?string $root, bool $mayBeMade): ?string
    {
        $argv = array_values(array_map('strval', is_array($command['command'] ?? null) ? $command['command'] : []));
        $cwd = is_string($command['cwd'] ?? null) ? $command['cwd'] : null;
        $program = $argv[0] ?? '';
        if ($program === '') {
            return null;
        }

        return self::words($argv) ?? ($root === null ? null : self::missing($argv, $cwd, $root, $mayBeMade));
    }

    /**
     * The words of a command written as one line; a line only a shell can read
     * is handed to one.
     *
     * @return list<string>
     */
    public static function argv(string $line): array
    {
        $line = trim($line);
        if (preg_match(self::SHELL_ONLY, (string) preg_replace('/\{\{[^{}]*\}\}/', 'x', $line)) === 1) {
            return ['bash', '-c', $line];
        }

        return preg_split('/\s+(?![^{}]*\}\})/', $line) ?: [$line];
    }

    /** @param list<string> $argv */
    private static function words(array $argv): ?string
    {
        $program = $argv[0];
        $plain = (string) preg_replace('/\{\{[^{}]*\}\}/', 'x', $program);
        if (preg_match('/\s/', $plain) === 1 && !is_file($program)) {
            return '"' . $program . '" is one word, and there is no program of that name. Write command: '
                . self::json(\count($argv) === 1 || preg_match(self::SHELL_ONLY, $plain) !== 1 ? [...self::argv($program), ...\array_slice($argv, 1)] : ['bash', '-c', self::joined($argv)]) . '.';
        }
        if (preg_match('/^[A-Za-z_]\w*=/', $program) === 1) {
            return "\"{$program}\" sets a variable only in a shell; here it is taken for the program. Write command: " . self::json(['env', ...$argv]) . '.';
        }
        $name = basename($program);
        foreach (\array_slice($argv, 1) as $word) {
            $why = match (true) {
                preg_match(self::OPERATOR, $word) === 1 && !\in_array($name, self::TAKES_OPERATORS, true) => 'would be an argument',
                preg_match('#^~(?:/|$)|^\$\(|^\$(?:HOME|PWD)\b#', $word) === 1,
                preg_match('#^\$\{?[A-Z_][A-Z0-9_]*\}?(?:/|$)#', $word) === 1 && !\in_array($name, self::TAKES_DOLLARS, true) => 'would be passed on as it is written',
                default => null,
            };
            if ($why !== null) {
                return "no shell reads this command, so \"{$word}\" {$why}. Write command: " . self::json(['bash', '-c', self::joined($argv)]) . '.';
            }
        }

        return null;
    }

    /** @param list<string> $argv */
    private static function missing(array $argv, ?string $cwd, string $root, bool $mayBeMade): ?string
    {
        $directory = $root;
        if ($cwd !== null) {
            if (str_contains($cwd, '{{')) {
                $directory = null;
            } else {
                $directory = CommandStageRunner::directoryInside($root, $cwd)[0] ?? null;
                if ($directory === null) {
                    return $mayBeMade ? null : "cwd \"{$cwd}\" is no directory inside the project root {$root}, so the command would not start. Correct it, or make the directory in an earlier stage.";
                }
            }
        }
        $program = $argv[0];
        if (str_contains($program, '{{') || ($directory === null && str_contains($program, '/') && !str_starts_with($program, '/')) || CommandStageRunner::startable($program, $directory)) {
            return null;
        }
        if (\in_array($program, self::SHELL_WORDS, true)) {
            return "\"{$program}\" is a word of the shell and no program. " . ($program === 'cd' && isset($argv[1])
                ? "Write cwd: {$argv[1]} beside the command that is to run there."
                : 'Write command: ' . self::json(['bash', '-c', self::joined($argv)]) . '.');
        }
        $path = str_starts_with($program, '/') ? $program : $directory . '/' . $program;
        if (str_contains($program, '/') && is_file($path)) {
            $runner = ['php' => 'php', 'sh' => 'sh', 'bash' => 'bash', 'py' => 'python3', 'js' => 'node', 'rb' => 'ruby', 'pl' => 'perl'][strtolower(pathinfo($program, PATHINFO_EXTENSION))] ?? 'sh';

            return "\"{$program}\" is not executable, so the command would not start. Write command: " . self::json([$runner, ...$argv]) . ', or make the file executable.';
        }

        return $mayBeMade ? null : "there is no program \"{$program}\" " . (str_contains($program, '/') ? "at {$path}" : 'on the PATH')
            . (is_file($directory . '/' . $program) ? "; the project's own file is \"./{$program}\"" : '') . ', so the command would not start. Correct the name, or install it before the run.';
    }

    /**
     * The words as the shell line their author had in mind: operators, `~`,
     * variables and file patterns bare, the rest quoted where it needs it.
     *
     * @param list<string> $argv
     */
    private static function joined(array $argv): string
    {
        if (\count($argv) === 1) {
            return $argv[0];
        }

        return implode(' ', array_map(
            static fn (string $word): string => preg_match(self::OPERATOR, $word) === 1 || preg_match('#^(?:~|\$)[\w/.${}(-]*#', $word) === 1 || preg_match('#^[\w./*?-]*[*?][\w./*?-]*$#D', $word) === 1 || preg_match('/^\{\{[^{}]*\}\}$/', $word) === 1
                ? $word
                : substr(CommandStageRunner::commandLine(['x', $word]), 2),
            $argv,
        ));
    }

    /** @param list<string> $argv */
    private static function json(array $argv): string
    {
        return json_encode($argv, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
    }
}
