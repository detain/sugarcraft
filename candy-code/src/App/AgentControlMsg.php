<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;
use SugarCraft\Code\Chat;

/**
 * Something the user asked of one or more delegated runs (roadmap P-D2/P-D3,
 * Appendix P §5.3–5.5), from the Agent View's composer and `Ctrl+X` chords,
 * the agent dashboard's `c`/`r`/`s`, or `Ctrl+G`. The shell
 * ({@see \SugarCraft\Code\App\App::consumeShellCmd()}) translates its key
 * commands into this one message and hands it to the hosted {@see Chat},
 * which owns the runs' mailboxes ({@see \SugarCraft\Code\Agents\Live\AgentInbox})
 * and the live registry the ids name.
 *
 * Every verb names its runs by {@see \SugarCraft\Code\Agents\Live\AgentLiveState::$id};
 * the shell expands a group (stop-all, a broadcast) into the list before
 * sending, so the chat never guesses a batch.
 *
 * - {@see MESSAGE}: the composer's draft, to each run — a mailbox line the
 *   run reads at its next step, or, for a run that has finished, a
 *   follow-up run that continues its conversation ({@see \SugarCraft\Code\Host\AgentResume}).
 * - {@see INTERRUPT} (P-AGENT.b): the composer's draft again, but delivered as
 *   a `MessageMode::Interrupt` mailbox line — the run reads it at its next
 *   step AND the step's calls that have not started yet are skipped, so a
 *   steer that must land NOW does not first spend the whole batch. A finished
 *   run follows up exactly as a MESSAGE does.
 * - {@see CANCEL}: soft cancel — a `cancel` control the run reads at its next
 *   tool or step, so it stops resumable. {@see STOP} is the hard second
 *   press (roadmap P-E1): `agent_cancel{agentId, callId}` on the turn that
 *   holds the run's Task call — SIGTERM, then SIGKILL two seconds later.
 * - {@see PAUSE} / {@see RESUME}: hold a running run at its next step
 *   boundary (for ten minutes at most, see
 *   {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}) and let it go again.
 *   RESUME on a finished run continues it with "Continue." (or $text).
 * - {@see OPEN_SESSION}: make the run's stored child session the session on
 *   screen — the "fork the agent into a full session" escape hatch.
 * - {@see BACKGROUND}: promote a running foreground run to a background
 *   session (roadmap P-E3) — it stops at its next tool or step, resumable,
 *   and a background session continues the same conversation, so the
 *   delegating `Task` call returns at once and the parent turn goes on; the
 *   session's result is announced when it settles, like any background run.
 */
final readonly class AgentControlMsg implements Msg
{
    public const MESSAGE = 'message';
    public const INTERRUPT = 'interrupt';
    public const CANCEL = 'cancel';
    public const STOP = 'stop';
    public const PAUSE = 'pause';
    public const RESUME = 'resume';
    public const OPEN_SESSION = 'open-session';
    public const BACKGROUND = 'background';

    /** Every verb, in the order the class doc lists them. */
    public const VERBS = [self::MESSAGE, self::INTERRUPT, self::CANCEL, self::STOP, self::PAUSE, self::RESUME, self::OPEN_SESSION, self::BACKGROUND];

    /**
     * @param list<string> $agentIds the runs it is for
     * @param string       $text     what to say; empty means the composer's
     *                               draft for {@see MESSAGE} and
     *                               {@see INTERRUPT}, and "Continue."
     *                               for a {@see RESUME} that continues a
     *                               finished run
     * @param array<string, array{name: string, address: \SugarCraft\Code\Host\Runs\RunAddress}> $steps
     *        for a message to steps of a workflow run, which no live registry
     *        holds: by their id in $agentIds, what to call each and where its
     *        messages go
     */
    public function __construct(
        public string $verb,
        public array $agentIds,
        public string $text = '',
        public array $steps = [],
    ) {
        if (!\in_array($verb, self::VERBS, true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an agent control verb (%s)', $verb, implode(', ', self::VERBS)));
        }
    }
}
