<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * The `isolation: worktree` machinery, shared by its two consumers (G2,
 * wf-g2g3): {@see TaskTool} for delegated sub-agent runs and
 * {@see EngineExecutor} for workflow stage runs. One copy on purpose — a
 * stage that declares isolation must land in exactly the same kind of tree,
 * with exactly the same refuse-not-degrade law and the same result note,
 * as a delegation that declares it.
 *
 * The law both consumers obey: a run that asks for a worktree and cannot
 * get one is NOT started in the shared checkout. The refusal is the result;
 * the run's work never silently degrades into the user's tree. At the end
 * of an isolated run, a tree nothing was made in is removed. Any other tree is
 * kept, and the note says where, on which branch and what it holds, so the
 * driver (a model reading a Task result, or a workflow reading stage output)
 * can find the work and a resume finds its files.
 */
final class WorktreeIsolation
{
    private function __construct()
    {
    }

    /**
     * The git worktree an `isolation: worktree` run works in (roadmap 4.9):
     * the one its suspension kept when it is still there, else a new one for
     * this run. Answers it, or null and why the run cannot be isolated.
     *
     * The answer carries the run's private scratch directory
     * ({@see WorktreeManager::scratchPath()}) under `scratch`, or null when it
     * could not be created: a run without scratch still runs isolated, it
     * just has nowhere outside the tree to write. `gone` is what the run has
     * to be told about the tree it goes on in, empty when nothing is missing.
     *
     * @return array{0: array{id: string, path: string, scratch: ?string, gone: string}|null, 1: string}
     */
    public static function enter(?WorktreeManager $manager, string $agentName, string $subAgentId, mixed $kept): array
    {
        if ($manager === null) {
            return [null, sprintf(
                'agent "%s" declares `isolation: worktree`, but this session has no worktree manager, so the run'
                . ' cannot be isolated and was not started; remove `isolation:` from the preset, or delegate from'
                . ' a session launched in a git checkout',
                $agentName,
            )];
        }
        if (\is_string($kept) && $kept !== '') {
            try {
                $gone = $manager->goneWithTree($kept);
                $path = $manager->reopen($kept);
            } catch (\RuntimeException $failure) {
                // Its work is there and cannot be used right now. A new tree
                // would start the run without it.
                return [null, sprintf(
                    'agent "%s" was to go on in the worktree it left, but %s, so the run was not started',
                    $agentName,
                    $failure->getMessage(),
                )];
            }
            if ($path !== null) {
                return [['id' => $kept, 'path' => $path, 'scratch' => self::scratch($manager, $kept), 'gone' => $gone === [] ? '' : sprintf(
                    '[Your worktree was cleaned up since you last worked in it, and was made again with your files. Not kept, because a command can build it'
                    . ' again: %s. Build it again if you need it; what you had changed in there is lost.]',
                    WorktreeContents::names($gone),
                )], ''];
            }
        }

        try {
            // A cheap, rate-limited sweep of stale trees that hold no work.
            $manager->sweepIfDue();
        } catch (\RuntimeException) {
            // A sweep that failed has already said so; it never blocks a run.
        }
        try {
            $path = $manager->createWorktree($subAgentId);
            try {
                $manager->markRunning($subAgentId);
            } catch (\RuntimeException) {
                // Without the note the sweep treats the tree as one it knows
                // nothing about, which only keeps it longer.
            }

            return [['id' => $subAgentId, 'path' => $path, 'scratch' => self::scratch($manager, $subAgentId), 'gone' => ''], ''];
        } catch (\RuntimeException|\InvalidArgumentException $failure) {
            return [null, sprintf(
                'agent "%s" declares `isolation: worktree`, but its worktree could not be created (%s), so the'
                . ' run was not started',
                $agentName,
                $failure->getMessage(),
            )];
        }
    }

    /**
     * The end of an isolated run (roadmap 4.9): its worktree is removed when
     * nothing was made in it, and kept otherwise, however the run ended.
     * Answers the note the result carries (empty when nothing remains and
     * nothing was lost) and the id of a kept tree, for the suspension.
     *
     * The run's scratch directory is removed when empty; one holding files
     * is kept, and the note names it so its notes or verdict can be read.
     *
     * @param array{id: string, path: string, scratch?: ?string, gone?: string}|null $worktree
     * @return array{0: string, 1: ?string}
     */
    public static function leave(?WorktreeManager $manager, ?array $worktree, string $agentName, WorktreeRunEnd $end = WorktreeRunEnd::Stopped): array
    {
        if ($worktree === null || $manager === null) {
            return ['', null];
        }
        try {
            $release = $manager->release($worktree['id']);
        } catch (\RuntimeException $failure) {
            $scratchNote = self::scratchNote($manager, $worktree, $agentName, treeStays: true);

            return [sprintf(
                "\n\n[sub-agent \"%s\" worked in its own git worktree at %s, which could not be checked or removed: %s]",
                $agentName,
                $worktree['path'],
                $failure->getMessage(),
            ) . $scratchNote, $worktree['id']];
        }
        $scratchNote = self::scratchNote($manager, $worktree, $agentName, treeStays: !$release['released']);
        if ($release['released']) {
            return [($release['rebuildable'] === [] ? '' : sprintf(
                "\n\n[sub-agent \"%s\" worked in its own git worktree, which was removed; nothing was in it but what a command can build again: %s]",
                $agentName,
                WorktreeContents::names($release['rebuildable']),
            )) . $scratchNote, null];
        }
        try {
            $manager->markEnded($worktree['id'], $end);
        } catch (\RuntimeException) {
            // The entry still names this process, which stops counting as
            // alive when it ends, and no end: the tree is kept for good.
        }
        $branch = $manager->branchOf($worktree['id']);
        $where = $worktree['path'] . ($branch === null ? '' : ' on branch ' . $branch);
        $why = ($release['held'] === [] ? '' : ' It has ' . implode('; ', $release['held']) . '.')
            . ($release['rebuildable'] === [] ? '' : sprintf(
                ' Not kept when this tree is cleaned up later, because a command can build it again: %s. Copy what was changed in there.',
                WorktreeContents::names($release['rebuildable']),
            ));

        return [($release['work'] === []
            ? sprintf("\n\n[sub-agent \"%s\" worked in its own git worktree, which was kept: %s.%s]", $agentName, $where, $why)
            : sprintf(
                "\n\n[sub-agent \"%s\" worked in its own git worktree; its changes were kept there, not in this checkout:"
                . ' %s.%s Review them and merge what you want (a resume continues in the same tree).]',
                $agentName,
                $where,
                $why,
            )) . $scratchNote, $worktree['id']];
    }

    private static function scratch(WorktreeManager $manager, string $agentId): ?string
    {
        try {
            return $manager->scratchForRun($agentId);
        } catch (\RuntimeException|\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * What the run left in its scratch directory and when it goes, for a
     * reader who may take it for a place that keeps things.
     *
     * @param array{id: string, path: string, scratch?: ?string, gone?: string} $worktree
     */
    private static function scratchNote(WorktreeManager $manager, array $worktree, string $agentName, bool $treeStays): string
    {
        $scratch = $worktree['scratch'] ?? null;
        if ($scratch === null || $manager->releaseScratchIfEmpty($worktree['id'])) {
            return '';
        }
        $left = $manager->scratchLeft($worktree['id']);
        if ($left['files'] === []) {
            return '';
        }

        return sprintf(
            "\n\n[sub-agent \"%s\" left %s in its scratch directory %s: %s. Read what you need there now and copy what has to last:"
            . ' that directory is temporary and is deleted after %s (%sunless a file in it changes), though not while this session is open.]',
            $agentName,
            \count($left['files']) === 1 ? 'a file' : \count($left['files']) . ' files',
            $scratch,
            WorktreeContents::names($left['files']),
            $left['expires']->format('Y-m-d'),
            $treeStays ? 'once its worktree is gone, and ' : '',
        );
    }
}
