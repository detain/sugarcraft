<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Execution-contract guard for the examples/ family (P4-3f, candy-starter-STEP-07).
 *
 * The plan asked for a candy-starter async AND subscription example — the
 * starter ships examples/headless.php (transitions, no doors) but nothing
 * that ever runs a Subscriptions source or a Cmd::promise settle. This file
 * pins that the walkthrough exists, RUNS, and demonstrates both async
 * outcomes (a resolved Msg and a rejected-to-ExceptionMsg failure) end to
 * end under a pipe, plus the stable-source law the example exists to teach.
 *
 * STEP-07 settled the family in one pass: the lint, bounded-run and
 * usage-header legs are a provider over EVERY shipped example, so
 * headless.php can no longer claim "runs" in docs with zero coverage. Each
 * dataset carries its own announce tokens — the transition table and final
 * frame for headless, the two async doors for the walkthrough. The
 * shape-only legs stay async-specific because they pin what THAT file must
 * contain, not what an example generically does.
 *
 * Linux-gated for the timeout-wrapped child leg exactly as
 * BinStartExecutionTest gates its pty legs: the bounded run needs coreutils
 * timeout(1); elsewhere that leg skips LOUDLY rather than green-lighting an
 * unrun contract. The source-shape legs are pure reads and run everywhere.
 */
final class AsyncSubscriptionExampleTest extends TestCase
{
    private const EXAMPLE_ASYNC = __DIR__ . '/../examples/async-and-subscriptions.php';
    private const EXAMPLE_HEADLESS = __DIR__ . '/../examples/headless.php';

    /**
     * Every example with the fragments its piped run MUST paint. The
     * dataset key doubles as the failure message's subject, so a red leg
     * names WHICH walkthrough broke.
     */
    public static function exampleContracts(): iterable
    {
        yield 'async' => [self::EXAMPLE_ASYNC, [
            'rejected: the demo fetch failed on purpose',
            'resolved: the timer answered with a Msg',
            'tick 2: arming the rejecting fetch',
        ]];

        yield 'headless' => [self::EXAMPLE_HEADLESS, [
            'start  count=0',
            'up     count=1  cmd=none',
            'q      count=1  cmd=quit',
            'count: 1',
        ]];
    }

    private string $scratchDir;

    protected function setUp(): void
    {
        $this->scratchDir = sys_get_temp_dir() . '/starter-async-' . getmypid() . '-' . spl_object_id($this);
        if (!is_dir($this->scratchDir) && !mkdir($this->scratchDir, 0700) && !is_dir($this->scratchDir)) {
            $this->fail('could not create scratch dir ' . $this->scratchDir);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->scratchDir . '/' . chr(42)) ?: [] as $leftover) {
            is_file($leftover) ? @unlink($leftover) : @rmdir($leftover);
        }
        @rmdir($this->scratchDir);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exampleContracts')]
    public function testEveryExampleLints(string $example): void
    {
        $this->assertFileExists($example, 'every shipped example must exist as a runnable file');

        $out = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($example) . ' 2>&1', $out, $status);
        $this->assertSame(0, $status, 'php -l must pass: ' . implode("\n", $out));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exampleContracts')]
    public function testEachExampleRunsBoundedAndPaintsItsAnnounceTokens(string $example, array $announce): void
    {
        $this->requireBoundedRunTooling();

        // The README's piped contract, generalized by STEP-07 to the whole
        // family: every example must exit 0 under `timeout -s KILL 15` with
        // stdin at EOF and keep stderr clean, then paint the tokens its docs
        // promise. For async that means BOTH promise doors — the rejection
        // surfacing through ExceptionMsg and the resolved value arriving as
        // a dispatchable Msg (stdin EOF does NOT stop it; exitOnStdinEof is
        // false). For headless it means the transition table rows and the
        // final frame, the whole "check a Model from a script" promise.
        $stdoutFile = $this->scratchDir . '/out.txt';
        $stderrFile = $this->scratchDir . '/err.txt';

        $out = [];
        $status = 0;
        exec(
            'timeout -s KILL 15 ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($example)
            . ' >' . escapeshellarg($stdoutFile) . ' 2>' . escapeshellarg($stderrFile) . ' </dev/null',
            $out,
            $status,
        );
        $stdout = (string) file_get_contents($stdoutFile);
        $stderr = (string) file_get_contents($stderrFile);

        $this->assertSame(0, $status, 'the bounded example must exit 0 under a pipe, saw ' . $status . ' on: ' . $stdout);
        $this->assertSame('', $stderr, 'the example must keep stderr clean: ' . $stderr);
        foreach ($announce as $token) {
            $this->assertStringContainsString(
                $token,
                $stdout,
                'the example must paint ' . $token . ' — this fragment is the contract its header announces',
            );
        }
    }

    public function testTheTickSubscriptionIsAHeldStableSource(): void
    {
        // The example exists to teach the stable-source law: the
        // Subscriptions collection is built ONCE and the same instance is
        // handed back every reconcile, so the harness never re-arms the
        // clock. Rebuilding it inside subscriptions() churns the signature
        // every cycle — the shape this leg reddens on.
        $source = (string) file_get_contents(self::EXAMPLE_ASYNC);

        $start = strpos($source, 'public function subscriptions(): ?Subscriptions');
        $this->assertNotFalse($start, 'subscriptions() must exist on the demo Model');
        $body = substr($source, $start, strpos($source, "\n    }", $start) - $start);
        $this->assertStringContainsString('return $this->subscriptions;', $body);
        $this->assertStringNotContainsString(
            'new Subscriptions',
            $body,
            'a fresh Subscriptions inside subscriptions() re-arms every reconcile — the churn this example must not teach',
        );
        $this->assertSame(
            1,
            substr_count($source, 'new Subscriptions'),
            'Subscriptions must be built exactly once, in the constructor',
        );
    }

    public function testTheDemoCarriesItsStateOnImmutableLegs(): void
    {
        // The model law the walkthrough exists to teach (candy-starter-STEP-01):
        // state rides constructor-promoted readonly values and EVERY update()
        // leg hands back a new instance. Aliasing the old one — or writing to
        // it — is the shape these legs redden on.
        $source = (string) file_get_contents(self::EXAMPLE_ASYNC);

        $this->assertSame(
            0,
            substr_count($source, '[$this,'),
            'no transition may hand back the same instance — every leg returns a new AsyncDemo',
        );
        foreach ([
            '$this->log =',
            '$this->log[]',
            '$this->tickCount =',
            '$this->tickCount++',
            '++$this->tickCount',
            '$this->outcome =',
            '$this->quitArmed =',
        ] as $write) {
            $this->assertStringNotContainsString(
                $write,
                $source,
                'AsyncDemo state is readonly: ' . $write . ' is a mutation-in-place the immutable legs must not carry',
            );
        }
        $this->assertStringNotContainsString(
            'script-local',
            $source,
            'the retired disclosure must not return — the demo now honors the model law, not an exemption from it',
        );
    }

    public function testBothPromiseDoorsAreWiredIntoTheScript(): void
    {
        // Structural arms the run above depends on: two Cmd::promise sites
        // (reject + timer-resolve) and the ExceptionMsg handler that makes
        // the rejection observable at all.
        $source = (string) file_get_contents(self::EXAMPLE_ASYNC);
        $this->assertSame(2, substr_count($source, 'Cmd::promise(static function'), 'the demo must arm both async outcomes');
        $this->assertStringContainsString('$msg instanceof ExceptionMsg', $source);
        $this->assertStringContainsString('Loop::addTimer', $source, 'the resolving door must settle on the loop, never block the model');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('exampleContracts')]
    public function testEveryExampleAnnouncesItsUsageLine(string $example): void
    {
        // STEP-07 turns the sibling-comparison into a family law: the
        // contract with a newcomer is a Usage header naming the exact
        // invocation, and NO example may read worse than any other.
        $source = (string) file_get_contents($example);
        $this->assertStringContainsString('php examples/' . basename($example), $source);
    }

    public function testTheExampleCarriesTheStopSignalExitTail(): void
    {
        // The crown gap candy-starter-STEP-05 closes: a top-level `return`
        // is discarded by the CLI SAPI, so an example that ends in one exits
        // 0 even after kill -INT — masking the signal bin/start promises.
        // Same grep-style family BinStartExitTailTest applies to the reference
        // bin, aimed at the example's tail block (pattern:candy-starter-exit-tail).
        $source = (string) file_get_contents(self::EXAMPLE_ASYNC);

        $this->assertStringContainsString('$program->run();', $source, 'the example must run through a captured Program, like bin/start');
        $this->assertStringContainsString('$program->stopSignal()', $source, 'the tail must consult stopSignal() after the run');
        $this->assertStringContainsString('exit(128 + $stoppedBySignal)', $source, 'a signal-stopped run must exit 128+N, not 0');
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*\$stoppedBySignal\s*!==\s*null\s*\)\s*\{/',
            $source,
            'the guard must be the null-check shape bin/start ships — cooperative quits stay 0',
        );
        $this->assertStringNotContainsString(
            'return (new Program(',
            $source,
            'the discarded top-level return shape must not return — it exits 0 even after a kill',
        );
    }

    private function requireBoundedRunTooling(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('bounded example run requires Linux coreutils timeout(1)');
        }

        $probe = [];
        $probeStatus = 0;
        exec('command -v timeout >/dev/null 2>&1 && timeout --version 2>&1 | head -1', $probe, $probeStatus);
        if ($probeStatus !== 0) {
            $this->markTestSkipped('timeout(1) unavailable — the bounded run leg is the contract, not a formality');
        }
    }
}
