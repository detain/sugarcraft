<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Workspace;

use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;

/**
 * The directories the user's own conversations ran in, most recent first: what
 * `workspace.recent` answers and the web UI's directory picker opens at.
 *
 * Read from the session database rather than remembered by the browser, so it
 * is the same in every browser and knows the sessions a terminal started.
 *
 * A directory outside the browse root is left out without a word: the caller
 * may not look there, so it is not told that something is there either. One
 * that is gone is kept and marked, because the list would otherwise lose a
 * project without saying why.
 */
final class RecentDirectories
{
    /** Directories one answer names by default, and at most. */
    public const DEFAULT_LIMIT = 12;

    public const MAX_LIMIT = 50;

    private function __construct()
    {
    }

    /**
     * @param list<array{cwd: string, lastUsedAt: string, sessions: int}> $used newest first
     *        ({@see \SugarCraft\Code\Session\SessionStore::usedDirectories()})
     * @param array<string, bool> $running every root this server serves now, the
     *        server's own first => whether it is the server's own
     *
     * @return list<array{root: string, name: string, lastUsedAt: string, sessions: int, exists: bool, primary: bool, running: bool}>
     */
    public static function of(array $used, DirectoryBrowser $browser, array $running, int $limit): array
    {
        $items = [];
        foreach ($used as $row) {
            try {
                $root = $browser->resolve($row['cwd']);
                $exists = true;
            } catch (DirectoryBrowserException $e) {
                if ($e->reason === DirectoryBrowserException::REASON_OUTSIDE_ROOT) {
                    continue;
                }
                $root = $row['cwd'];
                $exists = false;
            }
            if (isset($items[$root])) {
                // A second spelling of the same directory (a link to it).
                $items[$root]['sessions'] += $row['sessions'];
                continue;
            }
            if (\count($items) >= $limit) {
                break;
            }
            $items[$root] = [
                'root' => $root,
                'name' => \basename($root) ?: $root,
                'lastUsedAt' => $row['lastUsedAt'],
                'sessions' => $row['sessions'],
                'exists' => $exists,
                'primary' => $running[$root] ?? false,
                'running' => isset($running[$root]),
            ];
        }

        return \array_values($items);
    }
}
