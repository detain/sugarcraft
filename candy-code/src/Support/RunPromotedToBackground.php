<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * Thrown at a cooperative stop point when the user moved a running delegated
 * run to the background (roadmap P-E3, `Ctrl+X b` in the Agent View) — at
 * its next tool start or provider step, the same points a soft cancel stops
 * at ({@see ToolCallCancelled}), or at the next streamed chunk of the reply
 * the run is waiting for, which it abandons for the background session to
 * ask again; never inside a tool. The run's failure boundary in
 * {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool} saves it resumable and
 * hands it to a background session that continues the same conversation,
 * so the delegating `Task` call returns at once.
 */
final class RunPromotedToBackground extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('moved to the background by the user');
    }
}
