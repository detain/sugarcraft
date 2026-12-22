<?php

declare(strict_types=1);

namespace SugarCraft\Async;

/**
 * Found by {@see ChildRun} before PHP's own function: the child is started,
 * and this process gets a SIGTERM before anybody has the handle. On a busy
 * machine that gap is wide enough for a real one. The child's pid is left in
 * `$GLOBALS['childOfProcOpen']`.
 *
 * @param list<string>|string $command
 * @param array<int, mixed> $descriptors
 * @param array<int, resource>|null $pipes
 * @param array<string, string>|null $env
 *
 * @return resource|false
 */
function proc_open(array|string $command, array $descriptors, ?array &$pipes, ?string $cwd = null, ?array $env = null)
{
    $proc = \proc_open($command, $descriptors, $pipes, $cwd, $env);
    $GLOBALS['childOfProcOpen'] = $proc === false ? null : \proc_get_status($proc)['pid'];
    \posix_kill((int) \getmypid(), \SIGTERM);

    return $proc;
}
