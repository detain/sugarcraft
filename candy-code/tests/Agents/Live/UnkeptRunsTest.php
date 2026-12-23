<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\UnkeptRuns;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Events\SubAgentActivity;

/** The logs of an incognito session's runs go when the runs are over, and nobody else's do. */
#[CoversClass(UnkeptRuns::class)]
final class UnkeptRunsTest extends TestCase
{
    private const LANE = 'sess_20261223010101_cafe0001';

    private string $root;
    private ?string $pinned = null;
    private float $now = 100.0;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/cc_unkept_' . bin2hex(random_bytes(4)) . '/subagents';
        mkdir($this->root, 0o700, true);
        $this->pinned = SubAgentTranscriptLog::defaultRoot();
        SubAgentTranscriptLog::pinDefaultRoot($this->root);
    }

    protected function tearDown(): void
    {
        SubAgentTranscriptLog::pinDefaultRoot($this->pinned);
        foreach (glob($this->root . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->root . '/*') ?: [] as $directory) {
            rmdir($directory);
        }
        rmdir($this->root);
        $cards = \dirname($this->root) . '/' . \SugarCraft\Code\Agents\Live\AgentInbox::DIR_NAME;
        foreach (glob($cards . '/*/*/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }
        foreach ([...glob($cards . '/*/*') ?: [], ...glob($cards . '/*') ?: [], ...is_dir($cards) ? [$cards] : []] as $directory) {
            rmdir($directory);
        }
        rmdir(\dirname($this->root));
    }

    public function testTheLogOfARunThatIsOverIsRemovedAndItsDirectoryWithTheLastOne(): void
    {
        $runs = $this->runs('incog');
        $one = $this->log('incog', 'run_1');
        $two = $this->log('incog', 'run_2');
        $kept = $this->log('stored', 'run_3');

        $runs->hear(self::beat(SubAgentActivity::OP_PROGRESS, 'incog', $one));
        self::assertFalse($runs->waiting());
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $one));
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'stored', $kept));
        self::assertFileExists($one->path(), 'the view may still read it');
        $runs->drop();

        self::assertFileDoesNotExist($one->path());
        self::assertFileExists($two->path(), 'this one still works');
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $two, SubAgentActivity::OUTCOME_CANCELLED));
        $runs->drop();
        self::assertDirectoryDoesNotExist(\dirname($two->path()));
        self::assertFileExists($kept->path(), 'a session that is stored keeps its runs');
        self::assertFalse($runs->waiting());
    }

    /** A client over the wire reads the end of a run after it was told of it. */
    public function testTheLogIsLeftForAsLongAsTheCallerSays(): void
    {
        $runs = $this->runs('incog');
        $log = $this->log('incog', 'run_1');
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $log));

        $this->now += UnkeptRuns::VIEW_SECONDS - 1;
        $runs->drop(UnkeptRuns::VIEW_SECONDS);
        self::assertFileExists($log->path());
        $this->now += 1;
        $runs->drop(UnkeptRuns::VIEW_SECONDS);
        self::assertFileDoesNotExist($log->path());
    }

    public function testARunThatGoesOnKeepsItsLog(): void
    {
        $runs = $this->runs('incog');
        $moved = $this->log('incog', 'run_1');
        $resumed = $this->log('incog', 'run_2');

        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $moved, SubAgentActivity::OUTCOME_BACKGROUNDED));
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $resumed, SubAgentActivity::OUTCOME_CANCELLED));
        $runs->hear(self::beat(SubAgentActivity::OP_STARTED, 'incog', $resumed));
        $runs->drop();

        self::assertFileExists($moved->path());
        self::assertFileExists($resumed->path());
    }

    /** The rest of what a cancelled turn's runs had to say is dropped with the turn. */
    public function testTheRunsOfACancelledTurnAreOver(): void
    {
        $runs = $this->runs('incog');
        $going = $this->log('incog', 'run_1');
        $stored = $this->log('stored', 'run_2');
        $registry = AgentLiveRegistry::new();
        $registry->apply(self::beat(SubAgentActivity::OP_STARTED, 'incog', $going));
        $registry->apply(self::beat(SubAgentActivity::OP_STARTED, 'stored', $stored));
        $runs->turnCancelled($registry);
        $runs->drop();

        self::assertFileDoesNotExist($going->path());
        self::assertFileExists($stored->path());
    }

    /** They belong to the record of the workflow, which its resume needs. */
    public function testTheLogsOfAWorkflowsAgentsAreLeft(): void
    {
        $runs = $this->runs('ship-00000001');
        $log = $this->log('ship-00000001', 'step_1');
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'ship-00000001', $log));
        $runs->drop();

        self::assertFileExists($log->path());
    }

    /** After an Esc the log is gone while the run is still being stopped. */
    public function testARunThatStillWritesDoesNotBringItsLogBack(): void
    {
        $runs = $this->runs('incog');
        $log = $this->log('incog', 'run_1');
        $runs->ended('incog', $log->path());
        $runs->drop();

        self::assertFalse($log->assistant('one more word'));
        self::assertFalse(SubAgentTranscriptLog::written($log->path())->status('inbox', 'a note', null));
        self::assertDirectoryDoesNotExist(\dirname($log->path()));
        self::assertTrue(SubAgentTranscriptLog::at($log->path())->user('go on'), 'a resume begins it anew');
    }

    /** One that was over before the first look at it is no exception. */
    public function testTheLogsOfABackgroundRunGoWhenItIsOver(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $own = $this->log(self::LANE, 'main');
        $nested = $this->log(self::LANE, 'run_9');
        $other = $this->log('sess_20261223010101_cafe0002', 'main');
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Running));
        $supervisor->addSession($this->lane('sess_20261223010101_cafe0002', 'stored', BackgroundSessionStatus::Completed));
        $runs->lookAtLanes($supervisor);
        self::assertFalse($runs->waiting());

        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Stopped));
        $runs->lookAtLanes($supervisor);
        $runs->drop();
        $runs->lookAtLanes($supervisor);

        self::assertFalse($runs->waiting(), 'each is seen to once');
        self::assertDirectoryDoesNotExist(\dirname($own->path()));
        self::assertFileDoesNotExist($nested->path(), 'nor is one of its own agents\' left');
        self::assertFileExists($other->path());
    }

    /** A run moved to the background goes on with the log it began under its session. */
    public function testTheLogABackgroundRunWentOnWithGoesWithIt(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $log = $this->log('incog', 'run_1');
        $runs->laneWrites(self::LANE, $log->path());
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Completed));
        $runs->lookAtLanes($supervisor);
        $runs->drop();

        self::assertFileDoesNotExist($log->path());
    }

    /** Who goes on with a run does not make its log theirs. */
    public function testTheLogOfASessionThatIsKeptStaysWhoeverResumesItsRun(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $foreground = $this->log('stored', 'run_1');
        $background = $this->log('sess_20261223010101_cafe0002', 'run_2');
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $foreground));
        $runs->laneWrites(self::LANE, $background->path());
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Completed));
        $runs->lookAtLanes($supervisor);
        $runs->drop();
        $runs->closeAll();

        self::assertFileExists($foreground->path());
        self::assertFileExists($background->path());
    }

    /** One resumes in the foreground what it had run in the background. */
    public function testTheLogOfAnEarlierBackgroundRunGoesWithTheOneThatWentOnWithIt(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $log = $this->log(self::LANE, 'run_1');
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Completed));
        $runs->lookAtLanes($supervisor);
        $runs->hear(self::beat(SubAgentActivity::OP_STARTED, 'incog', $log));
        $runs->drop();
        self::assertFileExists($log->path());

        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $log));
        $runs->drop();
        self::assertFileDoesNotExist($log->path());
    }

    /** One that Ctrl+B moved to the background and that was over before the first look: only its card says which log it wrote. */
    public function testTheLogOfAMovedRunThatNobodySawWorkingGoesToo(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $log = $this->log('incog', 'run_1');
        $other = $this->log('incog', 'run_2');
        foreach ([['run_3', self::LANE, $log], ['run_4', 'sess_20261223010101_cafe0003', $other]] as [$run, $lane, $its]) {
            self::assertTrue(\SugarCraft\Code\Agents\Live\AgentRunCards::recordRun('incog', ['runId' => $run, 'agent' => 'coder', 'parent' => 'main', 'inboxSession' => $lane, 'background' => $lane, 'status' => 'complete', 'log' => $its->path()]));
        }
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Completed));
        $runs->lookAtLanes($supervisor);
        $runs->drop();

        self::assertFileDoesNotExist($log->path());
        self::assertFileExists($other->path());
    }

    public function testACopyBeginsWithWhatTheOtherHasAndIsItsOwn(): void
    {
        $kept = $this->log('stored', 'run_1');
        $before = (string) file_get_contents($kept->path());
        $copy = SubAgentTranscriptLog::forRun('incog', 'run_2');
        $copy->copyOf($kept->path());
        self::assertTrue($copy->assistant('more'));

        self::assertSame($before, file_get_contents($kept->path()));
        self::assertStringStartsWith($before, (string) file_get_contents($copy->path()));
        self::assertSame(0o600, fileperms($copy->path()) & 0o777);

        $empty = SubAgentTranscriptLog::forRun('incog', 'run_3');
        $empty->copyOf($this->root . '/stored/gone.jsonl');
        self::assertFileDoesNotExist($empty->path());
        self::assertTrue($empty->user('go on'));
    }

    public function testADaemonIsToldWhoseRunItIs(): void
    {
        $id = 'sess_20261223010101_' . bin2hex(random_bytes(4));
        $parent = 'told-' . bin2hex(random_bytes(4));
        $code = static fn (): string => (new BackgroundSupervisor())->buildSessionDaemonCode('/x.sock', '/x.buffer', '/x.token', $id, 'task', '/', '', '', null, parentSessionId: $parent);
        self::assertStringNotContainsString('unkept', $code());
        $this->runs($parent);
        self::assertStringContainsString('"unkept":"' . $parent . '"', $code());
        self::assertFalse(UnkeptRuns::isUnkept($id));

        self::assertSame(1, \SugarCraft\Code\Background\BackgroundSessionRunner::main(['sessionId' => $id, 'unkept' => $parent]), 'too little to start with');
        self::assertTrue(UnkeptRuns::isUnkept($id));
        self::assertTrue(UnkeptRuns::isUnkeptLog($this->root . '/' . $id . '/run_1.jsonl'));
        self::assertTrue(UnkeptRuns::isUnkeptLog($this->root . '/' . $parent . '/run_1.jsonl'));
        self::assertFalse(UnkeptRuns::isUnkeptLog($this->root . '/stored/run_1.jsonl'));
    }

    public function testTheProjectionTellsWhichLogABackgroundRunWrites(): void
    {
        $runs = $this->runs('incog');
        $supervisor = new BackgroundSupervisor(tempRoot: \dirname($this->root));
        $log = $this->log(self::LANE, 'main');
        $supervisor->addSession($this->lane(self::LANE, 'incog', BackgroundSessionStatus::Running));
        $registry = AgentLiveRegistry::new();
        // Its log was on its way out as the one of the run it continues.
        $runs->hear(self::beat(SubAgentActivity::OP_FINISHED, 'incog', $log));
        BackgroundRunProjection::of($registry)->sync($registry, $supervisor, ['incog'], 'incog', $this->root, $this->root . '-none', $runs);
        $runs->drop();

        self::assertFileExists($log->path());
    }

    public function testWhatASessionLeftGoesWithIt(): void
    {
        $runs = $this->runs('incog');
        $unheard = $this->log('incog', 'run_1');
        $stored = $this->log('stored', 'run_1');
        $runs->closed('stored');
        $runs->closed('incog');

        self::assertDirectoryDoesNotExist(\dirname($unheard->path()));
        self::assertFileExists($stored->path());
        self::assertTrue($runs->covers('incog'), 'a run of it may still end');

        $runs->add('other');
        $last = $this->log('other', 'run_1');
        $runs->closeAll();
        self::assertDirectoryDoesNotExist(\dirname($last->path()));
    }

    /** A server opens and closes them for as long as it is up. */
    public function testOnlyTheLastClosedSessionsAreRemembered(): void
    {
        $runs = $this->runs('open');
        for ($i = 0; $i < 150; $i++) {
            $runs->add('s' . $i);
            $runs->closed('s' . $i);
        }

        self::assertTrue($runs->covers('open'));
        self::assertTrue($runs->covers('s149'));
        self::assertTrue($runs->covers('s50'));
        self::assertFalse($runs->covers('s49'));
    }

    private function runs(string $sessionId): UnkeptRuns
    {
        $runs = new UnkeptRuns(fn (): float => $this->now);
        $runs->add($sessionId);

        return $runs;
    }

    private function log(string $sessionId, string $runId): SubAgentTranscriptLog
    {
        $log = SubAgentTranscriptLog::forRun($sessionId, $runId);
        $log->user('look');

        return $log;
    }

    private function lane(string $id, string $parent, BackgroundSessionStatus $status): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: 'bg',
            agent: new Agent(name: 'bg', description: 'd', prompt: '', model: 'm', provider: 'p', tools: [], skillNames: [], hooks: [], isActive: true),
            task: 'look',
            workingDirectory: \dirname($this->root),
            tags: [BackgroundSession::PARENT_TAG_PREFIX . $parent],
            status: $status,
        );
    }

    private static function beat(string $op, string $sessionId, SubAgentTranscriptLog $log, string $outcome = SubAgentActivity::OUTCOME_COMPLETE): SubAgentActivity
    {
        return new SubAgentActivity(
            $op,
            basename($log->path(), '.jsonl'),
            'coder',
            'look',
            1,
            '',
            outcome: $op === SubAgentActivity::OP_FINISHED ? $outcome : '',
            transcriptLog: $log->path(),
            parentSessionId: $sessionId,
        );
    }
}
