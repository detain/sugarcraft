<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\TranscriptRecorder;
use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;

/**
 * What a `/bg` or `/fork` session writes and reads as the agent it is: its
 * transcript, `subagents/<session>/main.jsonl`, and the mailbox beside it.
 * Its buffer has only its prose, so without this nobody could see it work,
 * and without the mailbox nobody could tell it anything.
 *
 * Mutable, one per session, used by the daemon that runs it.
 */
final class SessionTranscript
{
    private readonly TranscriptRecorder $recorder;

    private int $unread = 0;

    private function __construct(
        private readonly SubAgentTranscriptLog $log,
        private readonly ?AgentInbox $mailbox,
        private readonly ?MailboxTurnInbox $inbox,
    ) {
        $this->recorder = TranscriptRecorder::to($log);
    }

    /** Null when there is no owned home to keep one in. */
    public static function open(string $sessionId, ?AgentInbox $mailbox): ?self
    {
        try {
            $log = SubAgentTranscriptLog::forRun($sessionId, AgentRunCards::MAIN);
        } catch (\RuntimeException) {
            return null;
        }

        return new self($log, $mailbox, $mailbox === null ? null : MailboxTurnInbox::new($mailbox, AgentRunCards::MAIN, $log, AgentRunCards::MAIN));
    }

    /** The messages waiting for the session; null when it has no mailbox. */
    public function inbox(): ?MailboxTurnInbox
    {
        return $this->inbox;
    }

    public function asked(string $task): void
    {
        $this->log->user($task);
    }

    public function prose(string $delta): void
    {
        $this->recorder->prose($delta);
    }

    public function thinking(string $delta): void
    {
        $this->recorder->thinking($delta);
    }

    /** A turn event: the tool calls are the ones a transcript shows. */
    public function event(object $event): void
    {
        if ($event instanceof ToolStarted) {
            $this->recorder->close();
            $this->log->toolCall($event->toolCallId, $event->toolName, $event->arguments);
        } elseif ($event instanceof ToolFinished) {
            $this->log->toolResult($event->toolCallId, $event->toolName, !$event->result->isError(), $event->result->content());
        }
    }

    public function answered(string $reply): void
    {
        $this->recorder->finish($reply);
        $this->over('complete', SubAgentActivity::OUTCOME_COMPLETE, null);
    }

    public function failed(string $why): void
    {
        $this->recorder->close();
        $this->over('failed', SubAgentActivity::OUTCOME_FAILED, $why);
    }

    /**
     * What the user told the session while it worked, as rows of the
     * conversation it belongs to.
     *
     * @return list<Message>
     */
    public function userMessages(): array
    {
        $rows = [];
        foreach ($this->inbox?->delivered() ?? [] as $message) {
            if ($message['from'] === AgentMessage::FROM_USER) {
                $rows[] = Message::user($message['text']);
            }
        }

        return $rows;
    }

    /** How many messages to the session came too late for it to read, known once it is over. */
    public function unread(): int
    {
        return $this->unread;
    }

    private function over(string $status, string $outcome, ?string $error): void
    {
        if ($this->mailbox !== null) {
            // What came after the last step is said to be lost, not left to look delivered.
            $this->unread += MailboxTurnInbox::undelivered($this->mailbox, AgentRunCards::MAIN, $this->log, read: false);
        }
        $this->log->status($status, $outcome, $error);
    }
}
