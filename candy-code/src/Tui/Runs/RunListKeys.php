<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\App\AgentControlMsg;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\CancelAgentRunMsg;
use SugarCraft\Code\App\CloseAgentViewMsg;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Pane;

/**
 * The keys of the run list ({@see RunListPane}).
 *
 * Closed, `↓` opens it from a blank prompt ({@see \SugarCraft\Code\Chat::atBlankPrompt()}),
 * unless an open workflow run has the arrows for its steps, and `Alt+↓` from any. Open, `↓` and `↑` move, round from the last row to the
 * first but from the first one up to the prompt; `Enter` opens the run, and
 * `Esc` is the way back to the main chat from everywhere. `Ctrl+X` is the
 * leader the Agent View has: then `c`, twice, stops the run and `x` takes a
 * finished one off the list. Every other key is somebody else's, each letter
 * by itself above all: `↓` on a blank prompt is one press too many at the end
 * of the history, and the message typed next must do nothing to a run. The
 * shell closes the list and passes such a key on, whole.
 *
 * A prompt that asks the user something has the keys while it is up; the list
 * waits below it.
 */
final class RunListKeys
{
    private function __construct()
    {
    }

    /** Whether the list answers $key, a key's {@see \SugarCraft\Core\Msg\KeyMsg::string()}. */
    public static function claims(string $key, App $app): bool
    {
        if (!self::hasTheKeys($app)) {
            return false;
        }
        if ($app->runList === null) {
            // The leader of the view below: what follows it is its chord.
            return !$app->agentViewLeader && ($key === 'alt+down' || ($key === 'down' && $app->workflowView === null && $app->chat?->atBlankPrompt() === true)) && $app->runEntries() !== [];
        }

        return (\in_array($key, ['up', 'down', 'pageup', 'pagedown', 'enter', 'escape', 'ctrl+x', 'alt+down', 'alt+up'], true)
            || ($app->agentViewLeader && self::chord($key) !== null)) && $app->runEntries() !== [];
    }

    /**
     * Act on $key.
     *
     * @return array{0: App, 1: ?object}|null null when the list does not answer it
     */
    public static function handle(string $key, App $app): ?array
    {
        if (!self::claims($key, $app) || ($entries = $app->runEntries()) === []) {
            return null;
        }
        $list = $app->runList;
        if ($list === null) {
            return [$app->withRunList(RunListState::open($entries)), null];
        }

        $at = $list->indexIn($entries);
        $run = $entries[$at]->state;
        $chord = $app->agentViewLeader ? self::chord($key) : null;
        $app = $app->withAgentViewLeader($key === 'ctrl+x' && !$app->agentViewLeader);
        if ($chord !== null) {
            return $chord === 'c' ? self::askOrStop($app, $run) : [$run->isFinished() ? $app->dismissRun($run->id) : $app, null];
        }

        return match ($key) {
            'down' => [$app->withRunList($list->moved($entries, 1)), null],
            'up' => [$app->withRunList($at === 0 ? null : $list->moved($entries, -1)), null],
            'pagedown' => [$app->withRunList($list->moved($entries, RunListPane::MAX_ROWS - 2, false)), null],
            'pageup' => [$app->withRunList($list->moved($entries, 2 - RunListPane::MAX_ROWS, false)), null],
            // Closed first: the run may be the one the list is over.
            'enter' => [$app->withRunList(null)->openAgentView($run->id), null],
            // Said to the chat too, so that this Escape is no half of its cancel.
            'escape' => [$app->withRunList(null), new CloseAgentViewMsg()],
            'alt+up' => [$app->withRunList(null), null],
            default => [$app, null],
        };
    }

    /** Whether the keys are the chat pane's and nothing over or in it asks for them. */
    public static function hasTheKeys(App $app): bool
    {
        $chat = $app->chat;

        return $chat !== null && $app->pane === Pane::Chat
            && $app->viewInFront() === null && $app->modeMenu === null && MenuBar::activeMenu() === 0
            && $chat->pendingPermission() === null && $chat->keyHelp() === null
            && $chat->palette() === null && $chat->sessionPicker() === null && $chat->dirPicker() === null
            && $chat->titleEditor() === null && !$chat->ownsEnter();
    }

    /** The chord $key completes after the leader, or null. */
    private static function chord(string $key): ?string
    {
        return match (strtolower($key)) {
            'c' => 'c',
            'x' => 'x',
            default => null,
        };
    }

    /**
     * The first time $run is named, the second time it is stopped.
     *
     * @return array{0: App, 1: ?object}
     */
    private static function askOrStop(App $app, AgentLiveState $run): array
    {
        $asked = $app->withRunStopAsked($run);

        return $asked !== null ? [$asked, null] : [$app->withoutRunStopAsked(), self::stop($run)];
    }

    /**
     * The stop of $run alone: the cancel of the tool call it runs under, or its
     * own when it is a background run's or a workflow's, which may have no call
     * of this turn.
     */
    private static function stop(AgentLiveState $run): AgentControlMsg|CancelAgentRunMsg
    {
        return $run->isBackground() || $run->isWorkflow()
            ? new AgentControlMsg(AgentControlMsg::CANCEL, [$run->id])
            : new CancelAgentRunMsg($run->parentCallId);
    }
}
