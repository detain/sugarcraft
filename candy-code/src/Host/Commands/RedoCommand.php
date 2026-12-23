<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Host\ChatTextRefused;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * `/redo` (item 3.A-2) — step forward one checkpoint over what `/rewind` or
 * `/undo` set aside, back to where the first of them started. The
 * conversation always moves. Moved out of `Chat` in roadmap O-2h.
 *
 * THE FILES MOVE ONLY WHEN THEY ARE WHERE THE CONVERSATION IS: they must match
 * the snapshot of the checkpoint being left, which is true after `/undo` or
 * `/rewind --both` and false after a conversation-only rewind (the files never
 * went back) or once they have been edited since. Moving them in any other
 * case would overwrite work the redo knows nothing about, so they are left
 * alone and the reply says why.
 *
 * THE LAST THING DONE COMES BACK FIRST. The files a `/rewind --files` wrote over
 * are put back, with the conversation left as it is, ahead of the stack when
 * that was the later of the two, else once the stack has no step left: put back
 * sooner, they would no longer be the files the stack's steps start from. The
 * same rule holds for them: only while they still are what that restore made
 * them. If they are not, a step of the conversation is still taken.
 */
final class RedoCommand implements HostCommand
{
    public function run(CommandContext $context, string $text): CommandResult
    {
        $text = '/redo';
        $refusal = Checkpoints::refusal($context, $text);
        if ($refusal !== null) {
            return $refusal;
        }
        $store = Checkpoints::store($context);
        $sessionId = (string) $context->sessionId;

        try {
            $store->refuseNewerFormat($sessionId);
            $stack = $store->redoStack($sessionId);
            $kept = $store->keptFiles($sessionId);
            $further = \count($stack) >= 2;
            if ($kept !== null && (!$further || $kept['index'] > $stack[\count($stack) - 1]['index'])) {
                $reply = self::putFilesBack($context, $kept, $further);
                if ($reply !== null) {
                    return CommandResult::reply($text, $reply);
                }
            }
            if (!$further) {
                return CommandResult::reply($text, Lang::t('host.redo.nothing'));
            }
            [$from, $to] = [$stack[0], $stack[1]];
            // The files first: a failure half way must leave the row that holds
            // the rest of them in place, for another /redo.
            $filesNote = '';
            $left = false;
            if (WorkspaceCheckpointer::isCaptured($from['workspace']) && \is_array($from['workspace'])) {
                if (!WorkspaceCheckpointer::isCaptured($to['workspace']) || !\is_array($to['workspace'])) {
                    $filesNote = Lang::t('host.checkpoint.files_left', ['reason' => Checkpoints::noSnapshotReason($to['workspace'])]);
                } else {
                    Checkpoints::holdFiles($context, $to['workspace']);
                    $result = $store->workspaceCheckpointer($context->projectRoot())
                        ->restore($to['workspace'], $from['workspace'], [...array_column($stack, 'workspace'), ...$store->checkpointWorkspaces($sessionId)]);
                    if ($result['status'] === WorkspaceCheckpointer::STATUS_FAILED) {
                        return CommandResult::reply($text, Checkpoints::fileRestoreReport($result));
                    }
                    $filesNote = match ($result['status']) {
                        'restored' => ' ' . Checkpoints::fileRestoreReport($result),
                        'unchanged' => '',
                        WorkspaceCheckpointer::STATUS_CHANGED => Lang::t('host.redo.files_drifted'),
                        default => Lang::t('host.checkpoint.files_left', ['reason' => $result['reason']]),
                    };
                    $left = !\in_array($result['status'], ['restored', 'unchanged'], true);
                }
            }

            $step = $store->redoCheckpoint($sessionId, $left ? $from['workspace'] : null);
            if ($step === null) {
                return CommandResult::reply($text, Lang::t('host.redo.nothing'));
            }

            [$messages, $draft, $cursor, $chips, $chipCount] = Checkpoints::checkpointChatState($step['state']);
            $restored = max(0, Checkpoints::agentVisibleCount($messages) - Checkpoints::agentVisibleCount($context->history));
            $response = $step['tip']
                ? Lang::t('host.redo.to_tip', ['count' => $restored]) . $filesNote
                    . (!$left && $kept !== null ? Lang::t('host.redo.again') : '')
                : Lang::t('host.redo.to_checkpoint', ['count' => $restored, 'index' => $step['index']]) . $filesNote
                    . Lang::t('host.redo.again');

            return Checkpoints::restored($messages, $draft, $cursor, $text, $response, $chips, $chipCount);
        } catch (ChatTextRefused $refused) {
            throw $refused;
        } catch (\Throwable $e) {
            return CommandResult::errorReply($text, Lang::t('host.redo.error', ['error' => $e->getMessage()]));
        }
    }

    /**
     * The files as they were before the last restore, put back; null when they
     * must stay and the conversation still has a step to take ($further).
     *
     * @param array{index: int, workspace: array<string, mixed>, restoredTo: array<string, mixed>} $kept
     */
    private static function putFilesBack(CommandContext $context, array $kept, bool $further): ?string
    {
        $store = Checkpoints::store($context);
        Checkpoints::holdFiles($context, $kept['workspace']);
        $result = $store->workspaceCheckpointer($context->projectRoot())->restore($kept['workspace'], $kept['restoredTo']);
        if (!\in_array($result['status'], ['restored', 'unchanged'], true)) {
            return match (true) {
                $result['status'] === WorkspaceCheckpointer::STATUS_FAILED => Checkpoints::fileRestoreReport($result),
                $further => null,
                $result['status'] === WorkspaceCheckpointer::STATUS_CHANGED => Lang::t('host.redo.files_changed'),
                default => Lang::t('host.checkpoint.nothing_restored', ['reason' => $result['reason']]),
            };
        }
        $store->dropKeptFiles((string) $context->sessionId, $kept['index']);

        return Lang::t('host.redo.files', ['written' => $result['written'], 'deleted' => $result['deleted']])
            . ($further || $store->keptFiles((string) $context->sessionId) !== null ? Lang::t('host.redo.again') : '');
    }
}
