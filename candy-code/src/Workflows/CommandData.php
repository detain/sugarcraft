<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * From which word on a command only takes data, for an argv some of whose words
 * are somebody else's.
 *
 * It fails closed. Any program may have an option that runs what it is given
 * (`find -exec`, `sort --compress-program`, `git -c`, `sed -e`), a wrapper
 * starts another one, and an interpreter reads code from more places than one
 * list can keep up with. So only three shapes are known here: a script file run
 * by its interpreter, a script file run by itself, and a few plain tools. A
 * script gets its arguments as words of their own, whatever stands in them.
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

    private const TOKEN = '/\{\{[^{}]*\}\}/';

    private function __construct() {}

    /**
     * The place of the first word of $argv that is data, whatever it is; null
     * when the shape of the command is not one that is known.
     *
     * @param list<string> $argv as the plan has it, `{{tokens}}` and all
     */
    public static function from(array $argv): ?int
    {
        $program = $argv[0] ?? '';
        if ($program === '' || self::filled($program)) {
            return null;
        }
        $name = (string) preg_replace(self::SYSTEM, '', $program);
        if (\in_array($name, self::PLAIN, true)) {
            return 1;
        }
        foreach (self::INTERPRETERS as $known => [$alone, $withValue]) {
            if (preg_match("#^(?:{$known})\$#D", basename($name)) === 1) {
                return self::afterScript($argv, $alone, $withValue);
            }
        }

        return self::isScript($program) ? 1 : null;
    }

    /** Whether nothing but data is read in the directory of the command, so that anybody may name it. */
    public static function anywhere(string $program): bool
    {
        return \in_array((string) preg_replace(self::SYSTEM, '', $program), self::PLAIN, true);
    }

    /** @param list<string> $argv */
    private static function afterScript(array $argv, string $alone, ?string $withValue): ?int
    {
        for ($at = 1; $at < \count($argv); $at++) {
            if (self::filled($argv[$at])) {
                return null;
            }
            if (preg_match('/^[-+]/', $argv[$at]) !== 1) {
                // By its name: `node inspect FILE` and the like are no script.
                return preg_match('#[./]#', $argv[$at]) === 1 ? $at + 1 : null;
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

    /** A file of the user's by its path. A bare name is looked up, and may be any program. */
    private static function isScript(string $program): bool
    {
        return str_contains($program, '/')
            && preg_match(self::SYSTEM, $program) !== 1
            && !\in_array('..', explode('/', $program), true)
            && preg_match(CommandRule::RUNS_ANYTHING, $program) !== 1;
    }

    private static function filled(string $word): bool
    {
        return preg_match(self::TOKEN, $word) === 1;
    }
}
