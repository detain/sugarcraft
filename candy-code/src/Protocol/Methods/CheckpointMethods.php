<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Host\CheckpointPrompts;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Session\EnhancedSessionStore;

/**
 * `checkpoints.*`: where a session can be rewound to, and what that would do to
 * the files, for a client that offers the choice instead of asking for a count.
 * The rewind itself is `command.exec` of `/rewind --to <messageId>`.
 */
final class CheckpointMethods
{
    /** The most of a prompt one row carries: enough to tell it from its neighbors. */
    public const PROMPT_CHARS = 200;

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('checkpoints.list', Scope::Read, 'The prompts a session can be rewound to, newest first.', self::list(...)));
        $registry->add(MethodSpec::new('checkpoints.changes', Scope::Read, 'How many of the project\'s files a rewind to one prompt would overwrite and delete.', self::changes(...)));
    }

    /** @return array{items: list<array{index: int, messageId: string, prompt: string, createdAt: string, files: bool}>} */
    private static function list(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $store = self::store($call);
        $workspaces = $store->checkpointWorkspaces($sessionId);
        $checkpointer = $store->workspaceCheckpointer(FilesMethods::root($call));

        return ['items' => \array_map(static fn (array $checkpoint): array => [
            'index' => $checkpoint['index'],
            'messageId' => $checkpoint['messageId'],
            'prompt' => \mb_substr($checkpoint['prompt'], 0, self::PROMPT_CHARS),
            'createdAt' => $checkpoint['createdAt'],
            'files' => $checkpointer->refusalOf($workspaces[$checkpoint['index']] ?? null) === null,
        ], CheckpointPrompts::of($store, $sessionId, $call->host($sessionId)->history()))];
    }

    /**
     * Both counts are null when they cannot be known: the checkpoint is gone,
     * holds no snapshot of this project, or could not be restored now.
     *
     * @return array{overwritten: int|null, deleted: int|null}
     */
    private static function changes(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $messageId = $params->string('messageId');
        $store = self::store($call);
        $changes = null;
        foreach (CheckpointPrompts::of($store, $sessionId, $call->host($sessionId)->history()) as $checkpoint) {
            if ($checkpoint['messageId'] === $messageId) {
                $workspace = $store->checkpointWorkspaces($sessionId)[$checkpoint['index']] ?? null;
                $changes = $workspace === null ? null : $store->workspaceCheckpointer(FilesMethods::root($call))->changes($workspace);
                break;
            }
        }
        if (!\is_array($changes)) {
            return ['overwritten' => null, 'deleted' => null];
        }
        $deleted = \count(\array_filter($changes, static fn (array $change): bool => $change[0] === 'A'));

        return ['overwritten' => \count($changes) - $deleted, 'deleted' => $deleted];
    }

    private static function store(CallContext $call): EnhancedSessionStore
    {
        return $call->server->store()
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this server has no session store', 'no_store');
    }
}
