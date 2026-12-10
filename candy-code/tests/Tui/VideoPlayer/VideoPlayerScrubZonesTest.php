<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\VideoPlayer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Tests\Support\VideoPlayerScriptedDecoder;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\VideoPlayer\Scrubber;
use SugarCraft\Code\Tui\VideoPlayer\VideoPlayerKeys;
use SugarCraft\Code\Tui\VideoPlayer\VideoPlayerScreen;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use SugarCraft\Video\Render\Mode;

/**
 * D23 (plan :203): the scrubber row's click map, widget side.
 *
 * The buckets are deciles of the painted run, and each decile's id is the
 * digit key that seeks there — the Player's own percent-seek arm answers
 * `0`-`9` (`Player::update()`), so a click types a key rather than
 * inventing a transition (the runSessionRowAct law). The geometry here is
 * the painted-geometry twin of `VideoPlayerScreen::chrome()`; drift
 * between the two breaks the pins below exactly when the paint changes.
 *
 * @see VideoPlayerScreen::scrubBuckets()
 */
final class VideoPlayerScrubZonesTest extends TestCase
{
    private const SCRUB_CLIP = '/media/sess/clip.mp4';

    public function testScreensThatPaintNoScrubberAnswerNoZones(): void
    {
        self::assertSame(
            [],
            VideoPlayerScreen::preparing(self::SCRUB_CLIP, Mode::HalfBlock)->scrubBuckets(117),
            'the preparing card has no track to click',
        );
        self::assertSame(
            [],
            VideoPlayerScreen::failed(self::SCRUB_CLIP, 'no decoder', Mode::HalfBlock)->scrubBuckets(117),
            'the failure card has none either',
        );
    }

    public function testBandsTooNarrowForTheTrackRegisterNothing(): void
    {
        [$player] = $this->vpScriptedPlayer();
        $screen = VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::HalfBlock);

        self::assertSame(
            [],
            $screen->scrubBuckets(10),
            'below the scrubber floor chrome() paints no track, so nothing may answer clicks',
        );
    }

    public function testTheBucketsTileThePaintedRunExactly(): void
    {
        [$player] = $this->vpScriptedPlayer();
        $screen = VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::HalfBlock);

        $cols = 117;
        $hint = VideoPlayerKeys::hint();
        $track = $cols - Width::of($hint) - 2;
        $buckets = $screen->scrubBuckets($cols);

        self::assertNotSame([], $buckets);

        $cells = 0;
        foreach ($buckets as [$from, $to, $id]) {
            self::assertGreaterThan($from, $to, 'every bucket covers at least one cell');
            self::assertStringStartsWith(VideoPlayerScreen::ZONE_PREFIX, $id);
            $cells += $to - $from;
        }

        // Scrubber::render lays the track out as elapsed + ' ' + run + ' ' +
        // total; at this clip both timestamps are four ASCII cells ('0:00').
        self::assertSame($track - 4 - 4 - 2, $cells, 'only the timestamps and spacers sit outside the run');
        self::assertSame(5, $buckets[0][0], 'the run starts right after "0:00 "');
        self::assertSame(5 + $cells, $buckets[count($buckets) - 1][1]);

        for ($i = 1; $i < count($buckets); $i++) {
            self::assertSame(
                $buckets[$i - 1][1],
                $buckets[$i][0],
                'decile runs touch without gaps — no painted cell is left unanswerable',
            );
        }
    }

    public function testDigitsRunUpFromZeroToNine(): void
    {
        [$player] = $this->vpScriptedPlayer();
        $screen = VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::HalfBlock);

        $digits = array_map(
            static fn (array $b): int => (int) substr($b[2], strlen(VideoPlayerScreen::ZONE_PREFIX)),
            $screen->scrubBuckets(117),
        );

        self::assertSame(0, $digits[0]);
        self::assertSame(9, $digits[count($digits) - 1], 'the far end of the track is the 90 % key');

        for ($i = 1; $i < count($digits); $i++) {
            self::assertGreaterThanOrEqual($digits[$i - 1], $digits[$i], 'deciles never run backwards');
            self::assertLessThanOrEqual(9, $digits[$i]);
        }
    }

    public function testTheBucketsLandOnThePaintedBlockGlyphs(): void
    {
        [$player] = $this->vpScriptedPlayer();
        $screen = VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::HalfBlock);

        $lines = explode("\n", $screen->view(Theme::byName('dark'), 117, 10));
        $chrome = rtrim($lines[count($lines) - 1], "\r");
        self::assertStringContainsString(Scrubber::HEAD, $chrome, 'fixture: the track is painted');

        foreach ($screen->scrubBuckets(117) as [$from, $to, $id]) {
            $run = mb_substr($chrome, $from, $to - $from);
            self::assertNotSame('', $run);
            foreach (mb_str_split($run) as $glyph) {
                self::assertTrue(
                    in_array($glyph, [Scrubber::PASSED, Scrubber::HEAD, Scrubber::TRACK], true),
                    "zone {$id} may only cover track cells, not {$glyph}",
                );
            }
        }

        self::assertSame(' ', mb_substr($chrome, 4, 1), 'the elapsed spacer answers to no one');
    }

    public function testEveryCoveredCellRoundTripsThroughTheDecilesToItsOwnDigit(): void
    {
        [$player] = $this->vpScriptedPlayer();
        $screen = VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::HalfBlock);

        $buckets = $screen->scrubBuckets(117);
        $first = $buckets[0][0];
        $last = $buckets[count($buckets) - 1][1] - 1;

        // The decile rule: cell c of the run belongs to the digit round of its
        // share across the run. Every cell inside a bucket must agree with the
        // id stamped over it, edge cells included.
        foreach ($buckets as [$from, $to, $id]) {
            $digit = (int) substr($id, strlen(VideoPlayerScreen::ZONE_PREFIX));

            foreach ([$from, $to - 1] as $cell) {
                $share = $last === $first ? 0.0 : ($cell - $first) / ($last - $first);
                self::assertSame(
                    $digit,
                    min(9, max(0, (int) round($share * 10))),
                    "cell {$cell} carries {$id} but sits at share " . $share,
                );
            }
        }
    }

    /**
     * @return array{0: Player, 1: VideoPlayerScriptedDecoder}
     */
    private function vpScriptedPlayer(Mode $mode = Mode::HalfBlock, bool $png = false): array
    {
        $decoder = new VideoPlayerScriptedDecoder($this->vpSolidFrames(4, $mode, $png));

        return [Player::fromDecoder($decoder, 8, 3, 10.0, $mode, 4, self::SCRUB_CLIP, paused: false), $decoder];
    }

    /**
     * @return list<RgbFrame>
     */
    private function vpSolidFrames(int $count, Mode $mode, bool $png): array
    {
        // HalfBlock decodes at cell width by double cell height; graphics
        // protocols work in pixels, but the scripted clip stays tiny.
        [$w, $h] = $mode === Mode::HalfBlock ? [8, 6] : [80, 60];
        $frames = [];

        for ($i = 0; $i < $count; $i++) {
            $tint = chr(40 + $i * 30);
            $frames[] = new RgbFrame(
                $png ? '' : str_repeat($tint, $w * $h * 3),
                $w,
                $h,
                $png ? 'vp-scripted-png' : null,
            );
        }

        return $frames;
    }
}
