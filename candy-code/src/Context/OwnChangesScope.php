<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\ReadLedger;

/**
 * Decides whose changes the turn-context git section shows: the whole
 * working tree, or only the files this session's write tools changed.
 *
 * WHY. Background sub-agents write to the same working tree as the session
 * that launched them. While they run, the whole-tree status and diffs are
 * mostly their unfinished edits, re-sent on every step of the parent and easy
 * for it to take as its own work (or as finished work). So while any
 * background session is active the section is limited to the paths the
 * session's {@see ReadLedger} recorded as written
 * ({@see EnvironmentBlock::withOwnChanges()}); with none running it shows
 * the whole tree as it always has, since then every change is either this
 * session's or the user's own.
 *
 * WHERE "RUNNING" COMES FROM. The background supervisor the `Task` tool spawns
 * through. Its session table is read rather than the index records, because
 * the turn runs in a forked child and the index's owner check names the
 * parent process: the child's copy of the table still holds every session
 * that was running when the turn started, plus the ones the turn spawned.
 * A session that ends mid-turn keeps the filter on until the turn ends, the
 * conservative side of the error.
 */
final class OwnChangesScope
{
    private function __construct()
    {
    }

    /**
     * The paths the git section is limited to, or null for the whole tree:
     * null when no background session is active, or when there is no ledger
     * to say what this session wrote.
     *
     * @param iterable<mixed> $tools the session's tools
     *
     * @return list<string>|null
     */
    public static function of(iterable $tools): ?array
    {
        $ledger = null;
        $backgroundActive = false;
        foreach ($tools as $tool) {
            if ($tool instanceof TaskTool && !$backgroundActive) {
                $supervisor = $tool->backgroundSupervisor();
                $backgroundActive = $supervisor !== null && $supervisor->activeSessions() !== [];
            }
        }
        if ($backgroundActive) {
            $ledger = ReadLedger::in($tools);
        }

        return $ledger?->writtenPaths();
    }
}
