<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * The one owner of "is this ended agent still listed?": every check is a
 * threshold read on the registry's injected clock, so each pin moves that
 * clock by hand and asks between explicit advances — no wall clock, no
 * timers. The setting legs run under a HOME sandbox, where an empty config
 * answers the schema default.
 */
final class AgentLingerTest extends TestCase
{
    use HomeSandboxTrait;

    private string $home = '';

    private float $now = 100.0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->home = sys_get_temp_dir() . '/crush-agent-linger-' . bin2hex(random_bytes(6));
        mkdir($this->home . '/.candy-code', 0o700, true);
        $this->useHomeSandbox($this->home);
        SessionSettings::reset();
        UiSettings::forget();
    }

    protected function tearDown(): void
    {
        SessionSettings::reset();
        UiSettings::forget();
        Bootstrap::useConfigPath(null);
        $this->restoreHomeSandbox();
        self::removeLingerTree($this->home);

        parent::tearDown();
    }

    public function testTheSettingDefaultsToTenAndClampsToItsRange(): void
    {
        self::assertSame(10, AgentLinger::DEFAULT_SECONDS);
        self::assertSame(AgentLinger::DEFAULT_SECONDS, AgentLinger::seconds(), 'an empty config is the default');

        $this->writeLingerConfig([AgentLinger::SETTING_KEY => 25]);
        self::assertSame(25, AgentLinger::seconds());

        $this->writeLingerConfig([AgentLinger::SETTING_KEY => 0]);
        self::assertSame(0, AgentLinger::seconds(), '0 is a real preference: no floor');

        $this->writeLingerConfig([AgentLinger::SETTING_KEY => 99999]);
        self::assertSame(AgentLinger::DEFAULT_SECONDS, AgentLinger::seconds(), 'out of range costs the key, not the read');

        self::assertSame(0, AgentLinger::clamp(-3));
        self::assertSame(AgentLinger::MAX_SECONDS, AgentLinger::clamp(AgentLinger::MAX_SECONDS + 1));
        self::assertSame(42, AgentLinger::clamp(42));
    }

    public function testAFinishedRunIsListedForTheLingerThenLeaves(): void
    {
        $live = $this->registry();
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'run', 1));
        self::assertTrue(AgentLinger::runListed($live, $live->get('run'), 10), 'a running run is always listed');

        $this->now += 3600.0;
        $live->advance();
        self::assertTrue(AgentLinger::runListed($live, $live->get('run'), 10), 'however long it runs');

        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'run', 2));
        $this->now += 10.0;
        $live->advance();
        self::assertTrue(AgentLinger::runListed($live, $live->get('run'), 10), 'at exactly the linger it still shows');

        $this->now += 0.001;
        $live->advance();
        self::assertFalse(AgentLinger::runListed($live, $live->get('run'), 10), 'just past it, it leaves');
    }

    public function testALingerOfZeroDropsARunTheMomentItEnds(): void
    {
        $live = $this->registry();
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'run', 1));
        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'run', 2));

        self::assertFalse(AgentLinger::runListed($live, $live->get('run'), 0), 'no clock move needed');
        self::assertFalse(AgentLinger::endedRunListed($live, null, 10), 'a run the registry never heard of leaves at once');
    }

    /**
     * Every way a session can end — Failed and TimedOut above all, which
     * used to read differently — is stamped the first time it is seen over,
     * listed for the linger, then dropped.
     *
     * @dataProvider endings
     */
    public function testAnEndedSessionIsListedForTheLingerWhateverItsEnding(BackgroundSessionStatus $ending): void
    {
        $live = $this->registry();
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($session = self::session('sess_1', BackgroundSessionStatus::Running));
        $linger = AgentLinger::of($live);
        $linger->stampSettled($live, $supervisor);
        self::assertSame(['sess_1'], self::sessionIds($linger->listedSessions($live, $supervisor, 10)));

        $this->now += 500.0;
        $supervisor->addSession($session->withStatus($ending));
        $linger->stampSettled($live, $supervisor);
        self::assertSame(600.0, $live->now(), 'the stamp read a fresh clock, not the one stored before the idle gap');
        self::assertSame(['sess_1'], self::sessionIds($linger->listedSessions($live, $supervisor, 10)), 'ended, it still shows how');
        self::assertSame(10.0, AgentLinger::nextExpiry($live), 'and the idle tick waits for the moment it leaves');

        $this->now += 10.5;
        $live->advance();
        self::assertSame([], $linger->listedSessions($live, $supervisor, 10), 'past the linger it is gone, timed out or not');
        self::assertNull(AgentLinger::nextExpiry($live));
    }

    /** @return array<string, array{0: BackgroundSessionStatus}> */
    public static function endings(): array
    {
        return [
            'completed' => [BackgroundSessionStatus::Completed],
            'failed' => [BackgroundSessionStatus::Failed],
            'stopped' => [BackgroundSessionStatus::Stopped],
            'timed out' => [BackgroundSessionStatus::TimedOut],
        ];
    }

    public function testASessionAlreadyOverWhenFirstSeenIsNotListed(): void
    {
        $live = $this->registry();
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession(self::session('sess_old', BackgroundSessionStatus::TimedOut));
        $linger = AgentLinger::of($live);
        $linger->stampSettled($live, $supervisor);

        self::assertSame([], $linger->listedSessions($live, $supervisor, 10));
        self::assertFalse($linger->sessionListed($live, $supervisor->session('sess_old'), 10));
    }

    public function testListedSessionsKeepSpawnOrderWhileOneLingers(): void
    {
        $live = $this->registry();
        $supervisor = new BackgroundSupervisor();
        foreach (['sess_a', 'sess_b', 'sess_c'] as $id) {
            $supervisor->addSession(self::session($id, BackgroundSessionStatus::Running));
        }
        $linger = AgentLinger::of($live);
        $linger->stampSettled($live, $supervisor);
        $supervisor->addSession($supervisor->session('sess_b')->withStatus(BackgroundSessionStatus::Completed));
        $linger->stampSettled($live, $supervisor);
        $supervisor->addSession(self::session('sess_d', BackgroundSessionStatus::Running));

        self::assertSame(['sess_a', 'sess_b', 'sess_c', 'sess_d'], self::sessionIds($linger->listedSessions($live, $supervisor, 10)), 'the ended one keeps its slot; one spawned since the poll goes last');
    }

    public function testTheSupervisorsCapNeverTakesASessionStillLingering(): void
    {
        $live = $this->registry();
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession(self::session('sess_linger', BackgroundSessionStatus::Running));
        $linger = AgentLinger::of($live);
        $linger->stampSettled($live, $supervisor);
        $supervisor->addSession($supervisor->session('sess_linger')->withStatus(BackgroundSessionStatus::Completed));
        $linger->stampSettled($live, $supervisor);
        $supervisor->markAnnounced('sess_linger');
        $supervisor->tick(1000);

        // More hand-overs than the cap, all newer, inside one linger window.
        for ($i = 0; $i < BackgroundSupervisor::SETTLED_KEPT_MAX + 2; $i++) {
            $supervisor->addSession(self::session("sess_{$i}", BackgroundSessionStatus::Completed));
            $supervisor->markAnnounced("sess_{$i}");
            $supervisor->tick(1001 + $i);
        }
        self::assertNotNull($supervisor->session('sess_linger'), 'the oldest hand-over is still listed, so the cap passes it over');
        self::assertSame(['sess_linger'], self::sessionIds($linger->listedSessions($live, $supervisor, 10)));
        self::assertNull($supervisor->session('sess_0'), 'fixture: the cap does take the oldest rows nobody lists');

        // Past the linger the ledger lets it go, and the cap takes it.
        $this->now += 10.5;
        $live->advance();
        $linger->stampSettled($live, $supervisor);
        $supervisor->tick(1100);
        self::assertNull($supervisor->session('sess_linger'));
    }

    public function testTheNextExpiryIsThatOfTheFirstListedRunToLeave(): void
    {
        $live = $this->registry();
        self::assertNull(AgentLinger::nextExpiry($live), 'nothing at all');

        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'run', 1));
        self::assertNull(AgentLinger::nextExpiry($live), 'a running run has no linger to wait out');

        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'run', 2));
        self::assertSame(10.0, AgentLinger::nextExpiry($live));

        // Two waiting: the tick is for the one that leaves first.
        $this->now += 4.0;
        $live->advance();
        $live->apply(self::beat(SubAgentActivity::OP_STARTED, 'later', 1));
        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'later', 2));
        self::assertSame(6.0, AgentLinger::nextExpiry($live));

        $this->now += AgentLinger::DEFAULT_SECONDS + 0.5;
        $live->advance();
        self::assertNull(AgentLinger::nextExpiry($live), 'the tick after the last one leaves drops it');
    }

    public function testKeptDismissalsAreOnlyThoseOfRunsStillListed(): void
    {
        $live = $this->registry();
        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'old', 1));
        $this->now += 60.0;
        $live->advance();
        $live->apply(self::beat(SubAgentActivity::OP_FINISHED, 'new', 1));

        self::assertSame(['new' => true], AgentLinger::keepDismissed(['old' => true, 'new' => true, 'gone' => true], $live));
        self::assertSame([], AgentLinger::keepDismissed(['new' => true]), 'no registry, nothing to keep');
    }

    public function testATileStaysForTheLingerOfItsEndedRun(): void
    {
        $live = $this->registry();
        $manager = new AgentManager($this->createMock(ProviderInterface::class), new SkillRegistry());
        $manager->register(RosterAgent::named('coder'));
        foreach ([self::beat(SubAgentActivity::OP_STARTED, 'run', 1, 'working'), self::beat(SubAgentActivity::OP_STARTED, 'quiet', 1)] as $beat) {
            $live->apply($manager->projectRemoteSubAgent($beat));
        }
        $tileIds = static fn (): array => array_map(static fn (SubAgent $run): string => $run->id, AgentLinger::tileRuns($manager, $live, 10));
        self::assertSame(['run'], $tileIds(), 'a silent run opens no tile');

        $live->apply($manager->projectRemoteSubAgent(self::beat(SubAgentActivity::OP_FINISHED, 'run', 2, 'report')));
        self::assertSame(['run'], $tileIds(), 'the ended run keeps its tile, showing how it ended');

        $this->now += 10.5;
        $live->advance();
        self::assertSame([], $tileIds());
        self::assertSame([], AgentLinger::tileRuns(null, $live), 'no manager, no tiles');
    }

    private function registry(): AgentLiveRegistry
    {
        return AgentLiveRegistry::new(fn (): float => $this->now);
    }

    private static function beat(string $op, string $id, int $seq, string $tail = ''): SubAgentActivity
    {
        return new SubAgentActivity($op, $id, 'coder', 'a task', $seq, $tail, parentCallId: 'call_' . $id, outcome: $op === SubAgentActivity::OP_FINISHED ? SubAgentActivity::OUTCOME_COMPLETE : '');
    }

    private static function session(string $id, BackgroundSessionStatus $status): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: 'job ' . $id,
            agent: RosterAgent::named('bg'),
            task: 'a task',
            workingDirectory: '/tmp',
            status: $status,
        );
    }

    /**
     * @param list<BackgroundSession> $sessions
     *
     * @return list<string>
     */
    private static function sessionIds(array $sessions): array
    {
        return array_map(static fn (BackgroundSession $s): string => $s->id, $sessions);
    }

    /** @param array<string, mixed> $values */
    private function writeLingerConfig(array $values): void
    {
        file_put_contents($this->home . '/.candy-code/config.json', json_encode($values, JSON_THROW_ON_ERROR));
        UiSettings::forget();
    }

    private static function removeLingerTree(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);

            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeLingerTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }
}
