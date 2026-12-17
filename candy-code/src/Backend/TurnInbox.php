<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Messages\Message as TypedMessage;

/**
 * Messages that arrive for a turn WHILE it runs, delivered at its step
 * boundaries (roadmap 1.C-3; the drain seam Appendix P §5.3 shares).
 *
 * {@see EngineBackend::runTurn()} drains it at the top of every step and
 * appends what it hands back to the conversation before the step's provider
 * call, so the model reads a message the user typed mid-turn at the next
 * boundary instead of after the whole turn. A message waits for that
 * boundary: every call of the step it arrived in runs first, Task launches
 * included, so nothing the model asked for is cut short by news it has not
 * read yet. {@see \SugarCraft\Code\Runtime} also asks {@see interrupting()}
 * before each sequential tool call; only a message that asked to INTERRUPT
 * (queueMode `interrupt`, a sub-agent's `⚡ interrupt`) answers yes, and then
 * the step's calls that have not started are answered with {@see SKIPPED}
 * rather than run (OpenClaw's steering rule, kept as the explicit opt-in).
 *
 * Four implementations share the one seam: {@see SocketSteerInbox} (the main
 * turn's `steer` frames, 1.C-3), {@see MailboxTurnInbox} (a sub-agent's
 * mailbox, P-D1), {@see McpBackgroundInbox} (finished long MCP calls,
 * C-MCP-3.d) and {@see BackgroundResultInbox} (background runs that settled
 * while the main turn ran); {@see CompositeTurnInbox} lets a turn read them
 * together.
 */
interface TurnInbox
{
    /** The synthetic result an unstarted call gets once an interrupting message is waiting. */
    public const SKIPPED = 'Skipped to process an incoming message.';

    /**
     * Everything that arrived since the last drain, oldest first, each handed
     * out once, as the rows to append to the conversation.
     *
     * @param int $step the 1-based step the messages are delivered at (an
     *                  implementation may acknowledge delivery with it)
     *
     * @return list<TypedMessage>
     */
    public function drain(int $step): array;

    /**
     * Whether a message that asked to interrupt is waiting, WITHOUT handing it
     * out — the probe before each sequential tool call, true only when the
     * step's unstarted calls should be skipped. A plain message never makes
     * it true. A later {@see drain()} still delivers it.
     */
    public function interrupting(): bool;
}
