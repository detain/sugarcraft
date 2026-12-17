<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Detect;
use SugarCraft\Image\Tests\Support\KittyTerminal;

/**
 * @covers \SugarCraft\Image\Detect
 */
final class DetectUncoveredTest extends TestCase
{
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    /** @var resource|null */
    private $probeCapture = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Clear exactly the keys TermDb consults (see DetectTest).
        $keys = \SugarCraft\Image\TermDb::ENV_KEYS;
        foreach ($keys as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
        }
        Detect::reset();
        Detect::clearTmuxTermFeaturesOverride();
        Detect::setTerminfoSixelOverride(false);
        $this->probeCapture = fopen('php://temp', 'r+b');
        Detect::setProbeStdout($this->probeCapture); // SI-07: query bytes need a destination that is not the runner
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("$key=$value");
            }
        }
        Detect::reset();
        Detect::setProbeStdin(null);
        Detect::setProbeStdout(null);
        if (\is_resource($this->probeCapture)) {
            fclose($this->probeCapture);
        }
        $this->probeCapture = null;
        Detect::clearTmuxTermFeaturesOverride();
        Detect::clearTerminfoSixelOverride();
        parent::tearDown();
    }

    public function testProbeWithTmux(): void
    {
        putenv('TMUX=1');
        putenv('TERM_PROGRAM=iTerm.app');
        Detect::reset();

        $cap = Detect::probe();

        $this->assertTrue($cap->inTmux);
        $this->assertTrue($cap->iterm2);
    }

    public function testProbeWithKittyAndTmux(): void
    {
        putenv('TMUX=1');
        putenv('KITTY_WINDOW_ID=12345');
        Detect::reset();
        KittyTerminal::answer();

        $cap = Detect::probe();

        $this->assertTrue($cap->inTmux);
        $this->assertTrue($cap->kitty);
    }

    public function testResetClearsCachedResult(): void
    {
        putenv('TERM_PROGRAM=iTerm.app');
        $first = Detect::cached();
        Detect::reset();
        putenv('TERM_PROGRAM=mintty');
        $second = Detect::cached();

        // After reset and different env, should get different result
        $this->assertTrue($second->iterm2);
        $this->assertNotSame($first, $second);
    }

    public function testLastDa1ReplyStartsNull(): void
    {
        Detect::reset();
        Detect::setProbeStdin(null);

        $this->assertNull(Detect::lastDa1Reply());
    }

    /**
     * (si-S20, sugar-image-015) The stored DA1 reply is the exact bytes the
     * read loop collected. The old arm ran through this file's php://temp
     * "pair" — two UNCONNECTED streams — so the preload never reached the
     * reader, probeDa1() stored the empty buffer, and assertIsString('')
     * passed vacuously. A real socket pair plus an assertSame on the reply
     * bytes is what makes a storage regression fail here.
     */
    public function testLastDa1ReplyAfterProbe(): void
    {
        $pair = $this->createStreamPair();
        Detect::reset();
        Detect::setProbeStdin($pair['read']);

        // Preload DA1 reply
        $reply = "\x1b[?62;4;0c";
        @fwrite($pair['write'], $reply);
        @fflush($pair['write']);

        $cap = Detect::probe();

        @fclose($pair['write']);
        @fclose($pair['read']);

        $this->assertSame($reply, Detect::lastDa1Reply());
        $this->assertTrue($cap->sixel);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedDa1Replies(): iterable
    {
        // Each leg breaks the `ESC [ ? <attrs> c` reply shape in a different
        // way (measured at tip, php 8.3.37, socket pair + cleared TermDb env).
        yield 'truncated'  => ["\x1b[?62;4"];
        yield 'no-escape'  => ["hello"];
        yield 'query-echo' => ["\x1b[c"];
    }

    /**
     * (si-S20, sugar-image-015) Malformed replies are FAITHFULLY STORED, not
     * refused: lastDa1Reply() is documented as the raw bytes of the last DA1
     * reply, and probeDa1() assigns the read buffer verbatim before any
     * parse. Every leg must therefore come back byte-identical — and none of
     * these shapes may promote sixel. (Probe note: a fourth shape,
     * "\x1b[62;4c" — the '?' flag byte missing — stores verbatim too, but
     * parseDa1Reply()'s substring scan reads ';4c' in it and claims sixel.
     * That promotion is a source question outside this tests-only step; it
     * is reported as a follow-on finding rather than pinned here.)
     */
    #[DataProvider('malformedDa1Replies')]
    public function testAMalformedDa1ReplyIsStoredVerbatimWithoutPromotingSixel(string $bytes): void
    {
        $pair = $this->createStreamPair();
        Detect::reset();
        Detect::setProbeStdin($pair['read']);

        @fwrite($pair['write'], $bytes);
        @fflush($pair['write']);

        $cap = Detect::probe();

        @fclose($pair['write']);
        @fclose($pair['read']);

        $this->assertSame($bytes, Detect::lastDa1Reply(), 'the raw reply buffer must be stored verbatim');
        $this->assertFalse($cap->sixel, 'a malformed reply fabricated a sixel claim: ' . bin2hex($bytes));
    }

    // testSetProbeStdinWithNull deleted by si-S20 (sugar-image-062): its body
    // was a bare null-seam call ending in a tautological true-of-true
    // assertion. The no-throw leg it stood in for is already covered:
    // testLastDa1ReplyStartsNull above calls setProbeStdin(null), and
    // tearDown() calls it on every test in this file, so a throwing seam
    // would fail the suite without the placeholder.

    public function testCachedReturnsCachedResult(): void
    {
        putenv('TERM_PROGRAM=iTerm.app');
        Detect::reset();

        $first = Detect::cached();
        $second = Detect::cached();

        $this->assertSame($first, $second);
    }

    /**
     * Creates a pair of connected streams for mocking stdin.
     *
     * (si-S20) These MUST be two ends of one socket: the old helper opened
     * two UNCONNECTED php://temp streams, so a preload on `write` was never
     * visible on `read` — the DA1 read saw an empty buffer and every reply
     * assertion downstream of it was vacuous. Same idiom as DetectTest.
     * @return array{read: resource, write: resource}
     */
    private function createStreamPair(): array
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair not available');
        }

        // Disable buffering so writes appear immediately.
        stream_set_read_buffer($pair[0], 0);
        stream_set_write_buffer($pair[1], 0);

        return ['read' => $pair[0], 'write' => $pair[1]];
    }
}
