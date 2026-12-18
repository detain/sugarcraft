<?php

declare(strict_types=1);

namespace SugarCraft\Code\Hooks\BuiltIn;

/**
 * Where the program of one simple command starts, read through the words
 * that only LAUNCH another program: `nice`, `timeout 5`, `env -u HOME`,
 * `sudo -u root`, `exec -a NAME`, `xargs -n 1`, a shell keyword such as
 * `do` or `then`, and the rest of {@see LAUNCHERS}.
 *
 * WHY THE ARITY MATTERS. {@see BashEscapeDenyHook} judges sed and awk
 * program text only for the word it takes as the program. A launcher it did
 * not know left `sed` an ordinary argument (`nice sed 'w /etc/x' f`), and a
 * launcher option whose value it did not know took the value for the
 * program (`exec -a sed /usr/bin/sed 'w /etc/x' f` judged `/usr/bin/sed` as
 * sed's script). So every launcher here carries its value-taking options,
 * long ones are matched by unique GNU prefix, and anything else is OPAQUE:
 * the hook then fails closed, judging every later sed or awk word as a
 * program whose text is never exempt from the path check.
 */
final class CommandLaunchers
{
    /**
     * Per launcher (keyed by basename):
     *
     * - `values`: options that take the next word (or a glued `-xV`/`--x=V`);
     * - `flags`: options that take none (a long flag may still carry `=V`);
     * - `positional`: operands before the program (`timeout DURATION`,
     *   `flock FILE`, `taskset MASK`, `chrt PRIORITY`, `chroot DIR`);
     * - `assignments`: `NAME=value` words may sit among the options (`env`);
     * - `lines`: options whose value is a whole command line (`flock -c`,
     *   `env -S`), judged as one;
     * - `joins`: the program and its arguments are joined into one line
     *   for `sh -c` (`watch`), so they are judged as that line;
     * - `optionalGlued`: flags whose optional argument is the rest of the
     *   cluster (`xargs -i{}`), so no later letter of the word is an option;
     * - `numeric`: a `-NUMBER` word is a flag (`nice -10`);
     * - `noOptions`: a shell keyword, whose next word is the program as is.
     */
    private const LAUNCHERS = [
        'env' => [
            'values' => ['-u', '-C', '-S', '--unset', '--chdir', '--split-string'],
            'flags' => ['-i', '-0', '-v', '--ignore-environment', '--null', '--debug', '--help', '--version',
                '--block-signal', '--default-signal', '--ignore-signal', '--list-signal-handling'],
            'assignments' => true,
            'lines' => ['-S', '--split-string'],
        ],
        'command' => ['flags' => ['-p', '-v', '-V']],
        'builtin' => [],
        'exec' => ['values' => ['-a'], 'flags' => ['-c', '-l']],
        'nohup' => ['flags' => ['--help', '--version']],
        'time' => [
            'values' => ['-f', '-o', '--format', '--output'],
            'flags' => ['-p', '-a', '-v', '-q', '--append', '--verbose', '--quiet', '--portability', '--help', '--version'],
        ],
        'sudo' => [
            'values' => ['-u', '-g', '-C', '-h', '-p', '-r', '-t', '-T', '-U', '-D', '-R', '--user', '--group',
                '--close-from', '--host', '--prompt', '--role', '--type', '--command-timeout', '--other-user',
                '--chdir', '--chroot'],
            'flags' => ['-A', '-b', '-B', '-E', '-e', '-H', '-i', '-K', '-k', '-l', '-n', '-P', '-S', '-s', '-V', '-v',
                '--askpass', '--background', '--bell', '--preserve-env', '--edit', '--set-home', '--login',
                '--remove-timestamp', '--reset-timestamp', '--list', '--non-interactive', '--preserve-groups',
                '--stdin', '--shell', '--version', '--validate', '--help'],
        ],
        'doas' => ['values' => ['-u', '-C'], 'flags' => ['-n', '-s', '-L']],
        'nice' => ['values' => ['-n', '--adjustment'], 'flags' => ['--help', '--version'], 'numeric' => true],
        'timeout' => [
            'values' => ['-s', '-k', '--signal', '--kill-after'],
            'flags' => ['-v', '--verbose', '--preserve-status', '--foreground', '--help', '--version'],
            'positional' => 1,
        ],
        'stdbuf' => ['values' => ['-i', '-o', '-e', '--input', '--output', '--error'], 'flags' => ['--help', '--version']],
        'xargs' => [
            'values' => ['-a', '-d', '-E', '-I', '-L', '-n', '-P', '-s', '--arg-file', '--delimiter', '--max-args',
                '--max-procs', '--max-chars', '--process-slot-var'],
            // -e, -i and -l take an OPTIONAL argument, glued only.
            'flags' => ['-0', '-o', '-p', '-r', '-t', '-x', '-e', '-i', '-l', '--null', '--open-tty', '--interactive',
                '--no-run-if-empty', '--verbose', '--exit', '--show-limits', '--eof', '--replace', '--max-lines',
                '--help', '--version'],
            'optionalGlued' => ['-e', '-i', '-l'],
        ],
        'ionice' => [
            'values' => ['-c', '-n', '-p', '-P', '-u', '--class', '--classdata', '--pid', '--pgid', '--uid'],
            'flags' => ['-t', '--ignore', '--help', '--version'],
        ],
        'setsid' => ['flags' => ['-c', '-f', '-w', '--ctty', '--fork', '--wait', '--help', '--version']],
        'taskset' => ['flags' => ['-a', '-p', '-c', '--all-tasks', '--pid', '--cpu-list', '--help', '--version'], 'positional' => 1],
        'chrt' => [
            'values' => ['-T', '-P', '-D', '--sched-runtime', '--sched-period', '--sched-deadline'],
            'flags' => ['-a', '-b', '-d', '-e', '-f', '-i', '-m', '-o', '-p', '-r', '-R', '-v', '--all-tasks', '--batch',
                '--deadline', '--ext', '--fifo', '--idle', '--max', '--other', '--pid', '--rr', '--reset-on-fork',
                '--verbose', '--help', '--version'],
            'positional' => 1,
        ],
        'flock' => [
            'values' => ['-w', '-E', '-c', '--timeout', '--conflict-exit-code', '--command'],
            'flags' => ['-s', '-x', '-e', '-u', '-n', '-o', '-F', '-v', '--shared', '--exclusive', '--unlock',
                '--nonblock', '--nb', '--close', '--no-fork', '--verbose', '--help', '--version'],
            'positional' => 1,
            'lines' => ['-c', '--command'],
        ],
        'chroot' => ['values' => ['--userspec', '--groups'], 'flags' => ['--skip-chdir', '--help', '--version'], 'positional' => 1],
        'unbuffer' => ['flags' => ['-p']],
        'watch' => [
            'values' => ['-n', '-q', '--interval', '--equexit'],
            'flags' => ['-b', '-c', '-C', '-d', '-e', '-f', '-g', '-p', '-r', '-t', '-w', '-x', '--beep', '--color',
                '--no-color', '--differences', '--errexit', '--follow', '--chgexit', '--precise', '--no-rerun',
                '--no-title', '--no-wrap', '--exec', '--help', '--version'],
            'joins' => true,
        ],
        'busybox' => [],
        'toybox' => [],
        '!' => ['noOptions' => true],
        '{' => ['noOptions' => true],
        'do' => ['noOptions' => true],
        'then' => ['noOptions' => true],
        'else' => ['noOptions' => true],
        'elif' => ['noOptions' => true],
        'if' => ['noOptions' => true],
        'while' => ['noOptions' => true],
        'until' => ['noOptions' => true],
    ];

    /**
     * Whether $word names a launcher (by basename, so `/usr/bin/env` is `env`).
     */
    public static function isLauncher(string $word): bool
    {
        return isset(self::LAUNCHERS[basename($word)]);
    }

    /**
     * The index of the word bash runs as the program, past leading
     * `NAME=value` assignments and every launcher with its options.
     *
     * - `at`: that index; null when the command is only assignments. When a
     *   launcher cannot be read (an unknown or ambiguous option), `at` is that
     *   launcher's own index and `opaque` is true.
     * - `lines`: command lines a launcher runs through a shell (`flock -c X`,
     *   `env -S X`, `watch A B`), to be judged as lines of their own.
     *
     * @param list<string> $words
     * @return array{at: ?int, opaque: bool, lines: list<string>}
     */
    public static function resolve(array $words): array
    {
        $count = count($words);
        $lines = [];
        $i = 0;
        while ($i < $count && self::isAssignment($words[$i])) {
            $i++;
        }

        while ($i < $count && self::isLauncher($words[$i])) {
            $launcherAt = $i;
            $spec = self::LAUNCHERS[basename($words[$i])];
            $i++;
            if ($spec['noOptions'] ?? false) {
                continue;
            }

            $opaque = false;
            while ($i < $count) {
                $word = $words[$i];
                if ($word === '--') {
                    $i++;

                    break;
                }
                if (($spec['assignments'] ?? false) && self::isAssignment($word)) {
                    $i++;

                    continue;
                }
                if (!str_starts_with($word, '-') || $word === '-') {
                    break;
                }
                if (($spec['numeric'] ?? false) && preg_match('/^--?\d+$/', $word) === 1) {
                    $i++;

                    continue;
                }

                $read = self::option($spec, $words, $i);
                if ($read === null) {
                    $opaque = true;

                    break;
                }
                [$i, $line] = $read;
                if ($line !== null) {
                    $lines[] = $line;
                }
            }
            if ($opaque) {
                return ['at' => $launcherAt, 'opaque' => true, 'lines' => $lines];
            }

            $i += $spec['positional'] ?? 0;
            if (basename($words[$launcherAt]) === 'flock' && in_array($words[$i] ?? '', ['-c', '--command'], true)) {
                // `flock FILE -c 'line'`: no program follows, the line runs.
                $lines[] = $words[$i + 1] ?? '';

                return ['at' => $launcherAt, 'opaque' => true, 'lines' => $lines];
            }
            if ($spec['joins'] ?? false) {
                $lines[] = implode(' ', array_slice($words, $i));

                return ['at' => $launcherAt, 'opaque' => true, 'lines' => $lines];
            }
            if ($lines !== []) {
                // `env -S 'sed …' f`: the program comes out of the split line,
                // which is judged with the words that follow it.
                $lines[count($lines) - 1] .= ' ' . implode(' ', array_map(
                    static fn (string $w): string => "'" . str_replace("'", "'\\''", $w) . "'",
                    array_slice($words, $i),
                ));

                return ['at' => $launcherAt, 'opaque' => true, 'lines' => $lines];
            }
        }

        return ['at' => $i < $count ? $i : null, 'opaque' => false, 'lines' => $lines];
    }

    /**
     * Read one option word at $at: the index past it (and past its value),
     * and the command line it carries when it is a `lines` option. Null when
     * the option is not one this launcher is known to take.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $words
     * @return ?array{0: int, 1: ?string}
     */
    private static function option(array $spec, array $words, int $at): ?array
    {
        $values = $spec['values'] ?? [];
        $flags = $spec['flags'] ?? [];
        $lineOptions = $spec['lines'] ?? [];
        $word = $words[$at];

        if (str_starts_with($word, '--')) {
            $eq = strpos($word, '=');
            $name = self::longName($eq === false ? $word : substr($word, 0, $eq), [...$values, ...$flags]);
            if ($name === null) {
                return null;
            }
            if (!in_array($name, $values, true)) {
                return [$at + 1, null];
            }
            $value = $eq !== false ? substr($word, $eq + 1) : ($words[$at + 1] ?? '');
            $next = $eq !== false ? $at + 1 : $at + 2;

            return [$next, in_array($name, $lineOptions, true) ? $value : null];
        }

        $letters = substr($word, 1);
        $length = strlen($letters);
        for ($k = 0; $k < $length; $k++) {
            $option = '-' . $letters[$k];
            if (in_array($option, $spec['optionalGlued'] ?? [], true)) {
                return [$at + 1, null];
            }
            if (in_array($option, $flags, true)) {
                continue;
            }
            if (!in_array($option, $values, true)) {
                return null;
            }
            $glued = $k + 1 < $length;
            $value = $glued ? substr($letters, $k + 1) : ($words[$at + 1] ?? '');

            return [$glued ? $at + 1 : $at + 2, in_array($option, $lineOptions, true) ? $value : null];
        }

        return [$at + 1, null];
    }

    /**
     * The long option $name stands for: itself when listed, else the one
     * listed option it is a prefix of (GNU getopt accepts any unambiguous
     * abbreviation, so `--exp` IS `--expression`). Null when it is unknown or
     * ambiguous — the caller cannot know its arity then.
     *
     * @param list<string> $known
     */
    public static function longName(string $name, array $known): ?string
    {
        if (in_array($name, $known, true)) {
            return $name;
        }
        if (strlen($name) < 3) {
            return null;
        }
        $matches = array_values(array_unique(array_filter(
            $known,
            static fn (string $option): bool => str_starts_with($option, '--') && str_starts_with($option, $name),
        )));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private static function isAssignment(string $word): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\+?=/', $word) === 1;
    }
}
