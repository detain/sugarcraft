<?php

declare(strict_types=1);

namespace SugarCraft\Files;

/**
 * Pending-confirmation state for the {@see Manager}'s gate.
 *
 * No upstream — house pattern (finding 051). superfile confirms through
 * bubbletea dialog panes; this explicit enum gate is the library's own.
 *
 * `None` → the manager dispatches keys normally. Any other value →
 * the next keystroke is consumed by the confirmation handler, which
 * takes one of two shapes: DeleteSelected/CopySelected/MoveSelected
 * run a single-key gate (`y` OR the affirmative the active locale's
 * prompt teaches — German `j`, Russian `д`, Turkish `e` — confirms,
 * anything else cancels), while RenameSelected, MkdirPrompt,
 * PathPrompt and SelectPattern are the same text-entry submode —
 * printable runes append to the buffer, Enter commits, Esc cancels
 * (CF-10: `N` creates a directory through it; CF-29: `Ctrl+O` opens a
 * typed path through it; CF-31: `*` expands a glob-lite selection
 * through it).
 *
 * `PathBrowse` is the third shape (D27, UPSTREAM-PLAN ruling A): the
 * Open prompt's Tab arm converges the browse half onto the sugar-forms
 * FilePicker widget — keystrokes forward to that model while this state
 * owns the gate, and a selection or Escape hands the path back to
 * PathPrompt. The manager holds no browse logic of its own.
 */
enum ConfirmState
{
    case None;
    case DeleteSelected;
    case CopySelected;
    case MoveSelected;
    case RenameSelected;
    case MkdirPrompt;
    case PathPrompt;
    case SelectPattern;
    case PathBrowse;
}
