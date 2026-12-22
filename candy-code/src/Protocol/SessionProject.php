<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionDirectory;
use SugarCraft\Code\Protocol\Methods\SessionMethods;

/**
 * Whether the project a server answers from is the one the session on screen
 * belongs to.
 *
 * A project question (`files.*`, `fs.search`, `memory.*`) may name a session,
 * and the gateway then sends it to that session's own directory. When that
 * directory is gone there is no process to send it to, and the server's own
 * would answer with its own files and notes: another project's, under this
 * session's name. So it is refused, as a request to run the session is.
 */
final class SessionProject
{
    private function __construct()
    {
    }

    /**
     * Refuse a request that names a session of another project, or one that is
     * not known. Only a request that names no session is about the server's own.
     *
     * @throws RpcError session_not_found / session_root_missing / session_elsewhere
     */
    public static function check(CallContext $call, Params $params): void
    {
        $directory = self::known($call, $params);
        $refusal = $directory === null ? null : self::refusal($directory, $call->server->hub()->workspace()->root);
        if ($refusal !== null) {
            throw $call->withoutRootForViewer($refusal);
        }
    }

    /**
     * Refuse a request that names a session there is no row for: another client
     * deleted it, or it never was, and nobody can tell which project was meant.
     * Enough for what is stored about a session itself (its usage, its
     * decisions), which outlives the directory it ran in.
     *
     * @return SessionDirectory|null where the session was started; null when none is named or it is open here
     *
     * @throws RpcError session_not_found
     */
    public static function known(CallContext $call, Params $params): ?SessionDirectory
    {
        if (!$params->has('sessionId')) {
            return null;
        }
        $sessionId = SessionMethods::sessionId($params);
        $hub = $call->server->hub();
        if ($hub->isOpen($sessionId)) {
            return null;
        }
        $store = $hub->workspace()->sessionStore;
        $row = $store?->session($sessionId);
        if ($store !== null && $row === null) {
            throw RpcError::notFound(\sprintf('no session %s', $sessionId), 'session_not_found');
        }

        return SessionDirectory::of($row);
    }

    /** Why a process serving $root does not answer for a session of $directory; null when it does. */
    public static function refusal(SessionDirectory $directory, ?string $root): ?RpcError
    {
        return match (true) {
            $directory->belongsTo($root) => null,
            $directory->isMissing() => RpcError::of(ErrorCode::NotFound, 'the directory this session was started in no longer exists', 'session_root_missing', ['root' => $directory->recorded]),
            default => RpcError::of(ErrorCode::Conflict, 'this session belongs to another directory and runs in that directory\'s own process', 'session_elsewhere', ['root' => $directory->recorded]),
        };
    }
}
