<?php

declare(strict_types=1);

namespace SugarCraft\Code\Lint;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\Support\ShellInvocation;
use SugarCraft\Code\Support\ToolOutputSpill;
use SugarCraft\Code\Tools\Concerns\CapturesProcessOutput;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\Code\Tools\Sandbox\SandboxScope;

/**
 * Lints one file with the command configured for its extension (step 3.E).
 *
 * THE MAP. `php` is linted by `php -l` out of the box — the one linter every
 * install of this package is guaranteed to have, since it is the interpreter
 * running it. The user-tier `lintCommands` setting ({@see SETTINGS_KEY}) adds
 * or replaces entries, keyed by file extension:
 *
 *     {"lintCommands": {"php": "vendor/bin/phpstan analyse --no-progress --error-format=raw", "py": "flake8 --select=E9,F63,F7,F82", "js": false}}
 *
 * A command gets the file as its last argument, or wherever it writes
 * `{file}` ({@see FILE_PLACEHOLDER}); the path is shell-quoted either way —
 * so the placeholder must NOT be quoted. A `"{file}"` or `'{file}'` would
 * drop the real path inside the writer's own quotes, where double quotes
 * re-expand `$(…)` in a file name; {@see unquotePlaceholder()} collapses the
 * wrapped forms back to the bare placeholder and lets the single quoting
 * PosixShellQuote already applied stand alone.
 * `false`, `null` or `""` switches an extension off, the default `php` one
 * included. Anything unusable — a list, a non-string command — is ignored
 * rather than refused, the {@see \SugarCraft\Code\Config\StatusLineCommand}
 * precedent for a tolerant settings read: a lint map typed wrongly costs the
 * lint and nothing else.
 *
 * USER TIER ONLY, because it is command execution: a project file naming a
 * lint command would run arbitrary shell on the first edit after a clone,
 * with no tool call and no gate in the path — the argument
 * {@see \SugarCraft\Code\Config\LayeredSettings::PROJECT_TIER_KEYS} makes
 * for `statusLine`.
 *
 * WHY IT RIDES {@see CapturesProcessOutput} INSTEAD OF SPAWNING ITS OWN
 * CHILD — {@see \SugarCraft\Code\Workspace\GitRunner}'s reason: that trait is
 * the package's one bounded spawn path (`setsid -w` detach, non-interactive
 * and credential-scrubbed environment, both pipes drained, a wall-clock
 * deadline ending in the 15→9 ladder), so every lint child is already
 * accounted for by `DescriptorInheritanceGuardTest` and
 * `tools/check-child-lifetimes.php` without a row of its own.
 *
 * Immutable: every `with*()` returns a copy.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final class LintRunner
{
    use CapturesProcessOutput;

    /** The settings key the extension → command map is read from. */
    public const SETTINGS_KEY = 'lintCommands';

    /** Where a command wants the file path, when not as its last argument. */
    public const FILE_PLACEHOLDER = '{file}';

    /**
     * One lint's wall clock when nobody says otherwise. Generous, because a
     * whole-project analyser on one file is still a whole-project analyser;
     * `php -l` takes milliseconds.
     */
    public const DEFAULT_TIMEOUT_SECONDS = 30.0;

    /** Bytes of each stream kept from one lint run. */
    public const MAX_CAPTURE_BYTES = 65536;

    /** Files larger than this are linted but not quoted in the excerpt. */
    public const MAX_SOURCE_BYTES = 2 * 1024 * 1024;

    /**
     * @param array<string, string> $commands extension (lower case, no dot) => command
     * @param null|SandboxBackend $sandbox the jail a `lint` scope was paired
     *        into by {@see withSandbox()}, or null — every run of a null-
     *        sandboxed row is the exact command line this class has always
     *        built.
     */
    private function __construct(
        private readonly array $commands,
        private readonly float $timeoutSeconds,
        private readonly ?SandboxBackend $sandbox = null,
    ) {}

    /** A runner with only the built-in `php -l` entry. */
    public static function new(): self
    {
        return new self(self::defaultCommands(), self::DEFAULT_TIMEOUT_SECONDS);
    }

    /**
     * The entries every runner starts from: `php` → `php -l`, run by the
     * interpreter executing this code, with the ini forced so the parse error
     * arrives once, on stderr, whatever `display_errors`/`log_errors` the
     * user's php.ini sets.
     *
     * @return array<string, string>
     */
    public static function defaultCommands(): array
    {
        return ['php' => PosixShellQuote::quote(PHP_BINARY) . ' -d display_errors=0 -d log_errors=1 -d error_log= -l'];
    }

    /**
     * The same runner with $settings — the raw `lintCommands` value — laid
     * over its map. See the class docblock for the shape and the tolerance.
     */
    public function withCommands(mixed $settings): self
    {
        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            return $this;
        }

        $commands = $this->commands;
        foreach ($settings as $extension => $command) {
            $key = strtolower(ltrim(trim((string) $extension), '.'));
            if ($key === '') {
                continue;
            }

            if ($command === null || $command === false || (is_string($command) && trim($command) === '')) {
                unset($commands[$key]);
                continue;
            }

            if (is_string($command)) {
                $commands[$key] = trim($command);
            }
        }

        return new self($commands, $this->timeoutSeconds, $this->sandbox);
    }

    /** The same runner with each lint bounded at $seconds (floored at 10 ms). */
    public function withTimeout(float $seconds): self
    {
        return new self($this->commands, is_finite($seconds) ? max(0.01, $seconds) : self::DEFAULT_TIMEOUT_SECONDS, $this->sandbox);
    }

    /**
     * The same runner with its lints confined to a jail.
     *
     * The jail is the one `bashSandbox` builds — {@see SandboxScope} decides
     * only WHICH auxiliary runs pair with it. Paired, each lint command is
     * executed as {@see SandboxBackend::wrap()} renders it, with the project
     * root as the writable root (the linter reads sources and may write its
     * own cache beside them); not paired, nothing about a run changes. The
     * probe verdict is read at run time through the backend's own memo, so
     * this class never stores a refusal string: {@see
     * \SugarCraft\Code\Tools\BuiltIn\Bash::sandboxRefusal()} fills that memo
     * once per launch from `Bootstrap::hooks()`, and a jail built directly by
     * an embedder pays the same one bounded probe spawn Bash pays.
     */
    public function withSandbox(?SandboxBackend $sandbox): self
    {
        return new self($this->commands, $this->timeoutSeconds, $sandbox);
    }

    /** @return array<string, string> extension => command */
    public function commands(): array
    {
        return $this->commands;
    }

    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    /**
     * Collapse a placeholder the settings author wrapped in quotes —
     * `"{file}"`, `'{file}'`, or nestings of those — back to bare `{file}`
     * (ISS-011). The quoting the wrapper carries is the quoting PosixShellQuote
     * supplies; leaving the wrapper on re-enables expansion inside double
     * quotes, and the file name is model-influenced: a file called
     * `$(id).php` executed `id` through `php -l "{file}"`. A placeholder glued
     * into a longer quoted word (`"{file}:%l"`) is a FORMAT string, not a
     * wrapped path, and stays exactly as written.
     */
    private static function unquotePlaceholder(string $command): string
    {
        $pattern = '/(["\'])' . \preg_quote(self::FILE_PLACEHOLDER, '/') . '\1/';
        while (\preg_match($pattern, $command) === 1) {
            $command = (string) \preg_replace($pattern, self::FILE_PLACEHOLDER, $command);
        }

        return $command;
    }

    /** The command that lints $path, or null when its extension has none. */
    public function commandFor(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension === '' ? null : ($this->commands[$extension] ?? null);
    }

    /**
     * Lint $path, or null when there is nothing to lint: no command for its
     * extension, a path outside $root, or no regular file there (an edit that
     * failed to create it).
     *
     * THE PATH IS THE MODEL'S, SO IT IS JAILED EXACTLY AS THE EDIT WAS:
     * {@see PathJail::resolve()} against $root, the call `Edit` makes. A
     * `PostToolUse` chain also runs after an edit the tool itself REFUSED, and
     * a linter quotes the lines it flags — so an unjailed lint of
     * `/elsewhere/config.php` would put lines of a file the edit was not
     * allowed to touch into the model's context. Whatever the edit could not
     * reach, the lint does not read.
     *
     * The linter runs IN $root and is handed the path relative to it, so its
     * messages name the file the way the model named it.
     */
    public function lint(string $path, string $root): ?LintReport
    {
        $command = $this->commandFor($path);
        if ($command === null || $root === '') {
            return null;
        }

        $absolute = PathJail::resolve($root, $path);
        $rootReal = realpath($root);
        if ($absolute === null || $rootReal === false || !is_file($absolute)) {
            return null;
        }

        // PathJail's one answer outside the root is a saved tool-output file
        // (its read-only spill exception). That is not an edit target — Edit
        // refuses one by name — so it is not linted either, and every path
        // past this line is under $rootReal.
        if (ToolOutputSpill::readablePath($absolute) !== null) {
            return null;
        }

        $display = substr($absolute, strlen($rootReal) + 1);
        // `/`-spelled on Windows as well: the label the model reads matches
        // the Edit diff header, and the linter (via Git Bash) accepts it.
        if (\DIRECTORY_SEPARATOR === '\\') {
            $display = \strtr($display, '\\', '/');
        }

        $line = str_contains($command, self::FILE_PLACEHOLDER)
            ? str_replace(self::FILE_PLACEHOLDER, PosixShellQuote::quote($display), self::unquotePlaceholder($command))
            : $command . ' ' . PosixShellQuote::quote($display);

        if ($this->sandbox !== null) {
            $refusal = $this->sandbox->probe(
                // The probe run keeps Bash's own one-command ceiling and its
                // 4 KiB tail — per-command bounds, never a blanket
                // request timeout (E646). In the shipped path the verdict
                // memo was already answered by the launch's single probe, so
                // this closure does not spawn anything.
                fn (string $probe): array => $this->runCaptured($probe, null, 4096, 10.0),
            );
            if ($refusal !== null) {
                // FAIL CLOSED: a lint paired with a jail that cannot start is
                // SKIPPED with the reason — it does not run unconfined. Exit
                // 126 here is the house's CLASSIFICATION for "the command
                // could not run" ({@see LintReport::couldNotRun()}), which is
                // exactly what happened: the linter never started, inside a
                // jail or outside one, and the note says so.
                return new LintReport(
                    file: $display,
                    command: $line,
                    exitCode: 126,
                    output: Lang::t('sandbox.runner.skipped', [
                        'scope' => SandboxScope::SCOPE_LINT,
                        'mode' => $this->sandbox->mode(),
                        'name' => $this->sandbox->name(),
                        'reason' => $refusal,
                        'remedy' => $this->sandbox->refusalRemedy(),
                    ]),
                    timedOut: false,
                    timeoutSeconds: $this->timeoutSeconds,
                    source: '',
                );
            }

            $line = $this->sandbox->wrap($line, $rootReal);
        }

        // Shell syntax, so argv through ShellInvocation (see FormatRunner::run()).
        $argv = ShellInvocation::argv($line);
        $run = $argv === null
            ? ShellInvocation::refusedRun()
            : $this->runCaptured(
                $argv,
                $rootReal,
                self::MAX_CAPTURE_BYTES,
                $this->timeoutSeconds,
            );

        $source =filesize($absolute) <= self::MAX_SOURCE_BYTES ? (string) @file_get_contents($absolute) : '';

        return new LintReport(
            file: $display,
            command: $line,
            exitCode: $run['exitCode'],
            output: trim($run['stderr'] . "\n" . $run['stdout']),
            timedOut: $run['timedOut'],
            timeoutSeconds: $this->timeoutSeconds,
            source: $source,
        );
    }
}
