<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Host\AccessRefusal;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionAccess;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\Client;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * `session.authorize`, and the check every call that acts in a session goes
 * through because of it ({@see \SugarCraft\Code\Host\SessionAccess}).
 *
 * Only a chat plugin that runs in the server may name people. An id counts
 * from such a plugin only: from anybody else it is as if it were not there,
 * and a guarded session refuses the call.
 */
final class AuthorizationMethods
{
    /** The parameter an authorization id travels in. */
    public const PARAM = 'authorizationId';

    public const METHOD = 'session.authorize';

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new(self::METHOD, Scope::Admin, 'Let a person act in a session under an access policy, and guard the session: from then on nothing runs in it but for the people authorized. Only for a chat plugin that runs in the server.', self::authorize(...), true));
    }

    /**
     * The authorization id of $params, checked: the call may go on for the
     * person it stands for, or, when it is null, in a session nobody guards.
     * A session that is not open ($host null) knows no person at all.
     *
     * @throws RpcError when it may not
     */
    public static function check(CallContext $call, ?SessionHost $host, Params $params): ?string
    {
        $id = $params->optionalString(self::PARAM, 64);
        if (!self::isPlugin($call->client)) {
            $id = null;
        }
        self::refuse($host === null
            ? ($id === null ? null : AccessRefusal::unknown())
            : $host->access()->refusal($id, $call->client->isInProcess() || ChatApproval::ofCall($call->client, $params) !== null));

        return $id;
    }

    /**
     * Refuse a chat plugin the questions of a background run that the
     * conversation $parentId started: a run belongs to no person, so in a
     * guarded conversation there is nobody whose policy could allow it.
     *
     * @throws RpcError when it is refused
     */
    public static function checkRelayed(CallContext $call, ?string $parentId): void
    {
        if ($parentId === null || !self::isPlugin($call->client)) {
            return;
        }
        $hub = $call->server->hub();
        $access = $hub->get($parentId)?->access() ?? SessionAccess::of($parentId, $hub->workspace()->sessionStore, false);
        self::refuse($access->refusal(null, true));
    }

    /**
     * Whose text a call carries: what it says itself, or, for a person that
     * was {@see check()}ed, what their policy lets them answer.
     *
     * @throws RpcError as {@see ChatApproval::ofCall()} does
     */
    public static function approval(CallContext $call, SessionHost $host, Params $params, ?string $authorizationId): ?ChatApproval
    {
        $said = ChatApproval::ofCall($call->client, $params);

        return $host->access()->person($authorizationId)?->approval() ?? $said;
    }

    /** @throws RpcError when there is a $refusal */
    public static function refuse(?AccessRefusal $refusal): void
    {
        if ($refusal !== null) {
            throw self::error($refusal);
        }
    }

    public static function error(AccessRefusal $refusal): RpcError
    {
        return RpcError::of(ErrorCode::Forbidden, $refusal->message, $refusal->kind);
    }

    /** @return array{authorizationId: string} */
    private static function authorize(CallContext $call, Params $params): array
    {
        if (!self::isPlugin($call->client)) {
            throw RpcError::of(ErrorCode::Forbidden, 'only a chat plugin that runs in the server may authorize people', 'plugin_only');
        }
        try {
            $principal = Principal::fromArray($params->object('principal'));
        } catch (InvalidShapeException $e) {
            throw RpcError::invalidParams('principal: ' . $e->getMessage(), 'invalid_principal');
        }
        try {
            $policy = AccessPolicy::fromArray($params->object('policy'));
        } catch (InvalidShapeException $e) {
            throw RpcError::invalidParams('policy: ' . $e->getMessage(), 'invalid_policy');
        }

        $host = $call->host(SessionMethods::sessionId($params));
        // What it cancels and drops from the queue is told to whoever follows the session.
        $feed = $call->feed($host);
        $id = $host->authorize($principal, $policy);
        if ($id === null) {
            $refusal = AccessRefusal::notGuarded();
            throw RpcError::of(ErrorCode::Conflict, $refusal->message, $refusal->kind);
        }
        $feed->reconcileQueue('removed');

        return [self::PARAM => $id];
    }

    /** Whether $client is a plugin of this process, or the gateway that passes on the calls of one. */
    private static function isPlugin(Client $client): bool
    {
        return $client->isInProcess() || $client->principal() === ChatApproval::GATEWAY_PRINCIPAL;
    }
}
