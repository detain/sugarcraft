<?php

declare(strict_types=1);

namespace SugarCraft\Git;

/**
 * Which pane has focus. The Tab key cycles forward through them and Shift-Tab
 * walks them back; the order lives in {@see PaneRing}, this enum is the
 * vocabulary. Every
 * pane carries the row cursor and viewport movement; the status pane is
 * the one that takes file-line actions (stage/unstage/discard/diff) and
 * the branches pane the one that takes branch actions (Space checkout,
 * D delete, w worktrees overlay), while the log pane opens commit details and acts on the commit under the cursor (candy-git-015).
 * Repo-wide verbs — commit, amend, new branch, merge, cherry-pick,
 * rebase, undo/redo — dispatch regardless of which pane holds focus.
 */
enum Pane: string
{
    case Status   = 'status';
    case Branches = 'branches';
    case Log      = 'log';

    public function next(): self
    {
        return PaneRing::next($this);
    }

    public function previous(): self
    {
        return PaneRing::previous($this);
    }
}
