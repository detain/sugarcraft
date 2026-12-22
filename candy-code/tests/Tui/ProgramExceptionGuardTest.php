<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\BackendToolEventsMsg;
use SugarCraft\Code\App\BangShellResultMsg;
use SugarCraft\Code\App\CustomCommandExpandedMsg;
use SugarCraft\Code\App\GoalJudgedMsg;
use SugarCraft\Code\App\HistoryCompactedMsg;
use SugarCraft\Code\App\Tabs\TabScope;
use SugarCraft\Code\App\Tabs\TabScopedMsg;
use SugarCraft\Code\App\ToolResultsMsg;
use SugarCraft\Code\App\TurnFailedMsg;
use SugarCraft\Code\App\TurnHooksResolvedMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\PermissionConfigException;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\Tui\FatalExit;
use SugarCraft\Code\Tui\ProgramExceptionGuard;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\SubscriptionCapable;
use SugarCraft\Core\View;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The guard on a real {@see Program}: what it absorbs, what it lets end the
 * program, and what the user is told either way.
 */
final class ProgramExceptionGuardTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    private string $dir = '';

    private string|false $errorLog = false;

    private string|false $quiet = false;

    private float $now = 1000.0;

    private StreamSelectLoop $loop;

    /** @var list<resource> the input writers; a closed one reads as end-of-input */
    private array $writers = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy_code_guard_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
        $this->errorLog = ini_set('error_log', $this->dir . '/log');
        $this->quiet = getenv(Log::QUIET_LOGS_ENV);
        putenv(Log::QUIET_LOGS_ENV);
        RuntimeNoticeSink::arm(false);
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        ini_set('error_log', (string) $this->errorLog);
        putenv($this->quiet === false ? Log::QUIET_LOGS_ENV : Log::QUIET_LOGS_ENV . '=' . $this->quiet);
        RuntimeNoticeSink::reset();
        $this->writers = [];
        @unlink($this->dir . '/log');
        rmdir($this->dir);
    }

    public function testOneFailureKeepsTheSessionAndSaysSo(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['a', 'x', 'b']);

        $final = $program->run();

        self::assertInstanceOf(GuardProbeModel::class, $final);
        self::assertSame('ab', $final->typed, 'the key that failed is dropped and the next one still works');
        self::assertNull($guard->fatal());

        $notices = RuntimeNoticeSink::drain();
        self::assertCount(1, $notices);
        self::assertStringContainsString('update failed on x', $notices[0]);
        self::assertStringContainsString($this->dir . '/log', $notices[0]);

        $log = (string) file_get_contents($this->dir . '/log');
        self::assertStringContainsString('RuntimeException: update failed on x', $log);
        self::assertStringContainsString(GuardProbeModel::class . '->update(', $log, 'the log must carry the trace');
    }

    public function testTheThirdFailureInTheWindowEndsTheProgramOnItsLastGoodModel(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['a', 'x', 'x', 'x', 'b']);

        $escaped = null;
        try {
            $program->run();
        } catch (\RuntimeException $e) {
            $escaped = $e;
        }
        self::assertNotNull($escaped, 'the third failure must reach the launcher');
        $final = $guard->escaped($escaped);

        self::assertSame($escaped, $guard->fatal());
        self::assertInstanceOf(GuardProbeModel::class, $final);
        self::assertSame('a', $final->typed);
        self::assertSame(3, substr_count((string) file_get_contents($this->dir . '/log'), 'RuntimeException: update failed on x'));
    }

    public function testFailuresSpreadOutNeverEndTheProgram(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['x', 'x', 'x', 'x', 'x', 'b'], 5.0);

        $final = $program->run();

        self::assertInstanceOf(GuardProbeModel::class, $final);
        self::assertSame('b', $final->typed);
        self::assertNull($guard->fatal());
        self::assertCount(1, RuntimeNoticeSink::drain(), 'the same failure within a minute is one row, not five');
    }

    /**
     * A Msg that a promise delivers is dispatched inside the promise's own
     * then(), which swallows a re-throw: without the kill the program would
     * run on with every such message failing.
     */
    public function testFailuresOnMessagesFromAPromiseEndTheProgramToo(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['p', 'p', 'p', 'p']);

        $program->run();

        self::assertInstanceOf(\RuntimeException::class, $guard->fatal());
        self::assertSame('update failed on x', $guard->fatal()->getMessage());
        self::assertSame(3, substr_count((string) file_get_contents($this->dir . '/log'), 'RuntimeException: update failed on x'));
    }

    public function testRejectedCommandsAreReportedButNeverEndTheProgram(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['r', 'r', 'r', 'r', 'b']);

        $final = $program->run();

        self::assertNull($guard->fatal());
        self::assertInstanceOf(GuardProbeModel::class, $final);
        self::assertSame('rrrrb', $final->typed);
        self::assertStringContainsString('network down', RuntimeNoticeSink::drain()[0]);
        // Each comes by twice, as a message and at the handler.
        self::assertSame(4, substr_count((string) file_get_contents($this->dir . '/log'), 'RuntimeException: network down'));
    }

    public function testAnErrorBeforeTheFirstFrameEndsAtOnce(): void
    {
        [$program, $guard] = $this->guarded();
        $program->send(new KeyMsg(KeyType::Char, 'e'));

        try {
            $program->run();
            self::fail('nothing is on screen yet, so nothing can be told');
        } catch (\Error $e) {
            self::assertSame($e, $guard->fatal());
        }
    }

    /** A launch whose init() failed has no startup work: no prompt from the command line, no wizard. */
    public function testAnyFailureOfTheLaunchEndsIt(): void
    {
        $failure = new \RuntimeException('no database');
        [$program, $guard] = $this->guarded(new GuardProbeModel(initFailure: $failure));

        $escaped = null;
        try {
            $program->run();
        } catch (\RuntimeException $e) {
            $escaped = $e;
        }
        self::assertSame($failure, $escaped, 'a session without its startup work must not open');
        self::assertSame($failure, $guard->fatal());
        self::assertSame([], RuntimeNoticeSink::drain());
    }

    /** A request that fails while the first frame is on its way says nothing about the UI. */
    public function testACommandRejectedBeforeTheFirstFrameEndsNothing(): void
    {
        [$program, $guard] = $this->guarded();
        $program->send(new KeyMsg(KeyType::Char, 'r'));
        $this->afterFirstFrame($program, ['b']);

        $final = $program->run();

        self::assertInstanceOf(GuardProbeModel::class, $final);
        self::assertSame('rb', $final->typed);
        self::assertNull($guard->fatal());
        self::assertCount(1, RuntimeNoticeSink::drain());
    }

    /**
     * The commands of a session never reach the exception handler: its tab
     * turns a rejection into a message of its own.
     */
    public function testARejectedCommandOfATabIsLoggedAndShown(): void
    {
        [$program, $guard] = $this->guarded();
        $rejecting = Cmd::promise(static fn () => reject(new \RuntimeException('tab request failed')));
        $this->afterFirstFrame($program, ['b'], first: TabScope::cmd('tab-1', $rejecting));

        $program->run();

        self::assertNull($guard->fatal());
        $notices = RuntimeNoticeSink::drain();
        self::assertCount(1, $notices);
        self::assertStringContainsString('tab request failed', $notices[0]);
        self::assertSame(1, substr_count((string) file_get_contents($this->dir . '/log'), 'RuntimeException: tab request failed'));
    }

    /**
     * The reply is lost, the turn is not in flight any more, and the next
     * prompt is answered. On the real App, where every message of a turn is
     * scoped to its tab.
     */
    public function testAFailureOnTheReplyEndsTheTurnAndTheNextPromptRuns(): void
    {
        $app = App::new(new EchoProvider(), 'm')
            ->withChat(new Chat())
            ->withTabFactory(static fn (?string $sessionId): Chat => new Chat());
        [$program, $guard] = $this->guarded(new LosesTheFirstReplyModel($app));
        $type = static function (string $prompt) use ($program): void {
            foreach (str_split($prompt) as $rune) {
                $program->send(new KeyMsg(KeyType::Char, $rune));
            }
            $program->send(new KeyMsg(KeyType::Enter));
        };
        $rows = static fn (): array => array_map(static fn (Message $row): string => $row->content, FatalExit::chatOf($program->model()->app)->history ?? []);
        $lost = Lang::t('chat.turn.result_failed', ['reason' => 'the reply is lost']);
        $step = 0;
        $this->loop->addPeriodicTimer(0.01, static function () use ($program, $type, $rows, $lost, &$step): void {
            if ($step === 0 && $program->renderedFrames() > 0) {
                $step = 1;
                $type('one');
            } elseif ($step === 1 && \in_array($lost, $rows(), true)) {
                $step = 2;
                $type('two');
            } elseif ($step === 2 && str_contains(implode("\n", $rows()), "> two")) {
                $step = 3;
                $program->kill();
            }
        });
        // Only so that a failing run ends.
        $this->loop->addTimer(30.0, static fn () => $program->kill());

        $program->run();

        self::assertSame(3, $step, implode("\n", $rows()));
        self::assertNull($guard->fatal());
        self::assertFalse($program->model()->app->chat->inFlight);
        self::assertStringNotContainsString('> one', implode("\n", $rows()));
    }

    /**
     * A reply the model took in is not lost when something later fails, also
     * when it left the model as it was.
     */
    public function testAFailureAfterTheReplyEndsNoTurn(): void
    {
        $model = new FailsAfterTheReplyModel();
        [$program] = $this->guarded($model);
        $this->afterFirstFrame($program, ['b'], first: static fn (): Msg => new AssistantMsg(Message::assistant('done')));

        $program->run();

        self::assertStringContainsString('the command after the reply failed', RuntimeNoticeSink::drain()[0]);
        self::assertNotContains(TurnFailedMsg::class, $model->seen->getArrayCopy());
    }

    /** @return iterable<string, array{\Closure(int): Msg}> */
    public static function resultsOfATurn(): iterable
    {
        $reply = Message::assistant('done');
        yield 'the reply' => [static fn (int $generation): Msg => new AssistantMsg($reply, $generation)];
        yield 'a command report' => [static fn (): Msg => new AssistantMsg($reply)];
        yield 'tool results' => [static fn (int $generation): Msg => new ToolResultsMsg($reply, [], $generation)];
        yield 'tool events' => [static fn (int $generation): Msg => new BackendToolEventsMsg([], $reply, $generation)];
        yield 'a shell command' => [static fn (int $generation): Msg => new BangShellResultMsg($reply, $generation)];
        yield 'a goal check' => [static fn (int $generation): Msg => new GoalJudgedMsg($generation, null, null)];
        yield 'the prompt hooks' => [static fn (int $generation): Msg => new TurnHooksResolvedMsg($generation, 'x', HookResult::allow())];
        yield 'a command template' => [static fn (int $generation): Msg => new CustomCommandExpandedMsg($generation, 'x', null)];
    }

    /** @param \Closure(int): Msg $message */
    #[DataProvider('resultsOfATurn')]
    public function testEveryMessageATurnWaitsForEndsItWhenItIsLost(\Closure $message): void
    {
        $chat = new Chat(inFlight: true, generation: 4, streamingText: 'half a');

        $failed = TurnFailedMsg::for($message(4), 'why');
        self::assertNotNull($failed);
        [$ended] = $chat->update($failed);
        self::assertFalse($ended->inFlight);
        self::assertSame(Lang::t('chat.turn.result_failed', ['reason' => 'why']), $ended->history[\count($ended->history) - 1]->content);

        $late = $message(3);
        if (($late->generation ?? null) === 3) {
            [$same] = $chat->update(new TurnFailedMsg($late, 'why'));
            self::assertSame($chat, $same, 'the turn it belonged to is over already');
        }
        self::assertNull(TurnFailedMsg::for(new KeyMsg(KeyType::Char, 'x'), 'why'));
    }

    public function testALostSummaryReleasesWhatWaitsForIt(): void
    {
        $parked = new HistoryCompactedMsg('c1', parkedSubmission: 'prompt');
        $typed = new HistoryCompactedMsg('c1');

        [$ended] = (new Chat(inFlight: true, pendingCompactionId: 'c1'))->update(new TurnFailedMsg($parked, 'why'));
        self::assertFalse($ended->inFlight);

        [$ended] = (new Chat(inFlight: true, pendingCompactionId: 'c1'))->update(new TurnFailedMsg($typed, 'why'));
        self::assertTrue($ended->inFlight, 'the turn beside a /compact goes on');
        self::assertCount(1, $ended->history);

        [$again] = $ended->update(new TurnFailedMsg($typed, 'why'));
        self::assertSame($ended, $again, 'no longer waited for');
    }

    /** The one log is shared by every session of a launch, so each switch is said there. */
    public function testTheLogNamesEverySessionThatComesOnScreen(): void
    {
        $prefix = bin2hex(random_bytes(4));
        [$program, $guard] = $this->guarded($this->chat($prefix . '-first', []));
        $program = $guard->protect($program, namesSessions: true);
        $watch = $guard->watch(new ProgramOptions())->filter;
        self::assertNotNull($watch);
        foreach (['-first', '-second', '-second', '-first'] as $session) {
            $watch($this->chat($prefix . $session, []), new KeyMsg(KeyType::Char, 'a'));
        }

        preg_match_all("/shows session {$prefix}(\\S+)/", (string) file_get_contents($this->dir . '/log'), $named);
        self::assertSame(['-first', '-second', '-first'], $named[1]);
    }

    public function testAnUnusablePermissionPolicyIsNeverAbsorbed(): void
    {
        [$program, $guard] = $this->guarded();
        $this->afterFirstFrame($program, ['c']);

        $this->expectException(PermissionConfigException::class);
        try {
            $program->run();
        } finally {
            self::assertInstanceOf(PermissionConfigException::class, $guard->fatal());
        }
    }

    /** A forked child must die of its failure, not go on to run the parent's loop. */
    public function testAForkedChildAbsorbsNothing(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl is required to fork');
        }
        $guard = new ProgramExceptionGuard();
        $pid = $this->forkTracked();
        if ($pid === 0) {
            try {
                $guard->handle(new \RuntimeException('in the child'));
                file_put_contents($this->dir . '/child', 'absorbed');
            } catch (\RuntimeException) {
                file_put_contents($this->dir . '/child', 'thrown');
            }
            ForkedChild::exitNow(0);
        }
        pcntl_waitpid($pid, $status);
        $answer = @file_get_contents($this->dir . '/child');
        @unlink($this->dir . '/child');

        self::assertSame('thrown', $answer);
    }

    public function testAReasonIsOneShortPrintableLine(): void
    {
        self::assertSame('red and more', ProgramExceptionGuard::reason(new \RuntimeException("\x1b[31mred\x1b[0m\n and\tmore")));
        self::assertSame(\LogicException::class, ProgramExceptionGuard::reason(new \LogicException()));
        self::assertSame(200, mb_strlen(ProgramExceptionGuard::reason(new \RuntimeException(str_repeat('é', 500)))));
    }

    public function testNoNoticeNamesALogThatKeepsNothing(): void
    {
        putenv(Log::QUIET_LOGS_ENV . '=1');
        (new ProgramExceptionGuard())->handle(new \RuntimeException('boom'));

        self::assertSame([Lang::t('tui.guard.notice_unlogged', ['reason' => 'boom'])], RuntimeNoticeSink::drain());
        self::assertFileDoesNotExist($this->dir . '/log');
    }

    public function testTheExitMessageGivesTheReasonTheLogAndTheWayBack(): void
    {
        $chat = $this->chat('0123456789abcdef', [Message::user('hello')]);

        self::assertSame(
            "\r\ncandy-code: stopped after an error: boom\r\n"
            . "Details are in ~/x.log.\r\n"
            . "Resume with: candy-code --resume 0123456789abcdef\r\n",
            FatalExit::message('boom', '~/x.log', $chat),
        );
    }

    public function testASessionRootedElsewhereIsResumedThere(): void
    {
        $chat = $this->chat('0123456789abcdef', [Message::user('hello')], $this->dir);

        self::assertSame(
            'candy-code --root ' . escapeshellarg($this->dir) . ' --resume 0123456789abcdef',
            FatalExit::resumeCommand($chat),
        );
    }

    public function testNoResumeCommandForASessionThatWasNeverSaved(): void
    {
        self::assertNull(FatalExit::resumeCommand(null));
        self::assertNull(FatalExit::resumeCommand($this->chat('0123456789abcdef', [])));
        self::assertNull(FatalExit::resumeCommand(new Chat(history: [Message::user('hello')], currentSessionId: '0123456789abcdef')));
        self::assertSame("\r\ncandy-code: stopped after an error: boom\r\n", FatalExit::message('boom', null, null));
    }

    /** @param list<Message> $history */
    private function chat(string $id, array $history, ?string $root = null): Chat
    {
        return new Chat(history: $history, sessionStore: new SessionStore(':memory:'), currentSessionId: $id, projectRoot: $root);
    }

    /** @return array{0: Program, 1: ProgramExceptionGuard} */
    private function guarded(?Model $model = null): array
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($sockets);
        $this->writers[] = $sockets[1];
        $output = fopen('php://memory', 'w+');
        self::assertNotFalse($output);
        $guard = new ProgramExceptionGuard(fn (): float => $this->now);
        $program = $guard->protect(new Program($model ?? new GuardProbeModel(), $guard->watch(new ProgramOptions(
            useAltScreen: false,
            catchInterrupts: false,
            hideCursor: false,
            input: $sockets[0],
            output: $output,
            loop: $this->loop = new StreamSelectLoop(),
            windowSize: ['cols' => 80, 'rows' => 24],
        ))));

        return [$program, $guard];
    }

    /**
     * Type $keys from inside the loop, so the first frame is already up, then
     * quit.
     *
     * @param list<string> $keys
     */
    private function afterFirstFrame(Program $program, array $keys, float $secondsApart = 0.0, ?\Closure $first = null): void
    {
        $program->send(new GuardScriptMsg($keys, function () use ($secondsApart): void {
            $this->now += $secondsApart;
        }, $first));
    }
}

/** Keys the probe model feeds itself, one per Cmd. */
final class GuardScriptMsg implements Msg
{
    /**
     * @param list<string> $keys
     * @param \Closure(): void $between runs before each key
     * @param (\Closure(): ?Msg)|null $first a command before the keys
     */
    public function __construct(public readonly array $keys, public readonly \Closure $between, public readonly ?\Closure $first = null)
    {
    }
}

/** The real App, except that taking in the first reply of a turn throws. */
final class LosesTheFirstReplyModel implements Model
{
    use SubscriptionCapable;

    public function __construct(public readonly App $app, private readonly \ArrayObject $lost = new \ArrayObject())
    {
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof TabScopedMsg && $msg->inner() instanceof AssistantMsg && \count($this->lost) === 0) {
            $this->lost[] = true;
            throw new \RuntimeException('the reply is lost');
        }
        [$app, $cmd] = $this->app->update($msg);

        return [new self($app, $this->lost), $cmd];
    }

    public function view(): string|View
    {
        return $this->app->view();
    }
}

/** Takes a reply in without changing, and its next command throws. */
final class FailsAfterTheReplyModel implements Model
{
    use SubscriptionCapable;

    /** @param \ArrayObject<int, class-string> $seen */
    public function __construct(public readonly \ArrayObject $seen = new \ArrayObject())
    {
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        $this->seen[] = $msg::class;

        return [$this, $msg instanceof AssistantMsg
            ? static fn (): Msg => throw new \RuntimeException('the command after the reply failed')
            : (new GuardProbeModel())->update($msg)[1]];
    }

    public function view(): string
    {
        return '';
    }
}

final class GuardProbeModel implements Model
{
    use SubscriptionCapable;

    public function __construct(public readonly string $typed = '', private readonly ?\Throwable $initFailure = null)
    {
    }

    public function init(): ?\Closure
    {
        if ($this->initFailure !== null) {
            throw $this->initFailure;
        }

        return null;
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof GuardScriptMsg) {
            $steps = $msg->first === null ? [] : [$msg->first];
            foreach ($msg->keys as $key) {
                $steps[] = static function () use ($key, $msg): Msg {
                    ($msg->between)();

                    return new KeyMsg(KeyType::Char, $key);
                };
            }
            // The tick keeps the quit behind the promises the keys started.
            return [$this, Cmd::sequence(...$steps, ...[Cmd::tick(0.05, static fn (): Msg => new Msg\QuitMsg())])];
        }
        if (!$msg instanceof KeyMsg) {
            return [$this, null];
        }

        return match ($msg->rune) {
            'x' => throw new \RuntimeException('update failed on x'),
            'e' => throw new \Error('broken build'),
            'c' => throw new PermissionConfigException('unusable policy'),
            'p' => [$this, Cmd::promise(static fn () => resolve(new KeyMsg(KeyType::Char, 'x')))],
            'r' => [new self($this->typed . 'r'), Cmd::promise(static fn () => reject(new \RuntimeException('network down')))],
            default => [new self($this->typed . $msg->rune), null],
        };
    }

    public function view(): string
    {
        return $this->typed;
    }
}
