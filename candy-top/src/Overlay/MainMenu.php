<?php

declare(strict_types=1);

namespace SugarCraft\Top\Overlay;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Color;
use SugarCraft\Top\Input\KeyName;
use SugarCraft\Top\Msg\QuitRequestMsg;
use SugarCraft\Top\View\Banner;
use SugarCraft\Top\View\Logo;
use SugarCraft\Top\View\Surface;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuItem;
use SugarCraft\Widgets\Menu\MenuSelectedMsg;

/**
 * btop's main menu: the banner over three block-letter entries — Options,
 * Help, Quit.
 *
 * Keys: escape / q / m or a click outside the entries close it; down /
 * tab / j / wheel-down and up / shift_tab / k / wheel-up move the
 * selection (wrapping); enter / space — or clicking the selected entry —
 * open it: Options and Help open ON TOP (btop `Switch`, the main menu
 * stays underneath and comes back reset when they close), Quit quits.
 * Clicking another entry selects it.
 *
 * The entries are btop's own box-drawing artwork (menu_normal /
 * menu_selected), so they read in English whatever the locale.
 *
 * The selection and its wrapping walk are a sugar-widgets {@see Menu}
 * over three leaf rows (ids {@see IDS}); this class translates btop's key
 * names onto its Up / Down / Enter and paints the artwork from its cursor.
 *
 * Mirrors aristocratos/btop Menu::mainMenu (src/btop_menu.cpp:1219-1296).
 */
final class MainMenu implements Overlay
{
    public const OPTIONS = 0;

    public const HELP = 1;

    public const QUIT = 2;

    public const NORMAL = [
        [
            '┌─┐┌─┐┌┬┐┬┌─┐┌┐┌┌─┐',
            '│ │├─┘ │ ││ ││││└─┐',
            '└─┘┴   ┴ ┴└─┘┘└┘└─┘',
        ],
        [
            '┬ ┬┌─┐┬  ┌─┐',
            '├─┤├┤ │  ├─┘',
            '┴ ┴└─┘┴─┘┴  ',
        ],
        [
            '┌─┐ ┬ ┬ ┬┌┬┐',
            '│─┼┐│ │ │ │ ',
            '└─┘└└─┘ ┴ ┴ ',
        ],
    ];

    public const SELECTED = [
        [
            '╔═╗╔═╗╔╦╗╦╔═╗╔╗╔╔═╗',
            '║ ║╠═╝ ║ ║║ ║║║║╚═╗',
            '╚═╝╩   ╩ ╩╚═╝╝╚╝╚═╝',
        ],
        [
            '╦ ╦╔═╗╦  ╔═╗',
            '╠═╣╠╣ ║  ╠═╝',
            '╩ ╩╚═╝╩═╝╩  ',
        ],
        [
            '╔═╗ ╦ ╦ ╦╔╦╗ ',
            '║═╬╗║ ║ ║ ║  ',
            '╚═╝╚╚═╝ ╩ ╩  ',
        ],
    ];

    /** btop menu_width. */
    public const WIDTHS = [19, 12, 12];

    /** btop colors_normal: "#CC", "#AA", "#80" (grey shorthand). */
    private const NORMAL_GREYS = [0xCC, 0xAA, 0x80];

    /** The row ids of the {@see Menu}, by entry. */
    private const IDS = [self::OPTIONS => 'options', self::HELP => 'help', self::QUIT => 'quit'];

    /** The entry under the cursor: {@see OPTIONS}, {@see HELP} or {@see QUIT}. */
    public readonly int $selected;

    private function __construct(
        public readonly Menu $menu,
    ) {
        $this->selected = $menu->cursor()->index();
    }

    public static function new(): self
    {
        return new self(Menu::new([
            MenuItem::new('Options', self::IDS[self::OPTIONS]),
            MenuItem::new('Help', self::IDS[self::HELP]),
            MenuItem::new('Quit', self::IDS[self::QUIT]),
        ]));
    }

    public function capturesInput(): bool
    {
        return true;
    }

    public function minSize(): array
    {
        return [80, 24];
    }

    /** btop `y = Term::height / 2 - 10` (1-based banner row). */
    public static function top(int $rows): int
    {
        return intdiv($rows, 2) - 10;
    }

    /**
     * Extra rows a resolved logo adds over the 6-row banner, shared by
     * paint() and buttons() so painted rows and hit-rects never diverge.
     * Zero — the legacy banner path — whenever no logo resolved OR the
     * block (logo rows + gap + the three 3-row entries) would overrun the
     * bottom of the screen: a clipped logo is worse than no logo.
     */
    private static function logoDelta(OverlayContext $c): int
    {
        if ($c->logo === null) {
            return 0;
        }
        $delta = $c->logo->art->height() - Banner::height();
        if ($delta <= 0) {
            return 0;
        }

        // Logo top at 0-based y-1 (Logo::paint's row), the nine entry rows
        // end at 1-based y+6+delta+9; both extents must sit on-screen —
        // the same true-block gate the options and help menus use.
        $y = self::top($c->rows);

        return Logo::blockFits($y - 1, $y + 6 + $delta + 9, $c->rows) ? $delta : 0;
    }

    /**
     * btop's mouse_mappings button_0..2 (0-based [x, y, w, h]).
     *
     * `$delta` shifts the hit-rects down by however many extra rows a logo
     * adds over the 6-row banner — the SAME value {@see self::logoDelta()}
     * gives paint(), so clicks keep landing on the rows actually drawn.
     *
     * @return array<string, array{0: int, 1: int, 2: int, 3: int}>
     */
    public static function buttons(int $cols, int $rows, int $delta = 0): array
    {
        $map = [];
        $cy = self::top($rows) + 7 + $delta;
        foreach (self::WIDTHS as $i => $w) {
            $map['button_' . $i] = [intdiv($cols, 2) - intdiv($w, 2) - 1, $cy - 1, $w, 3];
            $cy += 3;
        }

        return $map;
    }

    public function update(Msg $msg, OverlayContext $context): OverlayResult
    {
        $key = KeyName::mapped($msg, self::buttons($context->cols, $context->rows, self::logoDelta($context)));
        if (in_array($key, ['escape', 'q', 'm', 'mouse_click'], true)) {
            return OverlayResult::close();
        }
        if (str_starts_with($key, 'button_')) {
            $pick = (int) substr($key, 7);

            return $pick === $this->selected ? $this->enter() : OverlayResult::keep(new self($this->menu->openAt($pick)));
        }
        if (in_array($key, ['enter', 'space'], true)) {
            return $this->enter();
        }
        if (in_array($key, ['down', 'tab', 'mouse_scroll_down', 'j'], true)) {
            return $this->step(KeyType::Down);
        }
        if (in_array($key, ['up', 'shift_tab', 'mouse_scroll_up', 'k'], true)) {
            return $this->step(KeyType::Up);
        }

        return OverlayResult::keep($this);
    }

    /** One wrapping Up or Down on the {@see Menu}. */
    private function step(KeyType $key): OverlayResult
    {
        $step = $this->menu->step(new KeyMsg($key));

        return OverlayResult::keep($step->changed() ? new self($step->menu()) : $this);
    }

    /** btop MainEntering: Options / Help switch on top (the menu returns reset), Quit quits. */
    private function enter(): OverlayResult
    {
        $cmd = $this->menu->step(new KeyMsg(KeyType::Enter))->cmd();
        $chosen = $cmd === null ? null : $cmd();
        if (!$chosen instanceof MenuSelectedMsg) {
            return OverlayResult::keep($this);
        }
        // The App answers with its quit Cmd (config save first). Named rather
        // than inlined: sugar-core's descriptor census reads the argument of
        // anything called close(), and has no word for a closure literal.
        $quit = static fn (): Msg => new QuitRequestMsg();

        return match ($chosen->id) {
            self::IDS[self::OPTIONS] => new OverlayResult(self::new(), null, Menus::options()),
            self::IDS[self::HELP] => new OverlayResult(self::new(), null, Menus::help()),
            default => OverlayResult::close($quit),
        };
    }

    public function paint(Surface $surface, OverlayContext $c): void
    {
        $ink = $c->ink;
        $tty = $c->tty();
        $y = self::top($c->rows);
        $delta = self::logoDelta($c);
        if ($delta !== 0) {
            Logo::paint($surface, $y - 1, $c->logo->art, $c->logo->frameIndex, $ink);
        } else {
            Banner::paint($surface, $y - 1, $ink, $tty);
        }
        $profile = $ink->profile();
        $cy = $y + 7 + $delta;
        foreach (self::WIDTHS as $i => $w) {
            // Finding 137: under tty_mode the swap used to collapse to
            // colour-only focus (hi_fg vs main_fg) — invisible on greyscale,
            // whiteout and NO_COLOR hosts. The frame-char swap (SELECTED
            // double-lines vs NORMAL light lines) now reads in tty mode
            // too; the colour still rides the tty arms below.
            $art = $i === $this->selected ? self::SELECTED[$i] : self::NORMAL[$i];
            foreach ($art as $ic => $line) {
                if ($tty) {
                    $sgr = $i === $this->selected ? $ink->fg('hi_fg') : $ink->fg('main_fg');
                } elseif ($i === $this->selected) {
                    $sgr = Color::hex(Banner::COLORS[$ic * 2])->toFg($profile);
                } else {
                    $grey = self::NORMAL_GREYS[$ic];
                    $sgr = Color::rgb($grey, $grey, $grey)->toFg($profile);
                }
                MenuDraw::at($surface, $cy++, intdiv($c->cols, 2) - intdiv($w, 2), $line, $sgr . MenuDraw::BOLD);
            }
        }
    }
}
