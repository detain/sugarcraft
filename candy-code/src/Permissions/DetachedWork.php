<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\ScheduleTool;
use SugarCraft\Code\Tools\BuiltIn\SendMessageTool;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;

/**
 * Work that would leave a session whose chat channel limits its tools.
 *
 * A {@see ChannelToolScope} lives on the gate of one session in one process. A
 * background daemon, a schedule and another session each build a gate of their
 * own, without it, so work handed to one of them would run unlimited. Such a
 * hand-over is refused; the same work in the foreground keeps the limits.
 */
final class DetachedWork
{
    private const WHY = 'this conversation has the tool limits of a chat channel, and work in another process or session would not keep them';

    private function __construct()
    {
    }

    /** Why $call may not run in a limited session, or null when it stays inside it. */
    public static function refusal(ToolCall $call): ?string
    {
        return match ($call->name) {
            ScheduleTool::NAME => self::WHY . '; do the work now, in this conversation',
            // Without the argument the tool settles where the call runs, and
            // asks {@see backgroundRefusal()} itself.
            TaskTool::NAME, WorkflowTool::NAME => ($call->arguments['background'] ?? null) === true ? self::backgroundRefusal() : null,
            SendMessageTool::NAME => self::leavesTheSession($call->arguments['to'] ?? null)
                ? self::WHY . '; answer here, or do the work in this conversation'
                : null,
            default => null,
        };
    }

    /** What a call is told that would have run in the background. */
    public static function backgroundRefusal(): string
    {
        return self::WHY . '; run it in the foreground: make the same call with background: false';
    }

    private static function leavesTheSession(mixed $to): bool
    {
        return \is_string($to) && str_starts_with(trim($to), SendMessageTool::SESSION_PREFIX);
    }
}
