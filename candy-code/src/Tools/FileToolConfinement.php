<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

use SugarCraft\Code\Agents\PathJail as AgentPathJail;

/**
 * What the file tools (Read, Write, Edit, Grep, Glob, Ls, NotebookEdit) say
 * and consult when their jail refuses a path.
 *
 * THE REFUSAL. It used to be a bare `Error: path outside workspace root`,
 * naming neither the root nor the way out, so a model handed a path by the
 * harness itself (a workflow capture, a skill's base directory) retried it,
 * then fell back to Bash, which asked the user. The text now names the path,
 * the root, what else reads reach, and whether Bash is confined too. The
 * leading `Error: path outside …` phrase is kept so existing readers of the
 * result still recognize it.
 *
 * THE FALLBACK ROOTS. Behind the primary jail a READ may resolve under: the
 * user's `references`, the harness's own directories (workflow stage
 * captures, skill base directories — {@see \SugarCraft\Code\Tools\Catalog\ToolBuildContext::$harnessReadRoots}),
 * and for a worktree-isolated sub-agent the parent checkout plus its scratch
 * directory ({@see \SugarCraft\Code\Agents\PathJailConfig::readableRoots()}).
 * Writes never consult this list.
 */
final class FileToolConfinement
{
    private function __construct()
    {
    }

    /**
     * Every directory a read may fall back to, in consulting order, without
     * duplicates.
     *
     * @param list<string> $readRoots the user's `references`
     * @param list<string> $harnessReadRoots the harness's own directories
     * @return list<string>
     */
    public static function fallbackRoots(array $readRoots, array $harnessReadRoots, ?AgentPathJail $jail): array
    {
        return array_values(array_unique([
            ...$readRoots,
            ...$harnessReadRoots,
            ...($jail?->config()->readableRoots() ?? []),
        ]));
    }

    /** The refusal of a path outside the session's workspace root. */
    public static function outsideRoot(string $path, string $root): string
    {
        return sprintf(
            'Error: path outside workspace root: %s is not under %s. Read, Write, Edit, Grep, Glob and Ls work only'
            . ' inside the workspace root (reads also reach the read-only references, workflow stage captures'
            . ' and skill directories); Bash is not confined to it, so use Bash for a path elsewhere.',
            $path,
            $root,
        );
    }

    /**
     * The refusal of a path outside a sub-agent's worktree jail. $write says
     * whether the refused call writes: the parent checkout is offered to
     * reads only.
     */
    public static function outsideWorktree(string $path, AgentPathJail $jail, bool $write): string
    {
        $config = $jail->config();
        $scratch = $config->scratchDir;
        $parents = $config->readRoots;

        $places = 'your worktree ' . $jail->root();
        if ($scratch !== null) {
            $places .= ' or your scratch directory ' . $scratch . ' ($TMPDIR)';
        }
        if (!$write && $parents !== []) {
            $places .= ', nor under the read-only parent checkout ' . implode(', ', $parents);
        }

        return sprintf(
            'Error: path outside worktree: %s is not under %s.%s Your Bash is held to the worktree%s too.',
            $path,
            $places,
            $write && $parents !== []
                ? ' The parent checkout ' . implode(', ', $parents) . ' is read-only for you; write in the worktree'
                    . ($scratch === null ? '' : ' or the scratch directory') . '.'
                : '',
            $scratch === null ? '' : ' and the scratch directory',
        );
    }
}
