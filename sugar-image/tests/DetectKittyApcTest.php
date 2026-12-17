<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\Detect;
use SugarCraft\Image\TermDb;

/**
 * P1-13b: Capability::kitty() is true only on an APC `a=q` reply. An env claim
 * (KITTY_WINDOW_ID, TERM=xterm-kitty, ...) is a hypothesis that the terminal
 * must confirm through the query.
 *
 * @covers \SugarCraft\Image\Detect::probe
 */
final class DetectKittyApcTest extends TestCase
{
    private const KITTY_OK = "\x1b_Gi=31;OK\x1b\\";
    private const DA1_ANSWER = "\x1b[?62;4c";

    /** @var array<string,string|false> */
    private array $savedEnv = [];

    /** @var resource|null */
    private $capture = null;

    /** @var resource|null */
    private $input = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (TermDb::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
            putenv($key);
        }
        Detect::reset();
        Detect::clearTmuxTermFeaturesOverride();
        Detect::setTerminfoSixelOverride(false);
        $this->capture = fopen('php://temp', 'r+b');
        Detect::setProbeStdout($this->capture);
        putenv('KITTY_WINDOW_ID=1');
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("{$key}={$value}");
            }
        }
        Detect::setProbeStdin(null);
        Detect::setProbeStdout(null);
        Detect::reset();
        Detect::clearTmuxTermFeaturesOverride();
        Detect::setTerminfoSixelOverride(false);
        if (is_resource($this->capture)) {
            fclose($this->capture);
        }
        if (is_resource($this->input)) {
            fclose($this->input);
        }
        parent::tearDown();
    }

    /** Inject a stdin that already holds $reply, as a terminal would have answered. */
    private function answerWith(string $reply): void
    {
        if (is_resource($this->input)) {
            fclose($this->input);
        }
        $this->input = fopen('php://temp', 'r+b');
        fwrite($this->input, $reply);
        rewind($this->input);
        Detect::setProbeStdin($this->input);
    }

    private function queriesWritten(): string
    {
        rewind($this->capture);

        return (string) stream_get_contents($this->capture);
    }

    public function testAnOkReplyConfirmsTheKittyClaim(): void
    {
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        $cap = Detect::probe();

        $this->assertTrue($cap->kitty);
        $this->assertFalse($cap->iterm2);
    }

    public function testTheQueryIsAnApcActionQueryForImageThirtyOne(): void
    {
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        Detect::probe();

        $written = $this->queriesWritten();
        $this->assertStringContainsString("\x1b_Gi=31,", $written);
        $this->assertStringContainsString('a=q', $written);
        $this->assertGreaterThan(
            strpos($written, 'a=q'),
            strpos($written, "\x1b[c"),
            'the DA1 closing the reply window follows the Kitty query',
        );
    }

    public function testADa1AnswerWithoutTheOkReplyDropsTheKittyClaim(): void
    {
        $this->answerWith(self::DA1_ANSWER);

        $cap = Detect::probe();

        $this->assertFalse($cap->kitty, 'the claim needs a reply, not just the environment');
    }

    public function testAConfirmedKittyWindowStillKeepsTheDa1AnswerForLastDa1Reply(): void
    {
        // The OK reply and the DA1 answer share one window; the DA1 answer is
        // still the last DA1 reply even though the Kitty claim was confirmed.
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        Detect::probe();

        $reply = Detect::lastDa1Reply();
        $this->assertNotNull($reply, 'a confirmed Kitty window that also carries DA1 keeps the DA1 answer');
        // The diagnostic reports the DA1 answer alone: the OK reply is not a DA1
        // reply, and `da1-reply:` in candy-image --dump-detect must not print it.
        $this->assertSame(self::DA1_ANSWER, $reply);
    }

    public function testAReplyThatLandsAfterTheOldHundredMsBudgetStillConfirmsKitty(): void
    {
        // A remote Kitty terminal (ssh) answers after the 100 ms the window used
        // to allow, and a stand-in child proves the wider KITTY_WINDOW_MS holds
        // it. The fixture must test the window arithmetic, not the scheduler
        // (sugar-image-017): interpreter boot used to count against the window,
        // which opens at query-write inside probe(), so a loaded host pushed
        // boot + sleep past the deadline, the claim was correctly dropped, and
        // the assertion went red on wall-clock luck — the ms↔ns headroom hazard
        // src/Deadline.php names in its own docblock. Two repairs: the sleep is
        // derived from the private constants (TIMEOUT_MS < sleep <
        // KITTY_WINDOW_MS is pinned below, so a window shrunk toward the old
        // budget reddens HERE, deterministically), and the child signals
        // readiness on stderr BEFORE the parent probes — the window opens only
        // once the far end is actually up, boot excluded from the race.
        $reflect     = new \ReflectionClass(Detect::class);
        $oldBudgetMs = $reflect->getConstant('TIMEOUT_MS');
        $windowMs    = $reflect->getConstant('KITTY_WINDOW_MS');
        $this->assertIsInt($oldBudgetMs, 'the probe timeout constant the fixture derives from must exist');
        $this->assertIsInt($windowMs, 'the Kitty window constant the fixture derives from must exist');
        $this->assertGreaterThan($oldBudgetMs, $windowMs, 'the Kitty window must stay wider than the old budget — the round trip this fixture stands in for');

        // 20 ms past the old-budget floor: late enough that the 100 ms window
        // would have dropped the reply, and (pinned next) comfortably inside
        // the 300 ms one.
        $sleepMs = $oldBudgetMs + 20;
        $this->assertLessThan($windowMs, $sleepMs, 'the stand-in reply must fit inside the Kitty window with headroom');

        $reply  = self::KITTY_OK . self::DA1_ANSWER;
        $script = 'fwrite(STDERR, "R"); fflush(STDERR); usleep(' . ($sleepMs * 1000) . '); fwrite(STDOUT, base64_decode("' . base64_encode($reply) . '"));';
        $proc   = proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc, 'the stand-in terminal must start');
        try {
            // Gate readiness OUTSIDE the probe window: boot may take as long as
            // the host likes, it just delays the probe. 10 s bounds a child that
            // died before signalling; anything shorter fails loudly.
            $read    = [$pipes[2]];
            $write   = null;
            $except  = null;
            $changed = @stream_select($read, $write, $except, 10);
            $this->assertSame(1, $changed, 'the stand-in terminal must signal readiness within 10 s');
            $this->assertSame('R', fread($pipes[2], 1), 'the readiness signal precedes the reply');

            Detect::setProbeStdin($pipes[1]);

            $cap = Detect::probe();

            $this->assertTrue($cap->kitty, 'a reply inside the Kitty window confirms the claim, however far away the terminal is');
        } finally {
            Detect::setProbeStdin(null);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }

    public function testInsideTmuxAKittyEnvClaimWithoutAnOkReplyIsDropped(): void
    {
        // A Kitty env claim inside tmux gets no exception: the pane's env is not
        // the outer terminal's answer, so only the APC reply confirms it.
        putenv('TMUX=/tmp/tmux-1000/default,1,0');
        Detect::setTmuxTermFeaturesOverride(null); // AUTO: no tmux process is spawned
        $this->answerWith(self::DA1_ANSWER);

        $cap = Detect::probe();

        $this->assertFalse($cap->kitty, 'a tmux pane with a Kitty env claim and no APC reply is not Kitty');
        $this->assertFalse($cap->iterm2);
    }

    public function testInsideTmuxAnOkReplyStillConfirmsTheKittyClaim(): void
    {
        putenv('TMUX=/tmp/tmux-1000/default,1,0');
        Detect::setTmuxTermFeaturesOverride(null);
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        $cap = Detect::probe();

        $this->assertTrue($cap->kitty, 'the APC reply is the confirmation inside tmux too');
    }

    public function testInsideTmuxTheKittyQueryIsWrittenRawWithoutADcsWrap(): void
    {
        // The README promises the query goes out raw; a DCS wrap would change what tmux forwards.
        putenv('TMUX=/tmp/tmux-1000/default,1,0');
        Detect::setTmuxTermFeaturesOverride(null);
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        Detect::probe();

        $written = $this->queriesWritten();
        $this->assertStringStartsWith("\x1b_Gi=31,", $written);
        $this->assertStringNotContainsString("\x1bPtmux;", $written, 'no tmux DCS passthrough wrap around the query');
    }

    public function testADa1AnswerWithSixelKeepsTheSixelVerdictWithoutASecondQuery(): void
    {
        // The DA1 answer the Kitty query already read carries the sixel bit; the
        // ladder reads it from there and does not ask DA1 a second time.
        $this->answerWith(self::DA1_ANSWER);

        $cap = Detect::probe();

        $this->assertFalse($cap->kitty);
        $this->assertTrue($cap->sixel, 'the DA1 answer still speaks for sixel');
        $this->assertSame(1, substr_count($this->queriesWritten(), "\x1b[c"), 'DA1 is written once, by the Kitty query');
    }

    public function testNoAnswerInTheWindowDropsTheKittyClaim(): void
    {
        $this->answerWith('');

        $cap = Detect::probe();

        $this->assertFalse($cap->kitty);
        $this->assertSame(1, substr_count($this->queriesWritten(), "\x1b[c"), 'a silent window is not asked for DA1 a second time');
    }

    public function testASilentWindowDoesNotInheritAnEarlierDa1Reply(): void
    {
        // Probe #1 hears a DA1 answer; probe #2 in the same process (no reset)
        // hears nothing. The silent window must clear the earlier answer, as
        // probeDa1() does, rather than leave it readable as this probe's reply.
        $this->answerWith(self::DA1_ANSWER);
        Detect::probe();
        $this->assertSame(self::DA1_ANSWER, Detect::lastDa1Reply());

        $this->answerWith('');
        Detect::probe();

        $this->assertSame('', Detect::lastDa1Reply(), 'a silent window reports no DA1 answer, not the previous probe\'s');
    }

    public function testWithoutATtyTheClaimCannotBeConfirmedAndIsDropped(): void
    {
        // No injected stdin and no interactive stdin: there is no reply
        // channel, so the environment alone does not make Capability::kitty().
        $GLOBALS['__candy_non_interactive'] = true;
        try {
            $cap = Detect::probe();
        } finally {
            unset($GLOBALS['__candy_non_interactive']);
        }

        $this->assertFalse($cap->kitty);
        $this->assertSame('', $this->queriesWritten(), 'nothing is written without a tty');
    }

    public function testTheOkReplyIsConsumedAndNeverReplayedAsInput(): void
    {
        $this->answerWith(self::KITTY_OK . self::DA1_ANSWER);

        Detect::probe();

        $this->assertSame('', Detect::takeStrayInputBytes(), 'the Kitty reply is not a keystroke');
    }

    public function testFromEnvNeverClaimsKittyAndNeverAsks(): void
    {
        // fromEnv() is the pure env ladder: it never asks, so the env claim stays unconfirmed.
        $cap = Detect::fromEnv(['KITTY_WINDOW_ID' => '1']);

        $this->assertFalse($cap->kitty);
        $this->assertSame('', $this->queriesWritten());
    }
}
