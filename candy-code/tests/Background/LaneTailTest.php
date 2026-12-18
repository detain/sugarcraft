<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Background;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\LaneTail;
use SugarCraft\Code\Background\SettledRecord;

/**
 * A background run that timed out or was stopped has no answer. Its
 * announcement quotes what the run's own transcript says it was doing, the
 * usage it reported while it worked, who stopped it, and whether it can be
 * resumed, instead of a bare `Output: (none)`. Every announcement closes with
 * how many of the conversation's background agents still run.
 */
final class LaneTailTest extends TestCase
{
    private string $logRoot;

    private string $id;

    /** @var list<string> */
    private array $buffers = [];

    /** @var list<string> transcript directories a test made beside its own */
    private array $extraDirs = [];

    protected function setUp(): void
    {
        $root = SubAgentTranscriptLog::defaultRoot();
        self::assertNotNull($root, 'the test bootstrap pins a transcript root');
        $this->logRoot = $root;
        $this->id = 'sess_lanetail_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ([$this->id, ...$this->extraDirs] as $dir) {
            foreach (glob($this->logRoot . '/' . $dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->logRoot . '/' . $dir);
        }
        foreach ($this->buffers as $buffer) {
            @unlink($buffer);
        }
    }

    public function testTheTailNamesTheLastMessageTheLastToolCallsTheRecordAndThatTheRunCannotResume(): void
    {
        $log = $this->transcript();
        $log->user('port the parser');
        $log->assistant('an early thought');
        foreach (['a.php', 'b.php', 'c.php', 'd.php'] as $n => $file) {
            $log->toolCall('c' . $n, 'Read', ['file_path' => 'src/' . $file]);
            $log->toolResult('c' . $n, 'Read', true, 'contents');
        }
        $log->assistant('Half of the parser is ported; the lexer is next.');

        $tail = LaneTail::of($this->session());

        self::assertNotNull($tail);
        self::assertStringContainsString("Its last tool calls, oldest first:\n- Read src/b.php\n- Read src/c.php\n- Read src/d.php", $tail);
        self::assertStringNotContainsString('src/a.php', $tail, 'only the last three calls');
        self::assertStringContainsString("Its last message (the last 12288 characters at most):\nHalf of the parser is ported; the lexer is next.", $tail);
        self::assertStringContainsString('Its transcript: ' . $log->path(), $tail);
        self::assertStringContainsString('Resumable: no.', $tail);
    }

    /** A `/fork` session's runs log under the fork's id, and the fork is the conversation that resumes. */
    public function testAForkSessionsTailIsReadUnderTheForkAndNamesItsResume(): void
    {
        $fork = 'sess_fork_' . bin2hex(random_bytes(4));
        $this->extraDirs[] = $fork;
        @mkdir($this->logRoot . '/' . $fork, 0o700, true);
        SubAgentTranscriptLog::forRun($fork, 'run_1', $this->logRoot)->assistant('Forked and halfway through.');

        $tail = LaneTail::of($this->session(null, ['session:' . $fork]));

        self::assertNotNull($tail, 'found under the fork id, not the background session id');
        self::assertStringContainsString('Forked and halfway through.', $tail);
        self::assertStringContainsString('`candy-code --resume ' . $fork . '`', $tail);
        self::assertStringNotContainsString('Resumable: no', $tail);
    }

    public function testARunWithNoTranscriptHasNoTail(): void
    {
        self::assertNull(LaneTail::of($this->session()));
    }

    public function testATimedOutRunIsAnnouncedWithItsTailAndTheUsageItReportedWhileWorking(): void
    {
        $this->transcript()->assistant('Still working on the lexer.');
        // What a killed run really leaves: the provisional usage record the
        // daemon writes as each step is billed (pinned by
        // BackgroundAgentRunnerTest), then the timeout, and no closing record.
        $supervisor = $this->reaped("[session:task:start]\n[session:usage] tokens=48211 cost=0.120000\n[session:task:timeout]\n");

        $settled = $supervisor->session($this->id);
        self::assertNotNull($settled);
        self::assertSame(BackgroundSessionStatus::TimedOut, $settled->status);
        $text = $settled->announcement();
        self::assertStringContainsString(BackgroundSession::OUTPUT_CUT_OFF . "\n", $text);
        self::assertStringNotContainsString(BackgroundSession::OUTPUT_NONE . "\n", $text);
        self::assertStringContainsString('Still working on the lexer.', $text);
        self::assertStringContainsString('48.2K', $text, 'the provisional usage reaches the stats line');
    }

    public function testAStopSaysWhoStoppedIt(): void
    {
        $signalled = $this->reaped("[session:task:start]\n[session:task:stopped] via=SIGTERM\n");
        self::assertStringContainsString('stopped by SIGTERM: a host shutdown', (string) $signalled->session($this->id)?->error);

        $this->id .= 'b';
        $asked = $this->reaped("[session:task:start]\n[session:task:stopped]\n");
        self::assertStringContainsString('stopped on request from another candy-code process', (string) $asked->session($this->id)?->error);
    }

    /**
     * A stop this process asked for that gave up, then landed: the daemon's
     * bare `stopped` record cannot say who sent it, and the settle, whether a
     * second stop or the next tick finds the daemon gone, names this process.
     */
    public function testAStopThisProcessAskedForIsNamedAsThisProcessWhenItLandsLater(): void
    {
        foreach (['second stop', 'tick'] as $path) {
            $this->id .= 'c';
            $supervisor = new BackgroundSupervisor();
            $supervisor->addSession($this->session()->withStatus(BackgroundSessionStatus::Running));
            $bufferPath = (string) tempnam(sys_get_temp_dir(), 'lanetail_');
            $this->buffers[] = $bufferPath;
            file_put_contents($bufferPath, "[session:task:start]\n");
            $prop = new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc');
            $ipc = $prop->getValue($supervisor);
            // A live pid with no start-time fingerprint: the stop has no socket
            // to speak on and no proven identity to signal, so it gives up.
            $ipc[$this->id] = ['socketPath' => $bufferPath . '.sock', 'bufferPath' => $bufferPath, 'pid' => (int) getmypid(), 'startTime' => null];
            $prop->setValue($supervisor, $ipc);
            self::assertSame(BackgroundStopOutcome::CouldNotStop, $supervisor->stopSession($this->id), $path);

            // The stop lands after all: the daemon wrote its bare record and exited.
            file_put_contents($bufferPath, "[session:task:stopped]\n", FILE_APPEND);
            $ipc[$this->id]['pid'] = 2_147_483_000;
            $prop->setValue($supervisor, $ipc);
            if ($path === 'tick') {
                $supervisor->tick();
            } else {
                self::assertSame(BackgroundStopOutcome::AlreadyFinished, $supervisor->stopSession($this->id), $path);
            }

            $settled = $supervisor->session($this->id);
            self::assertSame(BackgroundSessionStatus::Stopped, $settled?->status, $path);
            self::assertStringContainsString('stopped on request in this candy-code process', (string) $settled->error, $path);
        }
    }

    public function testTheAnnouncementClosesWithTheConversationsRunningCount(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session('mine-1', ['parent:conv-a'])->withStatus(BackgroundSessionStatus::Running));
        $supervisor->addSession($this->session('mine-2', ['parent:conv-a'])->withStatus(BackgroundSessionStatus::Running));
        $supervisor->addSession($this->session('theirs', ['parent:conv-b'])->withStatus(BackgroundSessionStatus::Running));
        $supervisor->addSession($this->session('done', ['parent:conv-a'])->withStatus(BackgroundSessionStatus::Completed));

        self::assertSame(2, $supervisor->runningCountFor('conv-a'));
        self::assertSame(3, $supervisor->runningCountFor(null));

        $done = $supervisor->session('done');
        self::assertNotNull($done);
        self::assertStringEndsWith("\nBackground agents still running for this conversation: 2.", $done->announcement(stillRunning: 2));
        self::assertStringNotContainsString('still running for this conversation', $done->announcement());
    }

    public function testTheTailSurvivesTheSettledRecord(): void
    {
        $session = $this->session()->withStatus(BackgroundSessionStatus::TimedOut)->withLaneTail("Its last message:\nhalfway");

        $restored = SettledRecord::restore($this->session(), SettledRecord::of($session));

        self::assertSame("Its last message:\nhalfway", $restored?->laneTail);
    }

    // ── harness ─────────────────────────────────────────────────────────

    private function transcript(): SubAgentTranscriptLog
    {
        @mkdir($this->logRoot . '/' . $this->id, 0o700, true);

        return SubAgentTranscriptLog::forRun($this->id, 'run_1', $this->logRoot);
    }

    /**
     * @param list<string> $tags
     */
    private function session(?string $id = null, array $tags = []): BackgroundSession
    {
        return new BackgroundSession(
            id: $id ?? $this->id,
            name: 'lane (@coder)',
            agent: new Agent(name: 'coder', description: 'd', prompt: '', model: 'm', provider: 'test', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'port the parser',
            workingDirectory: '',
            tags: $tags,
        );
    }

    /** A supervisor that reaped this test's session from a daemon gone with $buffer. */
    private function reaped(string $buffer): BackgroundSupervisor
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->session()->withStatus(BackgroundSessionStatus::Running));
        $bufferPath = (string) tempnam(sys_get_temp_dir(), 'lanetail_');
        $this->buffers[] = $bufferPath;
        file_put_contents($bufferPath, $buffer);

        $prop = new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc');
        $ipc = $prop->getValue($supervisor);
        // Above any pid_max, so no process can hold it: the daemon is gone.
        $ipc[$this->id] = ['socketPath' => $bufferPath . '.sock', 'bufferPath' => $bufferPath, 'pid' => 2_147_483_000, 'startTime' => null];
        $prop->setValue($supervisor, $ipc);

        $supervisor->tick();

        return $supervisor;
    }
}
