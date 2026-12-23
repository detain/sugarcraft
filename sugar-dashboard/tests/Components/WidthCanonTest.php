<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Card\Accordion;
use SugarCraft\Dashboard\Components\Card\ActivityEvent;
use SugarCraft\Dashboard\Components\Card\ActivityFeed;
use SugarCraft\Dashboard\Components\Card\Badge;
use SugarCraft\Dashboard\Components\Card\MetricCard;
use SugarCraft\Dashboard\Components\Card\MetricsGrid;
use SugarCraft\Dashboard\Components\Card\Profile;
use SugarCraft\Dashboard\Components\Media\Audio;
use SugarCraft\Dashboard\Components\Media\Avatar;
use SugarCraft\Dashboard\Components\Media\Picture;
use SugarCraft\Dashboard\Components\Media\Video;
use SugarCraft\Dashboard\Components\System\Console;
use SugarCraft\Dashboard\Components\System\ConsoleEntry;
use SugarCraft\Dashboard\Components\System\Log;
use SugarCraft\Dashboard\Components\System\LogEntry;
use SugarCraft\Dashboard\Components\System\LogViewer;
use SugarCraft\Dashboard\Components\System\ProgressList;
use SugarCraft\Dashboard\Components\System\Terminal;

/**
 * Present width canon family (S57 / D22).
 *
 * Every text surface below budgets a row in terminal CELLS but, before this
 * fix, cut and padded in a MIX of cells, codepoints and bytes. Non-ASCII is
 * the norm for a status dashboard, so a CJK or emoji run either overflowed
 * its frame (a codepoint clamp spends only 1 cell per CJK glyph where the
 * terminal lays 2) or sliced a multi-byte character in half (a byte substr).
 *
 * These pins route every surface through the sugar-core Width canon and hold
 * three invariants on a multibyte fixture: no visible row is wider than its
 * allocation, every rendered line is valid UTF-8 (no lone-byte slice), and a
 * row that must fit a tight slot actually does. Revert any clamp to
 * mb_substr/strlen and the matching row goes red.
 *
 * The round-1 fix adds a fourth invariant, liveness: the over-long-token cut
 * in System Log/Console must terminate when the slot is narrower than one
 * grapheme cluster. Those rows render in a child process under a wall
 * deadline, because an in-process hang stalls the runner instead of failing
 * the row.
 */
final class WidthCanonTest extends TestCase
{
    /** A CJK run: 7 codepoints, 21 bytes, 14 display cells. */
    private const CJK = '日本語のテキスト';

    /** Accented Latin: 8 codepoints, 13 bytes, 8 cells. */
    private const ACCENTED = 'Café Naïve';

    /** Emoji-presentation run: each is 2 cells. */
    private const EMOJI = '🎉🚀🔊 status';

    /**
     * @return array<string, array{0: string, 1: int, 2: callable(): string}>
     */
    public static function surfaces(): array
    {
        return [
            'Badge' => ['badge', 16, static fn (): string => self::fit(Badge::new(self::CJK . ' ' . self::EMOJI), 16, 1)->render()],
            'Profile' => ['profile', 24, static fn (): string => self::fit(
                Profile::new(self::CJK, self::ACCENTED, self::EMOJI . ' ' . self::CJK, self::CJK),
                24,
                14,
            )->render()],
            'MetricsGrid' => ['metrics', 30, static fn (): string => self::fit(
                MetricsGrid::new([new MetricCard(self::CJK . ' label', self::EMOJI)]),
                30,
                5,
            )->render()],
            'ActivityFeed' => ['feed', 40, static fn (): string => self::fit(
                ActivityFeed::new([new ActivityEvent(self::CJK, self::ACCENTED, self::EMOJI, 'commit', '12:34')]),
                40,
                3,
            )->render()],
            'Accordion' => ['accordion', 20, static fn (): string => self::fit(
                Accordion::new([['title' => self::CJK, 'content' => self::CJK . ' ' . self::EMOJI . ' ' . self::ACCENTED]]),
                20,
                10,
            )->render()],
            'Audio' => ['audio', 30, static fn (): string => self::fit(
                Audio::new()->withTitle(self::CJK)->withArtist(self::EMOJI),
                30,
                6,
            )->render()],
            'Video' => ['video', 30, static fn (): string => self::fit(Video::new(), 30, 6)->render()],
            'System/Log' => ['log', 30, static fn (): string => self::fit(
                Log::new()->withEntries([LogEntry::new(self::CJK . ' ' . self::EMOJI)]),
                30,
                5,
            )->render()],
            'System/Console' => ['console', 30, static fn (): string => self::fit(
                Console::new()->withEntries([ConsoleEntry::new(self::CJK . ' ' . self::EMOJI)]),
                30,
                5,
            )->render()],
            'System/LogViewer' => ['logviewer', 24, static fn (): string => self::fit(
                LogViewer::fromMessages([self::CJK . ' ' . self::EMOJI]),
                24,
                5,
            )->render()],
            'System/ProgressList' => ['progresslist', 40, static fn (): string => self::fit(
                ProgressList::new([['label' => self::CJK . ' ' . self::EMOJI, 'progress' => 0.5]]),
                40,
                3,
            )->render()],
            'System/Terminal' => ['terminal', 20, static fn (): string => self::fit(
                Terminal::new()->type(self::CJK . self::CJK),
                20,
                5,
            )->render()],
            'Media/Avatar' => ['avatar', 12, static fn (): string => self::fit(Avatar::fromName(self::CJK), 12, 5)->render()],
        ];
    }

    /**
     * setSize() returns a Sizer-typed clone; at runtime it is the concrete
     * component, so render() resolves. Narrowed here so the provider stays a
     * one-liner per surface.
     */
    private static function fit(object $component, int $w, int $h): object
    {
        /** @var \SugarCraft\Charts\Plot\Foundation\Sizer $component */
        return $component->setSize($w, $h);
    }

    /**
     * @param array{0: string, 1: int, 2: callable(): string} $_surface
     *
     * @dataProvider surfaces
     */
    public function testEveryRowFitsAllocationOnMultibyteFixture(string $label, int $width, callable $render): void
    {
        $out = $render();
        $this->assertNotSame('', $out, "$label rendered empty");

        foreach (explode("\n", $out) as $i => $line) {
            $visible = Ansi::strip($line);
            $cells = Width::string($visible);
            $this->assertLessThanOrEqual(
                $width,
                $cells,
                sprintf('%s: row %d is %d cells, over the %d-cell allocation (%s)', $label, $i, $cells, $width, $visible),
            );
        }
    }

    /**
     * @param array{0: string, 1: int, 2: callable(): string} $_surface
     *
     * @dataProvider surfaces
     */
    public function testNoLoneByteSlices(string $label, int $width, callable $render): void
    {
        $out = $render();
        foreach (explode("\n", $out) as $i => $line) {
            $visible = Ansi::strip($line);
            $this->assertTrue(
                mb_check_encoding($visible, 'UTF-8'),
                sprintf('%s: row %d is not valid UTF-8 — a byte slice cut a character in half', $label, $i),
            );
        }
    }

    /**
     * Direct mutation pins on the two canonical cut sites, so a revert to a
     * codepoint clamp is caught even if a component's chrome changes shape.
     */
    public function testBadgeCellClampIsNotCodepointClamp(): void
    {
        // 14 CJK cells in an inner slot of 16-2 = 14 cells: fits exactly once.
        // A codepoint clamp would keep all 7 codepoints = 14 cells but leave
        // the pad budget blind to the true width; the visible text must never
        // exceed the inner budget.
        $inner = 16 - 2;
        $badge = self::fit(Badge::new(self::CJK), 16, 1);
        $visible = Ansi::strip($badge->render());
        // The bracket frame is 2 cells; the content between is <= inner.
        $content = trim(str_replace(['[', ']'], '', $visible));
        $this->assertLessThanOrEqual($inner, Width::string($content));
    }

    public function testCjkMessageIsCellTruncated(): void
    {
        // A 14-cell CJK message into a 10-cell slot must measure <= 10 cells,
        // not the 10 codepoints (up to 20 cells) a mb_substr clamp yields.
        $log = self::fit(Log::new()->withEntries([LogEntry::new(self::CJK)]), 30, 6);
        foreach (explode("\n", $log->render()) as $line) {
            $this->assertLessThanOrEqual(30, Width::string(Ansi::strip($line)));
        }
    }

    public function testMetricValuesSurviveTheAnsiClamp(): void
    {
        // The card value/label lines carry inline ANSI. A codepoint clamp
        // (mb_strlen/mb_substr) counts the escape bytes and clips the visible
        // digits away to blank; the cell-aware clamp keeps them on the row.
        $grid = self::fit(
            MetricsGrid::new([new MetricCard('Revenue', '$12,450')]),
            60,
            5,
        );
        $stripped = Ansi::strip($grid->render());
        $this->assertStringContainsString('12,450', $stripped, 'metric value clipped away by a byte/cp clamp');
        $this->assertStringContainsString('Revenue', $stripped, 'metric label clipped away by a byte/cp clamp');
    }

    public function testAvatarInitialsAreNotByteSliced(): void
    {
        // A CJK single-token name: byte substr(0,2) would cut mid-character;
        // the codepoint slice yields the first two CJK chars, valid UTF-8.
        $avatar = self::fit(Avatar::fromName(self::CJK), 12, 5);
        $out = Ansi::strip($avatar->render());
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'), 'avatar initials sliced a lone byte');
    }

    public function testPictureInitialsAreNotByteSliced(): void
    {
        // Picture shares Avatar's byte-slice defect on its alt-text initials;
        // the codepoint slice keeps the fallback valid UTF-8.
        $picture = self::fit(Picture::fromUrl('http://x/y.png', self::CJK), 12, 5);
        $out = Ansi::strip($picture->render());
        $this->assertTrue(mb_check_encoding($out, 'UTF-8'), 'picture initials sliced a lone byte');
    }

    /**
     * CRITICAL-1 (review round 1 of STEP-57): the over-long-word branch cut
     * with Width::truncate, which returns '' when the FIRST cluster is wider
     * than the slot — the remainder never advanced and render() spun forever.
     * The `$messageWidth > 0` guard admits width 1, so a 2-cell CJK glyph in
     * a 1-cell message slot is the live edge: 890ce938af hung there on both
     * Log and Console where the parent 6baddc110c printed and exited 0. The
     * cut now runs through Width::wrapWords, whose cutAtWidth always takes
     * the first cluster, so every iteration makes progress.
     */
    public function testLogWideClusterInOneCellSlotTerminatesWithinDeadline(): void
    {
        // messageWidth = 28 - 19 (timestamp) - 5 (level) - 3 (separators) = 1.
        $rows = explode("\n", $this->renderChildWithinDeadline('log', '日', 28, 5));
        $this->assertCount(1, $rows, 'a single unbreakable cluster must not be cut further');
        $this->assertStringContainsString('日', $rows[0], 'the wide cluster vanished from the row');
        foreach ($rows as $i => $row) {
            $this->assertLessThanOrEqual(
                28,
                Width::string(Ansi::strip($row)),
                "log: row {$i} is over the 28-cell allocation",
            );
        }
    }

    public function testLogWideClusterRunMakesProgressInOneCellSlot(): void
    {
        // Two 2-cell clusters in a 1-cell slot: each is forced whole onto
        // its own row. A row may exceed the slot by exactly one unbreakable
        // cluster (the wider continuation is the 27-cell indent + 2 = 29
        // cells), never by the whole token — leaving the run uncut is the
        // parent's overflow, not a cure.
        $out = $this->renderChildWithinDeadline('log', '日本', 28, 5);
        $rows = explode("\n", $out);
        $this->assertCount(2, $rows, 'each forced cluster must land on its own row');
        foreach ($rows as $i => $row) {
            $this->assertLessThanOrEqual(
                29,
                Width::string(Ansi::strip($row)),
                "log: row {$i} carries more than one forced cluster",
            );
        }
        $this->assertStringNotContainsString('日本', $out, 'the over-long token was left whole');
    }

    public function testConsoleWideClusterInOneCellSlotTerminatesWithinDeadline(): void
    {
        // messageWidth = 11 - 0 (no timestamps) - 8 (prefix pad) - 2 (separators) = 1.
        $rows = explode("\n", $this->renderChildWithinDeadline('console', '日', 11, 5));
        $this->assertCount(1, $rows, 'a single unbreakable cluster must not be cut further');
        $this->assertStringContainsString('日', $rows[0], 'the wide cluster vanished from the row');
        foreach ($rows as $i => $row) {
            $this->assertLessThanOrEqual(
                11,
                Width::string(Ansi::strip($row)),
                "console: row {$i} is over the 11-cell allocation",
            );
        }
    }

    public function testConsoleWideClusterRunMakesProgressInOneCellSlot(): void
    {
        $out = $this->renderChildWithinDeadline('console', '日本', 11, 5);
        $rows = explode("\n", $out);
        $this->assertCount(2, $rows, 'each forced cluster must land on its own row');
        foreach ($rows as $i => $row) {
            // Console re-emits the entry prefix on every wrapped row, so
            // even the forced 2-cell cluster stays inside the allocation.
            $this->assertLessThanOrEqual(
                11,
                Width::string(Ansi::strip($row)),
                "console: row {$i} is over the 11-cell allocation",
            );
        }
        $this->assertStringNotContainsString('日本', $out, 'the over-long token was left whole');
    }

    /**
     * Render one Log/Console fixture in a child process and return its
     * stdout, failing — not hanging — when the child outlives the deadline.
     * The hang this guards is a pure-PHP loop: it would stall the PHPUnit
     * runner rather than turn it red, and a stalled suite proves nothing.
     */
    private function renderChildWithinDeadline(
        string $surface,
        string $message,
        int $width,
        int $height,
        int $deadlineSeconds = 10
    ): string {
        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        $this->assertNotFalse($autoload, 'the hang probe needs the lib autoloader built');

        $child = <<<'PHP'
            <?php
            require $argv[5];

            use SugarCraft\Dashboard\Components\System\Console;
            use SugarCraft\Dashboard\Components\System\ConsoleEntry;
            use SugarCraft\Dashboard\Components\System\Log;
            use SugarCraft\Dashboard\Components\System\LogEntry;

            $component = $argv[1] === 'log'
                ? Log::new()->withEntries([LogEntry::new($argv[2])])
                : Console::new()->withEntries([ConsoleEntry::info($argv[2])]);

            echo $component->setSize((int) $argv[3], (int) $argv[4])->render();
            PHP;

        // The pid suffix keeps concurrent runs (finding sugar-dashboard-154)
        // from clobbering each other's probe file.
        $tmpFile = sys_get_temp_dir() . '/dashbo57_hang_' . $surface . '_' . getmypid() . '.php';
        file_put_contents($tmpFile, $child);

        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, $tmpFile, $surface, $message, (string) $width, (string) $height, $autoload], $spec, $pipes);
        try {
            $this->assertNotFalse($proc, 'the hang probe could not start its child');
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $out = '';
            $err = '';
            $deadline = microtime(true) + $deadlineSeconds;
            while (true) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    // SIGKILL by number: pcntl may not be loaded, and a
                    // catchable signal would not stop a loop in userland.
                    proc_terminate($proc, 9);
                    $this->fail(sprintf(
                        '%s::render() did not return within %ds — the over-long-word cut hung (stderr: %s)',
                        $surface,
                        $deadlineSeconds,
                        trim($err),
                    ));
                }
                $read = [$pipes[1], $pipes[2]];
                $write = null;
                $except = null;
                if (stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1_000_000)) === false) {
                    continue;
                }
                foreach ($read as $stream) {
                    $data = fread($stream, 8192);
                    if ($data === false || $data === '') {
                        continue;
                    }
                    if ($stream === $pipes[1]) {
                        $out .= $data;
                    } else {
                        $err .= $data;
                    }
                }
                if (feof($pipes[1]) && feof($pipes[2])) {
                    break;
                }
            }
        } finally {
            @unlink($tmpFile);
            if (is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            if (is_resource($pipes[2])) {
                fclose($pipes[2]);
            }
            $rc = proc_close($proc);
        }

        $this->assertSame(0, $rc, "the hang-probe child died (rc={$rc}): {$err}");

        return $out;
    }
}
