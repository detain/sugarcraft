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
    /**
     * A harness read root ending in this names a directory's stage-capture
     * CHILDREN (`<runId>.stages/`), not the directory: workflow captures are
     * readable, the run records and plans beside them are not. Expanded on
     * every read, since a run started mid-session adds its own.
     */
    public const CAPTURE_DIRS = '/*.stages';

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
        $harness = [];
        foreach ($harnessReadRoots as $root) {
            if (!str_ends_with($root, self::CAPTURE_DIRS)) {
                $harness[] = $root;

                continue;
            }
            $parent = substr($root, 0, -\strlen(self::CAPTURE_DIRS));
            foreach (@scandir($parent) ?: [] as $entry) {
                $dir = $parent . '/' . $entry;
                if (str_ends_with($entry, '.stages') && $entry !== '.stages' && !is_link($dir) && is_dir($dir)) {
                    $harness[] = $dir;
                }
            }
        }

        return array_values(array_unique([
            ...$readRoots,
            ...$harness,
            ...($jail?->config()->readableRoots() ?? []),
        ]));
    }

    /**
     * The path-taking tools the workspace jail holds, as the refusals and the
     * `<env>` confinement line name them — one spelling, so the two cannot
     * disagree about which tools a model may expect to be refused.
     */
    public const FILE_TOOLS = 'Read, Write, Edit, ApplyPatch, NotebookEdit, Grep, Glob, Ls, Lsp';

    /**
     * Whether the canonical $path, though under a read root, is one a
     * worktree agent may not read: another run's worktree or scratch
     * directory ({@see \SugarCraft\Code\Agents\PathJailConfig::hides()}).
     */
    public static function hidden(?AgentPathJail $jail, string $path): bool
    {
        return $jail !== null
            && $jail->config()->hides($path)
            // The agent's own tree sits in the hidden worktrees directory too.
            && !\SugarCraft\Core\Util\PathJail::within($path, $jail->root());
    }

    /**
     * The directory a walk may start in because a pattern granted it — the
     * worktree jail's allow-globs, or for a run without a worktree its
     * {@see ExtraRoots} — with the directory its containment anchors at.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function grantedDir(string $path, ?AgentPathJail $jail, ?ExtraRoots $extra): ?array
    {
        if ($jail === null) {
            return $extra?->resolveDir($path);
        }
        $granted = $jail->config()->resolveAllowedTree($path);

        return $granted === null ? null : [$granted, $granted];
    }

    /** The sentence naming the places $extra adds, or '' for none. */
    public static function extraPlaces(?ExtraRoots $extra): string
    {
        $places = $extra?->places() ?? [];

        return $places === []
            ? ''
            : ' Except for Lsp, they also reach ' . implode(', ', $places) . '; a write there is approved like any write outside the workspace root.';
    }

    /** The refusal of a path outside the session's workspace root. */
    public static function outsideRoot(string $path, string $root, ?ExtraRoots $extra = null): string
    {
        return sprintf(
            'Error: path outside workspace root: %s is not under %s. The file tools (%s) work only'
            . ' inside the workspace root (reads, except by Lsp, also reach the read-only references, workflow stage captures,'
            . ' skill directories and sub-agent scratch directories).%s Bash is not confined to it, so use Bash'
            . ' for a path elsewhere.',
            $path,
            $root,
            self::FILE_TOOLS,
            self::extraPlaces($extra),
        );
    }

    /**
     * The Lsp tool's refusal: a language server is queried only for files in
     * the root it was jailed to — never the references, captures, scratch or
     * parent checkout the read tools reach — so the reads' wording would
     * promise a reach this tool does not have.
     */
    public static function outsideLspRoot(string $path, string $root, bool $worktree): string
    {
        return $worktree
            ? sprintf(
                'Error: path outside worktree: %s is not under your worktree %s. Lsp queries only files in your'
                . ' worktree; Read and Grep can still open a path in the parent checkout read-only.',
                $path,
                $root,
            )
            : sprintf(
                'Error: path outside workspace root: %s is not under %s. Lsp queries only files inside the'
                . ' workspace root; Bash is not confined to it, so use Bash for a path elsewhere.',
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
            if ($config->hiddenRoots !== []) {
                $places .= ' outside the other runs\' worktrees and scratch directories in ' . implode(', ', $config->hiddenRoots);
            }
        }

        return sprintf(
            'Error: path outside worktree: %s is not under %s.%s Bash, where you have it, refuses a command naming a path'
            . ' outside the worktree%s too.',
            $path,
            $places,
            $write && $parents !== []
                ? ' The parent checkout ' . implode(', ', $parents) . ' is read-only for you; write in the worktree'
                    . ($scratch === null ? '' : ' or the scratch directory') . '.'
                : '',
            $scratch === null ? '' : ' or the scratch directory',
        );
    }
}
