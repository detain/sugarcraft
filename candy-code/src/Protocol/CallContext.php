<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Message;

/**
 * What one method call runs with: who asked ({@see Client}), what they asked
 * ({@see Request}), and the server they asked ({@see ServerContext}).
 */
final class CallContext
{
    public function __construct(
        public readonly Client $client,
        public readonly Request $request,
        public readonly ServerContext $server,
        public readonly MethodRegistry $methods,
    ) {
    }

    /**
     * The open host of $sessionId (opened on demand), with its feed attached.
     * A client pinned to sessions gets no other one here, whichever way it
     * named it: not every id comes as the `sessionId` the dispatcher looks at
     * (`server.hello` resumes sessions by the keys of a map).
     *
     * @throws RpcError viewer_session_denied / not_found / session_root_missing / session_elsewhere / session_locked
     */
    public function host(string $sessionId): SessionHost
    {
        ClientSight::of($this->client)->assertCovers($sessionId);
        $host = $this->server->host($sessionId);
        $this->server->feedFor($host);

        return $host;
    }

    public function feed(SessionHost $host): SessionFeed
    {
        return $this->server->feedFor($host);
    }

    /** What the caller may read of an answer about more than one session. */
    public function sight(Params $params): ClientSight
    {
        return ClientSight::of($this->client)->within($params->has('sessions') ? $params->strings('sessions') : null);
    }

    /**
     * $rows of a transcript as the caller may read them, for an answer made of
     * their text, from which nothing can be taken afterwards. `withheld` is a
     * gateway's word for its own client: to this host it is the owner.
     *
     * @param list<Message> $rows
     *
     * @return list<Message>
     */
    public function rowsToRead(array $rows, Params $params): array
    {
        return $params->bool('withheld') ? WithheldCalls::messages($rows) : ClientSight::of($this->client)->messages($rows);
    }

    /** The calling client must hold $scope. */
    public function requireScope(Scope $scope): void
    {
        if (!$this->client->hasScope($scope)) {
            throw RpcError::of(ErrorCode::Forbidden, \sprintf('this needs the %s scope', $scope->value));
        }
    }
}
