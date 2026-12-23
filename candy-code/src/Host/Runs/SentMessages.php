<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Runs;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Backend\MailboxTurnInbox;

/**
 * The messages the user sent to runs that are not known to be read, so that
 * the user is told of each one nobody read.
 *
 * A run reads its mailbox at a step boundary, and it can end before the next
 * one: with its reply, on a time limit, killed. It can also end between the
 * moment the user's message is accepted and the moment it is written. Only
 * whoever sent the message still has it then, so the sender follows it here:
 * the run's transcript names it when it was read and when it was dropped, and
 * once the run is over ({@see RunMessenger} knows when) the mailbox shows
 * whether it is still unread.
 *
 * DELIBERATELY MUTABLE: one per registry ({@see of()}), like the projections
 * that feed it, and in memory only. {@see settle()} is asked on the host's
 * background poll and reads only what the transcripts gained since.
 */
final class SentMessages
{
    /** Messages followed at a time; the oldest is let go of past it. */
    private const MAX = 200;

    /** @var \WeakMap<AgentLiveRegistry, self>|null */
    private static ?\WeakMap $byRegistry = null;

    /** @var list<array{message: AgentMessage, inbox: AgentInbox, mailbox: string, runId: string, name: string, sessionId: string, tail: ?AgentTranscriptTail, end: \Closure(): RunEnd}> */
    private array $open = [];

    /** @var array<string, true> the runs messages were followed to, by id */
    private array $runs = [];

    private function __construct(private readonly \WeakReference $registry)
    {
    }

    public static function of(AgentLiveRegistry $registry): self
    {
        self::$byRegistry ??= new \WeakMap();

        return self::$byRegistry[$registry] ??= new self(\WeakReference::create($registry));
    }

    /**
     * What to call with each message put in agent $mailbox's box of $inbox,
     * made before it is sent: the run may read it at once, and its transcript
     * is followed from where it ends now.
     *
     * @param ?string $log the run's transcript, or null when it has not named one yet
     * @param \Closure(): RunEnd $end
     * @return \Closure(AgentMessage): void
     */
    public function follow(AgentInbox $inbox, string $mailbox, string $runId, string $name, string $sessionId, ?string $log, \Closure $end): \Closure
    {
        $tail = self::tail($log, true);

        return function (AgentMessage $message) use ($inbox, $mailbox, $runId, $name, $sessionId, $tail, $end): void {
            $this->open[] = [
                'message' => $message, 'inbox' => $inbox, 'mailbox' => $mailbox, 'runId' => $runId,
                'name' => $name, 'sessionId' => $sessionId, 'tail' => $tail, 'end' => $end,
            ];
            $this->open = \array_slice($this->open, -self::MAX);
            $this->runs[$runId] = true;
        };
    }

    /** Whether the user wrote to run $runId from here, so that {@see settle()} tells them what became of it. */
    public function follows(string $runId): bool
    {
        return isset($this->runs[$runId]);
    }

    /** Whether a message is still to be read or reported. */
    public function waiting(): bool
    {
        return $this->open !== [];
    }

    /**
     * The messages found lost since the last call, each reported once. One
     * that was read is forgotten.
     *
     * @return list<LostMessage>
     */
    public function settle(): array
    {
        $lost = [];
        $left = [];
        $notes = [];
        foreach ($this->open as $sent) {
            $id = $sent['message']->msgId;
            // Asked first: what the run wrote before its end is then all in the transcript.
            $end = ($sent['end'])();
            $sent['tail'] ??= self::tail($this->registry->get()?->get($sent['runId'])?->transcriptLog, false);
            [$fate, $sent['tail']] = self::fate($id, $sent['tail'], $end !== RunEnd::Going);
            $kept = false;
            if ($fate === null && $end !== RunEnd::Going) {
                $fate = !\in_array($id, $sent['inbox']->unread($sent['mailbox']), true);
                $kept = !$fate && $end === RunEnd::Resumable;
                if (!$fate) {
                    $notes[] = [$sent, $kept];
                }
            }
            if ($fate === null) {
                $left[] = $sent;
            } elseif (!$fate) {
                $lost[] = new LostMessage($id, $sent['runId'], $sent['name'], $sent['sessionId'], $sent['message']->text, $kept);
            }
        }
        $this->open = $left;
        // Last: a note empties the whole mailbox, others of these messages with it.
        foreach ($notes as [$sent, $kept]) {
            self::note($sent, $kept);
        }

        return $lost;
    }

    /** @param array{message: AgentMessage, inbox: AgentInbox, mailbox: string, tail: ?AgentTranscriptTail, ...} $sent */
    private static function note(array $sent, bool $kept): void
    {
        $log = $sent['tail'] === null ? null : SubAgentTranscriptLog::written($sent['tail']->path());
        if (!$kept) {
            MailboxTurnInbox::undelivered($sent['inbox'], $sent['mailbox'], $log, read: false);

            return;
        }
        // Left unread, for the agent that does the step's work over.
        $log?->append(SubAgentTranscriptLog::T_STATUS, [
            'status' => 'inbox',
            'outcome' => 'left a message unread',
            'error' => sprintf('the run stopped first; when it is resumed, the agent that goes on with this work reads it (id %s)', $sent['message']->msgId),
            'msgId' => $sent['message']->msgId,
        ]);
    }

    /**
     * What $tail says became of message $id: true when it was read, false when
     * it was dropped, null when it does not say; and the tail read on.
     *
     * @param bool $whole whether to read to the end, however long, and not one window
     * @return array{0: ?bool, 1: ?AgentTranscriptTail}
     */
    private static function fate(string $id, ?AgentTranscriptTail $tail, bool $whole): array
    {
        while ($tail !== null) {
            [$items, $next] = $tail->next();
            foreach ($items as $item) {
                if (($item['msgId'] ?? null) !== $id) {
                    continue;
                }

                return [$item['t'] === SubAgentTranscriptLog::T_INBOX, $next];
            }
            if (!$whole || $next->offset() === $tail->offset()) {
                return [null, $next];
            }
            $tail = $next;
        }

        return [null, null];
    }

    private static function tail(?string $log, bool $fromHere): ?AgentTranscriptTail
    {
        if ($log === null || !SubAgentTranscriptLog::isLogPath($log)) {
            return null;
        }
        clearstatcache(true, $log);

        return AgentTranscriptTail::of($log, $fromHere ? (int) @filesize($log) : 0);
    }
}
