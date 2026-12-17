<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Tui\PermissionModal\PermissionModalView;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;

/**
 * Which keys scroll the permission modal's body, and where they leave it.
 *
 * A question taller than the box — a long hook message, the `v` full view of
 * an Edit, an `AskUser` question on a short terminal — is a scroll window
 * ({@see \SugarCraft\Code\Tui\PermissionModal\PermissionModalFrame}), so
 * nothing in it is out of reach. The keys:
 *
 *   - `↑` / `↓` move one row. At an armed or disarmed prompt they used to
 *     disarm it like any key that is not an answer; they now scroll and never
 *     disarm, and where nothing overflows they do nothing at all. While the
 *     user types a note or a scope they stay the draft box's.
 *   - `PgUp` / `PgDn` move a box-full and the wheel three rows, but ONLY
 *     while the body overflows. Otherwise they keep scrolling the transcript
 *     behind the modal: reading the conversation while deciding how to answer
 *     is legitimate, and the modal has nothing to scroll.
 *
 * None of them answers, grants, refuses, re-arms or disarms anything.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class PermissionScrollKeys
{
    /**
     * The body scroll after $msg, or null when $msg is not this modal's to
     * take (it then goes wherever it went before). $view is the modal as the
     * frame lays it out now; $wheelLines is the wheel's notch.
     */
    public static function next(KeyMsg|MouseWheelMsg $msg, PermissionPromptStage $stage, int $scroll, PermissionModalView $view, int $wheelLines): ?int
    {
        $overflows = $view->maxScroll > 0;
        $delta = match (true) {
            $msg instanceof MouseWheelMsg => $overflows
                ? ($msg->button === MouseButton::WheelUp ? -$wheelLines : ($msg->button === MouseButton::WheelDown ? $wheelLines : null))
                : null,
            $msg->ctrl || $msg->alt => null,
            $msg->type === KeyType::PageUp => $overflows ? -$view->page : null,
            $msg->type === KeyType::PageDown => $overflows ? $view->page : null,
            $msg->type === KeyType::Up || $msg->type === KeyType::Down => $stage === PermissionPromptStage::Armed || $stage === PermissionPromptStage::Disarmed
                ? ($msg->type === KeyType::Up ? -1 : 1)
                : null,
            default => null,
        };

        return $delta === null ? null : max(0, min($scroll + $delta, $view->maxScroll));
    }
}
