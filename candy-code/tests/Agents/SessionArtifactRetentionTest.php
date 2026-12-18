<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Roadmap P-D1's retention remainder (Appendix P §5.6): a session's
 * sub-agent transcript logs and mailboxes follow it out — swept at launch
 * once the session is gone — instead of outliving it forever.
 */
final class SessionArtifactRetentionTest extends TestCase
{
    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/sc_artifact_retention_' . bin2hex(random_bytes(6));
        mkdir($this->home, 0o700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->home);
    }

    public function testAGoneSessionsLogsAndMailboxesAreSweptAndNothingElse(): void
    {
        $old = time() - 7200;
        $this->file('subagents/gone/run-1.jsonl', $old);
        $this->file('mailboxes/gone/run-1/inbox.jsonl', $old);
        $this->file('subagents/live/run-2.jsonl', $old);
        $this->file('mailboxes/live/run-2/inbox.jsonl', $old);
        // Gone from the store, but written to within the grace window: a
        // session row can trail its first sub-agent's files.
        $this->file('subagents/fresh/run-3.jsonl', time());
        // A link is never followed or removed.
        mkdir($this->home . '/elsewhere', 0o700);
        $this->file('elsewhere/keep.txt', $old);
        HostFs::symlinkOrSkip($this->home . '/elsewhere', $this->home . '/subagents/linked');

        $removed = AgentManager::pruneSessionArtifacts(static fn (string $id): bool => $id === 'live', $this->home);

        $this->assertSame(2, $removed);
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/gone');
        $this->assertDirectoryDoesNotExist($this->home . '/mailboxes/gone');
        $this->assertFileExists($this->home . '/subagents/live/run-2.jsonl');
        $this->assertFileExists($this->home . '/mailboxes/live/run-2/inbox.jsonl');
        $this->assertFileExists($this->home . '/subagents/fresh/run-3.jsonl');
        $this->assertTrue(is_link($this->home . '/subagents/linked'));
        $this->assertFileExists($this->home . '/elsewhere/keep.txt');
    }

    /**
     * A background lane's transcripts sit under its background session id,
     * which the conversation store never holds: they are kept a week past
     * their last write, not swept an hour after it, so a day's lanes are
     * still there to examine the next day. Its mailbox, and a deleted
     * conversation's records, still go at the hour.
     */
    public function testALanesTranscriptsAreKeptAWeekAndThenSwept(): void
    {
        $lane = 'sess_20261217082004_7f365b47';
        $stale = 'sess_20261209082004_0badc0de';
        $dayOld = time() - 86400;
        $this->file('subagents/' . $lane . '/run-1.jsonl', $dayOld);
        $this->file('mailboxes/' . $lane . '/run-1/inbox.jsonl', $dayOld);
        $this->file('subagents/' . $stale . '/run-1.jsonl', time() - AgentManager::LANE_RECORD_RETENTION_SECONDS - 60);
        $this->file('subagents/deleted-conversation/run-2.jsonl', $dayOld);

        putenv('CANDY_CODE_SESSION_RETENTION_DAYS=0');

        try {
            $removed = AgentManager::pruneSessionArtifacts(static fn (string $id): bool => false, $this->home);
        } finally {
            putenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        }

        $this->assertFileExists($this->home . '/subagents/' . $lane . '/run-1.jsonl', 'a day-old lane record survives');
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/' . $stale, 'a lane past the week goes');
        $this->assertDirectoryDoesNotExist($this->home . '/mailboxes/' . $lane);
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/deleted-conversation');
        $this->assertSame(3, $removed);
        $this->assertTrue(BackgroundSupervisor::isSessionId($lane));
        $this->assertFalse(BackgroundSupervisor::isSessionId('4a61571f3f1a9d6d'), 'a conversation id is no lane id');

        $make = new \ReflectionMethod(BackgroundSupervisor::class, 'generateSessionId');
        $this->assertTrue(BackgroundSupervisor::isSessionId($make->invoke(new BackgroundSupervisor())), 'the shape the supervisor makes');
    }

    /**
     * Past the lanes' joint cap the oldest quiet lanes go first, until the
     * rest fit; a lane in the session index or written within the grace is
     * never removed to make room, and conversation records are not counted.
     */
    public function testTheLaneRecordsAreCappedOldestFirstSparingLanesInUse(): void
    {
        $now = time();
        $lane = static fn (int $n): string => sprintf('sess_202612170800%02d_%08x', $n, $n);
        foreach ([1 => 5, 2 => 4, 3 => 3, 4 => 2] as $n => $daysAgo) {
            $this->file('subagents/' . $lane($n) . '/run.jsonl', $now - $daysAgo * 86400);
            file_put_contents($this->home . '/subagents/' . $lane($n) . '/run.jsonl', str_repeat('x', 1000));
            touch($this->home . '/subagents/' . $lane($n) . '/run.jsonl', $now - $daysAgo * 86400);
        }
        $this->file('subagents/' . $lane(5) . '/run.jsonl', $now);
        file_put_contents($this->home . '/subagents/' . $lane(5) . '/run.jsonl', str_repeat('x', 1000));
        $this->file('subagents/conversation/run.jsonl', $now - 5 * 86400);
        file_put_contents($this->home . '/subagents/conversation/run.jsonl', str_repeat('x', 5000));
        touch($this->home . '/subagents/conversation/run.jsonl', $now - 5 * 86400);

        putenv('CANDY_CODE_SESSION_RETENTION_DAYS=0');
        try {
            // Five lanes of 1000 bytes against a 3000-byte cap: the oldest
            // (lane 1) is in use, so lanes 2 and 3 go; lane 4 and the fresh
            // lane 5 stay.
            $removed = AgentManager::pruneSessionArtifacts(
                static fn (string $id): bool => true,
                $this->home,
                now: $now,
                laneCapBytes: 3000,
                lanesInUse: [$lane(1) => true],
            );
        } finally {
            putenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        }

        $this->assertSame(2, $removed);
        $this->assertDirectoryExists($this->home . '/subagents/' . $lane(1), 'a lane in the session index is spared');
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/' . $lane(2));
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/' . $lane(3));
        $this->assertDirectoryExists($this->home . '/subagents/' . $lane(4));
        $this->assertDirectoryExists($this->home . '/subagents/' . $lane(5));
        $this->assertDirectoryExists($this->home . '/subagents/conversation', 'only lanes count against the cap');
    }

    /** The lanes in use by default are the ones the session index names. */
    public function testTheSessionIndexNamesTheLanesInUse(): void
    {
        if (!\function_exists('posix_getuid')) {
            $this->markTestSkipped('the session index needs ext-posix');
        }
        $index = $this->home . '/' . BackgroundSupervisor::IPC_DIR_PREFIX . posix_getuid() . BackgroundSupervisor::INDEX_DIR_SUFFIX;
        mkdir($index, 0o700);
        file_put_contents($index . '/sess_20261217082004_7f365b47.json', '{}');
        file_put_contents($index . '/not-a-lane.json', '{}');

        $this->assertSame(['sess_20261217082004_7f365b47' => true], BackgroundSupervisor::indexedSessionIds($this->home));
        $this->assertSame([], BackgroundSupervisor::indexedSessionIds($this->home . '/nowhere'));
    }

    /** An opted-in retention shorter than the week ages a lane out on its own clock. */
    public function testAShorterRetentionWindowAlsoBoundsALanesRecords(): void
    {
        $this->file('subagents/sess_20261217082004_7f365b47/run-1.jsonl', time() - 2 * 86400 - 60);

        putenv('CANDY_CODE_SESSION_RETENTION_DAYS=2');

        try {
            $removed = AgentManager::pruneSessionArtifacts(static fn (string $id): bool => false, $this->home);
        } finally {
            putenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        }

        $this->assertSame(1, $removed);
    }

    /**
     * A plan run's stage-agent transcripts are named for the run, which is
     * never a stored session: the gone-session sweep leaves them for the
     * run's record prune to take, so a failed run can be examined later.
     */
    public function testAPlanRunsTranscriptsOutliveTheGoneSessionSweep(): void
    {
        $old = time() - 7200;
        $this->file('subagents/plan-0000000a-1/a-1.jsonl', $old);
        $this->file('subagents/gone/run-1.jsonl', $old);

        $removed = AgentManager::pruneSessionArtifacts(static fn (): bool => false, $this->home);

        $this->assertSame(1, $removed);
        $this->assertFileExists($this->home . '/subagents/plan-0000000a-1/a-1.jsonl');
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/gone');
    }

    public function testNoDirectoriesNoWork(): void
    {
        $this->assertSame(0, AgentManager::pruneSessionArtifacts(static fn (): bool => false, $this->home . '/nothing-here'));
    }

    public function testTheLaunchSweepsWhereTheWritersWrite(): void
    {
        $logs = SubAgentTranscriptLog::defaultRoot();
        $mail = AgentInbox::defaultRoot();
        $this->assertNotNull($logs, 'fixture: the test bootstrap pins the log root');
        $this->assertNotNull($mail);
        $gone = 'gone' . bin2hex(random_bytes(8));
        foreach ([$logs . '/' . $gone . '/run.jsonl', $mail . '/' . $gone . '/run/inbox.jsonl'] as $path) {
            @mkdir(\dirname($path), 0o700, true);
            file_put_contents($path, "{}\n");
            touch($path, time() - 7200);
            touch(\dirname($path), time() - 7200);
        }
        touch($mail . '/' . $gone, time() - 7200);

        $store = new EnhancedSessionStore($this->home . '/s.db');
        $app = App::new($this->createMock(ProviderInterface::class), 'm')->withChat(new Chat(sessionStore: $store));
        $batch = ($app->init())();
        $this->assertInstanceOf(BatchMsg::class, $batch);
        foreach ($batch->cmds as $cmd) {
            if ((new \ReflectionFunction($cmd))->getClosureScopeClass()?->getName() === App::class) {
                $cmd();
            }
        }

        $this->assertDirectoryDoesNotExist($logs . '/' . $gone);
        $this->assertDirectoryDoesNotExist($mail . '/' . $gone);
    }

    /**
     * Undelivered background results are residue by definition once their
     * session is gone — the inbox unlinks a row only as the session drains
     * it — so the same sweep takes them: a gone session's aged tree goes, a
     * live one's stays, and anything younger than the grace survives both.
     */
    public function testUndeliveredBackgroundResultRowsFollowTheirSessionOut(): void
    {
        $old = time() - 7200;
        $this->file('background-results/gone/res-1.json', $old);
        $this->file('background-results/live/res-2.json', $old);
        $this->file('background-results/gone-fresh/res-3.json', time());

        $removed = AgentManager::pruneSessionArtifacts(
            static fn (string $id): bool => $id === 'live',
            $this->home,
        );

        $this->assertSame(1, $removed, 'only the aged result tree of the gone session goes');
        $this->assertDirectoryDoesNotExist($this->home . '/background-results/gone');
        $this->assertFileExists($this->home . '/background-results/live/res-2.json');
        $this->assertFileExists($this->home . '/background-results/gone-fresh/res-3.json');
    }

    /**
     * rv-devops-4: with retention opted in, aged artifacts go even when their
     * session still exists — sub-agent dirs by the same newest-mtime basis,
     * media session dirs by their directory mtime (the last publish bumps it),
     * share exports file by file. Fresh work, stray files and links survive.
     */
    public function testRetentionDaysSweepsAgedArtifactsOfLiveSessionsToo(): void
    {
        $old = time() - 8 * 86400 - 3600;
        $this->file('subagents/live2/old-run.jsonl', $old);
        $this->file('media/oldsess/art.png', $old);
        $this->file('media/freshsess/art.png', time());
        $this->file('exports/old.md', $old);
        $this->file('exports/fresh.md', time());
        // Neither sweeper follows a link, in either root.
        HostFs::symlinkOrSkip($this->home . '/media/freshsess', $this->home . '/media/linked');
        $this->file('elsewhere/keep.txt', $old);
        HostFs::symlinkOrSkip($this->home . '/elsewhere', $this->home . '/subagents/linked');

        putenv('CANDY_CODE_SESSION_RETENTION_DAYS=7');

        try {
            // Every session exists: only the age leg can fire.
            $removed = AgentManager::pruneSessionArtifacts(static fn (string $id): bool => true, $this->home);
        } finally {
            putenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        }

        $this->assertSame(3, $removed, 'aged subagent dir + aged media dir + aged export file');
        $this->assertDirectoryDoesNotExist($this->home . '/subagents/live2');
        $this->assertDirectoryDoesNotExist($this->home . '/media/oldsess');
        $this->assertFileDoesNotExist($this->home . '/exports/old.md');
        $this->assertFileExists($this->home . '/media/freshsess/art.png');
        $this->assertFileExists($this->home . '/exports/fresh.md');
        $this->assertFileExists($this->home . '/elsewhere/keep.txt');
        $this->assertTrue(is_link($this->home . '/media/linked'));
        $this->assertTrue(is_link($this->home . '/subagents/linked'));
    }

    /**
     * Retention off (the default) keeps every byte the sweep could reach: the
     * gone-session legs stay, the aged-live legs never fire.
     */
    public function testRetentionOffLeavesAgedArtifactsOfLiveSessionsAlone(): void
    {
        $old = time() - 8 * 86400 - 3600;
        $this->file('subagents/live2/old-run.jsonl', $old);
        $this->file('media/oldsess/art.png', $old);
        $this->file('exports/old.md', $old);

        putenv('CANDY_CODE_SESSION_RETENTION_DAYS=0');

        try {
            $removed = AgentManager::pruneSessionArtifacts(static fn (string $id): bool => true, $this->home);
        } finally {
            putenv('CANDY_CODE_SESSION_RETENTION_DAYS');
        }

        $this->assertSame(0, $removed);
        $this->assertFileExists($this->home . '/subagents/live2/old-run.jsonl');
        $this->assertFileExists($this->home . '/media/oldsess/art.png');
        $this->assertFileExists($this->home . '/exports/old.md');
    }

    private function file(string $relative, int $mtime): void
    {
        $path = $this->home . '/' . $relative;
        @mkdir(\dirname($path), 0o700, true);
        file_put_contents($path, "{}\n");
        touch($path, $mtime);
        for ($dir = \dirname($path); $dir !== $this->home && str_starts_with($dir, $this->home); $dir = \dirname($dir)) {
            touch($dir, $mtime);
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
