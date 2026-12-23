<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;

/**
 * What an attached window hears of a workflow run that holds its session on
 * the server: where it begins, the rows it writes, and where it is over. Such
 * a run has no turn id; the session being busy and then free marks it.
 *
 * MUTABLE ON PURPOSE: it is what a listener has heard so far.
 */
final class FollowedRun
{
    private bool $running = false;

    private bool $over = false;

    /** @var list<string> */
    private array $rows = [];

    private bool $error = false;

    private bool $cancelled = false;

    /**
     * Whether the run is over and its report here. Cancelled, it frees the
     * session first and reports then.
     *
     * @param array<string, mixed> $data
     */
    public function hear(string $type, array $data): bool
    {
        if ($type === SessionEvent::SESSION_STATUS) {
            $this->running = $this->running || ($data['status'] ?? null) === 'busy';
            $this->over = $this->running && ($data['status'] ?? null) === 'idle';
        } elseif (!$this->running) {
            return false; // of whatever was there before it
        } elseif ($type === SessionEvent::TURN_STARTED || ($type === SessionEvent::TURN_DEQUEUED && ($data['reason'] ?? 'sent') === 'sent')) {
            $this->over = true; // a queued prompt goes on without a pause, and a queued run names no turn
        } elseif ($type === SessionEvent::MESSAGE_CREATED && ($data['role'] ?? null) === Role::Assistant->value) {
            $this->rows[] = (string) ($data['content'] ?? '');
            $this->error = ($data['error'] ?? false) === true;
        }

        return $this->over && $this->rows !== [];
    }

    /** Cancelled here: the window waits for its report only. */
    public function cancel(): void
    {
        $this->cancelled = true;
    }

    /** Whether the window it holds has to do with an event of $type: its questions only, its steps are the server's. */
    public function isAbout(string $type): bool
    {
        return !$this->cancelled && \in_array($type, [SessionEvent::PERMISSION_REQUESTED, SessionEvent::PERMISSION_RESOLVED], true);
    }

    /**
     * Whether it ended while the connection was gone, and too long ago for the
     * server to say so again: its report is in the transcript then.
     *
     * @param array<string, mixed> $snapshot
     * @param list<Message> $history
     */
    public function endedUnheard(array $snapshot, array $history): bool
    {
        if (($snapshot['status'] ?? null) !== 'idle') {
            return false;
        }
        $last = $history === [] ? null : $history[\count($history) - 1];
        if ($this->rows === [] && $last !== null) {
            $this->rows[] = $last->content;
            $this->error = $last->error;
        }

        return true;
    }

    public function report(): Message
    {
        return Message::assistant(\implode("\n\n", $this->rows))->withUiOnly()->withError($this->error);
    }
}
