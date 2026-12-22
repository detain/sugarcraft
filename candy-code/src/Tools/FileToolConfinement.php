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

    /** What an agent is told wherever it learns of its scratch directory: it is not a place to leave a result. */
    public const SCRATCH_EXPIRES = 'Files there are temporary, deleted after the cleanup period (`worktreeCleanupPeriodDays`, '
        . \SugarCraft\Code\Agents\WorktreeConfig::DEFAULT_CLEANUP_PERIOD_DAYS . ' days unless set): anything that has to last belongs in the worktree or in your answer.';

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

    /**
     * Where a Grep, Glob or Ls call starts: its `path`, or the tool's own root
     * when it gives none, which is what a call without one means.
     * {@see \SugarCraft\Code\Permissions\PermissionRule} reads it the same way.
     */
    public static function searchPath(mixed $path): mixed
    {
        return $path === null || $path === '' ? '.' : $path;
    }

    /** The most names {@see missing()} offers from the nearest directory. */
    private const CLOSE_NAMES = 10;

    /**
     * The refusal of a path that is inside one of $roots and does not exist,
     * or null when it is something else: outside them all, or a link (one that
     * leads out, or to nothing, is an escape and keeps the outside wording).
     *
     * WHY. The jail answers "no" both for an escape and for a path it cannot
     * resolve, and every "no" used to be worded as an escape. A model told
     * that `/repo/findings` is not under `/repo` was sent to Bash, where the
     * directory is missing too. The names nearby are what it needs instead.
     *
     * @param list<string> $roots where the caller's tool reaches; a relative
     *        $path is one of the first
     */
    public static function missing(string $path, array $roots, ?AgentPathJail $jail = null): ?string
    {
        // The text rules below are POSIX ones; a Windows path keeps the
        // outside wording rather than being misread as a relative name.
        if (str_contains($path, "\0") || \DIRECTORY_SEPARATOR !== '/') {
            return null;
        }
        foreach ($roots as $index => $root) {
            $real = realpath($root);
            if ($real === false || ($path !== '' && $path[0] !== '/' && $index > 0)) {
                continue;
            }
            $asked = self::lexical(($path[0] ?? '') === '/' ? $path : $real . '/' . $path);
            if (!self::under($asked, self::lexical($root)) && !self::under($asked, $real)) {
                continue;
            }

            for ($near = $asked; !is_dir($near); $near = \dirname($near)) {
                if (is_link($near) || ($near === $asked && file_exists($near))) {
                    return null;
                }
                $wanted = basename($near);
            }
            $nearReal = realpath($near);
            if (!isset($wanted) || $nearReal === false || !\SugarCraft\Core\Util\PathJail::within($nearReal, $real) || self::hidden($jail, $nearReal)) {
                return null;
            }

            return sprintf(
                'Error: no such file or directory: %s. The nearest existing directory is %s; %s.',
                $path,
                $near,
                self::closeNames($near, $wanted),
            );
        }

        return null;
    }

    /** What $dir holds, as {@see missing()} says it: the names closest to $wanted first. */
    private static function closeNames(string $dir, string $wanted): string
    {
        $names = array_diff(@scandir($dir) ?: [], ['.', '..']);
        if ($names === []) {
            return is_readable($dir) ? 'it is empty' : 'it cannot be listed';
        }

        $closeness = [];
        foreach ($names as $name) {
            similar_text(strtolower($wanted), strtolower($name), $percent);
            $closeness[$name] = $percent;
        }
        arsort($closeness);
        $shown = array_map(
            // A name is somebody's data on its way into a one-line message.
            static fn (string|int $name): string => mb_strimwidth((string) preg_replace('/[[:cntrl:]]/', '?', (string) $name), 0, 100, '…')
                . (is_dir($dir . '/' . $name) ? '/' : ''),
            \array_slice(array_keys($closeness), 0, self::CLOSE_NAMES),
        );

        return 'it holds: ' . implode(', ', $shown)
            . (\count($names) > \count($shown) ? sprintf(' (the closest %d of %d names)', \count($shown), \count($names)) : '');
    }

    /** $path with `.`, `..` and repeated slashes settled as text. */
    private static function lexical(string $path): string
    {
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '' && $segment !== '.') {
                $kept[] = $segment;
            }
        }

        return '/' . implode('/', $kept);
    }

    /** As text: $path does not exist, so this picks a wording and grants nothing. */
    private static function under(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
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
