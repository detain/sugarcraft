<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Background;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\ShellProcessLedger;
use SugarCraft\Code\Support\ProcessTree;

/**
 * Which processes a ledger will signal, and which it must not. The signal is
 * a recorder in every case here, so nothing is killed through the ledger: the
 * fixtures are this test's own children and end with it.
 */
final class ShellProcessLedgerTest extends TestCase
{
    private const ID = 'sh-0a0b0c0d';

    private string $dir;

    /** @var list<resource> */
    private array $children = [];

    /** @var list<int> */
    private array $signalled = [];

    protected function setUp(): void
    {
        if (!ShellProcessLedger::supported()) {
            self::markTestSkipped('the ledger needs /proc and ext-posix');
        }
        $this->dir = sys_get_temp_dir() . '/shell-ledger-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '/launch-7';
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            proc_terminate($child, 9);
            proc_close($child);
        }
        if (isset($this->dir)) {
            foreach (array_diff(scandir($this->dir) ?: [], ['.', '..']) as $entry) {
                unlink($this->dir . '/' . $entry);
            }
            rmdir($this->dir);
            rmdir(dirname($this->dir));
        }
    }

    public function testTheRecordedShellIsSignalled(): void
    {
        $pid = $this->spawn($this->exitPath());
        $ledger = $this->ledger();
        $ledger->record(self::ID, $pid, $this->exitPath(), null);

        self::assertSame([$pid], $ledger->reap(self::ID));
        self::assertContains($pid, $this->signalled);
    }

    /** The recorded number now belongs to somebody else. */
    public function testAProcessThatOnlyHasTheRecordedPidIsNotSignalled(): void
    {
        $pid = $this->spawn('/elsewhere/launch-8/' . self::ID . '.exit');
        $ledger = $this->ledger();
        $ledger->record(self::ID, $pid, $this->exitPath(), null);

        self::assertSame([], $ledger->reap(self::ID));
        self::assertSame([], $this->signalled);
    }

    /** The environment matches but the process is not the one recorded. */
    public function testAProcessWithAnotherStartTimeIsNotSignalled(): void
    {
        $pid = $this->spawn($this->exitPath());
        $start = (int) ProcessTree::stat($pid)['startTicks'];
        $ledger = $this->ledger();

        foreach ([$start - 1, $start + 1] as $other) {
            file_put_contents($this->dir . '/' . self::ID . '.proc', json_encode(['pid' => $pid, 'start' => $other, 'exit' => $this->exitPath(), 'scope' => null]));
            self::assertSame([], $ledger->reap(self::ID));
        }
        self::assertSame([], $this->signalled);
    }

    /**
     * A daemon started from a background shell inherits the variable and
     * leaves the session. It may be a workflow run that is still working.
     */
    public function testAProcessThatInheritedTheVariableButLeftTheSessionIsNotSignalled(): void
    {
        $shell = $this->spawn($this->exitPath());
        $daemon = $this->spawn($this->exitPath());
        $ledger = $this->ledger();
        $ledger->record(self::ID, $shell, $this->exitPath(), null);

        self::assertSame([$shell], $ledger->reap(self::ID));
        self::assertNotContains($daemon, $this->signalled);
    }

    public function testAScopeCoversItsNestedRunsAndNothingElse(): void
    {
        $pids = [];
        foreach (['sh-00000001' => 'aa', 'sh-00000002' => 'aa/bb', 'sh-00000003' => 'aab', 'sh-00000004' => null] as $id => $scope) {
            $exit = $this->dir . '/' . $id . '.exit';
            $pids[$id] = $this->spawn($exit);
            $this->ledger()->record($id, $pids[$id], $exit, $scope);
        }

        $reaped = $this->ledger()->reapScope('aa');
        sort($reaped);
        $expected = [$pids['sh-00000001'], $pids['sh-00000002']];
        sort($expected);
        self::assertSame($expected, $reaped);
    }

    public function testADirectoryInUseCannotBeClaimed(): void
    {
        $pid = $this->spawn($this->exitPath());
        $user = $this->ledger();
        $user->hold();
        $user->record(self::ID, $pid, $this->exitPath(), null);

        self::assertNull(ShellProcessLedger::claimAbandoned($this->dir));
        self::assertSame([], $user->reapAll(), 'a shared lease is no licence to end the directory\'s shells');

        $user->release();
        $claim = ShellProcessLedger::claimAbandoned($this->dir, $this->recorder());
        self::assertNotNull($claim);
        self::assertSame([$pid], $claim->reapAll());
        $claim->release();
    }

    /** An older version took no lease, so who still uses its directory is unknown. */
    public function testADirectoryWithoutALeaseIsNeverReaped(): void
    {
        $pid = $this->spawn($this->exitPath());
        $this->ledger()->record(self::ID, $pid, $this->exitPath(), null);

        $claim = ShellProcessLedger::claimAbandoned($this->dir, $this->recorder());
        self::assertNotNull($claim);
        self::assertSame([], $claim->reapAll());
        self::assertSame([], $this->signalled);
    }

    private function ledger(): ShellProcessLedger
    {
        return new ShellProcessLedger($this->dir, $this->recorder());
    }

    /** Reports failure, so a kill pass is not repeated for a process that stays. */
    private function recorder(): \Closure
    {
        return function (int $pid): bool {
            $this->signalled[] = $pid;

            return false;
        };
    }

    private function exitPath(): string
    {
        return $this->dir . '/' . self::ID . '.exit';
    }

    /**
     * A sleeping session leader whose environment names $exitPath. The read
     * returns once the final environment is in place, so nothing polls.
     */
    private function spawn(string $exitPath): int
    {
        $child = proc_open(
            ['setsid', 'sh', '-c', 'echo ready; exec sleep 120'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [BackgroundShellRegistry::EXIT_CODE_FILE_ENV => $exitPath, 'PATH' => (string) getenv('PATH')],
        );
        self::assertIsResource($child);
        $this->children[] = $child;
        self::assertSame("ready\n", $ready = fgets($pipes[1]), $ready ?? stream_get_contents($pipes[2]));

        return (int) proc_get_status($child)['pid'];
    }
}
