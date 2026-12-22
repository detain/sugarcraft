<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Server\Ws\Peer;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\Code\Support\Directories\DirectoryReads;

/**
 * Who may use the new-session directory picker: the one gate in front of
 * `fs.listDirs`, a browse-rooted `workspace.open` and what `server.hello` says
 * about both.
 *
 * - **The server** must have browsing on ({@see ServerConfig::withDirBrowse()}).
 * - **A viewer** never may, whatever scopes its token carries: a share does
 *   not show where the owner's projects live.
 * - **What was not asked for stays on this machine.** Browsing that is on only
 *   because the server looked local answers only while the configuration still
 *   says so, and only a socket a program of the server's own user opened itself
 *   ({@see Connection::isDirect()}, settled once per connection). An in-process client is refused as well:
 *   a chat bundle speaks for people elsewhere.
 * - **How much** goes by the same rule. A root the owner named holds for
 *   everyone. Without one, such a direct client of a local server sees the
 *   whole filesystem, and anybody else the home directory.
 *
 * A page on another site never gets this far: its upgrade is refused by
 * {@see \SugarCraft\Code\Server\Http\HostAndOriginGuard}, and nothing here is
 * answered over plain HTTP.
 */
final class DirBrowseAccess
{
    private function __construct()
    {
    }

    /** Whether $peer may browse directories on a server run with $config. */
    public static function allows(ServerConfig $config, Peer $peer): bool
    {
        if (!$config->dirBrowse || $config->browseRoot === null || $peer->principal() === 'viewer') {
            return false;
        }

        return !$config->dirBrowseLocalOnly || self::isLocal($config, $peer);
    }

    /** Whether only this machine can reach the server, and $peer is a program of its user that connected straight to it. */
    private static function isLocal(ServerConfig $config, Peer $peer): bool
    {
        return $config->isLocalOnly() && $peer instanceof Connection && $peer->isDirect();
    }

    /** What $peer may browse; null when it may not. */
    private static function rootOf(ServerConfig $config, Peer $peer): ?string
    {
        return match (true) {
            !self::allows($config, $peer) => null,
            self::isLocal($config, $peer) => $config->localBrowseRoot ?? $config->browseRoot,
            default => $config->browseRoot,
        };
    }

    /** Whether the server would let $peer browse, had it connected straight from a program of its user. */
    private static function isIndirect(ServerConfig $config, Peer $peer): bool
    {
        return $config->dirBrowseLocalOnly && $config->isLocalOnly() && $config->browseRoot !== null
            && $peer instanceof Connection && $peer->principal() !== 'viewer' && !$peer->isDirect();
    }

    /**
     * The `features.dirBrowse` of `server.hello`. A client that may not start
     * a session is not told the root either. One that is refused only for the
     * way it connected is told what turns it on.
     *
     * @return array{enabled: bool, root: string|null, reason: string|null}
     */
    public static function feature(ServerConfig $config, Client $client): array
    {
        $root = $client->hasScope(Scope::Write) ? self::rootOf($config, $client->connection()) : null;

        return [
            'enabled' => $root !== null,
            'root' => $root,
            'reason' => $client->hasScope(Scope::Write) && self::isIndirect($config, $client->connection()) ? Lang::t('serve.dir_browse.not_direct') : null,
        ];
    }

    /**
     * What $look finds at $path, asked in a child process ({@see DirectoryReads})
     * through a browser confined to the browse root.
     *
     * @param string $question all that $look depends on beside the root and $path: calls that ask the same share one answer
     * @param \Closure(DirectoryBrowser): mixed $look its answer must be scalars and arrays
     * @return PromiseInterface<mixed> rejects with the {@see RpcError} the client gets
     *
     * @throws RpcError when $peer may not browse
     */
    public static function look(ServerConfig $config, Peer $peer, string $path, string $question, \Closure $look): PromiseInterface
    {
        $root = self::root($config, $peer);

        return DirectoryReads::one(
            // One name for one directory, so that two spellings of it are not asked about at once.
            $path === '' ? $root : DirectoryBrowser::spelled($path, $root),
            static fn (): mixed => $look(DirectoryBrowser::new($root)),
            $root . "\0" . $question,
            $peer->id(),
        )->catch(static function (DirectoryBrowserException $e): never {
            throw self::refusal($e);
        });
    }

    /**
     * The browse root $peer's calls are confined to.
     *
     * @throws RpcError when $peer may not browse
     */
    public static function root(ServerConfig $config, Peer $peer): string
    {
        return self::rootOf($config, $peer)
            ?? throw RpcError::of(ErrorCode::Forbidden, Lang::t(self::isIndirect($config, $peer) ? 'serve.dir_browse.not_direct' : 'serve.dir_browse.disabled'), 'dir_browse_disabled');
    }

    /** A {@see DirectoryBrowserException} as the RPC error a client branches on. */
    public static function refusal(DirectoryBrowserException $e): RpcError
    {
        return match ($e->reason) {
            DirectoryBrowserException::REASON_OUTSIDE_ROOT => RpcError::of(ErrorCode::Forbidden, $e->getMessage(), $e->reason),
            DirectoryBrowserException::REASON_SLOW, DirectoryBrowserException::REASON_BUSY => RpcError::of(ErrorCode::Busy, $e->getMessage(), $e->reason),
            default => RpcError::notFound($e->getMessage(), $e->reason),
        };
    }
}
