<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Protocol\Client;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Plugins\Authorization\ApproveLevel;

/**
 * What the person behind a chat message may answer, as the plugin that carried
 * the message says it. Its presence on a submission is also what marks the text
 * as a chat's: null everywhere means text a person typed into candy-code itself.
 */
enum ChatApproval: string
{
    /** The sender may not answer approvals. */
    case None = 'none';

    /** Nobody is named as an approver, so whoever the chat serves may answer once. */
    case Open = 'open';

    /** The sender is on the approver list. */
    case Named = 'named';

    /** The parameter `session.send` and `command.exec` carry it in. */
    public const PARAM = 'approval';

    /** The principal of the connection a routed root's workspace host is called over. */
    public const GATEWAY_PRINCIPAL = 'workspace-gateway';

    /**
     * What a call of $client says, or null when its text is no chat's.
     *
     * An in-process client is a plugin, so its text is a chat's even when it
     * names nothing. A routed root's host hears the same plugin over the
     * gateway's own connection, which passes the parameter on for a plugin only.
     *
     * @throws RpcError for a value that is none of the cases, whoever sent it
     */
    public static function ofCall(Client $client, Params $params): ?self
    {
        $value = $params->optionalString(self::PARAM, 16);
        $named = $value === null ? null : (self::tryFrom($value)
            ?? throw RpcError::invalidParams('approval must be none, open or named', 'invalid_approval'));

        return match (true) {
            $client->isInProcess() => $named ?? self::None,
            $client->principal() === self::GATEWAY_PRINCIPAL => $named,
            default => null,
        };
    }

    /** What a person may answer whose access policy says $level. */
    public static function ofLevel(ApproveLevel $level): self
    {
        return match ($level) {
            ApproveLevel::None => self::None,
            ApproveLevel::Own => self::Open,
            ApproveLevel::Any => self::Named,
        };
    }

    /** The one of the two that lets the sender answer less. */
    public function lower(self $other): self
    {
        $order = [self::None, self::Open, self::Named];

        return array_search($other, $order, true) < array_search($this, $order, true) ? $other : $this;
    }

    /** Whether the sender may answer the question a call of theirs would raise. */
    public function answersAsk(): bool
    {
        return $this !== self::None;
    }

    /** Whether the sender may change permissions or save settings. */
    public function isNamed(): bool
    {
        return $this === self::Named;
    }
}
