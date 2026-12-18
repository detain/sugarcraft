<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Lang;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Theme;

/**
 * The shell's skills sidebar.
 *
 * Three states, in priority order: the open skill picker, the skills the
 * user has enabled, and — when neither applies — the skills actually
 * DISCOVERED on disk ({@see App::$availableSkills}, which {@see
 * \SugarCraft\Code\Cli\Bootstrap::app()} fills from the same loader the
 * engine's registry uses). That third state is the §10.5
 * wiring: a shell whose Skills pane reads "(no skills enabled)" while four
 * imported `.claude/skills` trees sit loaded is the failure mode, so the
 * pane shows what is available and marks what is on.
 *
 * Every row carries the §10.5 provenance badge ({@see
 * \SugarCraft\Code\Skills\SkillSource::badge()}) so an imported foreign
 * skill is distinguishable from native content.
 */
final class SkillsPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

    public static function render(App $a, int $width, int $rows): string
    {
        return self::plan($a, $width, $rows)[1]();
    }

    /**
     * {@see render()}: the rows the pane paints at $rows, counted without
     * painting it, and the paint — a stacked side sizes each pane before it
     * paints it once.
     *
     * @return array{0: int, 1: \Closure(): string}
     */
    public static function plan(App $a, int $width, int $rows): array
    {
        // Every branch is capped at the rows the pane actually has: the
        // sidebar is clipped by Tui\Renderer anyway, and an unbounded list
        // costs a styled string per skill per frame for rows nobody sees.
        $theme = $a->theme();
        $budget = max(1, $rows - self::CHROME_ROWS);
        // Style::width() is the CONTENT width — the border and padding paint
        // outside it — so the whole request is text budget.
        $labelWidth = max(1, $width);

        // Each row is chosen here and painted only in the paint.
        /** @var list<\Closure(): string> $lines */
        $lines = [];
        if ($a->skillPickerOptions !== []) {
            // Scroll the window so the cursor stays visible on a list longer
            // than the pane: an off-screen cursor is the same "cannot select"
            // dead end as having no cursor at all.
            $offset = max(0, min($a->skillPickerIndex - $budget + 1, count($a->skillPickerOptions) - $budget));
            foreach (array_slice($a->skillPickerOptions, $offset, $budget, true) as $row => $skill) {
                $isCursor = $row === $a->skillPickerIndex;
                $lines[] = static fn (): string => self::badgePrefix($skill, $theme) . Style::new()
                    ->foreground($isCursor ? $theme->shellPrimary : $theme->shellMuted)
                    ->render(RowElide::text(
                        ($isCursor ? ScreenReaderMode::cursor() . ' ' : '  ') . $skill->name . ' — ' . $skill->description,
                        $labelWidth,
                    ));
            }
            $title = ' ' . ScreenReaderMode::paneIcon(Pane::Skills) . ' ' . Lang::t('tui.skills.select_title') . ' ';
        } else {
            $title = ' ' . ScreenReaderMode::paneIcon(Pane::Skills) . ' ' . Lang::t('tui.pane.title.skills') . ' ';
            $enabled = $a->enabledSkills;

            if ($enabled !== []) {
                foreach (array_slice($enabled, 0, $budget) as $skill) {
                    // enabledSkills holds a mix of Skill objects (App::update()'s
                    // SelectSkillMsg path) and bare name strings (SkillManager's
                    // legacy path) depending on caller -- render either.
                    $lines[] = static fn (): string => ($skill instanceof Skill ? self::badgePrefix($skill, $theme) : '') . Style::new()
                        ->foreground($theme->shellForeground)
                        ->render(RowElide::text('• ' . ($skill instanceof Skill ? $skill->name : (string) $skill), $labelWidth));
                }
            } else {
                $available = array_slice(array_values($a->availableSkills->all()), 0, $budget);

                if ($available === []) {
                    $lines[] = static fn (): string => Style::new()->foreground($theme->shellMuted)
                        ->render(Lang::t('tui.skills.none_enabled'));
                }
                foreach ($available as $skill) {
                    // Dimmer than an enabled row and bulleted with '·'
                    // rather than '•': these are discovered-but-not-on,
                    // and the pane must not read as if they were active.
                    $lines[] = static fn (): string => self::badgePrefix($skill, $theme) . Style::new()
                        ->foreground($theme->shellMuted)
                        ->render(RowElide::text('· ' . $skill->name, $labelWidth));
                }
            }
        }

        return [PaneFrame::height(count($lines)), static function () use ($a, $theme, $width, $title, $lines): string {
            $st = Style::new()
                ->border(Border::rounded()->withTitle($title))
                ->padding(0, 1)
                ->width($width);

            $st = $a->pane === \SugarCraft\Code\Tui\Pane::Skills
                ? $st->borderForeground($theme->shellPrimary)
                : $st->borderForeground($theme->border);

            return PaneFrame::render($st, PaneFrame::body(array_map(static fn (\Closure $line): string => $line(), $lines)), $theme->border);
        }];
    }

    /**
     * The coloured provenance badge that precedes a skill's name, or '' for
     * native content (§10.5 — a native skill deliberately gets
     * no badge, so the badge means "imported" at a glance).
     */
    private static function badgePrefix(Skill $skill, Theme $theme): string
    {
        $badge = $skill->source->badge();

        return $badge === ''
            ? ''
            : Style::new()->foreground($skill->source->color($theme))->render($badge . ' ');
    }
}
