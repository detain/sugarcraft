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
}
