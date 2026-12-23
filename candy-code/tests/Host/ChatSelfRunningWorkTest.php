<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Goal\GoalMode;
use SugarCraft\Code\Goal\GoalState;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\Commands\BranchGoal;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\ChannelToolScope;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Host\Support\ChatCommandRun;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/** Loops and goals go on by themselves: anybody in a chat may end their own session's, and nobody learns of another's. */
final class ChatSelfRunningWorkTest extends TestCase
{
    private string $dir;

    private ScheduleRegistry $schedules;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/csw' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700, true);
        file_put_contents($this->dir . '/schedules.json', (string) json_encode(['version' => 1, 'schedules' => [
            ['name' => 'nightly', 'every' => 3600, 'prompt' => 'their job', 'root' => $this->dir],
            ['name' => 'broken', 'every' => 'never'],
        ]]));
        $this->schedules = ScheduleRegistry::atPath($this->dir . '/schedules.json', $this->dir);
        foreach (['loop-1' => 's1', 'loop-2' => 's2'] as $name => $session) {
            $this->schedules->add(new Schedule(name: $name, everySeconds: 60, prompt: "work of {$session}", nextDue: 2_000_000_000, persisted: false, sessionId: $session));
        }
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    public function testTheListIsThisSessionsAlone(): void
    {
        foreach ([ChatApproval::None, ChatApproval::Open] as $approval) {
            $said = $this->said('/schedules', $approval);
            self::assertStringContainsString('loop-1', $said);
            self::assertStringNotContainsString("\n", $said, 'one row, and nothing about the rest');

            $elsewhere = $this->said('/schedules list', $approval, 's3');
            self::assertSame(Lang::t('host.schedules.none'), $elsewhere);
        }

        $named = $this->said('/schedules', ChatApproval::Named);
        foreach (['loop-1', 'loop-2', 'nightly', 'broken'] as $row) {
            self::assertStringContainsString($row, $named);
        }
    }

    #[TestWith(['delete', 'loop-2'])]
    #[TestWith(['disable', 'loop-2'])]
    #[TestWith(['delete', 'nightly'])]
    #[TestWith(['disable', 'nightly'])]
    public function testARowOfAnotherIsAnsweredLikeNone(string $verb, string $row): void
    {
        foreach ([null, $this->limited()] as $gate) {
            self::assertSame(Lang::t('host.schedules.unknown', ['name' => $row]), $this->said("/schedules {$verb} {$row}", ChatApproval::Open, gate: $gate));
            self::assertSame(Lang::t('host.schedules.unknown', ['name' => 'loop-9']), $this->said("/schedules {$verb} loop-9", ChatApproval::Open, gate: $gate));
        }
        self::assertTrue($this->schedules->get($row)?->enabled);

        self::assertInstanceOf(CommandResult::class, $this->answer("/schedules {$verb} {$row}", ChatApproval::Named));
        self::assertNotTrue($this->schedules->get($row)?->enabled);
    }

    /** Also where the chat's limits keep it from starting any. */
    #[TestWith(['delete'])]
    #[TestWith(['disable'])]
    public function testEndingALoopOfThisSessionIsFree(string $verb): void
    {
        $this->said("/schedules {$verb} loop-1", ChatApproval::None, gate: $this->limited());

        self::assertNotTrue($this->schedules->get('loop-1')?->enabled);
        self::assertSame(Lang::t('host.chat.reason.named'), $this->answer('/schedules enable loop-1', ChatApproval::Open), 'starting it again is not');
    }

    #[TestWith(['/branch', ChatApproval::None, false])]
    #[TestWith(['/branch', ChatApproval::Open, false])]
    #[TestWith(['/branch', ChatApproval::Named, true])]
    #[TestWith(['/branch', null, true])]
    #[TestWith(['/fork read it', ChatApproval::Open, false])]
    #[TestWith(['/fork read it', ChatApproval::Named, true])]
    public function testACopyTakesALiveGoalAlongOnlyForANamedApprover(string $text, ?ChatApproval $approval, bool $goesOn): void
    {
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $store->createSession('s1', 'p', 'm');
        $transcripts = TranscriptStore::new($store);
        $history = [Message::user('hello'), GoalState::new(GoalMode::cases()[0], 'the tests pass')->toMessage()];
        $transcripts->save('s1', $history);
        $context = static fn (?ChatTextJudge $judge): CommandContext => CommandContext::new(
            history: $history,
            sessionId: 's1',
            transcripts: $transcripts,
            sessionStore: $store,
            backgroundSupervisor: new BackgroundSupervisor(),
            chat: $judge,
        );

        $answer = $approval === null ? ChatCommandRun::command($text)->run($context(null), $text) : ChatCommandRun::answer($text, $approval, $this->dir, $context);

        self::assertInstanceOf(CommandResult::class, $answer);
        $copies = $store->pdo()->query("SELECT id FROM sessions WHERE id <> 's1'")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $copies);
        self::assertSame($goesOn, GoalState::activeIn($transcripts->load($copies[0])) !== null);
        self::assertNotNull(GoalState::activeIn($transcripts->load('s1')), 'the goal itself stays');
        self::assertSame('hello', $transcripts->load($copies[0])[0]->content);
    }

    public function testACopyWithoutALiveGoalIsLeftAsItIs(): void
    {
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $store->createSession('copy', 'p', 'm');
        $transcripts = TranscriptStore::new($store);
        $transcripts->save('copy', [Message::user('hello')]);

        $answer = ChatCommandRun::answer('/help', ChatApproval::None, $this->dir, static function (ChatTextJudge $judge) use ($transcripts): CommandContext {
            $context = CommandContext::new(transcripts: $transcripts, chat: $judge);
            BranchGoal::settle($context, 'copy');

            return $context;
        });

        self::assertInstanceOf(CommandResult::class, $answer);
        self::assertCount(1, $transcripts->load('copy'));
    }

    private function limited(): PermissionGate
    {
        return (new PermissionGate(PermissionMode::Default))->withChannelScope(ChannelToolScope::of('discord group g1', 'group', ['Read'], [], []));
    }

    private function said(string $text, ChatApproval $approval, string $session = 's1', ?PermissionGate $gate = null): string
    {
        return ChatCommandRun::said($this->answer($text, $approval, $session, $gate));
    }

    private function answer(string $text, ChatApproval $approval, string $session = 's1', ?PermissionGate $gate = null): CommandResult|string
    {
        return ChatCommandRun::answer($text, $approval, $this->dir, fn (ChatTextJudge $judge): CommandContext => CommandContext::new(
            sessionId: $session,
            root: $this->dir,
            permissionGate: $gate,
            scheduleRegistry: $this->schedules,
            chat: $judge,
        ));
    }
}
