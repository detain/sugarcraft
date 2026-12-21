<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests\Support;

/**
 * Shared shell-execution helper for the generated completion scripts
 * (finding sugar-cli-003).
 *
 * WHY: CompletionTest pins the scripts as TEXT, so a wrong state id, a
 * broken `pending` reset or a mis-assembled `args` gate in the generator
 * re-baselines silently on any golden re-mint. This harness EXECUTES the
 * scripts instead: the shell's own parser for syntax (`<shell> -n`), and a
 * real bash child that sets COMP_WORDS/COMP_CWORD and calls the completion
 * function for behaviour (the COMPREPLY walk).
 *
 * Child discipline is BoundedChild's, the same one tests/ExamplesTest.php
 * uses: every child is wall-clock-bounded (timeout(1) where coreutils
 * ships it, TERM->KILL ladder where it does not) and every pipe is drained
 * to EOF before proc_close, so no wedged shell hangs the runner and no
 * undrained stderr deadlocks it.
 *
 * Original work: no charmbracelet upstream executes generated completions.
 */
final class CompletionShellHarness
{
    /** Wall-clock budget per child; sourcing a few dozen lines returns in milliseconds. */
    private const WALL_CLOCK_BUDGET_SECONDS = 20;

    private function __construct() {}

    /**
     * Is $binary present and executable on PATH?
     *
     * The `which`-style presence gate the finding asks for, probed the same
     * way BoundedChild::hasTimeout does — walking the PATH directories with
     * is_executable rather than spawning a `which` child.
     */
    public static function hasBinary(string $binary): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) (getenv('PATH') ?: '')) as $dir) {
            if ($dir !== '' && is_executable($dir . \DIRECTORY_SEPARATOR . $binary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Run `$shell -n $script` — a parse-only syntax check, nothing executes.
     *
     * @return array{exit: int, stderr: string} the parser verdict
     */
    public static function syntaxCheck(string $shell, string $script): array
    {
        return self::withTempScript($script, static function (string $path) use ($shell): array {
            $result = BoundedChild::run(
                [$shell, '-n', $path],
                self::pipes(),
                self::WALL_CLOCK_BUDGET_SECONDS,
            );

            return ['exit' => $result['exit'], 'stderr' => $result['streams'][2] ?? ''];
        });
    }

    /**
     * Drive one completion walk in a bash child: source $script, set
     * COMP_WORDS/$words and COMP_CWORD/$cword, call $fn, report COMPREPLY.
     *
     * The cursor word itself must be the element at $words[$cword] (bash
     * completion convention: COMP_WORDS includes the partial word under the
     * cursor), so a walk like `candy-code run <TAB>` passes
     * ['candy-code', 'run', ''] with $cword 2.
     *
     * @param list<string> $words
     * @return array{exit: int, reply: list<string>, stderr: string}
     */
    public static function bashWalk(string $script, string $fn, array $words, int $cword): array
    {
        $quoted = array_map(escapeshellarg(...), $words);
        $driver = implode("\n", [
            'source ' . escapeshellarg('SCRIPT_PLACEHOLDER'),
            'COMP_WORDS=(' . implode(' ', $quoted) . ')',
            'COMP_CWORD=' . $cword,
            $fn,
            'printf \'N=%d\n\' "${#COMPREPLY[@]}"',
            'for __w in "${COMPREPLY[@]}"; do printf \'W=%s\n\' "$__w"; done',
            '',
        ]);

        return self::withTempScript($script, static function (string $path) use ($driver): array {
            $result = BoundedChild::run(
                ['bash', '--noprofile', '--norc', '-c', str_replace('SCRIPT_PLACEHOLDER', $path, $driver)],
                self::pipes(),
                self::WALL_CLOCK_BUDGET_SECONDS,
            );

            $reply = [];
            foreach (explode("\n", rtrim($result['streams'][1] ?? '', "\n")) as $line) {
                if (str_starts_with($line, 'W=')) {
                    $reply[] = substr($line, 2);
                }
            }

            return ['exit' => $result['exit'], 'reply' => $reply, 'stderr' => $result['streams'][2] ?? ''];
        });
    }

    /**
     * @param callable(string): array{exit: int, stderr: string}|callable(string): array{exit: int, reply: list<string>, stderr: string} $run
     * @return array{exit: int, reply?: list<string>, stderr: string}
     */
    private static function withTempScript(string $script, callable $run): array
    {
        $path = tempnam(sys_get_temp_dir(), 'scli-completion-');
        if ($path === false) {
            throw new \RuntimeException('could not create a temp file for the completion script');
        }
        file_put_contents($path, $script);

        try {
            return $run($path);
        } finally {
            @unlink($path);
        }
    }

    /** @return array<int, array{string, string, string}> */
    private static function pipes(): array
    {
        return [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
    }
}
