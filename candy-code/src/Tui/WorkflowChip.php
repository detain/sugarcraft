<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\WorkflowRunProjection;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Workflows\WorkflowProgress;

/**
 * The status-bar chip for workflow runs executing in the background:
 * `⚙ drive-next-40 · drive 12/40 · 15 running · 3 failed` for one run,
 * `⚙ 2 workflows running` for several.
 *
 * The owner's complaint behind it was "tell when one is running": a run in
 * the daemon leaves the turn at once, so without the chip nothing on screen
 * said a plan was still working, or where it was. It reads only the state the
 * live projection folded on the last background tick
 * ({@see WorkflowRunProjection::progress()}) — never a file — so it is safe to
 * call while painting. Empty when no run is followed, which leaves every
 * other bar byte-unchanged.
 */
final class WorkflowChip
{
    /** The chip's click zone. */
    public const ZONE = 'wf:runs';

    /** The workflow name is clipped to this many characters on the chip. */
    public const NAME_MAX = 24;

    private function __construct()
    {
    }

    /** $progress's one-line summary, its counts worded in the person's language. */
    public static function progressText(WorkflowProgress $progress): string
    {
        return $progress->summary(self::word(...));
    }

    /** How many of $part (optional failed, running, ok, failed, tokens) there are, in the person's language. */
    public static function word(string $part, string $count): string
    {
        return match ($part) {
            'running' => Lang::t('tui.workflow.progress.running', ['count' => $count]),
            'optional failed' => Lang::t('tui.workflow.progress.optional', ['count' => $count]),
            'ok' => Lang::t('tui.workflow.progress.ok', ['count' => $count]),
            'failed' => Lang::t('tui.workflow.progress.failed', ['count' => $count]),
            default => Lang::t('tui.workflow.progress.tokens', ['count' => $count]),
        };
    }

    public static function text(AgentLiveRegistry $registry): string
    {
        $runs = WorkflowRunProjection::of($registry)->progress();
        if ($runs === []) {
            return '';
        }
        if (\count($runs) > 1) {
            return Lang::t('tui.workflow.chip.many', ['count' => \count($runs)]);
        }

        $run = reset($runs);
        $progress = $run['progress'];
        $name = $progress->name !== '' ? $progress->name : preg_replace('/^workflow:\s*/', '', $run['name']);
        $name = mb_strimwidth((string) $name, 0, self::NAME_MAX, '…', 'UTF-8');
        $summary = self::progressText($progress);

        return $summary === ''
            ? Lang::t('tui.workflow.chip.one', ['name' => $name])
            : Lang::t('tui.workflow.chip.stage', ['name' => $name, 'progress' => $summary]);
    }
}
