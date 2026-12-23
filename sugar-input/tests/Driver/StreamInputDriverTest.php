<?php

declare(strict_types=1);

namespace SugarCraft\Input\Tests\Driver;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Tty\Kernel32Interface;
use SugarCraft\Core\Util\Tty\WindowsConsoleInput;
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Input\Driver\StreamInputOptions;
use SugarCraft\Input\Event\KeyEvent;

/**
 * Tests for StreamInputDriver.
 *
 * Uses a pair of piped streams so we can simulate terminal input.
 */
final class StreamInputDriverTest extends TestCase
{
    /**
     * Stream ends handed out by createPipe(); tearDown closes whatever a
     * test body forgot, so the suite leaks no fds.
     *
     * @var list<resource>
     */
    private array $openStreams = [];

    protected function tearDown(): void
    {
        foreach ($this->openStreams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $this->openStreams = [];
    }

    public function testReadSingleKey(): void
    {
        [$r, $w] = $this->createPipe();

        // Write a single key
        fwrite($w, 'a');
        fclose($w);

        $driver = new StreamInputDriver($r);
        $event = $driver->read();

        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('a', $event->key);
    }

    public function testReadEscapeSequence(): void
    {
        [$r, $w] = $this->createPipe();

        fwrite($w, "\x1b[C"); // ArrowRight
        fclose($w);

        $driver = new StreamInputDriver($r);
        $event = $driver->read();

        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('ArrowRight', $event->key);
    }

    public function testReadMultipleEvents(): void
    {
        [$r, $w] = $this->createPipe();

        fwrite($w, "abc");
        fclose($w);

        $driver = new StreamInputDriver($r);

        // First read returns first character
        $event1 = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event1);
        $this->assertSame('a', $event1->key);

        // Subsequent reads get remaining characters
        $event2 = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event2);
        $this->assertSame('b', $event2->key);

        $event3 = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event3);
        $this->assertSame('c', $event3->key);

        // EOF
        $event4 = $driver->read();
        $this->assertNull($event4);
    }

    public function testReadReturnsNullOnEof(): void
    {
        [$r, $w] = $this->createPipe();
        fclose($w);

        $driver = new StreamInputDriver($r);
        $event = $driver->read();

        // After reading all data and hitting EOF, next read returns null
        $this->assertNull($event);
    }

    public function testReadReturnsNullOnEmptyNonBlockingStream(): void
    {
        [$r, $w] = $this->createPipe();
        fclose($w);

        $driver = new StreamInputDriver($r);

        // Calling read() on an exhausted stream should return null
        $this->assertNull($driver->read());
    }

    /**
     * The real law for a parked partial: an incomplete CSI stays in the
     * decoder's remainder — read() returns null without an EOF panic, and
     * nothing phantom surfaces at the caller.
     */
    public function testReadWithPartialSequenceThenEmpty(): void
    {
        [$r, $w] = $this->createPipe();

        // Write just CSI '[' prefix (incomplete sequence)
        fwrite($w, "\x1b[");
        fclose($w);

        $driver = new StreamInputDriver($r);

        $this->assertNull($driver->read(), 'the parked partial must never surface as a phantom event');
        $this->assertTrue($driver->hasPending(), 'the incomplete CSI stays pending — a continuation byte could still complete it');
        $this->assertSame("\x1b[", $driver->escapeDecoder()->remainder());
        $this->assertNull($driver->read(), 'EOF with a parked partial returns null, never an EOF panic');
    }

    public function testReadWithBareEscapeCharacter(): void
    {
        [$r, $w] = $this->createPipe();

        // Write just the escape character - this is a valid plain Escape key
        fwrite($w, "\x1b");
        fclose($w);

        $driver = new StreamInputDriver($r);

        $event = $driver->read();

        // Escape character should produce a KeyEvent with key='Escape'
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('Escape', $event->key);
    }

    /**
     * A3b: the driver takes over a blocking caller stream for its lifetime and
     * must hand the blocking flag back when destroyed — not leave the caller's
     * resource silently non-blocking forever.
     */
    public function testDestructRestoresBlockingFlag(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$r, $w] = $pair;

        $this->assertTrue(stream_get_meta_data($r)['blocked']);

        $driver = new StreamInputDriver($r);
        $this->assertFalse(stream_get_meta_data($r)['blocked'], 'ctor must clear blocking for its reads');

        unset($driver);
        $this->assertTrue(stream_get_meta_data($r)['blocked'], 'destruct must restore the caller flag we found');

        fclose($r);
        fclose($w);
    }

    public function testDestructLeavesAlreadyNonBlockingStreamAlone(): void
    {
        [$r, $w] = $this->createPipe(); // already non-blocking

        $driver = new StreamInputDriver($r);
        unset($driver);

        $this->assertFalse(stream_get_meta_data($r)['blocked'], 'a stream we did not flip must not be flipped back');

        fclose($r);
        fclose($w);
    }

    /**
     * n4: the constructor is the boundary — a non-resource is a usage error
     * refused loudly, never a read() that limps along on garbage.
     */
    public function testRejectsNonResourceStream(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('StreamInputDriver needs a readable stream resource, got string.');

        new StreamInputDriver('not a resource');
    }

    /**
     * M1/M3: the decoder seam + EOF/idle distinction. A burst of mixed event
     * sizes drains strictly in order (the cursor never reindexes already-issued
     * events), then the closed peer turns the null into a provable EOF.
     */
    public function testDecoderSeamEofAndOrderedDrain(): void
    {
        [$r, $w] = $this->createPipe();

        fwrite($w, "AB\x1b[A");
        fclose($w);

        $driver = new StreamInputDriver($r);

        $a = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $a);
        $this->assertSame('A', $a->key);

        $b = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $b);
        $this->assertSame('B', $b->key);

        $arrow = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $arrow);
        $this->assertSame('ArrowUp', $arrow->key);

        // Buffered events handed out, stream at EOF: read() answers null and
        // isEof() is now the truth the null alone could not carry.
        $this->assertNull($driver->read());
        $this->assertTrue($driver->isEof());
        $this->assertFalse($driver->hasPending());

        // M1 seam: hosts reach the decoder for reset()/counters/flush.
        $decoder = $driver->escapeDecoder();
        $this->assertSame($decoder, $driver->escapeDecoder());
        $decoder->reset();
    }

    /**
     * M3: a live stream with a half-arrived sequence is idle-with-pending,
     * never EOF — the law the class docblock teaches.
     */
    public function testPartialSequenceIsPendingNotEof(): void
    {
        [$r, $w] = $this->createPipe();

        fwrite($w, "\x1b["); // head of a CSI sequence, final byte missing

        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());
        $this->assertTrue($driver->hasPending());
        $this->assertFalse($driver->isEof());

        // Completing the sequence makes the held remainder decode live.
        fwrite($w, "C");
        $right = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $right);
        $this->assertSame('ArrowRight', $right->key);

        fclose($w);
    }

    /**
     * M1: options given to the driver actually reach its decoder — a host that
     * disables mouse protocol must see the SGR frame refused at the gate
     * (counted drop), not a MouseEvent on the wire.
     */
    public function testOptionsThreadThroughToDecoder(): void
    {
        [$r, $w] = $this->createPipe();

        $options = new \SugarCraft\Input\EscapeDecoderOptions(enableMouse: false);
        $driver = new StreamInputDriver($r, $options);

        fwrite($w, "\x1b[<0;10;10M");
        fclose($w);

        $first = $driver->read();
        $this->assertNull($first, 'mouse frames must not decode while enableMouse is off');
        $this->assertGreaterThanOrEqual(1, $driver->escapeDecoder()->droppedUnknownCount());
    }

    /**
     * 042/022 (demoted structural census, POSIX half): the select leg's shape
     * cannot be driven behaviorally here — a real `stream_select()` error is
     * not injectable on Linux (PHP 8 raises TypeError on dead resources before
     * select ever answers), so the false-vs-zero split stays a source census.
     * The Windows half of this test used to assert `PHP_OS_FAMILY === 'Windows'`
     * appears in the source and precedes the select arm — a text scan that
     * false-reds on an innocent reformat and stays green through a semantic
     * swap of the two legs. That law is pinned behaviorally below through the
     * console/pipe seams, so the scan is gone; what remains checks only what no
     * seam can reach.
     */
    public function testPosixSelectErrorAndIdleRemainDistinguishableBranches(): void
    {
        $ref = new \ReflectionMethod(StreamInputDriver::class, 'readNonBlocking');
        $src = implode('', array_slice(
            file($ref->getFileName()),
            $ref->getStartLine() - 1,
            $ref->getEndLine() - $ref->getStartLine() + 1,
        ));

        $this->assertStringContainsString('if ($changed === false) {', $src, 'false arm must be its own branch');
        $this->assertStringContainsString('throw new \\RuntimeException', $src, 'the false arm must surface, not launder into idle');
        $this->assertStringNotContainsString('$changed === false || $changed === 0', $src);

        // Idle really still reads as idle (no throw) on a live quiet stream.
        [$r, $w] = $this->createPipe();
        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());
        fclose($w);
        fclose($r);
    }

    /**
     * 022: the Windows console leg, executed on a POSIX host through the
     * consoleProvider seam. stdin-shaped uri + an answering provider means the
     * driver reads INPUT_RECORD bytes through the fake and never consults the
     * pipe leg or the real stream.
     */
    public function testWindowsConsoleLegReadsRecordBytesFromTheProvider(): void
    {
        $consoleCalls = 0;
        $pipeCalls = 0;
        $driver = new StreamInputDriver(
            $this->stdinStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static function () use (&$consoleCalls): ?\Closure {
                    $consoleCalls++;

                    return static fn (): string => "\x1b[C";
                },
                pipeReader: static function ($stream, int $max) use (&$pipeCalls): string {
                    $pipeCalls++;

                    return 'x';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $this->assertSame(1, $consoleCalls, 'the console provider is consulted once, at construction');

        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('ArrowRight', $event->key, 'console bytes must reach the decoder');
        $this->assertSame(0, $pipeCalls, 'a console stdin must never fall through to the pipe leg');
    }

    /**
     * 022: the Windows pipe leg. The provider answers null (the real
     * `WindowsConsoleInput::forStdin()` does exactly that when stdin is a pipe
     * or file), so the read goes through the injected pipe reader with the
     * driver's own stream and 8192-byte ceiling.
     */
    public function testWindowsPipeLegDrainsThroughThePipeReader(): void
    {
        $seen = [];
        $stream = $this->stdinStream();
        $driver = new StreamInputDriver(
            $stream,
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => null,
                pipeReader: static function ($pipe, int $max) use (&$seen): string {
                    $seen[] = [$pipe, $max];

                    return 'a';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('a', $event->key);
        $this->assertCount(1, $seen);
        $this->assertSame($stream, $seen[0][0], 'the pipe leg must read the caller stream');
        $this->assertSame(8192, $seen[0][1], 'with the driver read ceiling');
    }

    /**
     * 042: leg-per-stream-kind, behaviorally. A non-stdin stream must not be
     * offered the console leg at all — the uri gate, not the provider's good
     * faith, decides. Swap the two Windows arms in readNonBlocking() and this
     * goes red along with the ordering pin below.
     */
    public function testConsoleLegIsOfferedOnlyToAStdinStream(): void
    {
        [$r, $w] = $this->createPipe();
        $consoleCalls = 0;
        $driver = new StreamInputDriver(
            $r,
            null,
            new StreamInputOptions(
                consoleProvider: static function () use (&$consoleCalls): ?\Closure {
                    $consoleCalls++;

                    return static fn (): string => 'Z';
                },
                pipeReader: static fn ($pipe, int $max): string => 'b',
                onWindows: static fn (): bool => true,
            ),
        );

        $this->assertSame(0, $consoleCalls, 'a socket pair is not a console stdin');
        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('b', $event->key, 'the pipe leg answers for a non-stdin stream');
    }

    /**
     * 042: the ordering law itself. Both legs could answer the same read — the
     * console must be consulted FIRST, so a console stdin is never drained
     * through the pipe reader (which would park on a Windows console).
     */
    public function testWindowsConsoleLegOutranksThePipeLeg(): void
    {
        $pipeCalls = 0;
        $driver = new StreamInputDriver(
            $this->stdinStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => static fn (): string => 'k',
                pipeReader: static function ($pipe, int $max) use (&$pipeCalls): string {
                    $pipeCalls++;

                    return 'P';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('k', $event->key, 'console bytes outrank the pipe leg');
        $this->assertNotSame('P', $event->key);
        $this->assertSame(0, $pipeCalls, 'the pipe leg must stay untouched once a console answers');
    }

    /**
     * 007: the Windows pipe leg's soft EOF. A writer that closed keeps the
     * pipe reading empty — fstat size 0 forever, and feof() only answers
     * honestly after a read that could block, which this leg never does —
     * so writer-gone is INFERRED: a real chunk proves the writer existed,
     * then PIPE_SOFT_EOF_READS consecutive empty reads latch isEof(). The
     * README "Platforms" law, pinned through the pipeReader seam on a
     * stream whose fstat spells FIFO (WindowsPipeShapedStream).
     */
    public function testWindowsPipeSoftEofLatchesAfterWriterGone(): void
    {
        $calls = 0;
        $driver = new StreamInputDriver(
            $this->pipeShapedStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => null,
                pipeReader: static function ($pipe, int $max) use (&$calls): string {
                    $calls++;

                    return $calls === 1 ? 'a' : '';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('a', $event->key, 'the writer existed — that is the soft-EOF precondition');

        for ($i = 1; $i < StreamInputDriver::PIPE_SOFT_EOF_READS; $i++) {
            $this->assertNull($driver->read());
            $this->assertFalse($driver->isEof(), "empty read {$i} of " . StreamInputDriver::PIPE_SOFT_EOF_READS . ' must not latch early');
        }

        $this->assertNull($driver->read()); // the Nth consecutive empty read
        $this->assertTrue($driver->isEof(), 'sustained silence after data converges on the stop signal');
    }

    /**
     * 007, the false-latch half: a writer that has not started reads exactly
     * like a writer that is gone — empty — and until it has proved it exists
     * the driver must keep calling that idle, not EOF.
     */
    public function testWindowsPipeIdleWriterNeverLatches(): void
    {
        $driver = new StreamInputDriver(
            $this->pipeShapedStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => null,
                pipeReader: static fn ($pipe, int $max): string => '',
                onWindows: static fn (): bool => true,
            ),
        );

        for ($i = 0; $i < 2 * StreamInputDriver::PIPE_SOFT_EOF_READS; $i++) {
            $this->assertNull($driver->read());
        }

        $this->assertFalse($driver->isEof(), 'no real chunk, ever — the silence is an idle writer, not a gone one');
    }

    /**
     * 007: the latch is an inference, not an observation, so a chunk that
     * arrives after it revokes the EOF — bytes still flow and isEof() must
     * not lie over a live stream.
     */
    public function testWindowsPipeSoftEofRevokedByReturningWriter(): void
    {
        $calls = 0;
        $driver = new StreamInputDriver(
            $this->pipeShapedStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => null,
                pipeReader: static function ($pipe, int $max) use (&$calls): string {
                    $calls++;
                    if ($calls === 1) {
                        return 'a';
                    }

                    return $calls <= StreamInputDriver::PIPE_SOFT_EOF_READS + 1 ? '' : 'b';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $this->assertInstanceOf(KeyEvent::class, $driver->read());
        for ($i = 0; $i < StreamInputDriver::PIPE_SOFT_EOF_READS; $i++) {
            $driver->read();
        }
        $this->assertTrue($driver->isEof(), 'latched exactly as pinned above');

        $late = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $late);
        $this->assertSame('b', $late->key, 'a false latch must not mute the stream');
        $this->assertFalse($driver->isEof(), 'a real chunk revokes the inference');
    }

    /**
     * 010: the console leg's ENABLE_VIRTUAL_TERMINAL_INPUT precondition,
     * pinned through the consoleProvider seam driving the REAL
     * WindowsConsoleInput record decoder. Without EVTI the console host
     * delivers characterless keys — arrows, function keys — as key-down
     * records whose char is 0 (only vk/scan identify them), and this reader
     * has no vk fallback: the press decodes to SILENTLY NOTHING — no
     * phantom key, no remainder, no EOF, no crash. That is the documented
     * README "Platforms" law, not an accident: putting EVTI on the handle
     * (sugar-core's WindowsBackend::enableRawMode()) is the host's duty, and
     * its absence is the host's to observe through GetConsoleMode — the
     * arm() === false honesty idiom mirrored, degrade-not-crash on the
     * driver side.
     */
    public function testWindowsConsoleCharlessRecordsDecodeToSilentlyNothing(): void
    {
        $kernel32 = $this->createMock(Kernel32Interface::class);
        // One Home press as the queue holds it WITHOUT EVTI: vk 0x24,
        // scan 0x47, char 0 — the xterm byte sequence is only synthesized
        // when the handle carries ENABLE_VIRTUAL_TERMINAL_INPUT.
        $homeWithoutEvti = [
            'type' => Kernel32Interface::KEY_EVENT,
            'dataIndex' => 0,
            'keyDown' => true,
            'repeat' => 1,
            'vk' => 0x24,
            'scan' => 0x47,
            'char' => 0,
            'ctrl' => 0,
        ];
        $kernel32->expects($this->atLeastOnce())
            ->method('readConsoleInput')
            ->willReturnOnConsecutiveCalls([$homeWithoutEvti], []);
        $console = new WindowsConsoleInput(42, $kernel32);

        $pipeCalls = 0;
        $driver = new StreamInputDriver(
            $this->stdinStream(),
            null,
            new StreamInputOptions(
                consoleProvider: static fn (): ?\Closure => static fn (): string => $console->read(),
                pipeReader: static function ($pipe, int $max) use (&$pipeCalls): string {
                    $pipeCalls++;

                    return '';
                },
                onWindows: static fn (): bool => true,
            ),
        );

        $this->assertNull($driver->read(), 'a charless record must not surface as a phantom key');
        $this->assertSame('', $driver->escapeDecoder()->remainder(), 'and must not even reach the decoder');
        $this->assertFalse($driver->hasPending());
        $this->assertFalse($driver->isEof(), 'a quiet console is idle, not ended — the console leg never soft-EOFs');
        $this->assertSame(0, $pipeCalls, 'the console leg owns the read even when it answers nothing');
    }

    /**
     * 022: the gate is the only door to the Windows legs. On the POSIX arm
     * neither fake is consulted and the real select/fread path answers — so a
     * host that is not Windows cannot be steered into the console reader.
     */
    public function testPosixLegIgnoresBothWindowsSeams(): void
    {
        [$r, $w] = $this->createPipe();
        fwrite($w, 'q');
        $consoleCalls = 0;
        $pipeCalls = 0;
        $driver = new StreamInputDriver(
            $r,
            null,
            new StreamInputOptions(
                consoleProvider: static function () use (&$consoleCalls): ?\Closure {
                    $consoleCalls++;

                    return static fn (): string => 'Z';
                },
                pipeReader: static function ($pipe, int $max) use (&$pipeCalls): string {
                    $pipeCalls++;

                    return 'P';
                },
                onWindows: static fn (): bool => false,
            ),
        );

        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('q', $event->key, 'the posix leg must read the real stream');
        $this->assertSame(0, $consoleCalls);
        $this->assertSame(0, $pipeCalls);
    }

    /**
     * A stdin-shaped stream resource: the uri is what routes the console leg,
     * and it is the one resource a POSIX test host always has. Nothing is ever
     * read from it — the fakes answer every read in these tests.
     */
    private function stdinStream()
    {
        $stream = fopen('php://stdin', 'r');
        $this->assertIsResource($stream);
        $this->openStreams[] = $stream;

        return $stream;
    }

    /**
     * A stream whose fstat reports S_IFIFO: the Windows leg of the
     * constructor sets pipeLike from the mode bits, and no PHP stream on a
     * POSIX test host spells OS-pipe that way (a socket pair is S_IFSOCK).
     * The bytes never come from the wrapper — the pipeReader fake answers
     * every read — only the mode witness does.
     */
    private function pipeShapedStream()
    {
        WindowsPipeShapedStream::register();
        $stream = fopen('si-pipe-shape://input', 'r');
        $this->assertIsResource($stream);
        $this->openStreams[] = $stream;

        return $stream;
    }

    /**
     * 008: the README "Platforms" contract — construction throws rather than
     * accept a stream it could not make non-blocking. The witness is a
     * userland stream wrapper whose stream_set_option() refuses the switch:
     * a regular file or socket cannot fail stream_set_blocking() on POSIX,
     * so only the wrapper seam makes the refusal observable here.
     */
    public function testConstructionRefusesStreamThatCannotBeMadeNonBlocking(): void
    {
        BlockingRefusalStream::register();
        $stream = fopen('si-refusal-test://input', 'r');
        $this->assertIsResource($stream);
        $this->openStreams[] = $stream;
        BlockingRefusalStream::$setOptionLog = [];

        try {
            new StreamInputDriver($stream);
            $this->fail('construction must refuse a stream that cannot be made non-blocking');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('could not make the stream non-blocking', $e->getMessage());
            $this->assertStringContainsString('si-refusal-test://input', $e->getMessage());
        }

        // Exactly the one non-blocking attempt (option 1, arg 0) — the failed
        // switch took nothing over, so the destructor must not restore.
        $this->assertSame([[1, 0]], BlockingRefusalStream::$setOptionLog);
    }

    /**
     * 041: a partial stranded at EOF never completes, so isEof() would stay
     * false forever and a contract-following poll loop spins past the end of
     * the stream. eofDrainedPartial() drains the stranded remainder and the
     * stop signal converges; the latch keeps answering true.
     */
    public function testEofDrainedPartialReleasesStrandedPartial(): void
    {
        [$r, $w] = $this->createPipe();
        fwrite($w, "\x1b[");
        fclose($w);

        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());
        $this->assertNull($driver->read()); // EOF latched, partial still stranded

        $this->assertTrue($driver->hasPending(), 'the stranded remainder holds the stop signal hostage');
        $this->assertFalse($driver->isEof());

        $this->assertTrue($driver->eofDrainedPartial(), 'a partial WAS stranded and is now drained');
        $this->assertFalse($driver->hasPending());
        $this->assertTrue($driver->isEof(), 'the poll loop can finally stop');
        $this->assertTrue($driver->eofDrainedPartial(), 'the latch is idempotent');
    }

    /**
     * 041: on a live stream the hatch must not eat a completable partial —
     * it answers false and leaves the remainder for its continuation byte.
     */
    public function testEofDrainedPartialLeavesLivePartialPending(): void
    {
        [$r, $w] = $this->createPipe();
        fwrite($w, "\x1b[");

        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());

        $this->assertFalse($driver->eofDrainedPartial(), 'no EOF, no drain');
        $this->assertSame("\x1b[", $driver->escapeDecoder()->remainder());

        fwrite($w, "C");
        $event = $driver->read();
        $this->assertInstanceOf(KeyEvent::class, $event);
        $this->assertSame('ArrowRight', $event->key);
    }

    /**
     * 041: a clean EOF (nothing stranded) answers false — the hatch reports
     * whether it drained something, it is not an EOF flag.
     */
    public function testEofDrainedPartialFalseWhenNothingStranded(): void
    {
        [$r, $w] = $this->createPipe();
        fclose($w);

        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());
        $this->assertTrue($driver->isEof());

        $this->assertFalse($driver->eofDrainedPartial());
    }

    /**
     * SI-S28 parity leg: eofDrainedPartial() discards the stranded tail
     * through the counted door — droppedStrandedTailCount() reads 1 after
     * the drain, survives the reset() the drain runs, and the idempotent
     * latch leg re-counts nothing.
     */
    public function testEofDrainedPartialCountsTheStrandedTailDiscard(): void
    {
        [$r, $w] = $this->createPipe();
        fwrite($w, "\x1b[31");
        fclose($w);

        $driver = new StreamInputDriver($r);
        $this->assertNull($driver->read());
        $this->assertNull($driver->read()); // EOF latched, partial still stranded

        $this->assertTrue($driver->eofDrainedPartial());
        $this->assertSame(1, $driver->escapeDecoder()->droppedStrandedTailCount(), 'the EOF discard is observable at the public surface');

        $driver->escapeDecoder()->reset();
        $this->assertSame(1, $driver->escapeDecoder()->droppedStrandedTailCount(), 'reset() ends the epoch, not the session count');

        $this->assertTrue($driver->eofDrainedPartial(), 'the latch is idempotent');
        $this->assertSame(1, $driver->escapeDecoder()->droppedStrandedTailCount(), 'the second latch leg discards nothing more');
    }

    /**
     * SI-S28 normal-path pin: a clean EOF (nothing stranded) counts no
     * discard at this door either.
     */
    public function testCleanEofCountsNoStrandedTail(): void
    {
        [$r, $w] = $this->createPipe();
        fwrite($w, "a\x1b[A");
        fclose($w);

        $driver = new StreamInputDriver($r);
        $seen = 0;
        while ($driver->read() !== null) {
            $seen++;
        }

        $this->assertSame(2, $seen, 'both keys delivered before EOF');
        $this->assertFalse($driver->eofDrainedPartial());
        $this->assertSame(0, $driver->escapeDecoder()->droppedStrandedTailCount());
    }

    /**
     * Create a non-blocking pipe pair for testing.
     *
     * @return array{0: resource, 1: resource}
     */
    private function createPipe(): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($pair === false) {
            $this->fail('Failed to create pipe pair');
        }

        // Set non-blocking mode so reads don't hang
        stream_set_blocking($pair[0], false);
        stream_set_blocking($pair[1], false);

        $this->openStreams[] = $pair[0];
        $this->openStreams[] = $pair[1];

        return $pair;
    }
}

/**
 * Stream wrapper that refuses the blocking-mode switch — the POSIX witness
 * for sugar-input-008: stream_set_blocking() returns false only when the
 * transport's stream_set_option() refuses, which no regular file, pipe or
 * socket does on this platform. Declared beside its single consumer.
 */
final class BlockingRefusalStream
{
    /** @var list<array{int,int}> every stream_set_option($option, $arg1) call */
    public static array $setOptionLog = [];

    /** @var resource|null */
    public $context;

    private string $data = '';

    public static function register(): void
    {
        if (!in_array('si-refusal-test', stream_get_wrappers(), true)) {
            stream_wrapper_register('si-refusal-test', self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        self::$setOptionLog[] = [$option, $arg1];

        return false;
    }

    public function stream_close(): void
    {
    }
}


/**
 * Stream wrapper whose fstat reports a FIFO mode — the witness that lets a
 * POSIX test host drive the Windows pipe leg's soft-EOF law, which the
 * constructor gates on the S_IFIFO bits of fstat's mode. Declared beside
 * its single consumer (same law as BlockingRefusalStream above).
 */
final class WindowsPipeShapedStream
{
    /** @var resource|null */
    public $context;

    public static function register(): void
    {
        if (!in_array('si-pipe-shape', stream_get_wrappers(), true)) {
            stream_wrapper_register('si-pipe-shape', self::class);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function stream_stat(): array
    {
        return ['mode' => 0010600, 'size' => 0];
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        // The truth sugar-core's WindowsPipes measures for Windows pipes:
        // the blocking switch is refused. The Windows leg never attempts it.
        return false;
    }

    public function stream_close(): void
    {
    }
}
