<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Minesweeper\Board;
use SugarCraft\Minesweeper\Cell;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Lang;
use SugarCraft\Minesweeper\Renderer;
use SugarCraft\Minesweeper\Stats;
use SugarCraft\Minesweeper\Support\Keymap;
use SugarCraft\Core\Util\Width;

/**
 * The frame's footer promised "each line stays under
 * 80 cells" while the French help lines measured 78-79 BEFORE the two-cell
 * indent — a claim no test checked. This guard renders the frame in every
 * shipped locale and fails loudly on any line that would wrap on an 80-column
 * terminal.
 *
 * Status lines are locale-rendered too: the guard pins fresh, exploded and
 * won-with-a-three-digit-time boards, so banners and the timer format ride
 * the same budget. The notice toast used to be "excluded by construction"
 * on an unguarded claim (finding -087) — every toast key the code can
 * produce now rides the budget with its LOCALE'S OWN translated value in
 * both arms.
 */
final class FooterWidthGuardTest extends TestCase
{
    private const MAX_LINE = 80;

    /**
     * The full roster of notice toasts Game::withNotice/notice-mutate can
     * carry (msw-35, finding -087) — keys, not baked strings, so the guard
     * renders each locale's own value.
     *
     * @var list<string>
     */
    private const NOTICE_KEYS = [
        'ui.saved',
        'ui.save_failed',
        'ui.loaded',
        'ui.no_save',
        'ui.load_refused',
        'ui.restarted',
        'ui.confirm_quit',
        'ui.chord_not_ready',
        'ui.resume',
        'ui.game_over',
        'ui.flags_full',
    ];

    /**
     * @return list<array{0:string,1:Game}>
     */
    private static function toastFixtures(): array
    {
        $legs = [];
        foreach (self::NOTICE_KEYS as $key) {
            $legs[] = ['toast ' . $key, Game::withDifficulty(Difficulty::Standard, notice: Lang::t($key))];
        }
        return $legs;
    }

    /** @return list<array{0:string,1:Game}> */
    private function fixtures(): array
    {
        $fresh = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0);

        // Exploded 3x3 with a detonated mine: hand-built through the public
        // Board ctor (LossBoardGlyphTest idiom) so no drive randomness is
        // involved. Cursor parked off any flagged cell.
        $mines = [[false, false, false], [false, true, false], [true, false, false]];
        $rows = [];
        $adj = [[1, 2, 1], [2, 0, 3], [1, 3, 1]];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = new Cell(
                    mine: $mines[$y][$x],
                    revealed: $y === 1 && $x === 1,
                    flagged: false,
                    adjacent: $mines[$y][$x] ? 0 : $adj[$y][$x],
                );
            }
            $rows[] = $row;
        }
        $exploded = new Game(
            board: Board::fromRows(3, 3, 2, $rows, minesPlaced: true, exploded: true, revealedCount: 1, flaggedCount: 0),
            cursorX: 0,
            cursorY: 0,
        );

        // Won board carrying a >1h frozen time — the longest timer suffix.
        $winRows = [];
        for ($y = 0; $y < 2; $y++) {
            $row = [];
            for ($x = 0; $x < 2; $x++) {
                $row[] = new Cell(mine: false, revealed: true, flagged: false, adjacent: 0);
            }
            $winRows[] = $row;
        }
        // 2x2 with a mine cannot be won (revealedCount can never reach w*h-m
        // with the mine unopened), so use 3x3/8 safe cells all revealed.
        $safe = [];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = $y === 0 && $x === 0
                    ? new Cell(mine: true)
                    : new Cell(mine: false, revealed: true, flagged: false, adjacent: $x === 1 || $y === 1 ? 1 : 0);
            }
            $safe[] = $row;
        }
        $safeBoard = Board::fromRows(3, 3, 1, $safe, minesPlaced: true, exploded: false, revealedCount: 8, flaggedCount: 0);
        $won = new Game(
            board: $safeBoard,
            cursorX: 2,
            cursorY: 2,
            elapsedSeconds: 3625,
        );
        unset($winRows);

        return [['fresh', $fresh], ['exploded', $exploded], ['won+3digit', $won],
            // Expert (30×16) is the widest shipped preset board — 16+8 = 24
            // rows, the exact boot-fit floor, and the longest footer budget.
            ['expert', Game::withDifficulty(Difficulty::Expert)],
            // msw-08: the stats variant of the status line (preset name +
            // best-time segment with the widest legal number) and the
            // banner that quotes a beaten record — both ride the same
            // budget as the plain strings, in every locale.
            ['stats-status', Game::withDifficulty(
                Difficulty::Expert,
                static fn(int $max): int => 0,
                stats: new Stats(expertGames: 1, expertBest: 3599),
            )],
            ['stats-beat-banner', new Game(
                board: $safeBoard,
                cursorX: 2,
                cursorY: 2,
                elapsedSeconds: 3625,
                stats: new Stats(easyGames: 2, easyWins: 1, easyBest: 3600),
                newBest: true,
                beatenRecord: 3600,
            )],
            // msw-17: the signed over-flag counter (a restored board's flags
            // past the mine count) rides the same budget with its minus sign.
            ['over-flag', new Game(board: (static function (): Board {
                $rows = [];
                for ($y = 0; $y < 3; $y++) {
                    $row = [];
                    for ($x = 0; $x < 3; $x++) {
                        $mine = ($x === 1 && $y === 1) || ($x === 2 && $y === 2);
                        $row[] = new Cell(mine: $mine, flagged: !$mine && $x + $y < 3);
                    }
                    $rows[] = $row;
                }
                return Board::fromRows(3, 3, 2, $rows, minesPlaced: true, exploded: false, revealedCount: 0, flaggedCount: 5);
            })())],
            // msw-09: the new-game picker overlay and the custom-board form
            // shown WITH a refusal line (the validator's own translated
            // message) ride the same 80-cell budget as the game frame.
            ['picker', self::pickerFixture()],
            // candy-minesweeper-031: the picker's per-preset tally segment
            // (games · wins · rate), with the widest legal digits — every
            // locale's own copy of the row rides the same budget.
            ['picker-tally', self::tallyPickerFixture()],
            ['form-refused', self::refusedFormFixture()],
            // msw-35 (finding -087): the toast legs — every notice key, in
            // this locale's own words, on the 80-cell budget.
            ...self::toastFixtures(),
        ];
    }

    /** `n` from a fresh Easy board — the plain preset list. */
    private static function pickerFixture(): Game
    {
        [$picker] = Game::withDifficulty(Difficulty::Easy)
            ->update(new KeyMsg(KeyType::Char, 'n'));
        return $picker;
    }

    /**
     * The picker over a kept ledger (candy-minesweeper-031): every preset
     * row wears its games · wins · rate tally, with three-digit counts and
     * a three-digit rate-free row — the widest digits the app realistically
     * paints — so the tally segment rides the 80-cell budget in each
     * locale's own words.
     */
    private static function tallyPickerFixture(): Game
    {
        return Game::withDifficulty(
            Difficulty::Easy,
            static fn(int $max): int => 0,
            stats: new Stats(
                easyGames: 999, easyWins: 999,
                standardGames: 999, standardWins: 999, standardBest: 3599,
                mediumGames: 999, mediumWins: 0,
                expertGames: 999, expertWins: 999, expertBest: 3599,
            ),
        )->withPicker();
    }

    /** Picker → `c` → retyped to 3×3/1 → submit → refused (min-area law,
     *  msw-18). Built per-locale so the error string is that locale's own. */
    private static function refusedFormFixture(): Game
    {
        $press = static fn(Game $g, KeyType $t, string $rune = ''): Game => $g->update(new KeyMsg($t, $rune))[0];
        $g = self::pickerFixture();
        $g = $press($g, KeyType::Char, 'c');
        $g = $press($g, KeyType::Backspace);
        $g = $press($g, KeyType::Char, '3');
        $g = $press($g, KeyType::Enter);
        $g = $press($g, KeyType::Backspace);
        $g = $press($g, KeyType::Char, '3');
        $g = $press($g, KeyType::Enter);
        $g = $press($g, KeyType::Backspace);
        $g = $press($g, KeyType::Backspace);
        $g = $press($g, KeyType::Char, '1');
        return $press($g, KeyType::Enter);
    }

    public function testEveryFrameLineFitsEightyColumnsInEveryLocale(): void
    {
        $locales = [];
        foreach (glob(__DIR__ . '/../lang/*.php') as $file) {
            $locales[] = basename($file, '.php');
        }
        $this->assertNotEmpty($locales, 'sanity: locales ship in lang/');

        $previous = T::locale();
        try {
            foreach ($locales as $locale) {
                T::setLocale($locale);
                foreach ($this->fixtures() as [$name, $game]) {
                    foreach (explode("\n", Renderer::render($game)) as $line) {
                        $clean = rtrim(preg_replace('/\x1b\[[0-9;]*m/', '', $line) ?? $line, ' ');
                        $width = Width::of($clean);
                        $this->assertLessThanOrEqual(
                            self::MAX_LINE,
                            $width,
                            "locale {$locale} fixture {$name}: line wraps at {$width} cells: {$clean}",
                        );
                    }
                }
            }
        } finally {
            T::setLocale($previous);
        }
    }

    /**
     * Terminal fit (candy-minesweeper-001): on a narrow terminal the footer
     * word-wraps inside the live columns instead of reflowing the screen —
     * every rendered line of every locale must respect a 40-column budget.
     */
    public function testEveryFrameLineFitsFortyColumnsInEveryLocale(): void
    {
        // Built inside the locale loop (msw-09): the refused-form fixture
        // bakes the validator's translated message into model state at
        // drive time, so it must be driven under each locale.
        $fixtures = static fn(): array => [
            ['fresh', Game::withDifficulty(Difficulty::Easy)],
            ['expert', Game::withDifficulty(Difficulty::Expert)],
            // msw-35 (finding -087): real translated toasts, not the old
            // literal 'saved' that no production code path can produce.
            ...self::toastFixtures(),
            // msw-08 stats status must word-wrap inside the live columns too.
            ['stats', Game::withDifficulty(
                Difficulty::Expert,
                static fn(int $max): int => 0,
                stats: new Stats(expertGames: 1, expertBest: 3599),
            )],
            // msw-16: the post-mortem legend swap must ride this budget too.
            ['exploded', (static function (): Game {
                $mines = [[false, false, false], [false, true, false], [true, false, false]];
                $rows = [];
                for ($y = 0; $y < 3; $y++) {
                    $row = [];
                    for ($x = 0; $x < 3; $x++) {
                        $row[] = new Cell(mine: $mines[$y][$x], revealed: $y === 1 && $x === 1);
                    }
                    $rows[] = $row;
                }
                return new Game(
                    board: Board::fromRows(3, 3, 2, $rows, minesPlaced: true, exploded: true, revealedCount: 1, flaggedCount: 0),
                    cursorX: 0,
                    cursorY: 0,
                );
            })()],
            // msw-09: the picker overlay and the refused custom-board form
            // wrap inside the live columns too (finding 001 clamp covers
            // every frame the app can paint, not just the board one).
            ['picker', self::pickerFixture()],
            // candy-minesweeper-031: the tally rows word-wrap inside the
            // live columns like every other picker line.
            ['picker-tally', self::tallyPickerFixture()],
            ['form-refused', self::refusedFormFixture()],
        ];
        $locales = array_map('basename', array_combine($glob = glob(__DIR__ . '/../lang/*.php') ?: [], $glob));
        $this->assertNotEmpty($locales);

        $previous = T::locale();
        try {
            foreach ($locales as $locale) {
                T::setLocale($locale);
                foreach ($fixtures() as [$name, $game]) {
                    $narrow = $game->update(new WindowSizeMsg(40, 40))[0];
                    foreach (explode("\n", Renderer::render($narrow)) as $line) {
                        $clean = rtrim(preg_replace('/\x1b\[[0-9;]*m/', '', $line) ?? $line, ' ');
                        $width = Width::of($clean);
                        $this->assertLessThanOrEqual(
                            40,
                            $width,
                            "locale {$locale} narrow fixture {$name}: line overflows at {$width} cells: {$clean}",
                        );
                    }
                }
            }
        } finally {
            T::setLocale($previous);
        }
    }

    /**
     * The completeness law the footer carries (candy-minesweeper-003): the
     * legend is the app's only discoverability surface, so every verb on the
     * remappable map must name itself in the English help lines — except the
     * four row-jump nav twins, dated-exempt because Game keeps the "80-cell
     * legend has no room" note and the -003 fix spent the freed budget on n
     * and the marker cycle. Each exemption is re-checked for key presence
     * against the live map, so a fifth silently-skipped verb reddens this
     * census and so does a stale exemption left behind.
     */
    public function testTheLegendNamesEveryBoundKeyInEnglish(): void
    {
        $strings = require __DIR__ . '/../lang/en.php';
        $legend = $strings['ui.help_moves'] . ' ' . $strings['ui.help_board'] . ' ' . $strings['ui.help_session'];

        $navTwins = ['jumpStart', 'jumpEnd', 'pageUp', 'pageDown'];
        foreach ($navTwins as $verb) {
            $this->assertArrayHasKey($verb, Keymap::MAP, "stale exemption: {$verb} is no longer a bound verb");
        }

        // Special-key spellings as the legend prints them; the hjkl cluster
        // covers the four letter twins in one token, and bare letters ride
        // word boundaries so 'f' only counts as the key, never as the first
        // letter of its own label.
        $spellings = ['up' => '↑', 'down' => '↓', 'left' => '←', 'right' => '→', 'space' => 'space', 'enter' => 'enter', 'escape' => 'Esc'];

        foreach (array_diff(array_keys(Keymap::MAP), $navTwins) as $verb) {
            foreach (Keymap::MAP[$verb] as $chord) {
                if (isset($spellings[$chord])) {
                    $this->assertStringContainsString($spellings[$chord], $legend, "legend dropped {$verb} ({$chord})");
                } elseif (in_array($chord, ['h', 'j', 'k', 'l'], true)) {
                    $this->assertStringContainsString('hjkl', $legend, "legend dropped {$verb} (hjkl cluster)");
                } else {
                    $this->assertMatchesRegularExpression('/(?<![\p{L}\p{N}])' . $chord . '(?![\p{L}\p{N}])/u', $legend, "legend dropped {$verb} ({$chord})");
                }
            }
        }

        // Controls living OUTSIDE the map by dated decision — the uppercase
        // save/load runes and the terminal's own interrupt — plus the mouse
        // trio and the third marker state the legend must now show
        // (candy-minesweeper-009).
        foreach (['S', 'L'] as $rune) {
            $this->assertMatchesRegularExpression('/(?<![\p{L}\p{N}])' . $rune . '(?![\p{L}\p{N}])/u', $legend, "legend dropped the {$rune} rune");
        }
        $this->assertStringContainsString('Ctrl+C', $legend, 'legend dropped the interrupt chord');
        foreach (['left-click', 'right-click', 'middle-click'] as $mouse) {
            $this->assertStringContainsString($mouse, $strings['ui.help_board'], "board legend lost the {$mouse} action");
        }
        $this->assertStringContainsString('/?', $strings['ui.help_board'], 'board legend must name the ? marker beside the flag');
    }
}
