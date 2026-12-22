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
 * be any of them. The lists below say what is common, and are not meant to grow
 * with every program there is.
 *
 * What a script inside the project does with a plain word that is handed to it
 * is its owner's code, and is not judged any further.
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

    /** The same, as the directory a program lies in. */
    private const SYSTEM_DIRECTORY = '#^/(?:usr/)?(?:local/)?s?bin$#D';

    /** Programs that run or fetch what they are told to, also from a directory of the project. */
    private const RUNNERS = '#(?:^|/)(?:npx|pnpx|bunx|uvx|pipx|npm|pnpm|np[mx]-cli\.js|yarn(?:[\w.-]*\.c?js)?|composer(?:\.phar)?|make|mvnw?|gradlew?|docker|podman'
        . '|find|xargs|sed|watch|flock|script|su|tsx|ts-node|psysh|cross-env|concurrently)$#D';

    /** Where packages are installed: what lies there is somebody else's program. */
    private const INSTALLED = '#(?:^|/)(?:vendor|node_modules|\.?venv)/#';

    /**
     * Programs that take files and filters, and whose `run` runs the tests of
     * the project: where they are installed. A script of that name is a script.
     */
    private const TOOLS = '#(?:^|/)(?:phpunit|paratest|pest|phpstan|psalm|php-cs-fixer|phpcs|phpcbf|rector|eslint|prettier|stylelint|jest|vitest|mocha|playwright|tsc|pytest|ruff|mypy|black|rspec|rubocop)(?:\.(?:phar|php|js|mjs|cjs))?$#D';

    /** Letters of short options that commonly take code, a command or a file to load. */
    private const RUN_LETTERS = 'cerpx';

    /** How many letters after one dash are such options together; more are a name. */
    private const LETTERS_AT_MOST = 8;

    /** Words in the name of a long option that does so: `--pre-command`, `--runCommand`. */
    private const RUN_WORDS = ['eval', 'evaluate', 'exec', 'execute', 'command', 'cmd', 'code', 'shell', 'script', 'expr', 'expression', 'statement', 'loader', 'require', 'bootstrap'];

    /** Whole names that do, without what divides their words. */
    private const RUN_NAMES = ['run', 'rcfile', 'initfile'];

    /** A name that begins so turns it off: `--dry-run`, `--no-exec`. */
    private const NOT_RUN = ['no', 'dry', 'skip'];

    /** Commands of a script, alone or as in `php:eval`. */
    private const RUN_COMMANDS = ['eval', 'exec', 'execute', 'run', 'runner', 'shell', 'tinker', 'c', 'e', 'r', 'p', 'x'];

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

        return self::anywhere($argv[0]) || !self::isToldToRun($argv, $from, $at, $filled ?? [], self::isTool($argv[$from - 1], $root, $cwd));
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
     * the word at $at. A filled word counts as what it was filled with, since
     * that is what the script reads.
     *
     * @param list<string> $argv
     * @param int $from where the arguments of the script begin
     * @param list<string> $filled
     * @param bool $tool {@see isTool()}
     */
    private static function isToldToRun(array $argv, int $from, int $at, array $filled, bool $tool): bool
    {
        for ($i = $from; $i < $at; $i++) {
            $word = $argv[$i];
            $isFilled = self::filled($word);
            if ($isFilled && self::startRuns($word, $filled[$i] ?? '', $tool)) {
                return true;
            }
            if (str_starts_with($word, '-')) {
                [$option, $value] = [...explode('=', $word, 2), null];
                if (!$isFilled && self::isRunOption($option)) {
                    // A file it names is all that such an option takes, or a number.
                    $value ??= $i + 1 < $at ? $argv[++$i] : '';
                    if (!ctype_digit($value) && (strpbrk($value, './') === false || preg_match('#^[\w@+./-]+$#D', $value) !== 1)) {
                        return true;
                    }
                }

                continue;
            }
            if (!$tool && self::isRunCommand($isFilled ? $filled[$i] ?? '' : $word)) {
                return true;
            }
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
        $name = ltrim($option, '-');
        if ($option === "-{$name}" && \strlen($name) <= self::LETTERS_AT_MOST && ctype_alpha($name) && strpbrk(strtolower($name), self::RUN_LETTERS) !== false) {
            return true;
        }
        $words = array_map('strtolower', preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $name, -1, \PREG_SPLIT_NO_EMPTY) ?: []);

        return !\in_array($words[0] ?? '', self::NOT_RUN, true)
            && (array_intersect($words, self::RUN_WORDS) !== [] || \in_array(implode('', $words), self::RUN_NAMES, true));
    }

    private static function isRunCommand(string $word): bool
    {
        return \in_array(strtolower(substr((string) strrchr(':' . $word, ':'), 1)), self::RUN_COMMANDS, true) || preg_match(CommandRule::RUNS_ANYTHING, $word) === 1 || preg_match(self::RUNNERS, $word) === 1;
    }

    /**
     * Whether $path is a file of the project's own. A path that leads out of
     * it, by `..`, through a link or because it is absolute, may name any
     * program, and so may one that was installed.
     */
    private static function isOfTheProject(string $path, ?string $root, ?string $cwd): bool
    {
        if (preg_match(self::RUNNERS, $path) === 1) {
            return false;
        }
        $place = self::place($path, $root, $cwd);

        return ($place !== null && preg_match(self::INSTALLED, $place) !== 1) || self::isTool($path, $root, $cwd);
    }

    /**
     * Whether $path is one of {@see TOOLS} where packages are installed, or
     * where the system keeps its programs.
     */
    private static function isTool(string $path, ?string $root, ?string $cwd): bool
    {
        if (preg_match(self::TOOLS, $path) !== 1) {
            return false;
        }

        return preg_match(self::INSTALLED, self::place($path, $root, $cwd) ?? '') === 1
            || preg_match(self::SYSTEM_DIRECTORY, \dirname(self::straight($path))) === 1;
    }

    /** The path below the project that $path leads to, links and all; null when it leads out of it. */
    private static function place(string $path, ?string $root, ?string $cwd): ?string
    {
        if (str_starts_with($path, '~') || str_contains($path, "\0")) {
            return null;
        }
        $absolute = preg_match('#^(?:[/\\\\]|[A-Za-z]:)#', $path) === 1;
        $inside = $absolute || $cwd === null || self::filled($cwd) ? $path : "{$cwd}/{$path}";
        if ($root === null) {
            if ($absolute || \in_array('..', explode('/', $path), true)) {
                return null;
            }
        } else {
            $real = PathJail::resolveForCreate($root, $inside);
            if ($real === null) {
                return null;
            }
            $inside = substr($real, \strlen((string) realpath($root)));
        }

        return str_replace('\\', '/', self::straight($inside));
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
