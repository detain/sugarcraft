<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Workspace;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\Code\Support\Directories\DirectoryReads;

/**
 * The directories the user's own conversations ran in, most recent first: what
 * `workspace.recent` answers and the web UI's directory picker opens at.
 *
 * Read from the session database rather than remembered by the browser, so it
 * is the same in every browser and knows the sessions a terminal started.
 *
 * A directory outside the browse root is left out without a word: the caller
 * may not look there, so it is not told that something is there either. One
 * that is gone, or does not answer, is kept and marked, because the list would
 * otherwise lose a project without saying why.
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
     * Asked in a child process ({@see DirectoryReads}): a project on a network
     * share that is gone is answered with `exists` null, not waited for.
     *
     * @param list<array{cwd: string, lastUsedAt: string, sessions: int}> $used newest first
     *        ({@see \SugarCraft\Code\Session\SessionStore::usedDirectories()})
     * @param array<string, bool> $running every root this server serves now, the
     *        server's own first => whether it is the server's own
     * @param string $client who asks ({@see DirectoryReads::each()})
     *
     * @return PromiseInterface<list<array{root: string, name: string, lastUsedAt: string, sessions: int, exists: bool|null, primary: bool, running: bool}>>
     */
    public static function of(array $used, string $browseRoot, array $running, int $limit, string $client): PromiseInterface
    {
        /** @var DirectoryBrowser|null $browser made in the child: the browse root is asked about as well */
        $browser = null;

        return DirectoryReads::each(
            \array_column($used, 'cwd'),
            static function (string $cwd) use (&$browser, $browseRoot): array {
                try {
                    $browser ??= DirectoryBrowser::new($browseRoot);

                    return [$browser->resolve($cwd), ''];
                } catch (DirectoryBrowserException $e) {
                    return ['', $e->reason];
                }
            },
            static fn (array $found): bool => \count(\array_unique(\array_filter(\array_column($found, 0)))) > $limit,
            \implode("\0", ['recent', $browseRoot, $limit, ...\array_column($used, 'cwd')]),
            $client,
        )->then(static fn (array $found): array => self::items($used, $found, $browseRoot, $running, $limit));
    }

    /**
     * @param list<array{cwd: string, lastUsedAt: string, sessions: int}> $used
     * @param array<int, array{string, string}> $found by index in $used: the real directory, or why there is none
     * @param array<string, bool> $running
     *
     * @return list<array{root: string, name: string, lastUsedAt: string, sessions: int, exists: bool|null, primary: bool, running: bool}>
     */
    private static function items(array $used, array $found, string $browseRoot, array $running, int $limit): array
    {
        $items = [];
        foreach ($used as $index => $row) {
            [$real, $reason] = $found[$index] ?? ['', DirectoryBrowserException::REASON_SLOW];
            if ($reason === DirectoryBrowserException::REASON_OUTSIDE_ROOT) {
                continue;
            }
            if ($reason === DirectoryBrowserException::REASON_SLOW && !DirectoryBrowser::isSpelledWithin($row['cwd'], $browseRoot)) {
                // Not known to be inside, so not said.
                continue;
            }
            $root = $real !== '' ? $real : $row['cwd'];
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
                'exists' => match ($reason) {
                    '' => true,
                    DirectoryBrowserException::REASON_SLOW => null,
                    default => false,
                },
                'primary' => $running[$root] ?? false,
                'running' => isset($running[$root]),
            ];
        }

        return \array_values($items);
    }
}
