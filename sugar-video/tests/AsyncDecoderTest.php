<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\Await;
use SugarCraft\Video\Decode\AsyncDecoder;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Render\Mode;
use SugarCraft\Video\Tests\Concerns\CapturesErrorLog;
use SugarCraft\Video\Tests\Concerns\HidesPathBinaries;

/**
 * P3-3 async decoder: promise-shaped one-frame reads over faked child argv.
 *
 * The argvFactory seam replaces the built ffmpeg command, so every case runs a
 * 'php -r' emitter with deterministic output — no ffmpeg, no real video. The
 * 2x2-cell HalfBlock target is 24 raw RGB bytes; that is the frame the
 * full-delivery tests answer and the short-read tests refuse.
 *
 * @covers \SugarCraft\Video\Decode\AsyncDecoder
 */
final class AsyncDecoderTest extends TestCase
{
    use CapturesErrorLog;
    use HidesPathBinaries;

    /** HalfBlock 2x2 cells: frameW 2 x frameH 4 x 3 bytes. */
    private const FRAME_BYTES = 24;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function localSource(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'p33src');
        file_put_contents($path, 'x');
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Seam returning an argv that runs $phpCode directly (no trailing '-', so
     * the one-frame splice is intentionally skipped for the fake).
     */
    private function fake(string $phpCode): \Closure
    {
        return static fn (mixed ...$_): array => ['php', '-r', $phpCode];
    }

    /**
     * Settle one thumbnail ask and return [answer, advisory-log] — the async
     * twin of the sync path's announce-never-throw observation shape.
     *
     * @return array{0: mixed, 1: string}
     */
    private function ask(AsyncDecoder $decoder, ?Mode $mode = null, array $headers = []): array
    {
        $answer = 'unset';
        $log = $this->captureErrorLog(function () use ($decoder, $mode, $headers, &$answer): void {
            $answer = Await::until($decoder->thumbnailAsync(
                $this->localSource(),
                2,
                2,
                25.0,
                $mode,
                0.0,
                $headers,
            ), 10.0);
        });

        return [$answer, $log];
    }

    public function testResolvesTheExactFrameWhenTheChildDeliversEverything(): void
    {
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDOUT,str_repeat(chr(7),' . self::FRAME_BYTES . '));'
        ));

        [$frame, $log] = $this->ask($decoder);

        $this->assertInstanceOf(RgbFrame::class, $frame);
        $this->assertSame(str_repeat(chr(7), self::FRAME_BYTES), $frame->bytes);
        $this->assertSame(2, $frame->w);
        $this->assertSame(4, $frame->h);
        $this->assertNull($frame->png);
        $this->assertSame('', $log, 'a successful read announces nothing');
    }

    public function testAnswersNullForAShortReadAndAnnouncesOnce(): void
    {
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDOUT,str_repeat(chr(9),' . (self::FRAME_BYTES - 1) . '));'
        ));

        [$answer, $log] = $this->ask($decoder);

        $this->assertNull($answer);
        $this->assertStringContainsString('async thumbnail', $log);
        $this->assertStringContainsString('no complete frame', $log);
    }

    public function testAnswersNullWhenTheChildExitsBadlyAndQuotesSweptStderr(): void
    {
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDERR,"boom" . chr(27) . "[31m");exit(1);'
        ));

        [$answer, $log] = $this->ask($decoder);

        $this->assertNull($answer);
        $this->assertStringContainsString('boom', $log);
        $this->assertStringNotContainsString(chr(27) . '[31m', $log, 'escape bytes must be swept before the advisory');
    }

    public function testIdleBudgetRefusesAChildThatSaysNothing(): void
    {
        // The child would deliver a PERFECT frame — five seconds late. Only the
        // silence budget may end this wait: neuter the idle timeout (M1) and
        // the answer arrives late as a frame, reddening both the null assert
        // and the elapsed bound.
        $decoder = AsyncDecoder::new(
            argvFactory: $this->fake(
                'sleep(5);fwrite(STDOUT,str_repeat(chr(7),' . self::FRAME_BYTES . '));'
            ),
            idleSeconds: 0.4,
        );

        $start = microtime(true);
        [$answer, $log] = $this->ask($decoder);

        $this->assertLessThan(3.0, microtime(true) - $start, 'the silence budget, not the child, must end the wait');
        $this->assertNull($answer);
        $this->assertStringContainsString('budgets fired', $log);
    }

    public function testTotalBudgetRefusesAChildThatNeverSettles(): void
    {
        // stderr-only chatter keeps SOME transports' idle re-arms alive and the
        // stdout buffer never completes a frame; the TOTAL budget must fire.
        $decoder = AsyncDecoder::new(
            argvFactory: $this->fake('while(true){fwrite(STDERR,"x");usleep(20000);}'),
            timeoutSeconds: 0.5,
            idleSeconds: 10.0,
        );

        $start = microtime(true);
        [$answer, $log] = $this->ask($decoder);

        $this->assertNull($answer);
        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertStringContainsString('budgets fired', $log);
    }

    public function testDroppedBytesAtTheCaptureCeilingAreRefusedNotReshapedIntoAFrame(): void
    {
        // Over-cap output: the kept prefix may LOOK like a full frame while
        // bytes were dropped behind it. Removing the dropped-bytes leg of the
        // completeness guard hands this back as a frame — this test reddens.
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDOUT,str_repeat(chr(7),' . (self::FRAME_BYTES + 40) . '));'
        ));

        [$answer, $log] = $this->ask($decoder);

        $this->assertNull($answer);
        $this->assertStringContainsString('dropped', $log);
    }

    public function testGraphicsModeSlicesTheFirstCompletePng(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . str_repeat('A', 4) . "\x00\x00\x00\x00IEND\xae\x42\x60\x82" . 'JUNK-AFTER';
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDOUT,base64_decode(' . var_export(base64_encode($png), true) . '));'
        ));

        [$frame, $log] = $this->ask($decoder, Mode::Kitty);

        $this->assertInstanceOf(RgbFrame::class, $frame);
        $this->assertSame('', $frame->bytes);
        // Ctor cell pixels default 10x20: the 2x2 cell grid is a 20x40 pixel box.
        $this->assertSame(20, $frame->w);
        $this->assertSame(40, $frame->h);
        $this->assertSame(substr($png, 0, 24), $frame->png);
        $this->assertStringNotContainsString('JUNK-AFTER', (string) $frame->png);
        $this->assertSame('', $log);
    }

    public function testOneFrameCapIsSplicedBeforeTheDashOutputTarget(): void
    {
        $capFile = (string) tempnam(sys_get_temp_dir(), 'p33cap');
        $this->tempFiles[] = $capFile;

        // Fake argv deliberately ends in '-' (after a '--' end-of-options
        // marker, so php hands the tail to the script): the decoder must
        // splice '-frames:v 1' in front of that '-', and the child proves
        // what it actually received by writing its own argv to the file.
        $code = 'file_put_contents(' . var_export($capFile, true) . ', json_encode($argv));'
            . 'fwrite(STDOUT,str_repeat(chr(7),' . self::FRAME_BYTES . '));';
        $decoder = AsyncDecoder::new(argvFactory: static fn (mixed ...$_): array => ['php', '-r', $code, '--', '-']);

        [$frame] = $this->ask($decoder);

        $this->assertInstanceOf(RgbFrame::class, $frame);
        $argv = json_decode((string) file_get_contents($capFile), true);
        $this->assertSame(['-frames:v', '1', '-'], array_slice($argv, 1, 3));
    }

    public function testSpawnThatCannotStartIsAnAdvisoryNullNotARejection(): void
    {
        $decoder = AsyncDecoder::new(argvFactory: static fn (mixed ...$_): array => ['no-such-binary-zzz-p33']);

        [$answer, $log] = $this->ask($decoder);

        $this->assertNull($answer);
        $this->assertMatchesRegularExpression('/spawn failed|decode child failed/', $log);
    }

    public function testMissingLocalSourceThrowsAtTheCallSiteLikeTheSyncDecoder(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/not found/i');

        AsyncDecoder::new()->thumbnailAsync('/no/such/p33-source.mp4', 2, 2, 25.0);
    }

    public function testBinaryAbsentHostThrowsBeforeAnySpawn(): void
    {
        $source = $this->localSource();
        $capFile = (string) tempnam(sys_get_temp_dir(), 'p33never');
        $this->tempFiles[] = $capFile;

        $this->withoutPathBinaries(function () use ($source, $capFile): void {
            $decoder = AsyncDecoder::new(argvFactory: $this->fake(
                'file_put_contents(' . var_export($capFile, true) . ',"spawned");'
            ));

            try {
                $decoder->thumbnailAsync($source, 2, 2, 25.0);
                $this->fail('the ffmpeg gate must answer before scheduling a spawn');
            } catch (\RuntimeException $error) {
                $this->assertMatchesRegularExpression('/ffmpeg/i', $error->getMessage());
            }
        });

        $this->assertSame('', (string) file_get_contents($capFile), 'the gated call must never reach the child');
    }

    public function testHeadersOnALocalSourceAreDroppedWithAnAdvisoryAndDecodingContinues(): void
    {
        $decoder = AsyncDecoder::new(argvFactory: $this->fake(
            'fwrite(STDOUT,str_repeat(chr(7),' . self::FRAME_BYTES . '));'
        ));

        [$answer, $log] = $this->ask($decoder, null, ['X-Token' => 'sekrit-value']);

        $this->assertInstanceOf(RgbFrame::class, $answer);
        $this->assertMatchesRegularExpression('/ignor/i', $log);
        $this->assertStringNotContainsString('sekrit-value', $log, 'header VALUES must never reach the log');
    }
}
