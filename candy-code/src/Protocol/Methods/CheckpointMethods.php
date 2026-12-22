<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Host\CheckpointPrompts;
use SugarCraft\Code\Host\Commands\Checkpoints;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * `checkpoints.*`: where a session can be rewound to, for a client that offers
 * the choice instead of asking for a count. The rewind itself is
 * `command.exec` of `/rewind --to <messageId>`.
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
    }

    /** @return array{items: list<array{index: int, messageId: string, prompt: string, createdAt: string, files: bool}>} */
    private static function list(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $store = $call->server->store();
        if ($store === null) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'this server has no session store', 'no_store');
        }

        return ['items' => \array_map(static fn (array $checkpoint): array => [
            'index' => $checkpoint['index'],
            'messageId' => $checkpoint['messageId'],
            'prompt' => \mb_substr($checkpoint['prompt'], 0, self::PROMPT_CHARS),
            'createdAt' => $checkpoint['createdAt'],
            'files' => WorkspaceCheckpointer::isCaptured(Checkpoints::checkpointWorkspace($checkpoint['state'])),
        ], CheckpointPrompts::of($store, $sessionId, $call->host($sessionId)->history()))];
    }
}
