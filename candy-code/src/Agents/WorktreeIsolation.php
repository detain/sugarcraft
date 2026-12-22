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
 * of an isolated run, a tree that holds no work is removed with its branch;
 * so is one a finished run left with nothing but landed commits and small
 * untracked files, which move to the run's scratch directory. Any other tree
 * is kept, and the note says where and on which branch so the driver (a model
 * reading a Task result, or a workflow reading stage output) can find the work.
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
     * just has nowhere outside the tree to write.
     *
     * @return array{0: array{id: string, path: string, scratch: ?string}|null, 1: string}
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
                $path = $manager->worktreePath($kept);
                if (is_dir($path)) {
                    $manager->markRunning($kept);

                    return [['id' => $kept, 'path' => $path, 'scratch' => self::scratch($manager, $kept)], ''];
                }
            } catch (\RuntimeException) {
                // Swept or removed since: the resumed run starts a fresh tree.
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

            return [['id' => $subAgentId, 'path' => $path, 'scratch' => self::scratch($manager, $subAgentId)], ''];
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
     * The end of an isolated run (roadmap 4.9): its worktree is removed with
     * its branch when it holds no work, and kept otherwise — never deleted
     * with changes in it. Answers the note the result carries (empty when
     * nothing remains) and the id of a kept tree, for the suspension.
     *
     * A run that $end says is finished also gives up a tree whose commits all
     * landed; its untracked files move to the scratch directory, and the note
     * says so, because a report may name them by their old path.
     *
     * The run's scratch directory is removed when empty; one holding files
     * is kept, and the note names it so its notes or verdict can be read.
     *
     * @param array{id: string, path: string, scratch?: ?string}|null $worktree
     * @return array{0: string, 1: ?string}
     */
    public static function leave(?WorktreeManager $manager, ?array $worktree, string $agentName, WorktreeRunEnd $end = WorktreeRunEnd::Stopped): array
    {
        if ($worktree === null || $manager === null) {
            return ['', null];
        }
        try {
            $released = $end === WorktreeRunEnd::Finished
                ? $manager->releaseIfFinished($worktree['id'])
                : $manager->releaseIfUnused($worktree['id']);
            // After the release, which may have put files there.
            $scratchNote = self::scratchNote($manager, $worktree, $agentName);
            if ($released) {
                return [$scratchNote, null];
            }
        } catch (\RuntimeException $failure) {
            $scratchNote = self::scratchNote($manager, $worktree, $agentName);

            return [sprintf(
                "\n\n[sub-agent \"%s\" worked in its own git worktree at %s, which made no changes but could not be"
                . ' removed: %s]',
                $agentName,
                $worktree['path'],
                $failure->getMessage(),
            ) . $scratchNote, $worktree['id']];
        }
        if ($end !== WorktreeRunEnd::Continuing) {
            try {
                $manager->markSettled($worktree['id']);
            } catch (\RuntimeException) {
                // The entry still names this process, which stops counting
                // as alive when it ends.
            }
        }
        $branch = $manager->branchOf($worktree['id']);

        return [sprintf(
            "\n\n[sub-agent \"%s\" worked in its own git worktree; its changes were kept there, not in this checkout:"
            . ' %s%s. Review them and merge what you want (a resume continues in the same tree).]',
            $agentName,
            $worktree['path'],
            $branch === null ? '' : ' on branch ' . $branch,
        ) . $scratchNote, $worktree['id']];
    }

    private static function scratch(WorktreeManager $manager, string $agentId): ?string
    {
        try {
            return $manager->scratchPath($agentId);
        } catch (\RuntimeException|\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array{id: string, path: string, scratch?: ?string} $worktree
     */
    private static function scratchNote(WorktreeManager $manager, array $worktree, string $agentName): string
    {
        $scratch = $worktree['scratch'] ?? null;
        if ($scratch === null || $manager->releaseScratchIfEmpty($worktree['id'])) {
            return '';
        }

        $moved = is_dir($scratch . '/' . FinishedWorktree::SET_ASIDE_DIR) && !is_dir($worktree['path'])
            ? sprintf(
                ' Its worktree %s held no other work and was removed; the untracked files from it are under %s, at the same relative paths.',
                $worktree['path'],
                $scratch . '/' . FinishedWorktree::SET_ASIDE_DIR,
            )
            : '';

        return sprintf(
            "\n\n[sub-agent \"%s\" left files in its scratch directory %s; Read them there.%s]",
            $agentName,
            $scratch,
            $moved,
        );
    }
}
