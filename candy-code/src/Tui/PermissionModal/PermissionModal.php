<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Code\Tui\SgrFill;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * The blocking permission prompt's box (§1 E2, the rendering half), which
 * {@see \SugarCraft\Code\Renderer::render()} composites over the frame
 * through the same Veil mechanism the Ctrl+P palette uses.
 *
 * Two layouts share one frame: the agent's own question
 * ({@see QuestionFormLayout}) and every question about a call
 * ({@see PermissionModalLayout}). Both size the box from their content
 * ({@see PermissionModalGeometry}) and fit its height with one rule
 * ({@see PermissionModalFrame}), and {@see view()} is the one place the scroll
 * keys measure how far the body can move — the same layout the frame paints,
 * so the clamp can never disagree with the screen.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final class PermissionModal
{
    /** The boxed modal for $chat's pending prompt, or '' when none is up. */
    public static function render(Chat $chat, Theme $theme): string
    {
        $request = $chat->pendingPermission();
        $view = self::view($chat, $theme);
        if ($request === null || $view === null) {
            return '';
        }

        // The panel is a solid surface: the theme's row fill carries the box
        // interior, so the blank padding reads as the panel rather than as
        // holes punched in the transcript. The band outside the box stays
        // blanked ({@see ModalBackdrop}); the content rows keep their own
        // colors, and the fill is chrome — nothing is hidden by it. Each
        // styled label closes on a reset, which would drop the fill for the
        // rest of its row, so the fill is re-opened after every one.
        $fill = Style::new()->background($theme->shellSeparator);
        $open = (string) strstr($fill->render('x'), 'x', true);
        $rows = array_map(static fn (string $row): string => SgrFill::reassert($row, $open), $view->rows);

        return Style::new()
            ->border(ScreenReaderMode::border(Border::rounded()->withTitle(match ($request->pendingAsk?->question()) {
                AskUserTool::NAME => ' ' . Lang::t('tui.permission.title_ask') . ' ',
                PlanExitTool::NAME => ' ' . Lang::t('tui.permission.title_plan') . ' ',
                default => ' ' . Lang::t('tui.permission.title') . ' ',
            })))
            ->borderForeground($theme->border)
            ->background($theme->shellSeparator)
            ->padding($view->padded ? 1 : 0, 2)
            ->width($view->inner)
            ->render(implode("\n", $rows));
    }

    /** The modal's laid-out rows and scroll range, or null when no prompt is up. */
    public static function view(Chat $chat, Theme $theme): ?PermissionModalView
    {
        $request = $chat->pendingPermission();
        if ($request === null) {
            return null;
        }

        return $request->pendingAsk?->question() === AskUserTool::NAME
            ? QuestionFormLayout::view($chat, $theme)
            : PermissionModalLayout::view($chat, $theme);
    }
}
