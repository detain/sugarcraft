<?php

/**
 * English (default) translations for candy-git.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Git errors
    'git.spawn_failed' => 'git: failed to spawn: {reason}',
    'git.error'        => 'git: {stderr}',
    'git.bad_ref'  => 'ref cannot start with \'-\': {ref}',
    'git.timeout'      => 'git: command timed out after {seconds}s',
    'git.timeout_mutator' => 'git: mutator timed out after {seconds}s - the repository may be mid-operation (a stale .git/index.lock or a half-applied checkout); run git status outside candy-git and clear a lock you know is dead before retrying',
    'git.interrupted' => 'git: command was interrupted by a signal',
    'git.unsafe_path'  => 'git: unsafe worktree path: {path}',
    'git.unsafe_merge_driver' => 'git: the repository defines a merge driver that cannot be safely disabled; merge refused',
    'git.unsafe_filter_driver' => 'git: the repository defines a filter driver; strict filter mode refused the command',
    'git.unsafe_sha'           => 'git: refusing to restore a stash from a non-hex sha',
    'git.untracked_missing' => 'git: untracked file could not be read: {path}',
    'git.delete_failed'     => 'git: could not delete file: {path}',

    // CLI errors
    'cli.not_a_repo'   => 'candy-git: not a git repository: {cwd}',
    'cli.unknown_flag' => 'candy-git: unknown argument: {flag}',
    'cli.no_git'       => 'candy-git: git is unavailable - install git and make sure it is on PATH',
    'cli.old_git'      => 'candy-git: git {version} is too old - version {min} or newer is required',
    'cli.bare_repo'    => 'candy-git: {cwd} is a bare repository without a work tree - run candy-git from a checked-out working directory',
    'cli.needs_tty'    => 'candy-git: needs an interactive terminal (stdout is not a tty)',
    'cli.piped_stdout'    => 'candy-git: stdout was piped - the full-screen UI needs an interactive terminal',
    'cli.needs_tty_input' => 'candy-git: input was redirected - the UI needs an interactive terminal to read keys',
    'cli.help_summary' => 'candy-git - terminal git interface',
    'cli.help_usage'   => 'Usage:',
    'cli.help_browse'  => 'Browse the repository of the current directory',
    'cli.help_version' => 'Print the version',
    'cli.help_help'    => 'Show this help',
    'cli.try_help'     => 'candy-git: try --help',

    // UI labels
    'ui.error_prefix'  => 'error: ',
    // Chrome titles routed through Lang.
    'ui.title.app'    => ' CandyGit ',
    'ui.pane.status'  => ' status ',
    'ui.pane.branches'=> ' branches ',
    'ui.pane.log'     => ' log ',
    'ui.title.help'   => ' Help ',
    'ui.title.rebase' => ' rebase ',
    'ui.title.cherry' => ' cherry-pick ',
    'ui.title.merge' => ' merge ',
    'ui.title.stashes'=> ' stashes ',
    'ui.title.worktrees'=> ' worktrees ',
    'ui.title.interactive_rebase'=> ' interactive rebase ',
    'ui.group.general'=> 'General:',
    'ui.label.path'   => 'path: ',
    'ui.label.branch' => 'branch: ',
    'ui.count.n'      => 'n = ',
    'ui.diff_prefix'  => ' diff: ',
    'viewport.above'  => '+{n} above',
    'viewport.below'  => '+{n} below',

    // Empty-state messages
    'status.clean'          => 'clean working tree',
    'branches.empty'        => '(no branches)',
    'log.empty'             => '(empty log)',

    // Key hints
    'help.keyhints'         => 'S  stash  ·  V  cherry-pick  ·  i  rebase-i  ·  w  worktrees  ·  tab  switch pane  ·  j/k  move  ·  s  stage/unstage  ·  a  stage all  ·  d  discard  ·  enter  diff  ·  f  fetch  ·  p  pull  ·  P  push  ·  space  checkout  ·  c  commit  ·  A  amend  ·  n  new branch  ·  R  refresh  ·  u  undo  ·  M  merge  ·  r  rebase  ·  ?  help  ·  q  quit',

    // Help overlay
    'help.context_general'  => 'show this help',
    'help.quit'             => 'quit',
    'help.refresh'          => 'refresh',
    'help.switch_pane'      => 'switch pane',
    'help.switch_pane_back' => 'previous pane',

    'help.move_cursor'      => 'move cursor',
    'help.close_help'       => 'close',
    'help.too_short'        => 'Terminal too short for the key list - resize the window.',
    'help.ctrl_c'           => 'close overlay / quit',
    'help.porcelain_legend' => 'X=index Y=worktree; ?? new MM both UU conf',
    'help.pane_log'         => 'Log pane:',
    'help.log_details'      => 'open commit details (read-only); r/R/v inside them',
    'help.pane_navigation'  => 'Navigation:',
    'help.pane_status'      => 'Status pane:',
    'help.pane_branches'    => 'Branches pane:',
    'help.stage_single'    => 'stage / unstage file',
    'help.stage_all'       => 'stage all files',
    'help.checkout'         => 'checkout branch',
    'help.commit'           => 'commit (opens message input)',
    'help.amend'            => 'amend last commit',
    'help.new_branch'       => 'create new branch',
    'help.discard'          => 'discard changes to file (press twice)',
    'help.diff_viewer'     => 'open diff viewer',
    'help.fetch'            => 'fetch from remote (press twice)',
    'help.pull'             => 'pull from remote (press twice)',
    'help.push'             => 'push to remote (press twice)',

    // Checkout
    'checkout.no_branch'    => 'checkout: no branch selected',

    // Commit
    'commit.prompt'         => 'commit message: ',
    'commit.prompt_amend'   => 'amend message: ',
    'commit.empty_message'  => 'commit: message cannot be empty',

    // Branch creation
    'branch.prompt'         => 'branch name: ',
    'branch.prompt_from'    => 'new branch from {sha}: ',
    'branch.empty_name'     => 'branch: name cannot be empty',

    // Diff viewer
    'diff.hunk_staged'      => 'hunk staged',
    'diff.hunk_unstaged'    => 'hunk unstaged',
    'diff.no_hunks'         => 'nothing to stage: this diff has no hunks',
    'diff.partial_tail'     => 'tail truncated at 4 MiB - the last hunk cannot be staged',
    'diff.navigation_hint'  => 'j/k: scroll  ·  [ ]: hunk  ·  space: stage  ·  esc: close',
    'diff.navigation_hint_cached' => 'j/k: scroll  ·  [ ]: hunk  ·  space: unstage  ·  esc: close',
    'diff.side_staged'      => 'staged',
    'diff.side_worktree'    => 'worktree',
    'diff.side_commit'      => 'commit',
    'diff.details_hint'     => 'j/k: scroll  ·  [ ]: hunk  ·  r: revert  ·  R: reset  ·  v: cherry-pick  ·  esc: close',

    // Undo/Redo
    'history.nothing_to_undo' => 'nothing to undo',
    'history.nothing_to_redo' => 'nothing to redo',
    'history.undone'          => 'undone: {op}',
    'history.redone'          => 'redone: {op}',
    'history.op.stage'        => 'stage',
    'history.op.unstage'      => 'unstage',
    'history.op.discard'      => 'discard',
    'history.op.deleteUntracked' => 'delete untracked',
    'history.op.stashDrop'       => 'drop stash',
    'history.op.commit'       => 'commit',
    'history.op.checkout'     => 'branch switch',
    'history.op.createBranch' => 'branch creation',
    'history.op.deleteBranch' => 'branch deletion',
    'history.op.restoreBranch'=> 'branch restore',
    'history.op.stageAll'     => 'stage all',
    'history.op.unstageAll'   => 'unstage all',
    'history.op.stagePatch'   => 'hunk stage',
    'history.op.unstagePatch' => 'hunk unstage',
    'history.op.merge'        => 'merge',
    'history.op.amend'        => 'amend',
    'history.op.reset'        => 'reset',
    'history.op.revert'       => 'revert',
    'history.op.resetHard'    => 'reset --hard',
    'history.unavailable'     => 'history: unavailable',
    'history.cannot_undo'     => 'history: cannot undo {op} - the data it would restore is gone',
    'history.unknown_op'      => 'history: unknown operation {op}',

    // Branch delete
    'branch.delete_current'  => 'cannot delete current branch',
    'branch.delete_remote'   => 'delete: remote-tracking branches are read-only',
    'branch.deleted'         => 'deleted branch {name}',
    'branch.delete_no_select'=> 'delete: no branch selected',

    // Merge
    'merge.prompt'           => 'merge: ',
    'merge.empty_target'     => 'merge: target branch required',
    'merge.success'           => 'merged {branch}',
    'merge.conflict'          => 'could not merge {branch}: unresolved conflicts',
    'merge.sequence_success'  => 'merge: {action}',
    'confirm.stage_markers' => 'a: {count} conflicted file(s) still carry conflict markers ({files}) - press a again to stage anyway',
    'confirm.discard'         => 'discard {path}: press d again to discard (unrecoverable)',
    'confirm.discard_untracked' => 'delete {path}: press d again to remove it from disk (unrecoverable)',
    'discard.deleted'           => 'deleted {path}',
    'confirm.delete_branch'   => 'delete branch {name}: press D again to delete',
    'confirm.stash_drop'      => 'drop stash {ref}: press d again to drop (u restores it from the main view)',
    'confirm.stash_pop'       => 'pop stash {ref}: press p again to apply and drop it',
    'confirm.unstage_hunk'    => 'unstage hunk: press space again to remove it from the index',
    'confirm.fetch'           => 'fetch: press f again to fetch from the remote',
    'confirm.pull'            => 'pull: press p again to pull from the remote',
    'confirm.push'            => 'push: press P again to push to the remote (visible to others)',
    'confirm.revert'          => 'revert {sha}: press r again to stack the inverse commit on HEAD',
    'confirm.reset_hard'      => 'reset --hard {sha}: press R again - HEAD moves and uncommitted changes are destroyed',
    'revert.done'             => 'reverted {sha}',
    'reset.done'              => 'reset hard onto {sha}',

    // Notice lane (amber confirmation/hint state, candy-git-047)
    'notice.collect_hint'   => 'enter confirms · esc cancels',
    'notice.commit_hint'    => 'enter commits · tab newline · esc cancels',
    'notice.commit_hint_signed' => 'enter commits (pinentry on the tty) · tab newline · esc cancels',
    'notice.local_hooks'   => 'this repository ships active git hooks - they run with your git, announced once',
    'ui.cursor_line'        => 'cursor: {target}',

    // Remotes (fetch / pull / push)
    'remote.detached'       => 'cannot push: detached HEAD - check out a branch first',
    'remote.fetch_done'     => 'fetched from the remote',
    'remote.pull_done'      => 'pulled from the remote',
    'remote.push_done'      => 'pushed to the remote',

    // Rebase
    'rebase.prompt'          => 'rebase: [c]ontinue [a]bort [s]kip',
    'rebase.no_rebase'        => 'no rebase in progress',
    'rebase.cherry_prompt'    => 'cherry-pick: [c]ontinue [a]bort',
    'rebase.merge_prompt'     => 'merge: [c]ontinue [a]bort',
    'rebase.success'         => 'rebase: {action}',
    'rebase.continue'        => 'continue',
    'rebase.abort'          => 'abort',
    'rebase.skip'           => 'skip',
    'rebase.cancel'          => 'cancel',

    // Help overlay additions
    'help.undo'              => 'undo last operation',
    'help.redo'              => 'redo last undone operation',
    'help.delete_branch'      => 'delete branch',
    'help.merge'             => 'merge branch',
    'help.rebase'            => 'rebase options (when in progress)',
    'help.stash'            => 'open stash manager',
    'help.cherry_pick'      => 'cherry-pick a commit',
    'help.worktrees'        => 'open worktrees manager',
    'help.interactive_rebase'=> 'interactive rebase (preview actions)',
    'help.viewport'         => 'scroll / jump panes and hunks',

    // Stash
    'stash.empty'             => '(no stashes)',
    'stash.apply'             => 'apply stash',
    'stash.drop'             => 'drop stash',
    'stash.applied'          => 'applied {ref}',
    'stash.dropped'          => 'dropped {ref}',
    'stash.pushed'           => 'stashed',
    'stash.popped'           => 'popped {ref}',
    'stash.push'             => 'stash changes',
    'stash.push_untracked'   => 'stash incl. untracked',
    'stash.pop'              => 'pop (apply + drop)',
    'stash.prompt'           => 'stash message: ',
    'stash.prompt_untracked' => 'stash message (+untracked): ',
    'stash.filter'            => 'filter stashes',
    'stash.filter_prompt'     => 'filter: ',

    // Cherry-pick
    'cherry_pick.prompt'      => 'cherry-pick: ',
    'cherry_pick.empty_ref'  => 'cherry-pick: commit ref required',
    'cherry_pick.success'    => 'cherry-picked {ref}',

    // Worktrees
    'worktree.empty'          => '(no worktrees)',
    'worktree.empty_path'    => 'worktree: path required',
    'worktree.add_prompt'   => 'add worktree:',
    'worktree.confirm_add'  => 'confirm add',
    'worktree.added'        => 'added worktree {path}',
    'worktree.remove_confirm' => 'remove worktree {path}?',
    'worktree.remove_main'  => 'candy-git: the main worktree cannot be removed',
    'worktree.main'         => 'main',
    'worktree.detached'     => 'detached',
    'worktree.confirm_remove'=> 'confirm remove',
    'worktree.removed'      => 'removed worktree {path}',
    'worktree.add'           => 'add worktree',
    'worktree.remove'        => 'remove worktree',
    'worktree.branch_head_default'=> '(branch named from path)',
    'worktree.switch_field'       => 'switch field',

    // Interactive rebase
    'rebase_i.select_count'  => 'select number of commits to rebase:',
    'rebase_i.confirm_count' => 'confirm (enter)',
    'rebase_i.no_commits'   => '(no commits)',
    'rebase_i.todo_list'    => 'todo list:',
    'rebase_i.cycle_action'  => 'cycle action - parked, nothing changes',
    'rebase_i.drop'          => 'drop commit - parked, nothing changes',
    'rebase_i.preview_only'  => 'preview only - not yet executed',
    'rebase_i.count_positive' => 'count must be > 0',
];
