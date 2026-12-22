<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents\Live;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\HistoryMemo;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\AskOrigin;
use SugarCraft\Code\Role;

/**
 * What a turn in progress is waiting for, which decides what its two figures
 * count ({@see TurnClock}) and what its "thinking" row says.
 *
 * An open prompt is not the answer by itself. A question relayed from a
 * background run is not this turn's at all, and one parallel sub-agent
 * asking leaves the others at work.
 */
enum TurnWait
{
    /** The model: nothing else is open, so its silence means something. */
    case Model;

    /** Work is still going: a tool call or sub-agent the model asked for, or a command of the user's that holds the turn. */
    case Work;

    /** The user: a prompt of this turn is open and nothing else in it works. */
    case User;

    /** What $chat's turn waits for now. In memory: rows, runs and the open prompt. */
    public static function of(Chat $chat): self
    {
        $prompt = $chat->pendingPermission();
        $asked = $prompt !== null && !$chat->permissionRelayed();
        if ($asked && $prompt->pendingAsk === null) {
            // Chat's own tool path parks the whole batch behind the question.
            return self::User;
        }

        $open = self::openCalls($chat);
        if (!$asked) {
            return $open === [] && !$chat->commandHoldsTurn() ? self::Model : self::Work;
        }

        $live = $chat->agentLive();
        [$calls, $runs] = self::working($open, $live);
        $ask = $prompt->pendingAsk;
        if (isset($calls[$ask->toolCallId])) {
            unset($calls[$ask->toolCallId]);
        } elseif ($runs !== []) {
            // A sub-agent asks. One that cannot be named is still one of them.
            $asker = AskOrigin::locate($ask, array_values($open), $live)?->id;
            unset($runs[$asker !== null && isset($runs[$asker]) ? $asker : array_key_last($runs)]);
        }

        return $calls === [] && $runs === [] ? self::User : self::Work;
    }

    /**
     * The turn's calls that have no result yet, by call id. This is asked on
     * every tick and a turn can be thousands of rows long, so the rows since
     * its prompt are walked once per history, kept apart for each chat: two
     * tabs at work would otherwise push each other's answer out.
     *
     * @return array<string, Message>
     */
    private static function openCalls(Chat $chat): array
    {
        return HistoryMemo::remember($chat->agentLive(), 'turn-open-calls', $chat->history, static fn (): array => self::callsWithoutResult($chat->history));
    }

    /**
     * @param list<Message> $history
     *
     * @return array<string, Message>
     */
    private static function callsWithoutResult(array $history): array
    {
        $open = [];
        for ($i = \count($history) - 1; $i >= 0; --$i) {
            $row = $history[$i];
            if ($row->pendingToolCallId !== null) {
                $open[$row->pendingToolCallId] = $row;
            } elseif ($row->role === Role::User && !$row->uiOnly) {
                break;
            }
        }

        return $open;
    }

    /**
     * What of $open is really at work: the calls no run stands for, and the
     * runs under the others that are neither queued, over, nor blocked on a
     * run of their own.
     *
     * @param array<string, Message> $open
     *
     * @return array{0: array<string, true>, 1: array<string, true>} call ids, run ids
     */
    private static function working(array $open, AgentLiveRegistry $live): array
    {
        $calls = [];
        $runs = [];
        foreach (array_keys($open) as $callId) {
            $states = $live->forCall((string) $callId);
            $unfinished = array_filter($states, static fn (AgentLiveState $state): bool => !$state->isFinished());
            if ($unfinished === []) {
                $calls[$callId] = true;
            }
            foreach ($unfinished as $state) {
                if (!$state->isQueued()) {
                    $runs[$state->id] = true;
                }
            }
        }
        if ($runs === []) {
            return [$calls, []];
        }

        $blocked = [];
        // Oldest first, so a run's parent is known before the run.
        foreach ($live->all() as $state) {
            $parent = $state->parentAgentId;
            if ($parent !== null && isset($runs[$parent]) && $state->isRunning()) {
                $runs[$state->id] = true;
                $blocked[$parent] = true;
            }
        }

        return [$calls, array_diff_key($runs, $blocked)];
    }
}
