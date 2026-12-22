<?php

declare(strict_types=1);

namespace SugarCraft\Code\App\Tabs;

use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\ErrorMsg;
use SugarCraft\Code\App\TurnFailedMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Tui\Window\WindowAttention;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;

/**
 * The one answer to "what is this tab doing?".
 *
 * The tab strip, the Sessions pane, the terminal title, the thinking row and
 * the status bar all ask here, as do the close and quit warnings, so none of
 * them can say "running" while another says "waiting" or "idle".
 *
 * TWO SOURCES. Whether a turn runs and whether it waits for the user are read
 * off the tab's own Chat every time, never off a copy. Only what the user has
 * not seen yet ("finished", "failed", "something wanted to open") is an event
 * and not a state, so that half is NOTED on the deck by {@see after()} and
 * passed back in here.
 *
 * A turn waiting on a permission prompt or an AskUser question is Waiting,
 * not Working: the model does nothing until the user answers.
 */
final class TabStatus
{
    /** Notes that stay up until the user visits the tab or a new turn runs on it. */
    private const UNTIL_SEEN = [SessionDeck::ATTENTION_UNSEEN, SessionDeck::ATTENTION_FAILED];

    private function __construct()
    {
    }

    /**
     * What $model's tab is doing now. $noted is the deck's note for a PARKED
     * tab; the foreground tab has nothing unseen, so its caller passes none.
     */
    public static function of(?Model $model, string $noted = SessionDeck::ATTENTION_IDLE): WindowAttention
    {
        if ($model instanceof Chat && $model->pendingPermission() !== null) {
            return WindowAttention::Waiting;
        }

        $note = WindowAttention::tryFrom($noted);
        if ($note !== null && $note->needsAttention()) {
            return $note;
        }

        return self::busy($model) ? WindowAttention::Working : WindowAttention::Idle;
    }

    /**
     * Whether a turn holds the tab, waiting for the user included: what
     * closing the tab or quitting would cancel. Not to be confused with
     * {@see Chat::streamingEnabled()}, which is a setting and is on for an
     * idle tab too.
     */
    public static function busy(?Model $model): bool
    {
        return $model instanceof Chat && $model->inFlight;
    }

    /**
     * The note a parked tab carries after $msg took it from $before to
     * $after. $noted is the note it carried until now: a finished or failed
     * turn stays noted while later housekeeping messages (a transcript
     * flush, a notice poll) pass through, and a new turn replaces it.
     */
    public static function after(Chat $before, Chat $after, Msg $msg, string $noted): string
    {
        return match (true) {
            $after->pendingPermission() !== null => SessionDeck::ATTENTION_WAITING,
            $msg instanceof ErrorMsg => SessionDeck::ATTENTION_FAILED,
            $after->inFlight => SessionDeck::ATTENTION_WORKING,
            // One that came too late for its turn changes nothing.
            $msg instanceof TurnFailedMsg && $after !== $before => SessionDeck::ATTENTION_FAILED,
            $msg instanceof AssistantMsg, $before->inFlight => SessionDeck::ATTENTION_UNSEEN,
            \in_array($noted, self::UNTIL_SEEN, true) => $noted,
            default => SessionDeck::ATTENTION_IDLE,
        };
    }
}
