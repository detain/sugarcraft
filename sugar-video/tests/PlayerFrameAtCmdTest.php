<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Await;
use SugarCraft\Video\Decode\AsyncDecoder;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Msg\FrameReadyMsg;
use SugarCraft\Video\Player;
use SugarCraft\Video\Tests\Concerns\CapturesErrorLog;

/**
 * A replay double that behaves like the DecoderFactory's ffmpeg decoder for
 * the frameAtCmd() guards: it is NOT an in-place reopener (the throwaway
 * spawn kind) and it claims time-seekability.
 */
final class ThumbnailSeekingDecoder extends FakeDecoder
{
    public function reopensInPlace(): bool
    {
        return false;
    }

    public function seeksBySeconds(): bool
    {
        return true;
    }
}

/**
 * P3-3: the async thumbnail path — Player::frameAtCmd()/asyncThumbnail() and
 * the FrameReadyMsg fold that seeds the SV-L86/086 memo.
 *
 * The decode child is faked through AsyncDecoder::new's argvFactory seam
 * (`php -r` emitters, the same recipe tests/AsyncDecoderTest.php pins); the
 * memo/floor law rides openForTest's scripted clock seam exactly like
 * PlayerFrameAtMemoTest pins it for the synchronous peek.
 */
final class PlayerFrameAtCmdTest extends TestCase
{
    use CapturesErrorLog;

    /** HalfBlock 2x2 cells: frameW 2 x frameH 4 x 3 bytes (twin of the C1 test). */
    /**
     * The player clamps cells to MIN_COLS x MIN_ROWS (10 x 5), HalfBlock packs
     * 1 column x 2 rows per cell: frameW 10 x frameH 10 x 3 bytes = 300. The
     * async reader computes geometry from the CLAMPED cells — the fake must
     * emit exactly that many bytes or capture rightly refuses the frame.
     */
    private const FRAME_BYTES = 300;

    private string $frame;

    private string $source;

    protected function setUp(): void
    {
        $this->frame = str_repeat(chr(7), self::FRAME_BYTES);
        // The eager source gate mirrors FfmpegDecoder: the async reader needs a
        // path that EXISTS before the seam is ever consulted.
        $this->source = (string) tempnam(sys_get_temp_dir(), 'p33vid');
    }

    protected function tearDown(): void
    {
        @unlink($this->source);
    }

    public function testAnInPlaceDoubleAnswersNull(): void
    {
        // FakeDecoder reopens IN PLACE: the frameAt() reopen peek stays the
        // correct semantics there, so no command is offered.
        $player = Player::openForTest(new FakeDecoder([]), 24.0);

        $this->assertNull($player->frameAtCmd(2.0));
    }

    public function testAnUnboundPlayerAnswersNull(): void
    {
        $player = Player::openForTest(new ThumbnailSeekingDecoder([]), 24.0, videoPath: '');

        $this->assertNull($player->frameAtCmd(1.0));
    }

    public function testAnUnboundAsyncThumbnailThrows(): void
    {
        $player = Player::openForTest(new ThumbnailSeekingDecoder([]), 24.0, videoPath: '');

        $this->expectException(\LogicException::class);
        $player->asyncThumbnail(1.0);
    }

    public function testTheCommandIsServableForASeekableFactoryPlayer(): void
    {
        $player = $this->seekablePlayer(new ThumbnailSeekingDecoder([]));

        $this->assertInstanceOf(\Closure::class, $player->frameAtCmd(2.0));
    }

    public function testAsyncThumbnailResolvesTheFrameThroughTheInjectedReader(): void
    {
        $spawns = 0;
        $player = $this->seekablePlayer(new ThumbnailSeekingDecoder([]), $spawns);

        $msg = Await::until($player->asyncThumbnail(2.0), 8.0);

        $this->assertInstanceOf(FrameReadyMsg::class, $msg);
        $this->assertSame(2.0, $msg->sec);
        $this->assertInstanceOf(RgbFrame::class, $msg->frame);
        $this->assertSame($this->frame, $msg->frame->bytes);
        $this->assertSame(1, $spawns);
    }

    public function testTheSameBucketResolvesWithoutASecondSpawn(): void
    {
        $spawns = 0;
        $player = $this->seekablePlayer(new ThumbnailSeekingDecoder([]), $spawns);

        $first = Await::until($player->asyncThumbnail(2.0), 8.0);
        $second = Await::until($player->asyncThumbnail(2.1), 8.0);

        // Landing stored the memo under the SV-L86/086 law: bucket 2 again
        // answers the SAME frame object with no second child.
        $this->assertSame(1, $spawns);
        $this->assertSame($first->frame, $second->frame);
        $this->assertSame(2.1, $second->sec);
    }

    public function testTheFloorSuppressesABurstAndTheElapsedFloorResumes(): void
    {
        $t = 0.0;
        $clock = static function () use (&$t): float {
            return $t;
        };
        $spawns = 0;
        $player = Player::openForTest(
            new ThumbnailSeekingDecoder([]),
            24.0,
            cellsW: 10,
            cellsH: 5,
            videoPath: $this->source,
            clock: $clock,
        )->withAsyncDecoder($this->echoReader($spawns));

        $first = Await::until($player->asyncThumbnail(2.0), 8.0);
        $this->assertSame(1, $spawns);

        // A hover 0.2 s later crosses into bucket 5 — the floor serves the
        // bucket-2 frame instead of paying for a second spawn.
        $t = 0.2;
        $burst = Await::until($player->asyncThumbnail(5.0), 8.0);
        $this->assertSame(1, $spawns);
        $this->assertSame($first->frame, $burst->frame);

        // Once the floor has elapsed the burst resumes — rate, not denial.
        $t = 1.5;
        $resumed = Await::until($player->asyncThumbnail(5.0), 8.0);
        $this->assertSame(2, $spawns);
        $this->assertSame(5.0, $resumed->sec);
        $this->assertInstanceOf(RgbFrame::class, $resumed->frame);
    }

    public function testTheFoldSeedsTheMemoForFrameAt(): void
    {
        $spawns = 0;
        $decoder = new ThumbnailSeekingDecoder([]);
        $player = $this->seekablePlayer($decoder, $spawns);

        // A FrameReadyMsg folded through update() must land in the same memo
        // the sync peek reads. Without the fold, frameAt(9.4) falls through to
        // the sync world's throwaway spawn path, fails on the unprobeable temp
        // source, and answers null with an advisory — SV-M25/025.
        $seeded = new FrameReadyMsg(9.0, new RgbFrame($this->frame, 10, 10));
        [$next, $cmd] = $player->update($seeded);
        $this->assertNull($cmd);

        $answer = 'unset';
        $log = $this->captureErrorLog(static function () use ($next, $seeded, &$answer): void {
            $answer = $next->frameAt(9.4);
        });

        $this->assertSame($seeded->frame, $answer);
        $this->assertSame(0, $decoder->reopenCount());
        $this->assertSame(0, $spawns);
        $this->assertSame('', $log, 'a memo hit announces nothing');
    }

    public function testASpawnRefusalResolvesANullFrameNotARejection(): void
    {
        $calls = 0;
        $reader = AsyncDecoder::new(
            argvFactory: static function (mixed ...$_) use (&$calls): array {
                $calls++;
                return ['definitely-no-such-binary-p33'];
            },
        );
        $player = $this->seekablePlayer(new ThumbnailSeekingDecoder([]))->withAsyncDecoder($reader);

        $msg = 'unset';
        $log = $this->captureErrorLog(function () use ($player, &$msg): void {
            $msg = Await::until($player->asyncThumbnail(3.0), 8.0);
        });

        // SV-M25/025 law inherited: a refused thumbnail is a null answer plus
        // an advisory, never a rejection, never a dead session.
        $this->assertInstanceOf(FrameReadyMsg::class, $msg);
        $this->assertNull($msg->frame);
        $this->assertStringContainsString('async thumbnail', $log);
        $this->assertMatchesRegularExpression('/refused/', $log);

        // The null stored on landing suppresses the immediate retry.
        $again = Await::until($player->asyncThumbnail(3.1), 8.0);
        $this->assertNull($again->frame);
        $this->assertSame(1, $calls);
    }

    private function seekablePlayer(FakeDecoder $decoder, ?int &$spawns = null): Player
    {
        $player = Player::openForTest($decoder, 24.0, cellsW: 10, cellsH: 5, videoPath: $this->source);

        return $spawns === null ? $player : $player->withAsyncDecoder($this->echoReader($spawns));
    }

    private function echoReader(int &$spawns): AsyncDecoder
    {
        return AsyncDecoder::new(
            argvFactory: static function (mixed ...$_) use (&$spawns): array {
                $spawns++;

                return ['php', '-r', 'fwrite(STDOUT,str_repeat(chr(7),' . self::FRAME_BYTES . '));'];
            },
        );
    }
}
