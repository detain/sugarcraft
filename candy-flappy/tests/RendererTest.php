<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Flappy\Bird;
use SugarCraft\Flappy\Game;
use SugarCraft\Flappy\Renderer;
use PHPUnit\Framework\TestCase;

use SugarCraft\Flappy\Tests\Support\UsesHermeticConfig;

final class RendererTest extends TestCase
{
    use UsesHermeticConfig;

    private function game(): Game
    {
        // Deterministic PRNG: always return 0 → pipes pin to top.
        // M10: flap once so the board is LIVE, not on the ready card.
        [$g, ] = Game::start(static fn(int $max): int => 0, $this->hermeticConfigDir())
            ->update(new KeyMsg(KeyType::Space));
        return $g;
    }

    public function testRenderHasBirdGlyph(): void
    {
        // flappy-32: game() flaps, so the bird is CLIMBING and points up —
        // the velocity matrix test below owns all three buckets.
        $out = Renderer::render($this->game());
        $this->assertStringContainsString('^', $out);
    }

    public function testBirdGlyphPointsItsVelocity(): void
    {
        // flappy-32 (finding -035): climbing '^', level '>', falling 'v' —
        // the view finally reads the velocity the physics computes every
        // tick. ASCII posture so the cells are bare bytes.
        $spawn = Bird::spawn(Game::BIRD_COL, 9.0);
        $climbing = $spawn->flap();
        $falling = $climbing;
        // GRAVITY 18/s at 30 tps = +0.6 cells/s per tick; 17 ticks off the
        // -10 kick lands at +0.2 — just past the apex.
        for ($i = 0; $i < 17; $i++) {
            $falling = $falling->tick();
        }
        $this->assertGreaterThan(0.0, $falling->body->velocity->y, 'fixture must be past the apex');

        foreach ([
            '>' => $spawn,
            '^' => $climbing,
            'v' => $falling,
        ] as $glyph => $bird) {
            $g = new Game(
                bird: $bird,
                pipes: [],
                started: true,
                configDir: $this->hermeticConfigDir(),
                colorProfile: ColorProfile::Ascii,
            );
            $lines = explode("\n", $g->view());
            $cell = substr((string) $lines[1 + $bird->row()], Game::BIRD_COL + 1, 1);
            $this->assertSame($glyph, $cell, 'bird glyph for velocity ' . $bird->body->velocity->y);
        }
    }

    public function testRenderShowsScore(): void
    {
        $out = Renderer::render($this->game());
        $this->assertStringContainsString('score:', $out);
    }

    public function testRenderShowsHelpHintWhenAlive(): void
    {
        $out = Renderer::render($this->game());
        $this->assertStringContainsString('flap', $out);
        $this->assertStringContainsString('quit', $out);
        $this->assertStringNotContainsString('splat', $out);
    }

    public function testRenderShowsCrashHint(): void
    {
        $g = new Game(
            bird:  $this->game()->bird,
            pipes: [],
            score: 0,
            crashed: true,
            highScores: [],
        );
        $out = Renderer::render($g);
        $this->assertStringContainsString('splat', $out);
        $this->assertStringContainsString('press r', $out);
    }

    public function testRenderHasNonZeroDimensions(): void
    {
        $out = Renderer::render($this->game());
        $lines = explode("\n", $out);
        $this->assertGreaterThan(Game::HEIGHT, count($lines));
    }

    public function testRenderShowsNewHighScoreBanner(): void
    {
        // Build a crashed Game where the score IS a strict new record.
        // withHighScore(99) on an empty list creates newRecord=true.
        $base = new Game(
            bird:  $this->game()->bird,
            pipes: [],
            score: 0,
            crashed: false,
            highScores: [],
        );
        $crashed = $base->tickN(80);  // crash into floor
        $withScore = new Game(
            bird: $crashed->bird,
            pipes: $crashed->pipes,
            score: 99,
            crashed: true,
            tickIndex: $crashed->tickIndex,
            highScores: [99],
            newRecord: true,
        );
        $out = Renderer::render($withScore);
        $this->assertStringContainsString('NEW BEST', $out);
        $this->assertStringContainsString('🏆', $out);
    }

    public function testRenderShowsBestLineWhenNotARecord(): void
    {
        // Crashed with score below existing best — shows "best:" not "NEW BEST".
        $g = new Game(
            bird:  $this->game()->bird,
            pipes: [],
            score: 3,
            crashed: true,
            highScores: [10, 20],  // best is 20
            newRecord: false,
        );
        $out = Renderer::render($g);
        $this->assertStringContainsString('best:', $out);
        $this->assertStringNotContainsString('NEW BEST', $out);
    }

    public function testRenderTieDoesNotShowNewRecord(): void
    {
        // Tie (score equals best but doesn't beat it) — newRecord must be false.
        // The score=10, highScores=[10] means newRecord=false (not strictly greater).
        $g = new Game(
            bird:  $this->game()->bird,
            pipes: [],
            score: 10,
            crashed: true,
            highScores: [10],  // score equals best, not greater
            newRecord: false,
        );
        $out = Renderer::render($g);
        $this->assertStringNotContainsString('NEW BEST', $out);
        $this->assertStringContainsString('best:', $out);
    }

    /**
     * m6: pickHint's budget must equal the assembled status row. The old live
     * path under-counted by the four cells bestLine trails, so the full hint
     * was chosen for rows that only fit after fit() truncated them — the
     * giveaway is a status row containing NEITHER complete hint. Sweeps both
     * live postures across the band where budget and truth used to diverge.
     */
    public function testTheLiveStatusHintIsNeverMidRowTruncated(): void
    {
        $cases = [
            [true, 'space/⏎/↑/w flap · r restart · q quit', 'space flap · q quit'],
            [false, 'press space/⏎/↑/w to start · q quit', 'space to start · q quit'],
        ];
        foreach ($cases as [$started, $full, $short]) {
            for ($cols = Game::MIN_COLS; $cols <= Game::MIN_COLS + 19; $cols++) {
                $g = new Game(
                    bird: $this->game()->bird,
                    pipes: [],
                    score: 12345,
                    crashed: false,
                    started: $started,
                    highScores: [678],
                    frameCols: $cols,
                );
                $rows = explode("\n", Renderer::render($g));
                $status = $rows[count($rows) - 2];
                $this->assertLessThanOrEqual($cols, Width::of($status), "live status overran {$cols} cols (started=" . var_export($started, true) . ')');
                $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $status);
                $this->assertTrue(
                    str_contains($plain, $full) || str_contains($plain, $short),
                    "live hint truncated mid-word at {$cols} cols (started=" . var_export($started, true) . ')',
                );
            }
        }
    }

    /**
     * m6 companion: the crash path's budget already carried its three-cell
     * tail and matched the row exactly. fit() is SKIPPED from MIN_COLS+20 up,
     * so this band has no truncation safety net — pin the exact fit at the
     * width where the record banner's row (measured 83 cells) just clears it.
     */
    public function testTheCrashRecordRowFitsWhereFitIsSkipped(): void
    {
        for ($cols = 83; $cols <= 86; $cols++) {
            $g = new Game(
                bird: $this->game()->bird,
                pipes: [],
                score: 500,
                crashed: true,
                highScores: [500],
                newRecord: true,
                frameCols: $cols,
            );
            $rows = explode("\n", Renderer::render($g));
            $status = $rows[count($rows) - 2];
            $this->assertLessThanOrEqual($cols, Width::of($status), "crash record row overran {$cols} cols");
            $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $status);
            $this->assertStringContainsString('💥 splat — press r to restart · q to quit', $plain);
        }
    }

    /**
     * n9: at the 62-column floor the board row carrying the burst glyph must
     * keep its right border. The old full-width 💥 made that row 63 cells, so
     * fit() truncated it and the border was clipped away one column short.
     * Pin: every row of a crashed floor frame stays within budget, and the
     * burst's own row still ends on the │ border after ANSI is stripped.
     */
    public function testTheCrashBurstLeavesTheFloorFrameBorderIntact(): void
    {
        $g = new Game(
            bird: $this->game()->bird,
            pipes: [],
            score: 3,
            crashed: true,
            highScores: [42],
            frameCols: Game::MIN_COLS,
        );
        $rows = explode("\n", Renderer::render($g));
        $burstRows = 0;
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(Game::MIN_COLS, Width::of($row));
            $plain = (string) preg_replace('/\e\[[0-9;]*m/', '', $row);
            if (str_contains($plain, '✕')) {
                $burstRows++;
                $this->assertStringEndsWith('│', $plain, 'burst row lost its right border at the floor width');
            }
        }
        $this->assertSame(1, $burstRows, 'the crash burst is on the board exactly once');
    }

    public function testTheCellLoopCarriesNoStyleConstruction(): void
    {
        // M23 structural pin: the per-cell glyph path must draw from the
        // memoised styled strings — a reintroduced Style::new() inside
        // cellGlyph is the regression this catches.
        $src = (string) file_get_contents(__DIR__ . '/../src/Renderer.php');
        $start = strpos($src, 'private static function cellGlyph(');
        $this->assertIsInt($start);
        $body = substr($src, $start);
        $this->assertStringNotContainsString('Style::new()', $body);
        $this->assertStringNotContainsString('Color::hex(', $body);
    }
    /**
     * P4-3c: the notice fold now rides sugar-core Width::wrapWords at the
     * same 38-cell budget. The No-TTY refusal is a bare fold (no frame), so
     * every emitted row must fit the budget, and the fold must have folded
     * (the shipped lines exceed 38 cells end to end).
     */
    public function testNoTtyRefusalRowsStayInsideTheNoticeBudget(): void
    {
        $g = new Game(
            bird: Bird::spawn(Game::BIRD_COL, 9.0),
            pipes: [],
            colorProfile: ColorProfile::NoTty,
        );
        $rows = explode("\n", Renderer::render($g));
        $this->assertGreaterThanOrEqual(3, count($rows), 'the shipped lines must fold');
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(38, Width::of($row), 'no refusal row may exceed the budget: '.$row);
        }
    }

    /** P4-3c: the too-small notice folds on the same 38-cell budget. */
    public function testTooSmallNoticeRowsStayInsideTheNoticeBudget(): void
    {
        $g = new Game(
            bird: Bird::spawn(Game::BIRD_COL, 9.0),
            pipes: [],
            frameCols: 40,
            frameRows: 20,
        );
        $rows = explode("\n", Renderer::render($g));
        $this->assertGreaterThanOrEqual(3, count($rows), 'the notice and resume lines must fold');
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(38, Width::of($row), 'no size-notice row may exceed the budget: '.$row);
        }
    }

    /**
     * P4-3c parity law (as the deleted fold did, and Width::wrapWords
     * documents with breakWords: false): a word too wide for the budget
     * stands on its own line UNSPLIT. A generation-counter quarantine name
     * is 43 cells — wider than the 38-cell budget.
     */
    public function testAnOverWideQuarantineNameStandsAloneUnsplit(): void
    {
        $name = 'scores.json.corrupt-20261210-121314-000002';
        $this->assertGreaterThan(38, Width::of($name), 'fixture must be over the budget');
        $g = new Game(
            bird: Bird::spawn(Game::BIRD_COL, 9.0),
            pipes: [],
            quarantinedSave: $name,
        );
        $rows = array_map(trim(...), explode("\n", Renderer::render($g)));
        $this->assertContains($name, $rows, 'the artifact name must appear whole on its own row');
    }

    /**
     * P4-3c: word-pack semantics survived the move — runs of whitespace
     * collapse to single spaces, and no wrapped row carries edge padding
     * (the board indents with the joiner, never the words).
     *
     * STEP-39 (candy-flappy-001 / TEST-004): the trailing exact-row pin
     * (`['alpha beta', 'gamma']`) asserted sugar-core's internal packing
     * choice, not the fold contract flappy consumes — an upstream change
     * to WHERE the budget breaks these same three words would have
     * reddened flappy for a harmless formatting drift. The property reads
     * below keep the teeth that matter: rows trimmed, no double space
     * inside, every row within budget, and the word sequence intact end
     * to end (nothing split, dropped or reordered).
     */
    public function testFoldCollapsesWhitespaceRunsAndTrimsEdges(): void
    {
        $rows = Width::wrapWords('  alpha    beta  gamma  ', 12, breakWords: false);
        $this->assertNotSame([], $rows);
        foreach ($rows as $row) {
            $this->assertSame($row, trim($row), 'no row may carry edge padding');
            $this->assertStringNotContainsString('  ', $row, 'runs must collapse to one space');
            $this->assertLessThanOrEqual(12, Width::of($row), 'every folded row respects the budget');
        }
        // Boundary law: the fold repacks words, it never splits or drops
        // one — joined on a single space the rows read back the collapsed
        // input exactly.
        $this->assertSame('alpha beta gamma', implode(' ', $rows), 'the word sequence must survive the fold');
    }
}
