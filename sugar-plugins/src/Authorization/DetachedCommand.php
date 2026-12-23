<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Puts a command into a process group of its own, so that killing the group
 * reaches what the command started, except for a process that leaves the group, with
 * setsid or by becoming a daemon.
 *
 * Without that, a deadline kills only the program itself: a shell script's
 * `mysql` or `curl` would live on, once per message, for as long as the
 * database hangs.
 *
 * `setsid` runs the command in place here, without a fork, because a child of
 * proc_open() never leads a group already. A system that has no `setsid`, such as
 * macOS, gets the same from PHP itself. Where neither exists (Windows, or a PHP
 * without posix and pcntl) the command runs as it is, and only the program itself
 * can be killed.
 */
final class DetachedCommand
{
    private const SETSID = ['/usr/bin/setsid', '/bin/setsid', '/usr/local/bin/setsid'];

    private const STUB = 'if (posix_setsid() < 0) { exit(126); } @pcntl_exec($argv[1], array_slice($argv, 2)); exit(127);';

    /**
     * @param list<string> $argv      with an absolute path as its first entry
     * @param null|list<string> $setsid where to look for setsid, for a test
     *
     * @return array{0: list<string>, 1: bool} the argv to run, and whether it leads a group
     */
    public static function wrap(array $argv, ?array $setsid = null): array
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            return [$argv, false];
        }
        foreach ($setsid ?? self::SETSID as $path) {
            if (@\is_executable($path)) {
                return [[$path, ...$argv], true];
            }
        }
        if (\PHP_BINARY !== '' && \function_exists('posix_setsid') && \function_exists('pcntl_exec')) {
            return [[\PHP_BINARY, '-r', self::STUB, '--', ...$argv], true];
        }

        return [$argv, false];
    }
}
