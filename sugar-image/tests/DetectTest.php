<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Detect;
use SugarCraft\Image\Capability;
use SugarCraft\Image\Tests\Support\KittyTerminal;

final class DetectTest extends TestCase
{
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    /** @var resource|null */
    private $probeCapture = null;

    protected function setUp(): void
    {
        parent::setUp();
        // The cleared set is exactly TermDb::ENV_KEYS — the env vars
        // the terminal database consults — so the negative pins stay
        // hermetic on machines that leak KONSOLE_VERSION or GHOSTTY_BIN_DIR.
        // TMUX is in the set because of F-04: with it set, probe() would
        // consult the REAL tmux server (this suite may itself run inside
        // one) and the outer terminal's feature list could veto or
        // short-circuit the sixel expectations pinned here.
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
        // Restore env vars to pre-test state.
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
        if (isset($GLOBALS['__candy_non_interactive'])) {
            unset($GLOBALS['__candy_non_interactive']);
        }
        parent::tearDown();
    }

    public function testKittyViaKittyWindowId(): void
    {
        putenv('KITTY_WINDOW_ID=12345');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty);
        $this->assertFalse($cap->iterm2);
        $this->assertFalse($cap->sixel);
        $this->assertTrue($cap->halfblock);
    }

    public function testKittyViaTermProgramGhostty(): void
    {
        putenv('TERM_PROGRAM=ghostty');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty);
    }

    public function testKittyViaTermProgramWezTerm(): void
    {
        putenv('TERM_PROGRAM=WezTerm');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty);
    }

    public function testKittyViaXtermKittyTerm(): void
    {
        putenv('TERM=xterm-kitty');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty);
    }

    public function testIterm2ViaTermProgramItermApp(): void
    {
        putenv('TERM_PROGRAM=iTerm.app');
        $cap = Detect::probe();
        $this->assertFalse($cap->kitty);
        $this->assertTrue($cap->iterm2);
    }

    public function testIterm2ViaTermProgramWezTerm(): void
    {
        // WezTerm supports both Kitty and iTerm2 protocols; per our precedence
        // Kitty wins, so TERM_PROGRAM=WezTerm returns kitty capability.
        putenv('TERM_PROGRAM=WezTerm');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    public function testIterm2ViaTermProgramMintty(): void
    {
        putenv('TERM_PROGRAM=mintty');
        $cap = Detect::probe();
        $this->assertTrue($cap->iterm2);
    }

    public function testIterm2ViaLcTerminal(): void
    {
        putenv('LC_TERMINAL=iTerm2');
        $cap = Detect::probe();
        $this->assertTrue($cap->iterm2);
    }

    /**
     * WezTerm supports both Kitty and iTerm2 protocols but we exclusively
     * classify it as Kitty (Kitty protocol family wins the precedence).
     */
    public function testWezTermIsKittyOnlyNotIterm2(): void
    {
        putenv('TERM_PROGRAM=WezTerm');
        KittyTerminal::answer();
        $cap = Detect::probe();
        $this->assertTrue($cap->kitty, 'WezTerm must be detected as Kitty');
        $this->assertFalse($cap->iterm2, 'WezTerm must NOT be detected as iTerm2');
    }

    /**
     * When probeStdin is a socket pair (non-TTY), the isInteractiveTty() check
     * inside Detect returns false without invoking posix_isatty(0)/posix_isatty(1).
     * We verify this indirectly: with a mock non-TTY stdin and no TTY env vars,
     * the result should fall through to the unknown/halfblock path.
     */
    public function testNonTtyIsInteractiveIsFalse(): void
    {
        $pair = $this->createStreamPair();
        Detect::setProbeStdin($pair['read']);
        Detect::reset();
        // Explicitly re-enable interactive checks.
        unset($GLOBALS['__candy_non_interactive']);

        // With no env hints and a non-TTY stdin, DA1 probing runs but
        // falls back to unknown (halfblock only).
        $cap = Detect::probe();

        @fclose($pair['write']);

        // No protocol family detected; only halfblock is available.
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
        $this->assertFalse($cap->sixel);
        $this->assertTrue($cap->halfblock);
    }

    public function testSixelViaXtermVersionAndMlterm(): void
    {
        putenv('TERM=mlterm');
        putenv('XTERM_VERSION=Mlterm');
        $cap = Detect::probe();
        $this->assertTrue($cap->sixel);
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    public function testSixelViaXtermVersionAndFoot(): void
    {
        putenv('TERM=foot');
        putenv('XTERM_VERSION=Foot');
        $cap = Detect::probe();
        $this->assertTrue($cap->sixel);
    }

    public function testSixelViaXtermVersionAndXterm256color(): void
    {
        putenv('TERM=xterm-256color');
        putenv('XTERM_VERSION=XTerm');
        $cap = Detect::probe();
        $this->assertTrue($cap->sixel);
    }

    /**
     * mlterm and foot never export XTERM_VERSION, so their own $TERM entry must be
     * enough — an earlier revision ANDed the two and left them on half-block
     * whenever the DA1 round-trip could not run (non-interactive stdin).
     *
     * @return iterable<string, array{string}>
     */
    public static function sixelTermsWithoutXtermVersion(): iterable
    {
        yield 'mlterm'          => ['mlterm'];
        yield 'mlterm-256color' => ['mlterm-256color'];
        yield 'foot'            => ['foot'];
        yield 'foot-extra'      => ['foot-extra'];
        yield 'foot-direct'     => ['foot-direct'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sixelTermsWithoutXtermVersion')]
    public function testSixelViaTermAloneWithoutXtermVersion(string $term): void
    {
        putenv('TERM=' . $term);
        $cap = Detect::probe();
        $this->assertTrue($cap->sixel, "TERM={$term} alone must select Sixel");
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    public function testXtermSixelRequiresXtermVersion(): void
    {
        // $TERM=xterm* is claimed by nearly every emulator; only real xterm exports
        // XTERM_VERSION, so without it the env table must not claim Sixel.
        putenv('TERM=xterm-256color');
        $cap = Detect::probe();
        $this->assertFalse($cap->sixel);
    }

    public function testHalfBlockAlwaysAvailable(): void
    {
        $cap = Detect::probe();
        $this->assertTrue($cap->halfblock);
        // No other protocol detected.
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
        $this->assertFalse($cap->sixel);
    }

    /**
     * No-downgrade law: a Sixel claim that came from the terminal
     * database stays claimed even when the live DA1 reply denies sixel.
     * (The DA1 arm is true-only promotion — the reverse channel would let a
     * middlebox or a lying pane erase a published capability the table just
     * certified. This is the pin the S4.2 review brief asks to redden if
     * someone ever routes a table claim through the reply for demotion.)
     */
    public function testTableSixelClaimSurvivesNegativeDa1Reply(): void
    {
        putenv('TERM=mlterm');

        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);
        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // DA1 reply with no sixel bit.
        @fwrite($pair['write'], "\x1b[?62;0c");
        @fflush($pair['write']);

        $cap = Detect::probe();

        @fclose($pair['write']);

        $this->assertTrue($cap->sixel, 'a table claim must not be downgraded by a negative DA1 reply');
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    /**
     * Precedence union: an advertisement ($KITTY_WINDOW_ID) and a $TERM
     * row (mlterm) can match at once; the family precedence resolves it to
     * Kitty exactly as the old hardcoded ladder did (its kitty block was
     * checked first).
     */
    public function testKittyAdvertisementOutranksTermSixelClaim(): void
    {
        putenv('TERM=mlterm');
        putenv('KITTY_WINDOW_ID=7');

        KittyTerminal::answer();
        $cap = Detect::probe();

        $this->assertTrue($cap->kitty);
        $this->assertFalse($cap->sixel, 'Capability::kitty keeps the single-family shape — sixel rides the precedence decision, not the union');
        $this->assertFalse($cap->iterm2);
    }

    public function testCachedReturnsSameInstance(): void
    {
        putenv('TERM_PROGRAM=iTerm.app');
        $first  = Detect::cached();
        $second = Detect::cached();
        $this->assertSame($first, $second);
    }

    public function testCachedReturnsCapabilityInstance(): void
    {
        $cap = Detect::cached();
        $this->assertInstanceOf(Capability::class, $cap);
    }

    // -------------------------------------------------------------------------
    // DA1 probe tests
    // -------------------------------------------------------------------------

    public function testDaemonNonInteractiveReturnsNullFromDa1(): void
    {
        // Force non-interactive: use posix_isatty on a closed/null fd.
        // We achieve this by pointing setProbeStdin at a non-tty stream.
        // Note: real non-TTY CI environments naturally bypass DA1 because
        // posix_isatty(0) returns false — this test simulates that path
        // by ensuring sixel env hints (xterm-256color) WITHOUT a TTY
        // still allow the fallback to unknown.
        $GLOBALS['__candy_non_interactive'] = true;

        putenv('TERM=xterm-256color');
        Detect::reset();
        Detect::setProbeStdin(null); // reset probe stdin override

        $cap = Detect::probe();

        // No sixel env hints (XTERM_VERSION missing), no TTY, so unknown.
        $this->assertFalse($cap->sixel);
        $this->assertTrue($cap->halfblock);
    }

    public function testSixelDetectedViaDa1Reply(): void
    {
        // Disable font-size TTY probing — it would consume the DA1 reply
        // bytes from the socket before probeDa1() gets to read them.
        $GLOBALS['__candy_non_interactive'] = false;

        // Create a socket pair and preload the reply before calling probe().
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // Preload the socket with the DA1 reply — probe() will drain it.
        $reply = "\x1b[?62;4;0c";
        $written = @fwrite($pair['write'], $reply);
        $this->assertNotFalse($written, 'fwrite to mock stdin failed');
        @fflush($pair['write']);

        // Now probe — it will write DA1 query to STDOUT (silently ignored)
        // then read the reply from our preloaded socket.
        $cap = Detect::probe();

        @fclose($pair['write']);

        $this->assertTrue($cap->sixel);
        $this->assertFalse($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    public function testDa1ReplyWithoutSixelReturnsFalse(): void
    {
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // DA1 reply with no sixel bit: ESC [ ?62 ; 0 c
        $reply = "\x1b[?62;0c";
        @fwrite($pair['write'], $reply);
        @fflush($pair['write']);

        $cap = Detect::probe();

        @fclose($pair['write']);

        // No sixel env hints, no sixel in DA1 reply → unknown.
        $this->assertFalse($cap->sixel);
        $this->assertTrue($cap->halfblock);
    }

    public function testDa1TimeoutReturnsNull(): void
    {
        // Create a pair with write end closed immediately — Detect will time out
        // because there's no data when it first reads.
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // Write nothing; close write end immediately.
        @fclose($pair['write']);

        $cap = Detect::probe();

        // Without sixel env hints and after a DA1 timeout, we fall back to unknown.
        $this->assertFalse($cap->sixel);
        $this->assertTrue($cap->halfblock);
    }

    public function testKittyEnvVarPreventsDa1Query(): void
    {
        // A Kitty claim the APC reply confirms skips the DA1 round-trip: the
        // reply window closes on the DA1 answer the query already read, and
        // that answer is kept as the last DA1 reply.
        putenv('KITTY_WINDOW_ID=99');
        Detect::reset();

        KittyTerminal::answer();
        $cap = Detect::probe();

        $this->assertTrue($cap->kitty);
        $this->assertNotNull(Detect::lastDa1Reply());
        $this->assertStringContainsString("\x1b[?62;4c", (string) Detect::lastDa1Reply());
    }

    public function testLastDa1ReplyRecordsRawResponse(): void
    {
        $GLOBALS['__candy_non_interactive'] = false;

        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        $reply = "\x1b[?62;4;0c";
        @fwrite($pair['write'], $reply);
        @fflush($pair['write']);

        Detect::probe();

        @fclose($pair['write']);

        $this->assertSame($reply, Detect::lastDa1Reply());
    }

    public function testProbeDa1AcceptsSixelAnywhereInReply(): void
    {
        // Sixel bit (4) can appear in different positions depending on
        // the terminal's DA1 response format:
        //   \x1b[?62;4;0c   - 4 as secondary attr  (contains ";4;")
        //   \x1b[?62;0;4c   - 4 as tertiary attr   (contains ";4c")
        //   \x1b[0;4;0c     - abbreviated           (contains ";4;")
        //   \x1b[?4c        - sixel-only (mlterm)   (contains "?4c")
        $cases = [
            "\x1b[?62;4;0c" => true,
            "\x1b[?62;0;4c" => true,
            "\x1b[0;4;0c"   => true,
            "\x1b[?4c"      => true,
            "\x1b[?62;0c"   => false, // no sixel bit
        ];

        foreach ($cases as $reply => $expectSixel) {
            $GLOBALS['__candy_non_interactive'] = false;

            $pair = $this->createStreamPair();
            stream_set_blocking($pair['write'], false);
            stream_set_blocking($pair['read'], false);

            Detect::setProbeStdin($pair['read']);
            Detect::reset();

            @fwrite($pair['write'], $reply);
            @fflush($pair['write']);

            $cap = Detect::probe();

            @fclose($pair['write']);

            $this->assertSame(
                $expectSixel,
                $cap->sixel,
                "Expected sixel=" . ($expectSixel ? 'true' : 'false')
                . ' for reply: ' . addcslashes($reply, "\x1b\0..\37\177")
            );
        }
    }

    /**
     * @group tty
     * Font-size probing requires a real interactive terminal (STDOUT write +
     * STDIN read round-trip).  Socket-pair tests cannot simulate this because
     * probeXtwino() writes XTWINOPS queries to STDOUT and reads replies from
     * STDIN — the socket pair only mocks the read side.  In a TTY environment
     * these tests run end-to-end; in CI / non-interactive environments they
     * are skipped and the parse logic is covered by unit tests instead.
     */
    public function testFontSizeDetectedViaXtwino16(): void
    {
        if (!posix_isatty(1) || !posix_isatty(0)) {
            $this->markTestSkipped('Font-size probe requires an interactive TTY.');
        }

        // Terminal responds to XTWINOPS 16 with cell pixel size.
        // Reply format: ESC [ 6 ; <cellHeight> ; <cellWidth> t
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // Write reply AFTER setProbeStdin so the data sits in the kernel
        // socket buffer until stream_select is called inside probeFontSize().
        @fwrite($pair['write'], "\x1b[6;20;10t");
        @fflush($pair['write']);
        usleep(20_000);

        $cap = Detect::probe();

        @fclose($pair['write']);

        $this->assertNotNull($cap->cellSize);
        $this->assertSame(10, $cap->cellSize->cellWidth);
        $this->assertSame(20, $cap->cellSize->cellHeight);
    }

    /**
     * @group tty  — see testFontSizeDetectedViaXtwino16 for rationale.
     */
    public function testFontSizeDerivedFromXtwino14Plus18(): void
    {
        if (!posix_isatty(1) || !posix_isatty(0)) {
            $this->markTestSkipped('Font-size probe requires an interactive TTY.');
        }

        // Terminal does NOT support 16t, but responds to 14t + 18t.
        // We load all three replies so the reader processes them in order:
        //   1. 16t times out (empty) → probe tries 14t
        //   2. 14t: window 800×480  → probe tries 18t
        //   3. 18t: 24 rows × 80 cols
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // Write AFTER setProbeStdin (see testFontSizeDetectedViaXtwino16 note).
        @fwrite($pair['write'], "\x1b[4;480;800t\x1b[8;24;80t");
        @fflush($pair['write']);
        usleep(20_000);

        $cap = Detect::probe();

        @fclose($pair['write']);

        // window 800×480 ÷ 80 cols × 24 rows = 10×20 cell pixels
        $this->assertNotNull($cap->cellSize);
        $this->assertSame(10, $cap->cellSize->cellWidth);
        $this->assertSame(20, $cap->cellSize->cellHeight);
    }

    public function testFontSizeReturnsNullOnTimeout(): void
    {
        // No font-size replies → cellSize stays null.
        Detect::reset();
        Detect::setProbeStdin(null);

        $cap = Detect::probe();

        // cellSize is null when font-size probing returns no reply.
        $this->assertNull($cap->cellSize);
    }

    /**
     * Unit test for parseXtwinoReply: verifies 16t (direct cell size) parsing.
     * Uses reflection to access the private method.
     */
    public function testParseXtwinoReply16tDirectCellSize(): void
    {
        $reply = "\x1b[6;20;10t";  // cellHeight=20, cellWidth=10
        $method = new \ReflectionMethod(Detect::class, 'parseXtwinoReply');
        $method->setAccessible(true);
        $result = $method->invoke(null, $reply, "\x1b[16t");

        $this->assertNotNull($result);
        $this->assertSame(10, $result->cellWidth);
        $this->assertSame(20, $result->cellHeight);
    }

    /**
     * Unit test for parseXtwinoReply: verifies 14t+18t (window÷grid cell size).
     * Uses reflection to access the private method.
     */
    public function testParseXtwinoReplyComputesCellSizeFrom14Plus18(): void
    {
        // 14t reply: window 800×480 px
        $reply14 = "\x1b[4;480;800t";
        $method = new \ReflectionMethod(Detect::class, 'parseXtwinoReply');
        $method->setAccessible(true);
        $windowSize = $method->invoke(null, $reply14, "\x1b[14t");

        // 18t reply: 80 cols × 24 rows
        $reply18 = "\x1b[8;24;80t";
        $gridSize = $method->invoke(null, $reply18, "\x1b[18t");

        // 14t: window pixel dimensions  (800 cols × 480 rows)
        // 18t: terminal grid dimensions (80 cols × 24 rows)
        // Derived cell size: 800/80=10 px/cell, 480/24=20 px/cell
        $this->assertNotNull($windowSize);
        $this->assertNotNull($gridSize);
        $this->assertSame(800, $windowSize->cellWidth);   // window px
        $this->assertSame(480, $windowSize->cellHeight);  // window px
        $this->assertSame(80, $gridSize->cellWidth);      // grid cols
        $this->assertSame(24, $gridSize->cellHeight);     // grid rows
    }

    /**
     * Without a real TTY the font-size probe returns null (no reply to read),
     * but Kitty detection from env vars still works correctly.  The cellSize
     * assertion mirrors the real-world behaviour: env-driven detection bypasses
     * the DA1 + font-size I/O round-trip, so cellSize stays null.
     *
     * @group tty  — see testFontSizeDetectedViaXtwino16 for rationale.
     */
    public function testFontSizeAttachedToKittyCapability(): void
    {
        if (!posix_isatty(1) || !posix_isatty(0)) {
            $this->markTestSkipped('Font-size probe requires an interactive TTY.');
        }

        // KITTY_WINDOW_ID triggers kitty detection; font-size probe still runs.
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();
        putenv('KITTY_WINDOW_ID=1');

        @fwrite($pair['write'], KittyTerminal::OK_REPLY . KittyTerminal::DA1_REPLY . "\x1b[6;16;8t");
        @fflush($pair['write']);

        $cap = Detect::probe();

        @fclose($pair['write']);
        putenv('KITTY_WINDOW_ID');

        $this->assertTrue($cap->kitty);
        $this->assertFalse($cap->iterm2);
        $this->assertNotNull($cap->cellSize);
        $this->assertSame(8, $cap->cellSize->cellWidth);
        $this->assertSame(16, $cap->cellSize->cellHeight);
    }

    /**
     * @group tty  — see testFontSizeDetectedViaXtwino16 for rationale.
     */
    public function testFontSizeAttachedToSixelCapability(): void
    {
        if (!posix_isatty(1) || !posix_isatty(0)) {
            $this->markTestSkipped('Font-size probe requires an interactive TTY.');
        }

        // DA1 confirms sixel; font-size probe still runs.
        // No env hints → probeEnv returns unknown → DA1 is issued.
        $pair = $this->createStreamPair();
        stream_set_blocking($pair['write'], false);
        stream_set_blocking($pair['read'], false);

        Detect::setProbeStdin($pair['read']);
        Detect::reset();

        // Font-size reply first (consumed by probeFontSize), then DA1
        // reply (consumed by probeDa1).  Write AFTER setProbeStdin.
        @fwrite($pair['write'], "\x1b[6;12;6t\x1b[?62;4;0c");
        @fflush($pair['write']);
        usleep(20_000);

        $cap = Detect::probe();

        @fclose($pair['write']);

        $this->assertTrue($cap->sixel);
        $this->assertNotNull($cap->cellSize);
        $this->assertSame(6, $cap->cellSize->cellWidth);
        $this->assertSame(12, $cap->cellSize->cellHeight);
    }

    /**
     * ISS-048: the reply terminators key on the REPLY shapes only. The old
     * read scanned for the query bytes "\x1b[c", which a reply never
     * contains, so every DA1 read burned its full timeout — and echoed
     * query bytes must never satisfy the scan either.
     */
    public function testTheReplyTerminatorsMatchRepliesNotQueries(): void
    {
        foreach (["\x1b[?62;4;0c", "\x1b[?4c", "\x1b[?1;2;4c"] as $reply) {
            $this->assertSame(1, preg_match(Detect::DA1_REPLY_TERMINATOR, $reply), "DA1 terminator rejected {$this->escape($reply)}");
        }
        foreach (["\x1b[c", "\x1b[?16", "plain"] as $notAReply) {
            $this->assertSame(0, preg_match(Detect::DA1_REPLY_TERMINATOR, $notAReply), "DA1 terminator accepted {$this->escape($notAReply)}");
        }

        foreach (["\x1b[6;20;10t", "\x1b[4;480;800t", "\x1b[8;24;80t"] as $reply) {
            $this->assertSame(1, preg_match(Detect::XTWINOPS_REPLY_TERMINATOR, $reply), "XTWINOPS terminator rejected {$this->escape($reply)}");
        }
        // The queries are ESC [ <digits> t — no ';' before the 't', so an
        // echoed query byte string can never end a read.
        foreach (["\x1b[16t", "\x1b[14t", "\x1b[18t", "\x1b[c"] as $notAReply) {
            $this->assertSame(0, preg_match(Detect::XTWINOPS_REPLY_TERMINATOR, $notAReply), "XTWINOPS terminator accepted {$this->escape($notAReply)}");
        }
    }

    /** Escape the control bytes so a failure message names them legibly. */
    private function escape(string $bytes): string
    {
        return str_replace("\x1b", 'ESC', $bytes);
    }

    /**
     * ISS-048, behaviour side: a complete reply ends the read long before
     * the timeout budget, and an incomplete one still runs it out (the
     * terminator discriminates, it does not merely fire on first contact).
     */
    public function testAPreloadedReplyEndsTheReadBeforeItsTimeout(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "\x1b[?62;4;0c");
        @fflush($pair['write']);
        usleep(20_000);

        $start = hrtime(true);
        $buf   = $read->invoke(null, 400, $pair['read'], Detect::DA1_REPLY_TERMINATOR);
        $tookMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertSame("\x1b[?62;4;0c", $buf);
        $this->assertLessThan(300, $tookMs, "the full reply arrived yet the read still timed out ({$tookMs} ms)");

        $half = $this->createStreamPair();
        @fwrite($half['write'], "\x1b[?62;4");
        @fflush($half['write']);
        usleep(20_000);

        $start = hrtime(true);
        $buf   = $read->invoke(null, 100, $half['read'], Detect::DA1_REPLY_TERMINATOR);
        $tookMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertSame("\x1b[?62;4", $buf, 'an unterminated reply must still come back for the parser');
        $this->assertGreaterThanOrEqual(90, $tookMs, 'the read abandoned its budget on an incomplete reply');

        @fclose($pair['write']);
        @fclose($half['write']);
    }

    /**
     * CC-QA-3: keystrokes that share a buffer with a reply stay OUT of the
     * returned reply text and land in the take-once stray store, in order.
     * The boot query readers used to hand the whole slurp to the parser,
     * which matched its reply and dropped the rest — the tty had already
     * consumed the user's typing, and with no pump installed yet it died
     * with the cooked-mode echo that surfaced it on the pre-alt screen.
     */
    public function testKeystrokesSharingTheBufferSurviveOutsideTheReply(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "hello\r\x1b[?62;4;0c" . "\x1b[16t");
        @fflush($pair['write']);
        usleep(20_000);

        $buf = $read->invoke(null, 400, $pair['read'], Detect::DA1_REPLY_TERMINATOR);

        $this->assertSame("hello\r\x1b[?62;4;0c\x1b[16t", $buf, 'the read must keep handing the whole buffer to the parser');
        $this->assertSame("hello\r\x1b[16t", Detect::takeStrayInputBytes(), 'surplus bytes must reach the stray store, reply excluded and in order');

        @fclose($pair['write']);
    }

    /**
     * CC-QA-3 polarity leg: an unterminated reply IS reply material, not
     * surplus — the parser still consumes it — and nothing may be stashed
     * for replay from it.
     */
    public function testAnUnterminatedReplyStashesNothing(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "\x1b[?62;4");
        @fflush($pair['write']);

        $buf = $read->invoke(null, 80, $pair['read'], Detect::DA1_REPLY_TERMINATOR);

        $this->assertSame("\x1b[?62;4", $buf);
        $this->assertSame('', Detect::takeStrayInputBytes(), 'unterminated reply bytes are parser input, never replay material');

        @fclose($pair['write']);
    }

    /**
     * CC-QA-3 unanswered leg: a terminal (or harness) that never answers
     * leaves the user's plain-text keystrokes as the whole buffer. No ESC
     * can open them, so they are by construction not reply material and
     * must reach the stray store for replay rather than die in a parser
     * that will never match a terminator against them.
     */
    public function testPlainKeystrokesSurviveAnUnansweredRead(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "hello\r");
        @fflush($pair['write']);
        usleep(20_000);

        $buf = $read->invoke(null, 80, $pair['read'], Detect::DA1_REPLY_TERMINATOR);

        $this->assertSame("hello\r", $buf);
        $this->assertSame("hello\r", Detect::takeStrayInputBytes(), 'an ESC-less buffer in an unanswered read is plain user input and joins the stray store');

        @fclose($pair['write']);
    }

    /**
     * CC-QA-3 take-once: a completed read feeds the stray store exactly
     * once; a later read adds nothing, so the store cannot double-replay.
     */
    public function testTakingTheStrayStoreClearsIt(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "a\x1b[?1;2c");
        @fflush($pair['write']);
        usleep(20_000);

        $read->invoke(null, 400, $pair['read'], Detect::DA1_REPLY_TERMINATOR);
        $this->assertSame('a', Detect::takeStrayInputBytes());
        $this->assertSame('', Detect::takeStrayInputBytes(), 'the stray store is take-once');

        $more = $this->createStreamPair();
        @fwrite($more['write'], "\x1b[?62;2c");
        @fflush($more['write']);
        usleep(20_000);

        $read->invoke(null, 400, $more['read'], Detect::DA1_REPLY_TERMINATOR);
        $this->assertSame('', Detect::takeStrayInputBytes(), 'a clean reply contributes nothing to the store');

        @fclose($pair['write']);
        @fclose($more['write']);
    }

    /**
     * ISS-048 guard: enterQueryMode() must never touch the developer's
     * real terminal for an exchange that reads from an injected stream or
     * from no interactive tty at all.
     */
    public function testEnterQueryModeStaysOffTheRealTerminalForInjectedProbes(): void
    {
        $enter = new \ReflectionMethod(Detect::class, 'enterQueryMode');

        $pair = $this->createStreamPair();
        Detect::setProbeStdin($pair['read']);
        $this->assertNull($enter->invoke(null), 'an injected probe stdin still entered raw mode on the real tty');

        Detect::setProbeStdin(null);
        $GLOBALS['__candy_non_interactive'] = true;
        $this->assertNull($enter->invoke(null), 'a non-interactive process still tried to re-set the terminal');

        $exit = new \ReflectionMethod(Detect::class, 'exitQueryMode');
        $exit->invoke(null, null); // null snapshot = never took anything off; must no-op
        $this->assertTrue(true, 'exitQueryMode(null) threw');

        // Wiring: probe() must actually bracket the query phase, restoring
        // even on a throw (finally). A pipe harness can never observe the
        // stty side, so the call structure itself is the pin.
        $probe = new \ReflectionMethod(Detect::class, 'probe');
        $body  = implode('', array_slice(
            file($probe->getFileName()),
            $probe->getStartLine() - 1,
            $probe->getEndLine() - $probe->getStartLine() + 1,
        ));
        $this->assertStringContainsString('self::enterQueryMode()', $body, 'probe() no longer arms raw mode');
        $this->assertStringContainsString('try {', $body);
        $this->assertStringContainsString('finally {', $body, 'the restore is not on the throw path');
        $this->assertStringContainsString('self::exitQueryMode($restore)', $body);
        $this->assertStringContainsString('self::probeQueries()', $body);

        @fclose($pair['read']);
        @fclose($pair['write']);
    }

    /**
     * sugar-image-003: the `!is_resource($proc)` arm of
     * runTmuxFeatureQuery() must release every pipe handle proc_open
     * populated before it returns null — the foreach-fclose sweep the
     * runTmux twin (TmuxPassthrough::runTmux) already carried.
     *
     * Trigger for the forced failure: SUGAR_IMAGE_TMUX points at a file
     * that passes the ResolvedBinary gate (is_file && is_executable) but
     * is not a valid executable image, so proc_open() itself refuses the
     * spawn. Measured on PHP 8.3.37/Linux: the bad-argv shapes leave
     * $pipes empty (PHP releases the visible handles itself), so this
     * pin guards the platform variance and the future spec shapes, not
     * a live leak on this build.
     */
    public function testFailedTmuxSpawnLeaksNoDescriptors(): void
    {
        if (!is_dir('/proc/self/fd')) {
            $this->markTestSkipped('fd census requires /proc/self/fd (Linux)');
        }

        $bogus = tempnam(sys_get_temp_dir(), 'si15-bogus-');
        $this->assertIsString($bogus);
        file_put_contents($bogus, "not-an-executable-image\n");
        chmod($bogus, 0755);
        putenv('SUGAR_IMAGE_TMUX=' . $bogus);

        $query = new \ReflectionMethod(Detect::class, 'runTmuxFeatureQuery');
        $before = $this->openDescriptorCount();
        $answer = $query->invoke(null);
        $after  = $this->openDescriptorCount();

        putenv('SUGAR_IMAGE_TMUX');
        unlink($bogus);

        $this->assertNull($answer, 'a refused spawn must read back as AUTO (null)');
        $this->assertSame($before, $after, 'a failed proc_open must not leak descriptors');
    }

    /**
     * sugar-image-086: the select-budget normalizer splits whole
     * milliseconds into the (sec, usec) pair select(2) demands — a
     * 1500 ms slice is 1 s + 500 000 µs, never 0 s + 1 500 000 µs.
     */
    public function testSelectTimeoutSplitsMillisecondBudgets(): void
    {
        $split = new \ReflectionMethod(Detect::class, 'selectTimeout');

        $this->assertSame([1, 500_000], $split->invoke(null, 1500));
        $this->assertSame([0, 300_000], $split->invoke(null, 300));
        $this->assertSame([1, 0], $split->invoke(null, 1000));
        $this->assertSame([0, 0], $split->invoke(null, 0));
        $this->assertSame([0, 0], $split->invoke(null, -5), 'a spent budget clamps, never a negative usec');
    }

    /**
     * sugar-image-086 behaviour leg: a synthetic 1500 ms budget answers
     * a preloaded reply through the real select loop — the normalized
     * slice waits, it does not EINVAL or overshoot the early exit.
     */
    public function testAFifteenHundredMillisecondBudgetAnswersItsReply(): void
    {
        $read = new \ReflectionMethod(Detect::class, 'readStdinTimed');

        $pair = $this->createStreamPair();
        @fwrite($pair['write'], "\x1b[?62;4;0c");
        @fflush($pair['write']);
        usleep(20_000);

        $start  = hrtime(true);
        $buf    = $read->invoke(null, 1500, $pair['read'], Detect::DA1_REPLY_TERMINATOR);
        $tookMs = (hrtime(true) - $start) / 1_000_000;

        $this->assertSame("\x1b[?62;4;0c", $buf);
        $this->assertLessThan(1000, $tookMs, "a 1500 ms budget with a waiting reply must still end on the reply ({$tookMs} ms)");

        @fclose($pair['write']);
    }

    /**
     * sugar-image-086 source pin: all four select loops route through
     * selectTimeout() and no call site hands a raw `$remaining * 1000`
     * microsecond count to stream_select() any more.
     */
    public function testEverySelectLoopRoutesThroughTheNormalizer(): void
    {
        $src = file_get_contents((new \ReflectionClass(Detect::class))->getFileName());
        $this->assertIsString($src);

        $this->assertSame(4, substr_count($src, 'self::selectTimeout($remaining)'), 'a select loop bypassed the normalizer');
        $this->assertSame(0, substr_count($src, '$remaining * 1000'), 'a raw millisecond-to-microsecond product reached stream_select');
    }

    /**
     * House fd-census idiom (candy-vcr PlayerPrologueLeakTest shape).
     */
    private function openDescriptorCount(): int
    {
        $fds = scandir('/proc/self/fd');

        return is_array($fds) ? count($fds) : -1;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Create a blocking stream pair for simulated stdin I/O.
     *
     * @return array{read: resource, write: resource}
     */
    private function createStreamPair(): array
    {
        $pair = @stream_socket_pair(
            STREAM_PF_UNIX,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP,
        );
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair not available');
        }

        // Disable buffering so writes appear immediately.
        stream_set_read_buffer($pair[0], 0);
        stream_set_write_buffer($pair[1], 0);

        return ['read' => $pair[0], 'write' => $pair[1]];
    }
}
