<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Lang;
use SugarCraft\Image\PngPixels;
use SugarCraft\Image\PngScanlineStream;
use SugarCraft\Image\PngVerifyInterrupted;
use SugarCraft\Image\PngVerifier;

/**
 * Signal preservation across the streamed PNG verify's attach/teardown:
 * the pump consults the process's own handlers and an optional probe
 * between image-data slices, a torn-down attach refuses under the
 * preserved VERIFY_MESSAGE reason and swallows late bytes, and the
 * no-probe path keeps the old contract byte-for-byte (damage still names
 * the first defect, never the interrupt).
 *
 * The helpers mirror {@see PngPixelsVerifyTest}'s byte-identically — same
 * fixture, same names — so the two files cannot drift apart.
 *
 * @covers \SugarCraft\Image\PngScanlineStream
 * @covers \SugarCraft\Image\PngVerifier
 * @covers \SugarCraft\Image\PngVerifyInterrupted
 */
final class PngVerifyStreamSignalTest extends TestCase
{
    private const SIG = "\x89PNG\r\n\x1a\n";

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function ihdr(int $w, int $h, int $colorType = 6, int $depth = 8, int $interlace = 0): string
    {
        return self::chunk('IHDR', pack('NNCCCCC', $w, $h, $depth, $colorType, 0, 0, $interlace));
    }

    /** A 2×2 RGBA PNG whose IDAT carries $raw (filter bytes included). */
    private static function rgba2x2(string $raw, string $tail = ''): string
    {
        return self::SIG . self::ihdr(2, 2) . self::chunk('IDAT', (string) gzcompress($raw)) . $tail . self::chunk('IEND', '');
    }

    private static function validRaw(): string
    {
        return "\x00" . str_repeat("\x10\x20\x30\xff", 2) . "\x02" . str_repeat("\x01\x01\x01\x00", 2);
    }

    /** $bytes as a seekable stream, the shape {@see PngPixels::verifyStream()} reads. */
    private static function stream(string $bytes)
    {
        $handle = fopen('php://memory', 'w+b');
        self::assertNotFalse($handle);
        fwrite($handle, $bytes);
        fseek($handle, 3); // verifyStream reads from the start wherever the stream stands

        return $handle;
    }

    /**
     * A 1024×1024 RGBA PNG whose IDAT spans many 64 KiB read slices — the
     * shape where "between slices" is observable: its payload resists
     * compression, so the pump runs dozens of consults before the end.
     */
    private static function wideIdatPng(): string
    {
        $rows = '';
        for ($y = 0; $y < 1024; $y++) {
            $rows .= "\x00" . random_bytes(4096);
        }

        return self::SIG . self::ihdr(1024, 1024) . self::chunk('IDAT', gzcompress($rows, 1)) . self::chunk('IEND', '');
    }

    private static function interruptMessage(): string
    {
        return Lang::t(PngScanlineStream::VERIFY_MESSAGE);
    }

    public function testAnUndisturbedAttachStillFinishesClean(): void
    {
        // The control for the abort tests below: the same bytes, torn by
        // nothing, finish whole — so any refusal there comes from the
        // abort, never from the fixture.
        $stream = PngScanlineStream::open(2, 2, 32, false, static function (int $filter, string $row, int $pass, int $rowIndex): void {
        }, false);
        $stream->feed((string) gzcompress(self::validRaw()));
        $stream->finish();
        $this->addToAssertionCount(1);
    }

    public function testAbortTearsDownLateFeedsAndFinishKeepsTheReason(): void
    {
        $rows = 0;
        $stream = PngScanlineStream::open(16, 16, 32, false, function (int $filter, string $row, int $pass, int $rowIndex) use (&$rows): void {
            $rows++;
        }, false);

        // Feed only the head of a compressed stream whose head provably
        // completes no whole frame: the attach is still mid-payload, so the
        // abort guard — not a budget already met — is what has to stop the
        // late bytes from resuming the decode.
        $raw = '';
        for ($y = 0; $y < 16; $y++) {
            $raw .= "\x00" . str_repeat(\chr(65 + $y % 26), 64);
        }
        $z = (string) gzcompress($raw, 6);
        $head = substr($z, 0, intdiv(strlen($z), 2));
        $stream->feed($head);
        $rowsAtAbort = $rows;
        self::assertLessThan(16, $rowsAtAbort, 'the head slice alone completes no whole frame');

        $stream->abort();
        self::assertTrue($stream->aborted());

        // Late bytes from a half-read response are swallowed: re-accepting
        // them would hand the caller rows decoded under a dead reason and
        // could flip the interrupt verdict into some other error.
        $stream->feed(substr($z, intdiv(strlen($z), 2)));
        $stream->feed("\xff\xff\xff");
        $stream->feedRange('junk', 0, 4);
        self::assertSame($rowsAtAbort, $rows, 'no further row may reach the callback after abort');

        try {
            $stream->finish();
            self::fail('a torn-down attach must not report success');
        } catch (PngVerifyInterrupted $e) {
            self::assertSame(self::interruptMessage(), $e->getMessage());
        }
    }

    public function testVerifyStreamRefusesAtTheNextSliceWhenTheProbeFires(): void
    {
        $consults = 0;
        $probe = static function () use (&$consults): bool {
            $consults++;

            return $consults >= 3;
        };

        try {
            PngPixels::verifyStream(self::stream(self::wideIdatPng()), PngPixels::MAX_PIXELS, $probe);
            self::fail('the verify ran to the end despite the probe');
        } catch (PngVerifyInterrupted $e) {
            self::assertSame(self::interruptMessage(), $e->getMessage());
        }

        // Consulted between slices, not once at the door: a third consult
        // means the pump stopped mid-payload with most of the stream unread.
        self::assertSame(3, $consults);
    }

    public function testVerifyStreamCompletesWhenTheProbeStaysQuiet(): void
    {
        // The vacuity pair of the refusal above: the identical bytes pass
        // when nothing ever answers "stop".
        PngPixels::verifyStream(self::stream(self::wideIdatPng()), PngPixels::MAX_PIXELS, static fn (): bool => false);
        $this->addToAssertionCount(1);
    }

    public function testDamageStillNamesItsOwnDefectWithoutAProbe(): void
    {
        $bytes = self::rgba2x2('');
        try {
            PngPixels::verifyStream(self::stream($bytes));
            self::fail('a bad IDAT length was accepted');
        } catch (PngVerifyInterrupted $e) {
            self::fail('damage must never launder into the interrupt message');
        } catch (\InvalidArgumentException $e) {
            $expected = Lang::t('png.bad_idat_length', ['actual' => 0, 'expected' => 18]);
            self::assertSame($expected, $e->getMessage());
        }
    }

    public function testThePumpsDispatchRunsTheProcessOwnSigintHandlerUntouched(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_signal_dispatch')
            || !\function_exists('pcntl_signal_get_handler') || !\function_exists('posix_kill')
            || !\defined('SIGINT')
        ) {
            $this->markTestSkipped('ext-pcntl/posix are not loaded');
        }

        $hit = false;
        $previous = \pcntl_signal_get_handler(\SIGINT);
        \pcntl_signal(\SIGINT, static function () use (&$hit): void {
            $hit = true;
        });

        try {
            $probe = static function () use (&$hit): bool {
                if (!$hit) {
                    \posix_kill(\getmypid(), \SIGINT);
                }

                return $hit;
            };

            try {
                PngPixels::verifyStream(self::stream(self::wideIdatPng()), PngPixels::MAX_PIXELS, $probe);
                self::fail('a delivered SIGINT did not stop the verify');
            } catch (PngVerifyInterrupted $e) {
                self::assertSame(self::interruptMessage(), $e->getMessage());
            }

            self::assertTrue($hit, 'the pump dispatched to the process handler mid-decode');
            // Preservation: the attach never re-arms a disposition — the
            // consumer's handler is still in place when the pump is done.
            self::assertIsCallable(\pcntl_signal_get_handler(\SIGINT));
        } finally {
            \pcntl_signal(\SIGINT, $previous);
        }
    }

    /**
     * The other half of the preservation claim: the dispatch runs between
     * slices even when no probe is attached at all — the shape a consumer
     * like FileMentions::isDamagedOversizePng() uses. Were the dispatch
     * gated behind a non-null probe, a Ctrl+C during that walk would go
     * unnoticed until the (damaged or intact) verdict, and the handler's
     * own throw would never reach the caller; here the handler throws its
     * marker class from inside the walk's own pcntl_signal_dispatch(), mid
     * payload, proving both that the pump consults with a null probe and
     * that the consumer's answer travels out byte-for-byte.
     */
    public function testThePumpDispatchesEvenWhenNoProbeIsAttached(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_signal_dispatch')
            || !\function_exists('pcntl_signal_get_handler') || !\function_exists('posix_kill')
            || !\defined('SIGINT')
        ) {
            $this->markTestSkipped('ext-pcntl/posix are not loaded');
        }

        $previous = \pcntl_signal_get_handler(\SIGINT);
        $dispatched = 0;
        $marker = new PngVerifyInterrupted('rider: null-probe dispatch');
        // The ONLY delivery channel being tested is the pump's own per-slice
        // pcntl_signal_dispatch(). This suite's bootstrap pins the shared
        // loop, and StreamSelectLoop's constructor turns async delivery on
        // process-wide — under async the handler would fire at any opcode and
        // the pin would pass without the pump ever consulting it (exactly how
        // a probe-gated dispatch mutation survived the first cut of this
        // test). Force dispatch-only for the duration, hand the mode back.
        $wasAsync = \pcntl_async_signals(false);

        try {
            \pcntl_signal(\SIGINT, static function () use (&$dispatched, $marker): void {
                $dispatched++;
                throw $marker;
            });
            \posix_kill(\getmypid(), \SIGINT);

            try {
                PngPixels::verifyStream(self::stream(self::wideIdatPng()));
                self::fail('the pump never consulted the process handler without a probe');
            } catch (PngVerifyInterrupted $e) {
                self::assertSame($marker, $e, 'the handler threw from inside the walk dispatch, exactly once');
            }

            self::assertSame(1, $dispatched);
            self::assertIsCallable(\pcntl_signal_get_handler(\SIGINT));
        } finally {
            \pcntl_signal(\SIGINT, $previous);
            \pcntl_async_signals($wasAsync);
        }
    }
}
