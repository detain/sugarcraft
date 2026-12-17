<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\ForegroundDetach;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;

/**
 * The one-key "send every foreground sub-agent of this turn to the
 * background" request: `Ctrl+B` (`chat.detach-agents`) and the palette's
 * **Detach foreground agents** row both land here, through
 * {@see App}, and the answer is a status line.
 *
 * Only the session on screen is asked, and only while its turn runs: a
 * foreground `Task` run exists only under a running turn, so an idle press
 * answers at once without reading any run card.
 *
 * The answer says "asked", never "moved": {@see ForegroundDetach} can only
 * post the control to each run's mailbox, and the run's own `backgrounded`
 * frame is the confirmation that it moved.
 */
final class DetachForegroundAgents
{
    /**
     * The detach the tests substitute: `(string $sessionId, ?AgentInbox
     * $inbox): list<string>` returning the run ids asked. Null runs the real
     * {@see ForegroundDetach}.
     *
     * @var (\Closure(string, ?AgentInbox): list<string>)|null
     */
    private static ?\Closure $detacher = null;

    private function __construct()
    {
    }

    /**
     * Ask the foreground sub-agents of $chat's running turn to move to the
     * background, and say what was asked, for the status line.
     */
    public static function answer(?Chat $chat): string
    {
        if ($chat === null || !($chat->inFlight || $chat->isStreaming())) {
            return Lang::t('tui.app.detach_idle');
        }

        $sessionId = $chat->currentSessionId();
        if ($sessionId === null || $sessionId === '') {
            return Lang::t('tui.app.detach_none');
        }

        // The workspace's inbox signs with the key this launch pinned before
        // any turn forked, which is the key the runs verify the control with.
        $inbox = $chat->workspace()?->agentInbox($sessionId);
        $asked = self::$detacher !== null
            ? (self::$detacher)($sessionId, $inbox)
            : ForegroundDetach::forSession($sessionId, $inbox)->detachAll();

        return $asked === []
            ? Lang::t('tui.app.detach_none')
            : Lang::t('tui.app.detach_asked', ['count' => \count($asked)]);
    }

    /**
     * Replace the detach with $detacher, or restore the real one with null.
     * Tests only: the real one reads run cards and writes mailboxes.
     *
     * @param (\Closure(string, ?AgentInbox): list<string>)|null $detacher
     */
    public static function useDetacherForTesting(?\Closure $detacher): void
    {
        self::$detacher = $detacher;
    }
}
