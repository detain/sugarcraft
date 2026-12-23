<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\ChatTextRefused;
use SugarCraft\Code\Host\CheckpointPrompts;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * What `/rewind`, `/undo`, `/redo` and `/diff` share (item 3.A-2; moved out of
 * `Chat` in roadmap O-2h): the refusal when a session cannot hold
 * checkpoints, the conversation and file rewinds, and the reading of a
 * checkpoint's stored state.
 *
 * The git work runs synchronously, as it did in `Chat::update()`. Making it
 * asynchronous (a Cmd and a result Msg) is the W4-d follow-up; this seam is
 * where it lands, since both drivers already apply a command's result.
 */
final class Checkpoints
{
    private function __construct()
    {
    }

    /**
     * Why a checkpoint command cannot run here, or null when it can: no store,
     * a store without checkpoints, or no session.
     */
    public static function refusal(CommandContext $context, string $text): ?CommandResult
    {
        if ($context->sessionStore === null) {
            return CommandResult::errorReply($text, Lang::t('host.checkpoint.no_store'));
        }

        if (!$context->sessionStore instanceof EnhancedSessionStore) {
            return CommandResult::reply($text, Lang::t('host.checkpoint.unsupported_store'));
        }

        if ($context->sessionId === null) {
            return CommandResult::errorReply($text, Lang::t('host.checkpoint.no_session'));
        }

        return null;
    }

    /**
     * The checkpoint taken for the prompt $messageId names, or null when it has
     * none: it is not a prompt, its checkpoint was pruned, or it is gone.
     * Call after {@see refusal()}.
     *
     * @return array{index: int, steps: int}|null
     */
    public static function takenFor(CommandContext $context, string $messageId): ?array
    {
        foreach (CheckpointPrompts::of(self::store($context), (string) $context->sessionId, $context->history) as $checkpoint) {
            if ($checkpoint['messageId'] === $messageId) {
                return ['index' => $checkpoint['index'], 'steps' => $checkpoint['steps']];
            }
        }

        return null;
    }

    /**
     * Rewind the conversation $stepsBack checkpoints — and, with $withFiles,
     * the files to that checkpoint's snapshot. Call after {@see refusal()}.
     *
     * WITH FILES, NOTHING MOVES UNLESS BOTH CAN: a snapshot whose restore would
     * be refused (HEAD has moved since — restoring would silently undo those
     * commits, Cline's rule — the repository is gone, or the files as they are
     * now cannot be saved first) refuses the whole command before the
     * conversation is touched. A checkpoint that simply has
     * no snapshot (taken in the home directory, a failed capture) still
     * rewinds the conversation and says why the files stayed.
     *
     * WITHOUT, THE FILE RESTORE IS OFFERED ONLY WHEN IT WOULD CHANGE SOMETHING
     * (Zed): the reply names how many files differ and the command that puts
     * them back, and says nothing about files that already match.
     */
    public static function rewindConversation(CommandContext $context, string $text, int $stepsBack, bool $withFiles): CommandResult
    {
        $store = self::store($context);
        $sessionId = (string) $context->sessionId;

        try {
            $checkpoints = $store->listCheckpoints($sessionId, $stepsBack);
            if ($checkpoints === []) {
                return CommandResult::reply($text, Lang::t('host.checkpoint.none'));
            }
            $target = $checkpoints[min($stepsBack, \count($checkpoints)) - 1];
            $targetIndex = (int) $target['index'];
            $workspace = self::checkpointWorkspace($target['state_data']);
            $checkpointer = $store->workspaceCheckpointer($context->projectRoot());
            $captured = WorkspaceCheckpointer::isCaptured($workspace);

            // The files first, so that a refusal leaves the conversation where it
            // is, and a crash in between leaves them for /redo to put back.
            $filesNote = '';
            $kept = null;
            if ($withFiles && !$captured) {
                $filesNote = Lang::t('host.checkpoint.files_left', ['reason' => self::noSnapshotReason($workspace)]);
            } elseif ($withFiles && \is_array($workspace)) {
                [$result, $kept] = self::restoreFiles($context, $workspace, $store->redoStack($sessionId)[0]['workspace'] ?? null);
                if (\in_array($result['status'], [WorkspaceCheckpointer::STATUS_REFUSED, WorkspaceCheckpointer::STATUS_CHANGED], true)) {
                    return CommandResult::reply(
                        $text,
                        Lang::t('host.checkpoint.files_unrestorable', [
                            'index' => $targetIndex,
                            'reason' => $result['reason'],
                            'steps' => $stepsBack,
                        ]),
                    );
                }
                if ($result['status'] === WorkspaceCheckpointer::STATUS_FAILED) {
                    return CommandResult::reply($text, self::fileRestoreReport($result) . Lang::t('host.checkpoint.files_redo_hint'));
                }
                $filesNote = ' ' . self::fileRestoreReport($result);
            }

            $state = $store->restoreCheckpoint($sessionId, $targetIndex, self::redoTipState($context), $context->root, $kept);
            if ($state === null) {
                return CommandResult::reply($text, Lang::t('host.checkpoint.not_found', ['index' => $targetIndex]));
            }

            if (!$withFiles && $captured && \is_array($workspace)) {
                $changes = $checkpointer->changes($workspace);
                if (\is_array($changes) && $changes !== []) {
                    $filesNote = Lang::t(
                        \count($changes) === 1 ? 'host.checkpoint.files_differ.one' : 'host.checkpoint.files_differ.other',
                        ['count' => \count($changes)],
                    );
                }
            }

            [$messages, $draft, $cursor, $chips, $chipCount] = self::checkpointChatState($state);
            // Counted AFTER the legacy trim, so "Rewound N" is the rows the
            // restore really took away: the prompt, its reply and everything
            // the turn added in between.
            $rewound = \count($context->history) - \count($messages);
            $response = Lang::t('host.checkpoint.rewound', ['count' => $rewound, 'index' => $targetIndex]) . $filesNote
                . Lang::t('host.checkpoint.redo_hint');

            return self::restored($messages, $draft, $cursor, $text, $response, $chips, $chipCount);
        } catch (ChatTextRefused $refused) {
            throw $refused;
        } catch (\Throwable $e) {
            return CommandResult::errorReply($text, Lang::t('host.checkpoint.error', ['error' => $e->getMessage()]));
        }
    }

    /**
     * `/rewind [n] --files` — put the files back to checkpoint n's snapshot and
     * leave the conversation, and every checkpoint row, as it is. $index names
     * the checkpoint outright when $stepsBack came from a live one: right after
     * a rewind this count starts one earlier ({@see fileCheckpointPositions()}).
     */
    public static function rewindFiles(CommandContext $context, string $text, int $stepsBack, ?int $index = null): CommandResult
    {
        $store = self::store($context);

        try {
            $positions = self::fileCheckpointPositions($store, (string) $context->sessionId, $stepsBack + ($index === null ? 0 : 1));
            if ($positions === []) {
                return CommandResult::reply($text, Lang::t('host.checkpoint.none'));
            }
            $named = $index === null ? false : array_search($index, array_column($positions, 'index'), true);
            $target = $positions[$named === false ? min($stepsBack, \count($positions)) - 1 : $named];
            if (!WorkspaceCheckpointer::isCaptured($target['workspace'])) {
                return CommandResult::reply(
                    $text,
                    Lang::t('host.checkpoint.no_file_snapshot', [
                        'index' => $target['index'],
                        'reason' => self::noSnapshotReason($target['workspace']),
                    ]),
                );
            }

            [$result] = self::restoreFiles($context, $target['workspace']);
            $response = match ($result['status']) {
                'restored' => Lang::t('host.checkpoint.files_restored_to', [
                    'index' => $target['index'],
                    'written' => $result['written'],
                    'deleted' => $result['deleted'],
                ]) . Lang::t('host.checkpoint.files_redo_hint'),
                'unchanged' => Lang::t('host.checkpoint.files_already_match', ['index' => $target['index']]),
                WorkspaceCheckpointer::STATUS_FAILED => self::fileRestoreReport($result) . Lang::t('host.checkpoint.files_redo_hint'),
                default => Lang::t('host.checkpoint.nothing_restored', ['reason' => $result['reason']]),
            };

            return CommandResult::reply($text, $response);
        } catch (ChatTextRefused $refused) {
            throw $refused;
        } catch (\Throwable $e) {
            return CommandResult::errorReply($text, Lang::t('host.checkpoint.error', ['error' => $e->getMessage()]));
        }
    }

    /**
     * Restore the files to $workspace once they are saved as they are now, for
     * `/redo`: they may hold edits no turn made, which nothing else keeps. Not
     * saved is refused. $heldBy is a snapshot that may hold them already.
     *
     * @param array<string, mixed> $workspace
     * @param array<string, mixed>|null $heldBy
     * @return array{0: array{status: string, written: int, deleted: int, reason: string}, 1: int|null}
     *         the outcome, and the index of the row the files were saved in, if one was
     */
    private static function restoreFiles(CommandContext $context, array $workspace, ?array $heldBy = null): array
    {
        $store = self::store($context);
        $sessionId = (string) $context->sessionId;
        $store->refuseNewerFormat($sessionId);
        $checkpointer = $store->workspaceCheckpointer($context->projectRoot());
        $changes = $checkpointer->changes($workspace);
        if (!\is_array($changes) || $changes === []) {
            return [['status' => \is_string($changes) ? WorkspaceCheckpointer::STATUS_REFUSED : 'unchanged', 'written' => 0, 'deleted' => 0, 'reason' => \is_string($changes) ? $changes : ''], null];
        }
        self::holdFiles($context, $workspace, $changes);
        if ($heldBy !== null && $checkpointer->holdsTheFiles($heldBy, $workspace)) {
            return [$checkpointer->restore($workspace, $heldBy), null];
        }

        $saved = $store->keepFiles($sessionId, self::redoTipState($context), $context->projectRoot(), $workspace);
        if (!WorkspaceCheckpointer::isCaptured($saved)) {
            $reason = Lang::t('host.checkpoint.unsaved', ['reason' => (string) ($saved['reason'] ?? '')]);

            return [['status' => WorkspaceCheckpointer::STATUS_REFUSED, 'written' => 0, 'deleted' => 0, 'reason' => $reason], null];
        }
        $kept = $store->keptFiles($sessionId)['index'] ?? null;
        $result = $checkpointer->restore($workspace, $saved);
        if ($kept !== null && !\in_array($result['status'], ['restored', WorkspaceCheckpointer::STATUS_FAILED], true)) {
            $store->dropKeptFiles($sessionId, $kept);
            $kept = null;
        }

        return [$result, $kept];
    }

    /**
     * Hold a chat's sender to every file a restore of $workspace rewrites or
     * deletes, before the first one is touched.
     *
     * @param array<string, mixed> $workspace
     * @param list<array{0: string, 1: string}>|null $changes {@see WorkspaceCheckpointer::changes()}, when it was asked already
     * @throws ChatTextRefused
     */
    public static function holdFiles(CommandContext $context, array $workspace, ?array $changes = null): void
    {
        if ($context->chat === null) {
            return;
        }
        $changes ??= self::store($context)->workspaceCheckpointer($context->projectRoot())->changes($workspace);
        foreach (\is_array($changes) ? $changes : [] as [, $path]) {
            $context->entryToReplace($workspace['workTree'] . '/' . $path);
        }
    }

    /**
     * The checkpoints `/rewind --files` and `/diff` count back through, newest
     * first, at most $limit of them: the checkpoint the conversation is
     * rewound to, when it is (the redo stack's lowest row), then the live
     * ones. So right after `/rewind`, `/rewind --files` is "the files of the
     * checkpoint you just rewound to" — what the rewind's reply offers.
     *
     * @return list<array{index: int, workspace: array<string, mixed>|null}>
     */
    public static function fileCheckpointPositions(EnhancedSessionStore $store, string $sessionId, int $limit): array
    {
        $positions = [];
        $stack = $store->redoStack($sessionId);
        if (\count($stack) >= 2) {
            $positions[] = ['index' => $stack[0]['index'], 'workspace' => $stack[0]['workspace']];
        }
        if (\count($positions) < $limit) {
            foreach ($store->checkpointWorkspaces($sessionId, $limit - \count($positions)) as $index => $workspace) {
                $positions[] = ['index' => $index, 'workspace' => $workspace];
            }
        }

        return $positions;
    }

    /**
     * The state `/redo` returns to last: the conversation as it stands now,
     * stored in the pre-turn shape a checkpoint has, with an empty draft (the
     * box holds the command that is rewinding).
     *
     * @return array<string, mixed>
     */
    public static function redoTipState(CommandContext $context): array
    {
        $state = [
            'messages' => CompactionService::withoutContextReminders($context->history),
            TurnController::CHECKPOINT_PRE_TURN_KEY => true,
            'inputBuf' => '',
            'inputCursor' => null,
            'inFlight' => false,
            'agentContext' => [
                'currentSessionId' => $context->sessionId,
            ],
        ];

        return $context->sessionStore instanceof EnhancedSessionStore && $context->sessionId !== null
            ? CheckpointPrompts::stamp($context->sessionStore, $context->sessionId, $state)
            : $state;
    }

    /**
     * The workspace outcome a decoded checkpoint state carries, if any.
     *
     * @return array<string, mixed>|null
     */
    public static function checkpointWorkspace(mixed $state): ?array
    {
        if (!\is_array($state)) {
            return null;
        }
        $key = EnhancedSessionStore::CHECKPOINT_WORKSPACE_KEY;
        $workspace = $state[$key] ?? $state['state_data'][$key] ?? null;

        return \is_array($workspace) ? $workspace : null;
    }

    /** @param array<string, mixed>|null $workspace */
    public static function noSnapshotReason(?array $workspace): string
    {
        $reason = \is_string($workspace['reason'] ?? null) ? $workspace['reason'] : null;

        return $reason === null
            ? Lang::t('host.checkpoint.no_snapshot')
            : Lang::t('host.checkpoint.no_snapshot_because', ['reason' => $reason]);
    }

    /** @param array{status: string, written: int, deleted: int, reason: string} $result */
    public static function fileRestoreReport(array $result): string
    {
        return match ($result['status']) {
            'restored' => Lang::t('host.checkpoint.files_restored', [
                'written' => $result['written'],
                'deleted' => $result['deleted'],
            ]),
            'unchanged' => Lang::t('host.checkpoint.files_match'),
            default => Lang::t('host.checkpoint.files_unrestored', ['reason' => $result['reason']]),
        };
    }

    /**
     * The messages, draft and caret a checkpoint state restores — plus the
     * chip payloads captured beside the draft (ISS-051 review fix; empty for
     * chip-less and pre-fix checkpoints) and the counter that issued them.
     *
     * @param array<string, mixed> $state
     * @return array{0: list<Message>, 1: string, 2: ?int, 3: array<string, string>, 4: int}
     */
    public static function checkpointChatState(array $state): array
    {
        $messages = $state['state_data']['messages'] ?? $state['messages'] ?? [];
        // Raw arrays become Message objects, healing any placeholder whose tool
        // call died with the checkpointing process (§1 E7).
        $messages = array_map(
            static fn (array $msg): Message => Chat::reviveCheckpointMessage($msg),
            \is_array($messages) ? array_values($messages) : [],
        );
        $messages = CheckpointPrompts::reidentified($messages, \is_array($state['state_data'] ?? null) ? $state['state_data'] : $state);
        $draft = $state['state_data']['inputBuf'] ?? $state['inputBuf'] ?? '';
        $draft = \is_string($draft) ? $draft : '';
        // E4: the caret offset the checkpoint captured, as a flat codepoint
        // offset; absent (null) for hand-saved or pre-E4 checkpoints, which
        // restore with the caret at the end.
        $cursor = $state['state_data']['inputCursor'] ?? $state['inputCursor'] ?? null;

        // AN OLDER CHECKPOINT STILL ENDS ON THE PROMPT ITS DRAFT RE-SEEDS (audit
        // SES-1): before the save side learned to store the pre-turn
        // transcript, every auto-save serialised the history WITH the user's
        // line, so restoring one as-is leaves the prompt in the transcript and
        // in the box at once — Enter sends it twice. Only when the checkpoint
        // lacks the pre-turn marker: in a current one a trailing user row equal
        // to the draft is a real earlier turn (the same prompt sent twice).
        $key = TurnController::CHECKPOINT_PRE_TURN_KEY;
        $preTurnShape = ($state['state_data'][$key] ?? $state[$key] ?? false) === true;
        if (!$preTurnShape) {
            $messages = self::withoutLegacyTrailingPrompt($messages, $draft);
        }

        // ISS-051 (review fix): the chip map rides the checkpoint, filtered to
        // string payloads — a hand-mangled or foreign state contributes chips
        // nothing matches, never garbage the model would read.
        $rawChips = $state['state_data']['pasteChips'] ?? $state['pasteChips'] ?? [];
        $chips = \is_array($rawChips)
            ? array_filter(
                $rawChips,
                static fn (mixed $v, string|int $k): bool => \is_string($k) && \is_string($v),
                \ARRAY_FILTER_USE_BOTH,
            )
            : [];
        $rawCounter = $state['state_data']['pasteCounter'] ?? $state['pasteCounter'] ?? 0;

        return [$messages, $draft, \is_int($cursor) ? $cursor : null, $chips, \is_int($rawCounter) ? $rawCounter : 0];
    }

    /**
     * A checkpoint's conversation restored, its draft offered back, and the
     * command and its reply appended as UI-only rows.
     *
     * @param list<Message> $messages
     * @param array<string, string> $pasteChips the chip payloads stored beside the draft (ISS-051)
     */
    public static function restored(
        array $messages,
        string $draft,
        ?int $cursor,
        string $text,
        string $response,
        array $pasteChips = [],
        int $pasteCounter = 0,
    ): CommandResult {
        return CommandResult::reply($text, $response)
            ->withEffect(CommandEffect::restoreCheckpoint($messages, $draft, $cursor, $pasteChips === [] ? null : $pasteChips, $pasteCounter));
    }

    /** @param list<Message> $messages */
    public static function agentVisibleCount(array $messages): int
    {
        return \count(array_filter($messages, static fn (Message $message): bool => !$message->uiOnly));
    }

    /**
     * $text in a Markdown code fence one backtick longer than the longest run
     * inside it, so a patch that itself contains a fence cannot close this one
     * early.
     */
    public static function fenced(string $text, string $info): string
    {
        $longest = 0;
        if (preg_match_all('/`+/', $text, $runs) > 0) {
            foreach ($runs[0] as $run) {
                $longest = max($longest, \strlen($run));
            }
        }
        $fence = str_repeat('`', max(3, $longest + 1));

        return $fence . $info . "\n" . $text . "\n" . $fence;
    }

    /**
     * A pre-SES-1 checkpoint's $messages with the prompt it was taken for cut
     * off the end.
     *
     * That save serialised the dispatched history, whose tail was
     * `[...notes, user prompt, 70% reminder?]`, so the prompt is the last user
     * row and only system rows can follow it. It is dropped together with
     * those followers only when its content is exactly the restored draft —
     * trimmed, the way a submit trims it — so a checkpoint that does not end on
     * its own prompt is restored untouched.
     *
     * @param list<Message> $messages
     * @return list<Message>
     */
    public static function withoutLegacyTrailingPrompt(array $messages, string $draft): array
    {
        $prompt = trim($draft);
        if ($prompt === '') {
            return $messages;
        }

        $messages = array_values($messages);
        for ($i = \count($messages) - 1; $i >= 0; $i--) {
            $message = $messages[$i];
            if ($message->role === Role::System) {
                continue;
            }

            return $message->role === Role::User && $message->content === $prompt
                ? \array_slice($messages, 0, $i)
                : $messages;
        }

        return $messages;
    }

    /** The store a checkpoint command reads — {@see refusal()} has vouched for it. */
    public static function store(CommandContext $context): EnhancedSessionStore
    {
        $store = $context->sessionStore;
        if (!$store instanceof EnhancedSessionStore) {
            throw new \LogicException('A checkpoint command needs an EnhancedSessionStore; ask refusal() first.');
        }

        return $store;
    }
}
