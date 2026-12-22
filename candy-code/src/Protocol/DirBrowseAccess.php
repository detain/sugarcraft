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

        return !$config->dirBrowseLocalOnly
            || ($config->isLocalOnly() && $peer instanceof Connection && $peer->isDirect());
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
        $enabled = $client->hasScope(Scope::Write) && self::allows($config, $client->connection());

        return [
            'enabled' => $enabled,
            'root' => $enabled ? $config->browseRoot : null,
            'reason' => $client->hasScope(Scope::Write) && self::isIndirect($config, $client->connection()) ? Lang::t('serve.dir_browse.not_direct') : null,
        ];
    }

    /**
     * What $look finds at $path, asked in a child process ({@see DirectoryReads})
     * through a browser confined to the browse root.
     *
     * @param \Closure(DirectoryBrowser): mixed $look its answer must be scalars and arrays
     * @return PromiseInterface<mixed> rejects with the {@see RpcError} the client gets
     *
     * @throws RpcError when $peer may not browse
     */
    public static function look(ServerConfig $config, Peer $peer, string $path, \Closure $look): PromiseInterface
    {
        $root = self::root($config, $peer);

        return DirectoryReads::one(
            $path === '' ? $root : $path,
            static fn (): mixed => $look(DirectoryBrowser::new($root)),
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
        if (!self::allows($config, $peer) || $config->browseRoot === null) {
            throw RpcError::of(ErrorCode::Forbidden, Lang::t(self::isIndirect($config, $peer) ? 'serve.dir_browse.not_direct' : 'serve.dir_browse.disabled'), 'dir_browse_disabled');
        }

        return $config->browseRoot;
    }

    /** A {@see DirectoryBrowserException} as the RPC error a client branches on. */
    public static function refusal(DirectoryBrowserException $e): RpcError
    {
        return match ($e->reason) {
            DirectoryBrowserException::REASON_OUTSIDE_ROOT => RpcError::of(ErrorCode::Forbidden, $e->getMessage(), $e->reason),
            DirectoryBrowserException::REASON_SLOW => RpcError::of(ErrorCode::Busy, $e->getMessage(), $e->reason),
            default => RpcError::notFound($e->getMessage(), $e->reason),
        };
    }
}
