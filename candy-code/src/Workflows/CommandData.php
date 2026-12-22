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
 * A script gets its arguments as words of their own, whatever stands in them;
 * where the plan itself says that one of them is to be run (`manage.py shell -c`,
 * `composer exec`), what follows is no data.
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
    private const RUNNERS = '#/(?:npx|pnpx|bunx|find|xargs|tsx|ts-node|psysh)$#D';

    /** What a script is told to run what follows with: an option, or the name of a command of its. */
    private const RUN_OPTION = '-[a-z]?[cer]|--(?:eval|exec|execute|run|command)';
    private const RUN_COMMAND = '(?:[\w-]+:)*(?:eval|exec|execute|run|runner|shell|tinker)';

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

        return self::anywhere($argv[0]) || !self::isToldToRun($argv, $from, $at, $filled ?? []);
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
            && preg_match(self::RUNNERS, $program) !== 1 && self::isOfTheProject($program, $root, $cwd) ? 1 : null;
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
     * the word at $at. A filled word before it counts as what
     * it was filled with where that is an option, or stands where the name of
     * a command does.
     *
     * @param list<string> $argv
     * @param int $from where the arguments of the script begin
     * @param list<string> $filled
     */
    private static function isToldToRun(array $argv, int $from, int $at, array $filled): bool
    {
        for ($i = $from; $i <= $at; $i++) {
            $literal = $i < $at && !self::filled($argv[$i]);
            // The word itself: what the plan has before the first token.
            $word = $literal ? $argv[$i] : rtrim((string) preg_replace('/\{\{.*/s', '', $argv[$i]), " \t=:");
            if (preg_match('#^(?:' . self::RUN_OPTION . '|' . self::RUN_COMMAND . ')' . ($literal ? '(?:=|$)' : '$') . '#Di', $word) === 1) {
                return true;
            }
            $run = $literal ? '' : $filled[$i] ?? '';
            if (preg_match('#^(?:' . self::RUN_OPTION . ')(?:=|$)|^-[cer]#Di', $run) === 1
                || ($i === $from && $i < $at && preg_match('#^' . self::RUN_COMMAND . '$#Di', $run) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $path is a file of the project's own. A path that leads out of
     * it, by `..`, through a link or because it is absolute, may name any program.
     */
    private static function isOfTheProject(string $path, ?string $root, ?string $cwd): bool
    {
        if (str_starts_with($path, '~') || str_contains($path, "\0")) {
            return false;
        }
        $absolute = preg_match('#^(?:[/\\\\]|[A-Za-z]:)#', $path) === 1;
        if ($root === null) {
            return !$absolute && !\in_array('..', explode('/', $path), true);
        }

        return PathJail::resolveForCreate($root, $absolute || $cwd === null || self::filled($cwd) ? $path : "{$cwd}/{$path}") !== null;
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
