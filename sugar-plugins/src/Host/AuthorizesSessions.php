<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Host;

use React\Promise\PromiseInterface;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * A host in which every message of a shared session runs under its own sender's
 * permissions.
 *
 * A plugin with access control on checks `instanceof AuthorizesSessions` before it
 * starts and refuses to run without it: a host that does not know the interface would
 * take the messages and run them without limits.
 *
 * The plugin says who a person is and what their policy is; the host holds every call,
 * command, approval and stop of that person to it. After the first
 * {@see authorizeSession()} a session is guarded for good: the calls below are refused
 * without the id it returned, with the refusal kind {@see REQUIRED} or {@see UNKNOWN}
 * ({@see RefusedCall::refusalKind()}).
 *
 * Policies are held in memory only. After a restart, or when the host has closed an idle
 * session, an id is unknown and the person has to be authorized again.
 */
interface AuthorizesSessions extends HostServices
{
    /** The refusal kind of a call on a guarded session that carries no authorization id. */
    public const REQUIRED = 'authorization_required';

    /** The refusal kind of a call whose authorization id the session does not know (any more). */
    public const UNKNOWN = 'authorization_unknown';

    /** The refusal kind of a call the person's policy does not allow. */
    public const DENIED = 'authorization_denied';

    /**
     * Mirrors the wire call session.authorize: from now on $principal acts in the session
     * under $policy.
     *
     * Called again for the same person (platform, id and account) it replaces the policy and
     * resolves to the same id. When the policy changed, the host cancels the turn that person
     * has running, because that turn was started under the old one. A person whose account
     * changed gets a new id, and the old one stops working.
     *
     * @return PromiseInterface<string> the authorization id
     */
    public function authorizeSession(string $sessionId, Principal $principal, AccessPolicy $policy): PromiseInterface;

    /**
     * {@see HostServices::sendTurn()} for the person $authorizationId stands for. In a guarded
     * session their policy decides, and $approval is ignored.
     *
     * @return PromiseInterface<array>
     */
    public function sendTurn(
        string $sessionId,
        string $text,
        string $delivery,
        ?string $idempotencyKey,
        array $images,
        array $documents,
        string $approval = 'none',
        ?string $authorizationId = null,
    ): PromiseInterface;

    /**
     * {@see HostServices::execCommand()} for the person $authorizationId stands for.
     *
     * @return PromiseInterface<array>
     */
    public function execCommand(string $sessionId, string $name, string $args, string $approval = 'none', ?string $authorizationId = null): PromiseInterface;

    /**
     * {@see HostServices::respondPermission()} for the person $authorizationId stands for: an
     * answer counts when their policy lets them approve the request, and `always` only from
     * somebody who may approve everybody's.
     *
     * @return PromiseInterface<array>
     */
    public function respondPermission(string $sessionId, string $askId, string $reply, ?string $note, string $scope = '', ?string $authorizationId = null): PromiseInterface;

    /**
     * {@see HostServices::cancelSession()} for the person $authorizationId stands for: their
     * own turn always, somebody else's when their policy lists the `stop` command.
     *
     * @return PromiseInterface<array>
     */
    public function cancelSession(string $sessionId, string $mode, ?string $authorizationId = null): PromiseInterface;
}
