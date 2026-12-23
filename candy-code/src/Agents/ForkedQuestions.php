<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\ApprovalVerdict;
use SugarCraft\Code\Permissions\AskOrigin;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Support\PermissionAskRelay;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The permission questions of a workflow run's forked agents, put to whoever
 * holds the session the run is a turn of.
 *
 * The agents run in children of the process that has the user, so each asks
 * over a {@see PermissionAskRelay} and waits there. {@see poll()} reads the
 * relays between two steps of the run and hands the questions on, one at a
 * time: the answer is given in the session, on the loop, and goes back down
 * the relay as it was settled.
 *
 * Mutable: it lives as long as one run and is shared by the pools of its stages.
 */
final class ForkedQuestions
{
    /** @var array<string, array{agent: SubAgent, relay: PermissionAskRelay}> by agent id */
    private array $members = [];

    /** @var list<array{agentId: string, askId: string, call: ToolCall, ask: HookResult}> */
    private array $waiting = [];

    private ?PendingAsk $open = null;

    private string $openAgent = '';

    private int $put = 0;

    /**
     * @param \Closure(PermissionAsked|PermissionResolved): void $tell the session: told each question, and how it was settled
     * @param string  $mode the permission mode the run is judged under
     * @param ?string $root the project the questions are about
     * @param ?CancellationSource $run the token that cancels the run
     */
    public function __construct(
        private readonly \Closure $tell,
        private readonly string $mode,
        private readonly ?string $root,
        private readonly ?CancellationSource $run = null,
    ) {
    }

    /** In the parent, after $agent was forked with $relay. */
    public function forked(SubAgent $agent, PermissionAskRelay $relay): void
    {
        $this->ended($agent->id);
        $relay->becomeReader();
        $this->members[$agent->id] = ['agent' => $agent, 'relay' => $relay];
    }

    /** In a forked child: let go of its siblings' relays, which are the parent's to read. */
    public function leaveToParent(): void
    {
        foreach ($this->members as $member) {
            $member['relay']->close();
        }
        $this->members = [];
        $this->waiting = [];
        $this->open = null;
    }

    /** Read what the agents asked since the last time, and put the next question when none is open. */
    public function poll(): void
    {
        foreach ($this->members as $agentId => $member) {
            foreach ($member['relay']->takeAsks() as $askId => $question) {
                $this->waiting[] = ['agentId' => (string) $agentId, 'askId' => (string) $askId, ...$question];
            }
        }
        // A question the session answers by itself (an earlier "always") is settled before this comes round.
        while ($this->open === null && $this->waiting !== []) {
            $this->put(array_shift($this->waiting));
        }
    }

    /** Whether $agentId waits for an answer. */
    public function isAsking(string $agentId): bool
    {
        return ($this->open !== null && $this->openAgent === $agentId)
            || \in_array($agentId, array_column($this->waiting, 'agentId'), true);
    }

    /** $agentId is over: what it asked and nobody answered is withdrawn. */
    public function ended(string $agentId): void
    {
        $member = $this->members[$agentId] ?? null;
        if ($member === null) {
            return;
        }
        unset($this->members[$agentId]);
        $this->waiting = array_values(array_filter($this->waiting, static fn (array $question): bool => $question['agentId'] !== $agentId));
        if ($this->openAgent === $agentId) {
            $this->open?->cancel('the agent that asked has ended');
        }
        $member['relay']->close();
    }

    /** @param array{agentId: string, askId: string, call: ToolCall, ask: HookResult} $question */
    private function put(array $question): void
    {
        ['agent' => $agent, 'relay' => $relay] = $this->members[$question['agentId']];
        $askId = $question['askId'];
        if (StopAtRefusal::holds($this->run)) {
            $relay->reply($askId, ApprovalVerdict::reject(StopAtRefusal::REFUSED_UNSEEN));

            return;
        }
        $call = $question['call'];
        // Providers that number their calls give two agents the same id, and a
        // question is known to its clients by a hash over it.
        $named = new ToolCall(sprintf('%s/%d/%s', $agent->id, ++$this->put, $call->id()), $call->name(), $call->arguments());
        $frame = AskOrigin::during(
            new AskOrigin($agent->id, $agent->agent->name),
            fn (): array => PendingAsk::describe($named, $question['ask'], $this->mode, $this->root),
        );
        $ask = PendingAsk::fromFrame($frame, function (PermissionResolved $resolution) use ($relay, $askId): void {
            $this->open = null;
            $this->openAgent = '';
            // Nothing is put any more once a refusal has stopped the run, so this is the one that did.
            $relay->reply($askId, ApprovalVerdict::fromResolution($resolution), $resolution->reply === PermissionReply::Reject && StopAtRefusal::holds($this->run));
            ($this->tell)($resolution);
        });
        if ($ask === null) {
            $relay->reply($askId, ApprovalVerdict::unanswered('the permission request could not be read'));

            return;
        }
        $this->open = $ask;
        $this->openAgent = $question['agentId'];
        ($this->tell)(new PermissionAsked($ask));
    }
}
