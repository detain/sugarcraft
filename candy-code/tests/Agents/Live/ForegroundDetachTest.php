<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\ForegroundDetach;

/**
 * Detaching a turn's foreground sub-agents: the entry point the detach key
 * and palette entry call. It asks, through each run's signed mailbox, only
 * the live foreground runs the session's own agent delegated, and says which
 * it asked.
 */
final class ForegroundDetachTest extends TestCase
{
    use \SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;

    private const SESSION = 'sess-detach';

    private const LAUNCH_KEY = 'detach-key-fedcba9876543210';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sc_fg_detach_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        $this->remove($this->root);
    }

    public function testDetachAllAsksOnlyTheLiveForegroundRunsOfTheMainAgent(): void
    {
        $this->card('run_fg_a', startedAt: 1);
        $this->card('run_fg_b', startedAt: 2);
        $this->card('run_nested', parent: 'run_fg_a');
        $this->card('run_bg', background: self::SESSION);
        $this->card('run_done', status: 'complete');
        $this->card('run_gone', pid: $this->deadPid());
        $this->card('run_other_inbox', inboxSession: 'sess-elsewhere');

        $detach = $this->detach();

        $this->assertSame(['run_fg_a', 'run_fg_b'], array_column($detach->detachable(), 'runId'));
        $this->assertSame(['run_fg_a', 'run_fg_b'], $detach->detachAll());

        foreach (['run_fg_a', 'run_fg_b'] as $runId) {
            $controls = $this->inbox()->takeControls($runId);
            $this->assertCount(1, $controls, $runId . ' was asked once');
            $this->assertSame(AgentInbox::BACKGROUND_VERB, $controls[0]->text);
            $this->assertTrue($controls[0]->isFromUser(), 'signed as the user\'s, so the run accepts it');
        }
        foreach (['run_nested', 'run_bg', 'run_done', 'run_gone', 'run_other_inbox'] as $runId) {
            $this->assertSame(0, $this->inbox()->size($runId), $runId . ' was not asked');
        }
    }

    public function testDetachAsksOneRunAndRefusesAnyOther(): void
    {
        $this->card('run_fg');
        $this->card('run_bg', background: self::SESSION);

        $detach = $this->detach();

        $this->assertTrue($detach->detach('run_fg'));
        $this->assertFalse($detach->detach('run_bg'), 'already in the background');
        $this->assertFalse($detach->detach('run_unknown'));
        $this->assertSame(AgentInbox::BACKGROUND_VERB, $this->inbox()->takeControls('run_fg')[0]->text ?? null);
        $this->assertSame(0, $this->inbox()->size('run_bg'));
    }

    public function testWithNoRunsNothingIsAsked(): void
    {
        $this->assertSame([], $this->detach()->detachable());
        $this->assertSame([], $this->detach()->detachAll());
    }

    public function testAnInboxWithNoKeyCannotAskAndSaysSo(): void
    {
        $this->card('run_fg');

        $unsigned = ForegroundDetach::forSession(self::SESSION, AgentInbox::new(new \SugarCraft\Code\Agents\Mailbox($this->root . '/' . self::SESSION)), $this->root);

        $this->assertSame([], $unsigned->detachAll(), 'a user control needs the launch key');
        $this->assertFalse($unsigned->detach('run_fg'));
    }

    private function detach(): ForegroundDetach
    {
        return ForegroundDetach::forSession(self::SESSION, $this->inbox(), $this->root);
    }

    private function inbox(): AgentInbox
    {
        $inbox = AgentInbox::forSession(self::SESSION, self::LAUNCH_KEY, $this->root);
        $this->assertNotNull($inbox);

        return $inbox;
    }

    private function card(
        string $runId,
        string $parent = AgentRunCards::MAIN,
        string $background = '',
        string $status = AgentRunCards::STATUS_RUNNING,
        ?int $pid = null,
        string $inboxSession = self::SESSION,
        int $startedAt = 0,
    ): void {
        $this->assertTrue(AgentRunCards::recordRun(self::SESSION, [
            'runId' => $runId,
            'agent' => 'coder',
            'parent' => $parent,
            'inboxSession' => $inboxSession,
            'background' => $background,
            'status' => $status,
            'startedAt' => $startedAt,
            'pid' => $pid ?? (int) getmypid(),
        ], $this->root));
    }

    /** A pid that names no process: a reaped child's. */
    private function deadPid(): int
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl_fork() unavailable');
        }
        $pid = $this->forkTracked();
        if ($pid === 0) {
            \SugarCraft\Code\Support\ForkedChild::exitNow();
        }
        pcntl_waitpid($pid, $status);

        return $pid;
    }

    private function remove(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }
        unlink($path);
    }
}
