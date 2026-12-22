<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionHost;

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
     *
     * @throws RpcError not_found / session_root_missing / session_elsewhere / session_locked
     */
    public function host(string $sessionId): SessionHost
    {
        try {
            $host = $this->server->host($sessionId);
        } catch (RpcError $e) {
            throw $this->withoutRootForViewer($e);
        }
        $this->server->feedFor($host);

        return $host;
    }

    /** $refusal as this client may read it: a viewer token does not learn the owner's paths. */
    public function withoutRootForViewer(RpcError $refusal): RpcError
    {
        return $this->client->principal() === 'viewer' && isset($refusal->data['root'])
            ? RpcError::of($refusal->errorCode, $refusal->getMessage(), $refusal->kind, \array_diff_key($refusal->data, ['root' => true]))
            : $refusal;
    }

    public function feed(SessionHost $host): SessionFeed
    {
        return $this->server->feedFor($host);
    }

    /** The calling client must hold $scope. */
    public function requireScope(Scope $scope): void
    {
        if (!$this->client->hasScope($scope)) {
            throw RpcError::of(ErrorCode::Forbidden, \sprintf('this needs the %s scope', $scope->value));
        }
    }
}
