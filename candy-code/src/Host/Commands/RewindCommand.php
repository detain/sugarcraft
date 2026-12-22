<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Lang;

/**
 * `/rewind [n] [--chat|--files|--both]` — restore an earlier checkpoint: the
 * conversation, the project's files (item 3.A-2), or both (moved out of
 * `Chat::handleRewindCommand()` in roadmap O-2h).
 *
 * `--to <message-id>` names the prompt to go back to before instead of
 * counting, for a client that has the transcript on screen.
 *
 * `[n]` counts checkpoints back, `1` when omitted. The scope word may come
 * before or after it, once. Anything else is answered with usage and rewinds
 * NOTHING: the old `(int)` cast clamped to 1, so `/rewind last`,
 * `/rewind help`, `/rewind -2` and `/rewind:all` each performed a one-step
 * rewind — a destructive command run on input that asked for something else
 * (audit 15b-22).
 *
 * A CONVERSATION REWIND CAN BE UNDONE: the rows it steps over go onto the redo
 * stack instead of being deleted (`EnhancedSessionStore::restoreCheckpoint()`),
 * and {@see RedoCommand} walks back up it until the next prompt is sent.
 * `--files` alone touches no row of it, but saves the files it is about to
 * overwrite, which {@see RedoCommand} puts back first.
 */
final class RewindCommand implements HostCommand
{
    /** The scope words, Cline's and Claude Code's three choices. */
    public const SCOPES = ['--chat' => 'chat', '--files' => 'files', '--both' => 'both'];

    public function run(CommandContext $context, string $text): CommandResult
    {
        $refusal = Checkpoints::refusal($context, $text);
        if ($refusal !== null) {
            return $refusal;
        }

        $stepsBack = null;
        $scope = null;
        $messageId = null;
        $words = CommandText::words($text);
        while ($words !== []) {
            $word = array_shift($words);
            if ($word === '--to' && $messageId === null && $words !== []) {
                $messageId = array_shift($words);
                continue;
            }
            if ($scope === null && isset(self::SCOPES[$word])) {
                $scope = self::SCOPES[$word];
                continue;
            }
            if ($stepsBack === null && ctype_digit($word) && (int) $word >= 1) {
                $stepsBack = (int) $word;
                continue;
            }

            return CommandResult::reply($text, Lang::t('host.rewind.usage'));
        }

        $index = null;
        if ($messageId !== null) {
            if ($stepsBack !== null) {
                return CommandResult::reply($text, Lang::t('host.rewind.usage'));
            }
            $checkpoint = Checkpoints::takenFor($context, $messageId);
            if ($checkpoint === null) {
                return CommandResult::errorReply('/rewind', Lang::t('host.rewind.no_such_prompt'));
            }
            ['index' => $index, 'steps' => $stepsBack] = $checkpoint;
            // Echoed as the count it came to: an id says nothing to a reader.
            $text = '/rewind ' . $stepsBack . ' --' . ($scope ?? 'chat');
        }

        return match ($scope ?? 'chat') {
            'files' => Checkpoints::rewindFiles($context, $text, $stepsBack ?? 1, $index),
            'both' => Checkpoints::rewindConversation($context, $text, $stepsBack ?? 1, true),
            default => Checkpoints::rewindConversation($context, $text, $stepsBack ?? 1, false),
        };
    }
}
