<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Tools\PathJail;

/**
 * From which word on a command only takes data, for an argv some of whose words
 * are somebody else's.
 *
 * It fails closed. Any program may have an option that runs what it is given
 * (`find -exec`, `sort --compress-program`, `git -c`, `sed -e`), a wrapper
 * starts another one, and an interpreter reads code from more places than one
 * list can keep up with. So only three shapes are known here: a script file of
 * the project run by its interpreter, one run by itself, and a few plain tools.
 * A script gets its arguments as words of their own, whatever stands in them.
 *
 * What was installed into the project is no script of it: such a program is held
 * unless it is known to take files and filters (`phpunit`, `eslint`). And the
 * plan itself can say that a script is to run what follows. That is told by the
 * shape of the words before it, not by the options of each program: a short
 * option with a letter that commonly means so (`-c`, `-lc`, `-p`, `-x`), a long
 * one whose name says it (`--exec-command`), or the name of such a command
 * (`shell`, `php:eval`, `bash`). A value that looks like an option itself could
 * be any of them.
 */
final class CommandData
{
    /**
     * Interpreters whose first word that is no option is a script file when it
     * looks like one (`tool.php`, `./tool`), with
     * the options that may stand before it: alone, or with the next word as
     * their value. Any other option there may be code.
     */
    private const INTERPRETERS = [
        '(?:ba|da|z|k)?sh' => ['/^(?:-[euxfvn]+|--norc|--noprofile|--posix)$/D', '/^-[euxfvn]*o$/D'],
        'php[\d.]*' => ['/^-[nq]$/D', '/^-[cd]$/D'],
        'python[\d.]*' => ['/^-[uBEsSOIq]+$/D', '/^-[WX]$/D'],
        'node' => ['/^--(?:no-warnings|enable-source-maps)$/D', null],
        'ruby[\d.]*|perl[\d.]*' => ['/^-w$/D', null],
    ];

    /** Tools that run nothing else and write no file's contents, whatever their options. */
    private const PLAIN = ['echo', 'printf', 'cat', 'head', 'tail', 'wc', 'cut', 'tr', 'basename', 'dirname', 'realpath', 'stat', 'ls', 'grep', 'jq', 'test', 'true', 'false', 'touch', 'mkdir', 'sleep', 'date'];

    /** Where the system keeps its programs: such a path names a program, no script of the project. */
    private const SYSTEM = '#^/(?:usr/)?(?:local/)?s?bin/#';

    /** Programs that run or fetch what they are told to, also from a directory of the project. */
    private const RUNNERS = '#(?:^|/)(?:npx|pnpx|bunx|find|xargs|tsx|ts-node|psysh|cross-env|concurrently)$#D';

    /** Where packages are installed: what lies there is somebody else's program. */
    private const INSTALLED = '#(?:^|/)(?:vendor|node_modules|\.?venv)/#';

    /** Programs that take files and filters, and whose `run` runs the tests of the project. */
    private const TOOLS = '#(?:^|/)(?:phpunit|paratest|pest|phpstan|psalm|php-cs-fixer|phpcs|phpcbf|rector|eslint|prettier|stylelint|jest|vitest|mocha|playwright|tsc|pytest|ruff|mypy|black|rspec|rubocop)(?:\.(?:phar|php|js|mjs|cjs))?$#D';

    /** Letters of short options that commonly take code, a command or a file to load. */
    private const RUN_LETTERS = '/^-(?=[a-z]*[cerpx])[a-z]{1,4}$/iD';

    /** Long options that do so by their name; not `--dry-run`. */
    private const RUN_NAME = '/^--?(?:run$|(?!(?:no|dry|skip)-)(?:[\w-]*-)?(?:eval|exec|execute|command|cmd|shell|script|expr|loader|require|bootstrap)(?:-|$))/iD';

    /** Commands of a script, alone or as in `php:eval`. */
    private const RUN_COMMAND = '/^(?:[\w-]+:)*(?:eval|exec|execute|run|runner|shell|tinker|[cerpx])$/iD';

    private const TOKEN = '/\{\{[^{}]*\}\}/';

    private function __construct() {}

    /**
     * Whether the word at $at of $argv is data to the command, whatever it is.
     *
     * @param list<string> $argv as the plan has it, `{{tokens}}` and all
     * @param ?string $root the project's directory, null when there is none
     * @param ?string $cwd where in it the command runs
     * @param ?list<string> $filled the same words as they are run, once that is known
     */
    public static function isData(array $argv, int $at, ?string $root = null, ?string $cwd = null, ?array $filled = null): bool
    {
        $from = self::from($argv, $root, $cwd);
        if ($from === null || $at < $from) {
            return false;
        }

        return self::anywhere($argv[0]) || !self::isToldToRun($argv, $from, $at, $filled ?? [], preg_match(self::TOOLS, $argv[$from - 1]) === 1);
    }

    /**
     * The place of the first word of $argv that the command takes as an
     * argument; null when its shape is not one that is known.
     *
     * @param list<string> $argv
     */
    public static function from(array $argv, ?string $root = null, ?string $cwd = null): ?int
    {
        $program = $argv[0] ?? '';
        if ($program === '' || self::filled($program)) {
            return null;
        }
        if (self::anywhere($program)) {
            return 1;
        }
        foreach (self::INTERPRETERS as $known => [$alone, $withValue]) {
            if (preg_match("#^(?:{$known})\$#D", basename($program)) === 1) {
                $at = self::script($argv, $alone, $withValue);

                return $at !== null && self::isOfTheProject($argv[$at], $root, $cwd) ? $at + 1 : null;
            }
        }

        // A bare name is looked up, and may be any program.
        return str_contains($program, '/') && preg_match(CommandRule::RUNS_ANYTHING, $program) !== 1
            && self::isOfTheProject($program, $root, $cwd) ? 1 : null;
    }

    /** Whether nothing but data is read in the directory of the command, so that anybody may name it. */
    public static function anywhere(string $program): bool
    {
        return \in_array((string) preg_replace(self::SYSTEM, '', self::straight($program)), self::PLAIN, true);
    }

    /**
     * The place of the script file an interpreter is given, or null.
     *
     * @param list<string> $argv
     */
    private static function script(array $argv, string $alone, ?string $withValue): ?int
    {
        for ($at = 1; $at < \count($argv); $at++) {
            if (self::filled($argv[$at])) {
                return null;
            }
            if (preg_match('/^[-+]/', $argv[$at]) !== 1) {
                // By its name: `node inspect FILE` and the like are no script.
                return preg_match('#[./]#', $argv[$at]) === 1 ? $at : null;
            }
            if ($withValue !== null && preg_match($withValue, $argv[$at]) === 1) {
                $at++;
                if (self::filled($argv[$at] ?? '')) {
                    return null;
                }
            } elseif (preg_match($alone, $argv[$at]) !== 1) {
                return null;
            }
        }

        return null;
    }

    /**
     * Whether the words before it, or its own beginning, tell a script to run
     * the word at $at. A filled word counts as what it was filled with where
     * that is an option, or stands where the name of a command does.
     *
     * @param list<string> $argv
     * @param int $from where the arguments of the script begin
     * @param list<string> $filled
     * @param bool $tool whether the script is one of {@see TOOLS}
     */
    private static function isToldToRun(array $argv, int $from, int $at, array $filled, bool $tool): bool
    {
        $named = false; // whether a word stood where the name of a command does
        for ($i = $from; $i < $at; $i++) {
            $word = $argv[$i];
            $isFilled = self::filled($word);
            if ($isFilled && self::startRuns($word, $filled[$i] ?? '', $tool)) {
                return true;
            }
            if (str_starts_with($word, '-')) {
                [$option, $value] = [...explode('=', $word, 2), null];
                if (!$isFilled && self::isRunOption($option)) {
                    // A file it names is all that such an option takes.
                    $value ??= $i + 1 < $at ? $argv[++$i] : '';
                    if (preg_match('#^[\w@+.-]*[./][\w@+./-]*$#D', $value) !== 1) {
                        return true;
                    }
                }

                continue;
            }
            if (!$tool && self::isRunCommand($isFilled ? ($named ? '' : $filled[$i] ?? '') : $word)) {
                return true;
            }
            // `--env prod` may be an option with its value.
            $named = $named || $i === $from || !str_starts_with($argv[$i - 1], '-');
        }

        return self::startRuns($argv[$at], $filled[$at] ?? '', $tool);
    }

    /**
     * Whether what stands before the first token of $word says that the rest is
     * to be run; where nothing does, whether $value, what it was filled with,
     * is an option.
     */
    private static function startRuns(string $word, string $value, bool $tool): bool
    {
        $start = (string) preg_replace('/\{\{.*/s', '', $word);
        if ($start === '') {
            return preg_match('/^--?[a-z]/i', $value) === 1;
        }
        if ($start[0] !== '-') {
            return !$tool && self::isRunCommand(rtrim($start, " \t:"));
        }
        $option = explode('=', $start, 2)[0];

        // `--{{name}}` is any option, and so is `--ex{{rest}}`.
        return self::isRunOption($option) || ($option === $start && preg_match('/^-[a-z]$/iD', $option) !== 1);
    }

    private static function isRunOption(string $option): bool
    {
        return preg_match(self::RUN_LETTERS, $option) === 1 || preg_match(self::RUN_NAME, $option) === 1;
    }

    private static function isRunCommand(string $word): bool
    {
        return preg_match(self::RUN_COMMAND, $word) === 1 || preg_match(CommandRule::RUNS_ANYTHING, $word) === 1 || preg_match(self::RUNNERS, $word) === 1;
    }

    /**
     * Whether $path is a file of the project's own. A path that leads out of
     * it, by `..`, through a link or because it is absolute, may name any
     * program, and so may one that was installed.
     */
    private static function isOfTheProject(string $path, ?string $root, ?string $cwd): bool
    {
        if (str_starts_with($path, '~') || str_contains($path, "\0") || preg_match(self::RUNNERS, $path) === 1) {
            return false;
        }
        $absolute = preg_match('#^(?:[/\\\\]|[A-Za-z]:)#', $path) === 1;
        $inside = $absolute || $cwd === null || self::filled($cwd) ? $path : "{$cwd}/{$path}";
        if ($root === null) {
            if ($absolute || \in_array('..', explode('/', $path), true)) {
                return false;
            }
        } else {
            $real = PathJail::resolveForCreate($root, $inside);
            if ($real === null) {
                return false;
            }
            $inside = substr($real, \strlen((string) realpath($root)));
        }

        return preg_match(self::INSTALLED, str_replace('\\', '/', self::straight($inside))) !== 1 || preg_match(self::TOOLS, $path) === 1;
    }

    /** $path without the detours that change nothing: `/usr//bin/./find`. */
    private static function straight(string $path): string
    {
        return (string) preg_replace('#/(?:\.?/)+#', '/', $path);
    }

    private static function filled(string $word): bool
    {
        return preg_match(self::TOKEN, $word) === 1;
    }
}
