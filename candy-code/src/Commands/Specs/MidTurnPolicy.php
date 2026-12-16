<?php

declare(strict_types=1);

namespace SugarCraft\Code\Commands\Specs;

/**
 * What a built-in slash command typed while a turn is running does
 * ({@see \SugarCraft\Code\Host\TurnController::midTurnRoute()}), set per
 * command in its `builtin-commands/` spec ({@see BuiltInCommand::withMidTurn()}).
 *
 * The default is {@see Refuse}, so a command added later is refused mid-turn
 * until someone decides otherwise — the same fail-closed rule the read-only
 * allowlist follows. A command file (and an MCP prompt) is a PROMPT, and is
 * queued like one without a policy of its own.
 */
enum MidTurnPolicy: string
{
    /**
     * Runs now, beside the turn: the handler only shows something (UI-only
     * rows, an overlay, a file it writes outside the session) and touches no
     * history the turn is about to append to.
     */
    case Run = 'run';

    /**
     * Waits behind the turn and runs at the next idle boundary, exactly as if
     * typed then: it rewrites history or starts a turn of its own (`/compact`),
     * or only takes effect on the next turn anyway (`/model`).
     */
    case Queue = 'queue';

    /**
     * Refused with the draft kept in the box: destructive or session-switching
     * (`/clear`, `/rewind`, `/undo`, `/new`), so the user should choose the
     * moment rather than have it fire minutes later on a transcript they are
     * reading.
     */
    case Refuse = 'refuse';
}
