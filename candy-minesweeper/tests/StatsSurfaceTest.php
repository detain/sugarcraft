<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Lang;
use SugarCraft\Minesweeper\Stats;
use SugarCraft\Minesweeper\Ui\CustomDifficulty;

/**
 * msw-08 (findings 010/095): with persistence enabled the stats were
 * invisible — reading your best time meant `cat`ing the JSON, a NEW BEST
 * badge never said WHICH record fell, and no screen named the preset or
 * hinted that custom shapes exist. These pins own the three surfaces: the
 * status line's preset/best segments (gated on stats being kept), the
 * banner's beaten-record suffix, and the plain no-stats status staying
 * byte-identical so every golden that predates this row still proves.
 */
final class StatsSurfaceTest extends TestCase
{
    private static function key(KeyType $type, string $rune = ''): KeyMsg
    {
        return new KeyMsg($type, $rune);
    }

    /** Drive cursor moves through update() so afterAction() stamps. */
    private static function driveTo(Game $g, int $x, int $y): Game
    {
        while ($g->cursorX !== $x) {
            [$g, ] = $g->update($g->cursorX < $x ? self::key(KeyType::Right) : self::key(KeyType::Left));
        }
        while ($g->cursorY !== $y) {
            [$g, ] = $g->update($g->cursorY < $y ? self::key(KeyType::Down) : self::key(KeyType::Up));
        }
        return $g;
    }

    /** Open every safe cell (rand→0 Easy flood-resolves to a win). */
    private function winDrive(Game $g): Game
    {
        [$g, ] = $g->update(self::key(KeyType::Space));
        $b = $g->board;
        for ($y = 0; $y < $b->height; $y++) {
            for ($x = 0; $x < $b->width; $x++) {
                $c = $b->cell($x, $y);
                if ($c !== null && !$c->mine && !$c->revealed) {
                    $g = self::driveTo($g, $x, $y);
                    [$g, ] = $g->update(self::key(KeyType::Space));
                    if ($g->board->isWon()) {
                        break 2;
                    }
                }
            }
        }
        $this->assertTrue($g->board->isWon(), 'sanity: drive reached the win');

        return $g;
    }

    public function testPresetStatusWithStatsNamesThePresetAndDashesAnEmptyRecord(): void
    {
        $view = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0, stats: new Stats())->view();

        $this->assertStringContainsString(Lang::t('ui.preset_standard'), $view, 'stats keep score — the status must say for which preset');
        $this->assertStringContainsString('best: --', $view, 'no record yet, the segment shows a placeholder');
        $this->assertStringNotContainsString('mines: 12', $view, 'the preset name replaces the redundant mine count');
    }

    public function testPresetStatusShowsTheCurrentBestTime(): void
    {
        $stats = new Stats(standardGames: 5, standardWins: 2, standardBest: 42);
        $view = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0, stats: $stats)->view();

        $this->assertStringContainsString('best: 0:42', $view, 'the stored tally must surface without catting the JSON');
    }

    public function testCustomBoardStatusSpellsItsRawShape(): void
    {
        // 12×8 with 10 mines matches no preset — the head segment is the
        // width-first custom label routed through CustomDifficulty::labelShape
        // (msw-09/-033), so the board proves custom sizes exist in the same
        // vocabulary the form and CLI speak.
        $game = Game::withCustom(12, 8, 10, static fn(int $max): int => 0, stats: new Stats());

        $view = $game->view();
        $this->assertStringContainsString('12×8 · 10 mines  ·  ', $view, 'custom head names its own shape (width×height · mines per the naming law)');
        $this->assertStringContainsString('best: --', $view, 'custom boards tally nothing, the placeholder stays');
    }

    public function testNoStatsStatusStaysThePlainLegacyLine(): void
    {
        $view = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0)->view();

        $this->assertStringContainsString('mines: 12', $view);
        $this->assertStringNotContainsString('best:', $view, 'nothing is being tallied, nothing is advertised');
    }

    public function testBannerNamesTheRecordItBeat(): void
    {
        $g = $this->winDrive(Game::withDifficulty(
            Difficulty::Easy,
            static fn(int $max): int => 0,
            stats: new Stats(easyGames: 1, easyWins: 0, easyBest: 3600),
        ));

        $this->assertTrue($g->newBest, 'sanity: a sub-hour win beat the stored hour');
        $this->assertSame(3600, $g->beatenRecord, 'the fallen record survives the tally merge long enough to be quoted');
        $view = $g->view();
        $this->assertStringContainsString(
            Lang::t('ui.beat_best', ['prev' => '60:00']),
            $view,
            'the banner must name the number it beat, not just wave a badge',
        );
    }

    public function testFirstRecordWearsTheBareBadge(): void
    {
        $g = $this->winDrive(Game::withDifficulty(
            Difficulty::Easy,
            static fn(int $max): int => 0,
            stats: new Stats(),
        ));

        $this->assertTrue($g->newBest);
        $this->assertNull($g->beatenRecord, 'there was no record to beat');
        $this->assertStringContainsString(Lang::t('ui.new_best'), $g->view());
        $this->assertStringNotContainsString(
            Lang::t('ui.beat_best', ['prev' => '0:00']),
            $g->view(),
            'a first win quotes no fallen time (the arrow check would be silly — the help footer has arrows)',
        );
    }

    public function testRestartClearsTheBeatenRecord(): void
    {
        $g = $this->winDrive(Game::withDifficulty(
            Difficulty::Easy,
            static fn(int $max): int => 0,
            stats: new Stats(easyGames: 1, easyWins: 0, easyBest: 3600),
        ));
        $this->assertNotNull($g->beatenRecord, 'sanity: the win named a record');

        [$restarted, ] = $g->update(self::key(KeyType::Char, 'r'));

        $this->assertFalse($restarted->newBest, 'msw-03 sticky-badge carry');
        $this->assertNull($restarted->beatenRecord, 'a fresh board has quoted nobody');
    }

    /**
     * candy-minesweeper-031: games/wins/win-rate were tallied to disk but
     * painted nowhere — the picker is the one screen that shows all four
     * preset buckets at once, so the aggregate ledger surfaces there. The
     * expected rows are composed through the same Lang::t the renderer
     * reads, which keeps the pin locale-independent while still pinning
     * the values: a mutation that drops the segment, swaps games for
     * wins, omits the never-played bucket, or formats the rate with a
     * fixed decimal (40.0 where 40 is the honest figure) reddens exactly
     * its leg.
     */
    public function testPickerRowsCarryEveryPresetsGamesWinsAndRate(): void
    {
        $stats = new Stats(
            easyGames: 2, easyWins: 2,
            standardGames: 5, standardWins: 2, standardBest: 42,
            mediumGames: 0, mediumWins: 0,
            expertGames: 3, expertWins: 1,
        );
        $view = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0, stats: $stats)->withPicker()->view();

        $tally = static fn(int $games, int $wins, string $rate): string => Lang::t('ui.picker_tally', [
            'games' => $games,
            'wins'  => $wins,
            'rate'  => $rate,
        ]);

        $this->assertStringContainsString(
            '1 · ' . Lang::t('ui.preset_easy') . ' · ' . CustomDifficulty::labelShape(9, 9, 10) . ' · ' . $tally(2, 2, '100'),
            $view,
            'a clean sheet reads 100, not 100.0',
        );
        $this->assertStringContainsString(
            '2 · ' . Lang::t('ui.preset_standard') . ' · ' . CustomDifficulty::labelShape(10, 10, 12) . ' · ' . $tally(5, 2, '40'),
            $view,
            'the live preset reads its own tally on its row',
        );
        $this->assertStringContainsString(
            '3 · ' . Lang::t('ui.preset_medium') . ' · ' . CustomDifficulty::labelShape(16, 16, 40) . ' · ' . $tally(0, 0, '0'),
            $view,
            'a never-played preset answers zero rather than vanishing from the ledger it belongs to',
        );
        $this->assertStringContainsString(
            '4 · ' . Lang::t('ui.preset_expert') . ' · ' . CustomDifficulty::labelShape(30, 16, 99) . ' · ' . $tally(3, 1, '33.3'),
            $view,
            'one third is 33.3 — the tenth stays visible where a whole-percent round would lie',
        );
    }

    public function testPickerRowsStayUntouchedWhileStatsAreOff(): void
    {
        $view = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0)->withPicker()->view();

        foreach (Game::presetKeys() as $key => $preset) {
            $plain = $key . ' · ' . Lang::t('ui.preset_' . strtolower($preset->name))
                . ' · ' . CustomDifficulty::labelShape($preset->width(), $preset->height(), $preset->mines());
            $this->assertStringContainsString($plain, $view, 'the shape row is the pre-tally line, byte for byte');
            $this->assertStringNotContainsString(
                $plain . ' ·',
                $view,
                'nothing is being tallied, so no row may advertise a tally',
            );
        }
    }

    public function testStatusSegmentsFitTheFortyColumnBudget(): void
    {
        $stats = new Stats(standardGames: 5, standardWins: 2, standardBest: 3599);
        $game = Game::withDifficulty(Difficulty::Standard, static fn(int $max): int => 0, stats: $stats)
            ->update(new WindowSizeMsg(40, 40))[0];
        foreach (explode("\n", $game->view()) as $line) {
            $clean = rtrim(preg_replace('/\x1b\[[0-9;]*m/', '', $line) ?? $line, ' ');
            $this->assertLessThanOrEqual(40, mb_strlen($clean), "narrow stats status overflows: {$clean}");
        }
    }
}
