<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Server\Ws\Peer;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;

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
 *   says so, and only a socket a program on this machine opened itself
 *   ({@see Connection::isDirect()}). An in-process client is refused as well:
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

    /**
     * The `features.dirBrowse` of `server.hello`. A client that may not start
     * a session is not told the root either.
     *
     * @return array{enabled: bool, root: string|null}
     */
    public static function feature(ServerConfig $config, Client $client): array
    {
        $enabled = $client->hasScope(Scope::Write) && self::allows($config, $client->connection());

        return ['enabled' => $enabled, 'root' => $enabled ? $config->browseRoot : null];
    }

    /**
     * The browser $peer's call runs under, confined to the browse root.
     *
     * @throws RpcError when $peer may not browse
     */
    public static function browser(ServerConfig $config, Peer $peer): DirectoryBrowser
    {
        if (!self::allows($config, $peer)) {
            throw RpcError::of(ErrorCode::Forbidden, Lang::t('serve.dir_browse.disabled'), 'dir_browse_disabled');
        }
        try {
            return DirectoryBrowser::new($config->browseRoot);
        } catch (DirectoryBrowserException $e) {
            throw self::refusal($e);
        }
    }

    /** A {@see DirectoryBrowserException} as the RPC error a client branches on. */
    public static function refusal(DirectoryBrowserException $e): RpcError
    {
        return $e->reason === DirectoryBrowserException::REASON_OUTSIDE_ROOT
            ? RpcError::of(ErrorCode::Forbidden, $e->getMessage(), $e->reason)
            : RpcError::notFound($e->getMessage(), $e->reason);
    }
}
