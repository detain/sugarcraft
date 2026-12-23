<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\SessionHost;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatReply;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * What a session does differently with text that came from a chat
 * ({@see ChatApproval}): who judges it, and how its sender hears of an answer
 * that comes after the message was taken.
 */
trait SessionChatText
{
    /** The token of the `!` line of a chat that holds the session, or held it last. */
    private ?CancellationSource $chatShell = null;

    /** Who judges the shortcuts of a chat's text, or null when the text is no chat's. */
    private function chatJudge(?ChatApproval $approval, ?PermissionMode $modeCeiling = null, ?string $authorizationId = null): ?ChatTextJudge
    {
        $approval = $this->access->approval($approval, $authorizationId);

        return $approval === null ? null : ChatTextJudge::new($this->callForecaster($modeCeiling, $authorizationId), $approval, $this->root());
    }

    /**
     * What a turn of this session would be answered for a call: its mode under
     * $modeCeiling, the limits of its chat channel and of the person it is
     * for, its primary agent, the remembered answers and its hooks.
     *
     * @return \Closure(ToolCall): CallForecast
     */
    private function callForecaster(?PermissionMode $modeCeiling, ?string $authorizationId): \Closure
    {
        $root = $this->root();
        $grants = $this->grantsOf($authorizationId);
        $policyGrants = $this->policyGrantsOf($authorizationId);
        if ($this->primaryAgentProblem() !== null) {
            // No turn would start here either ({@see lostPrimaryAgent()}).
            return static fn (ToolCall $call): CallForecast => CallForecast::of($call, $root, [], null, null);
        }

        $backend = ($this->sessionBackend ?? $this->workspace->backend) === null ? null : TurnRunner::backendForTurn(
            $this->backend($modeCeiling, $authorizationId),
            null,
            0.0,
            null,
            $this->sessionId,
            $grants,
            policyGrants: $policyGrants,
        );
        if ($backend instanceof EngineBackend) {
            return static fn (ToolCall $call): CallForecast => $backend->foresee($call, $root);
        }

        $gate = $this->sessionGate($this->basePermissionGate(), $modeCeiling, $authorizationId);
        if ($gate !== null && $grants->patterns() !== []) {
            $gate = $gate->withSessionRules($grants->rules());
        }
        $hooks = $this->workspace->hooks;

        return fn (ToolCall $call): CallForecast => CallForecast::of($call, $root, null, $gate, $hooks, policyGrants: $policyGrants, sessionId: $this->sessionId);
    }

    /** The `Bash` tool a turn of this session has, for the jail it runs its commands in. */
    private function shellTool(): ?Bash
    {
        $backend = $this->sessionBackend ?? $this->workspace->backend;
        foreach ($backend instanceof EngineBackend ? $backend->tools() : [] as $tool) {
            if ($tool instanceof Bash) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * Tell a chat that its message was refused when the call that sent it has
     * been answered already: it waited in the queue, or behind work that left
     * this thread. Anybody else reads the ticket, or saw the same line typed.
     */
    private function noteLateRefusal(TurnTicket $ticket, ?ChatApproval $approval): void
    {
        if ($approval !== null && $ticket->admitted === TurnTicket::REFUSED) {
            $this->appendMessageRow(Message::notice((string) $ticket->reason), ChatReply::Refused->facts($approval));
        }
    }
}
