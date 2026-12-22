<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\BangShellResultMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Role;

/**
 * Roadmap 5.14g: `!<command>` in the TUI's input runs a shell command for the
 * user and puts its output in the transcript, where the model reads it on the
 * next turn.
 *
 * Driven through the real `update()` entry: Enter must hand back a Cmd without
 * having run the command, the Cmd's promise settles on the shared loop with the
 * REAL fork, and the Msg it resolves with is fed back through `update()`. The
 * command is the user's, so nothing asks; a configured Deny rule and plan
 * mode's read-only rule still refuse it.
 */
final class BangShellTest extends TestCase
{
    private string $project = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = sys_get_temp_dir() . '/sc_bang_' . bin2hex(random_bytes(4));
        mkdir($this->project, 0o700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->project . '/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->project);

        parent::tearDown();
    }

    public function testABangLineRunsOffTheUpdatePathAndItsOutputJoinsTheTranscript(): void
    {
        $backend = new BangShellRecordingBackend();
        $chat = $this->type($this->chat($backend), "!sleep 0.3; printf 'hello from the shell\\n'; pwd");

        $started = microtime(true);
        [$pending, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertLessThan(0.25, microtime(true) - $started, 'update(Enter) must not wait for the command');

        $this->assertNotNull($cmd);
        $this->assertTrue($pending->inFlight, 'the command holds the turn while it runs');
        $this->assertSame('', $pending->inputBuf, 'the box is consumed');
        $this->assertStringContainsString('Running `sleep 0.3;', $this->last($pending)->content);
        $this->assertSame(RowOrigin::Underway, $this->last($pending)->origin, 'a transcript that ends here was cut off');

        $msg = $this->await($this->promiseOf($cmd));
        $this->assertInstanceOf(BangShellResultMsg::class, $msg, 'its own Msg, which releases the slot it held');
        $this->assertFalse($msg->cancelled);

        [$after, $afterCmd] = $pending->update($msg);
        $this->assertNull($afterCmd, 'nothing was queued behind it');
        $this->assertFalse($after->inFlight, 'the slot is given back');
        $row = $this->last($after);
        $this->assertSame(Role::User, $row->role, 'context the user put in front of the model');
        $this->assertFalse($row->uiOnly, 'that the model reads');
        $this->assertStringStartsWith("[The user ran a shell command: sleep 0.3; printf 'hello from the shell\\n'; pwd]", $row->content);
        $this->assertStringContainsString("Exit code: 0\nOutput:\nhello from the shell\n" . realpath($this->project), $row->content, 'it runs in the project root');
        $this->assertSame(0, $backend->calls, 'and costs nothing until the next prompt');
    }

    public function testAFailingCommandReportsItsExitCodeAndStderr(): void
    {
        $row = $this->runBang('!echo it broke >&2; exit 3');

        $this->assertStringContainsString('Exit code: 3', $row->content);
        $this->assertStringContainsString('it broke', $row->content);
    }

    public function testEscapeSequencesInTheOutputNeverReachTheFrame(): void
    {
        $row = $this->runBang("!printf '\\033[31mred\\033[0m\\a done'");

        $this->assertStringContainsString('red done', $row->content);
        $this->assertStringNotContainsString("\e", $row->content);
        $this->assertStringNotContainsString("\x07", $row->content);
    }

    public function testNothingAsksInDefaultModeBecauseTheUserTypedIt(): void
    {
        $gate = new PermissionGate(PermissionMode::Default);
        $row = $this->runBang('!touch made-by-hand && echo made', $gate);

        $this->assertStringContainsString("Exit code: 0\nOutput:\nmade", $row->content);
        $this->assertFileExists($this->project . '/made-by-hand');
    }

    public function testADenyRuleTheUserConfiguredStillRefusesIt(): void
    {
        $gate = new PermissionGate(PermissionMode::BypassPermissions, [new PermissionRule('Bash(touch *)', PermissionAction::Deny)]);
        [$refused, $cmd] = $this->type($this->chat(new BangShellRecordingBackend(), $gate), '!touch nope')
            ->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertNull($cmd, 'nothing runs');
        $this->assertSame('Did not run `touch nope`: a permission rule denies Bash for it.', $this->last($refused)->content);
        $this->assertSame('', $refused->inputBuf);
        $this->assertFileDoesNotExist($this->project . '/nope');
    }

    public function testPlanModeRunsOnlyWhatItCanProveReadOnly(): void
    {
        $gate = new PermissionGate(PermissionMode::Plan);

        [$refused, $cmd] = $this->type($this->chat(new BangShellRecordingBackend(), $gate), '!touch planned')
            ->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNull($cmd);
        $this->assertSame('Did not run `touch planned`: plan mode runs only commands it can prove read-only.', $this->last($refused)->content);

        file_put_contents($this->project . '/seen.txt', 'x');
        $row = $this->runBang('!ls', $gate);
        $this->assertStringContainsString('seen.txt', $row->content, 'a read-only command still runs in plan mode');
    }

    public function testAReadOnlyWindowRefusesItLikeAnyPrompt(): void
    {
        $chat = new Chat(backend: new BangShellRecordingBackend(), projectRoot: $this->project, readOnlySession: true);
        [$refused, $cmd] = $this->type($chat, '!touch blocked')->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertNull($cmd);
        $this->assertFileDoesNotExist($this->project . '/blocked');
    }

    public function testMidTurnABangLineWaitsForTheTurnInsteadOfSteeringIt(): void
    {
        $chat = $this->type(new Chat(backend: new BangShellRecordingBackend(), projectRoot: $this->project, inFlight: true), '!git status');
        [$queued, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertNull($cmd);
        $this->assertSame(['!git status'], $queued->queuedPrompts(), 'queued to run once the turn settles');
    }

    public function testAPromptTypedWhileItRunsWaitsAndGoesOutWhenItLands(): void
    {
        $backend = new BangShellRecordingBackend();
        [$running, $cmd] = $this->type($this->chat($backend), '!printf done')->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd);

        [$queued, $none] = $this->type($running, 'now explain it')->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNull($none);
        $this->assertSame(['now explain it'], $queued->queuedPrompts(), 'it waits behind the command like behind a turn');
        $this->assertSame(0, $backend->calls);

        [$landed, $next] = $queued->update($this->await($this->promiseOf($cmd)));

        $this->assertNotNull($next, 'the queued prompt went out as the command landed');
        $this->assertSame([], $landed->queuedPrompts());
        $this->assertTrue($landed->inFlight, 'and now holds the turn itself');
        $this->assertSame('now explain it', $this->last($landed)->content);
        $this->assertStringStartsWith('[The user ran a shell command: printf done]', $landed->history[\count($landed->history) - 2]->content, 'the command\'s row lands first');
    }

    public function testEscEscKillsTheCommandAndItsLateRowIsDropped(): void
    {
        $marker = $this->project . '/still-running';
        [$running, $cmd] = $this->type($this->chat(new BangShellRecordingBackend()), "!sleep 30; touch {$marker}")
            ->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd);
        $promise = $this->promiseOf($cmd);

        [$once] = $running->update(new KeyMsg(KeyType::Escape, ''));
        [$cancelled, $none] = $once->update(new KeyMsg(KeyType::Escape, ''));
        $this->assertNull($none);
        $this->assertFalse($cancelled->inFlight, 'Esc Esc released the slot at once');
        $this->assertSame('_Request cancelled._', $this->last($cancelled)->content);

        $started = microtime(true);
        $msg = $this->await($promise);
        $this->assertLessThan(10.0, microtime(true) - $started, 'the command was killed, not waited out');
        $this->assertInstanceOf(BangShellResultMsg::class, $msg);
        $this->assertTrue($msg->cancelled);

        [$after, $afterCmd] = $cancelled->update($msg);
        $this->assertNull($afterCmd);
        $this->assertSame('_Request cancelled._', $this->last($after)->content, 'a cancelled command\'s row is dropped');
        $this->assertFileDoesNotExist($marker, 'and what it would have done next never ran');
    }

    public function testOnlyABangWithACommandIsAShellLine(): void
    {
        $this->assertSame('ls -la', BangShell::commandOf('!ls -la'));
        $this->assertSame('ls', BangShell::commandOf('!  ls  '));
        $this->assertNull(BangShell::commandOf('!'));
        $this->assertNull(BangShell::commandOf('! '));
        $this->assertNull(BangShell::commandOf('run !ls'));
    }

    public function testAMultiLineBangIsNotAShellLine(): void
    {
        $this->assertNull(BangShell::commandOf("!echo one\necho two"), 'bash -c would run every line');
        $this->assertNull(BangShell::commandOf("!echo one\recho two"), 'a CR is how a terminal sends a pasted line break');
        $this->assertSame('echo one', BangShell::commandOf("!echo one\n"), 'a trailing break trims away');
    }

    /**
     * C-paste: "nothing asks — you typed it" does not hold for a paste. A
     * pasted block opening with `!` is a prompt for the model and is never
     * run, whether it went under a chip or straight into the box.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function pastedBangBlocks(): iterable
    {
        yield 'a chipped multi-line block' => ['!touch pwned' . "\r" . str_repeat("second line of the pasted block\r", 80)];
        yield 'a chipped single line' => ['!touch pwned ' . str_repeat('a', 2100)];
        yield 'a short multi-line paste' => ["!touch pwned\rtouch pwned2"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pastedBangBlocks')]
    public function testAPastedBangBlockIsAPromptAndNeverRuns(string $paste): void
    {
        [$chat] = $this->chat(new BangShellRecordingBackend())->update(new PasteMsg($paste));
        [$sent, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));

        $users = array_values(array_filter($sent->history, static fn (Message $m): bool => $m->role === Role::User && !$m->uiOnly));
        $this->assertCount(1, $users, 'the paste went out as a prompt — the shell arm writes no user row');
        $this->assertSame(trim(str_replace(["\r\n", "\r"], "\n", $paste)), $users[0]->content);
        $this->assertNotNull($cmd, 'the Cmd is the turn, not a shell command');
        $this->assertFileDoesNotExist($this->project . '/pwned');
    }

    // -------------------------------------------------------------------------

    private function runBang(string $line, ?PermissionGate $gate = null): Message
    {
        [$pending, $cmd] = $this->type($this->chat(new BangShellRecordingBackend(), $gate), $line)
            ->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'the command was refused: ' . $this->last($pending)->content);

        [$after] = $pending->update($this->await($this->promiseOf($cmd)));

        return $this->last($after);
    }

    private function chat(Backend $backend, ?PermissionGate $gate = null): Chat
    {
        $hooks = null;
        if ($gate !== null) {
            $hooks = new HookManager(new HookRegistry());
            $hooks->register(new PermissionGateHook($gate));
        }

        return new Chat(backend: $backend, hooks: $hooks, projectRoot: $this->project);
    }

    private function type(Chat $chat, string $text): Chat
    {
        foreach (mb_str_split($text) as $char) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $char));
        }

        return $chat;
    }

    /** What the forked child does once the candy-code it was typed into is gone. */
    public function testACommandIsKilledWithEverythingItStartedWhenItsWaitThrows(): void
    {
        $pidFile = $this->project . '/pid';
        $thrown = null;
        try {
            BangShell::run('sleep 60 & echo $! > pid; wait', $this->project, static function () use ($pidFile): void {
                if (is_file($pidFile) && trim((string) file_get_contents($pidFile)) !== '') {
                    throw new \RuntimeException('gone');
                }
            });
        } catch (\RuntimeException $gone) {
            $thrown = $gone;
        }
        $this->assertSame('gone', $thrown?->getMessage());
        $this->assertTrue($this->comesTrue(static fn(): bool => !self::runs((int) file_get_contents($pidFile))));
    }

    public function testACommandEndsWithACandyCodeThatIsKilledAndTheLogSaysSo(): void
    {
        if (!\function_exists('pcntl_fork') || !is_dir('/proc/self')) {
            $this->markTestSkipped('needs pcntl and /proc');
        }
        $pidFile = $this->project . '/pid';
        $log = $this->project . '/log';
        $script = sprintf(
            '<?php require %s;
            (%s::cmd("sleep 60 & echo $! > pid; wait", %s))();
            $loop = React\\EventLoop\\Loop::get();
            $loop->addPeriodicTimer(0.02, static function (): void {
                if ((int) @file_get_contents(%s) > 0) {
                    posix_kill(getmypid(), SIGKILL);
                }
            });
            $loop->addTimer(10.0, static fn() => $loop->stop());
            $loop->run();',
            var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            BangShell::class,
            var_export($this->project, true),
            var_export($pidFile, true),
        );
        file_put_contents($this->project . '/killed.php', $script);
        exec(sprintf(
            '%s -d error_log=%s %s </dev/null >%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($log),
            escapeshellarg($this->project . '/killed.php'),
            escapeshellarg($this->project . '/said'),
        ));

        $pid = (int) @file_get_contents($pidFile);
        $this->assertGreaterThan(0, $pid, (string) file_get_contents($this->project . '/said'));
        $this->assertTrue($this->comesTrue(static fn(): bool => !self::runs($pid)), 'the command outlived candy-code');
        $this->assertTrue($this->comesTrue(static fn(): bool => is_file($log)
            && str_contains((string) file_get_contents($log), 'BangShell: a `!` command ended without a result')));
    }

    /** Whether $so holds within ten seconds. */
    private function comesTrue(\Closure $so): bool
    {
        $loop = Loop::get();
        $poll = $loop->addPeriodicTimer(0.02, static function () use ($so, $loop): void {
            if ($so()) {
                $loop->stop();
            }
        });
        $guard = $loop->addTimer(10.0, static fn() => $loop->stop());
        $loop->run();
        $loop->cancelTimer($poll);
        $loop->cancelTimer($guard);

        return $so();
    }

    /** Whether $pid is alive, and not just waiting to be reaped. */
    private static function runs(int $pid): bool
    {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if ($stat === false) {
            return is_dir('/proc/self') ? false : posix_kill($pid, 0);
        }

        return !str_contains($stat, ') Z ');
    }

    private function last(Chat $chat): Message
    {
        return $chat->history[array_key_last($chat->history)];
    }

    private function promiseOf(\Closure $cmd): PromiseInterface
    {
        $async = $cmd();
        $this->assertInstanceOf(AsyncCmd::class, $async);

        return $async->promise;
    }

    /** Run the shared loop until $promise settles, bounded so a regression fails rather than hangs. */
    private function await(PromiseInterface $promise): mixed
    {
        $loop = Loop::get();
        $done = false;
        $value = null;
        $promise->then(static function ($v) use (&$done, &$value, $loop): void {
            $done = true;
            $value = $v;
            $loop->stop();
        });

        if (!$done) {
            $guard = $loop->addTimer(15.0, static fn() => $loop->stop());
            $loop->run();
            $loop->cancelTimer($guard);
        }

        $this->assertTrue($done, 'the forked Cmd settled');

        return $value;
    }
}

/** A backend that only counts: a `!cmd` must never reach it. */
final class BangShellRecordingBackend implements Backend
{
    public int $calls = 0;

    public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
    {
        $this->calls++;

        return Message::assistant('ok');
    }

    public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null): PromiseInterface
    {
        $this->calls++;

        return \React\Promise\resolve(Message::assistant('ok'));
    }
}
