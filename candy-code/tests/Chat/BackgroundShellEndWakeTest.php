<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\App\BackgroundTickMsg;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * A background shell the model detached with Bash's `run_in_background`
 * tells the session when it ends: the background poll stays armed while the
 * shell runs, and the first tick with no turn running that sees it ended
 * writes a notice and sends the announcement as a turn
 * ({@see \SugarCraft\Code\Chat\Handlers\HandlesShellEnds}). Driven through the real `update()` with the
 * {@see BackgroundTickMsg} the live poll sends.
 */
final class BackgroundShellEndWakeTest extends TestCase
{
    private const OWNER = 'shell-end-main';

    private string $root;

    private BackgroundShellRegistry $registry;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sc_shell_end_' . getmypid() . '_' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);
        $this->registry = BackgroundShellRegistry::forSession('wake', $this->root . '/shells');
    }

    protected function tearDown(): void
    {
        $this->registry->teardown();
        self::remove($this->root);
    }

    public function testAnIdleChatWakesWhenItsShellEnds(): void
    {
        $chat = $this->chat();
        $id = $this->start('echo wave booked; exit 0', 'Launch drive-wave', self::OWNER);
        self::assertNotNull($chat->subscriptions(), 'a running shell keeps the background poll armed');
        $this->awaitEnded($id);

        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        self::assertNotNull($cmd, 'the woken turn comes back with its Cmd, or it is never sent');
        self::assertTrue($next->inFlight, 'an idle chat starts the turn at once');
        self::assertSame([], $next->queuedPrompts());

        $row = $next->history[array_key_last($next->history)];
        self::assertSame(Role::User, $row->role, 'the announcement is a turn the agent reads');
        self::assertStringStartsWith(sprintf("[Background shell %s ('Launch drive-wave') exited with code 0", $id), $row->content);
        self::assertStringContainsString('wave booked', $row->content);

        $contents = array_map(static fn (Message $m): string => $m->content, $next->history);
        self::assertContains(sprintf("Background shell %s ('Launch drive-wave') exited with code 0.", $id), $contents);
    }

    public function testTwoShellsEndingOnOneTickShareOneTurn(): void
    {
        $chat = $this->chat();
        $first = $this->start('exit 0', 'First', self::OWNER);
        $second = $this->start('exit 4', 'Second', self::OWNER);
        $this->awaitEnded($first, $second);

        [$next] = $chat->update(new BackgroundTickMsg());

        $users = array_values(array_filter($next->history, static fn (Message $m): bool => $m->role === Role::User));
        self::assertCount(1, $users, 'one turn for both');
        self::assertStringContainsString($first, $users[0]->content);
        self::assertStringContainsString(sprintf("%s ('Second') exited with code 4", $second), $users[0]->content);
    }

    /**
     * Mid-turn the table may not yet hold the turn's own `ShellStop` marks
     * (a forked turn brings them home when it settles), so nothing is
     * announced until the turn is over; the poll stays armed meanwhile.
     */
    public function testABusyChatWaitsForTheTurnToEnd(): void
    {
        [$busy] = $this->chat('the first thing')->update(new KeyMsg(KeyType::Enter, ''));
        self::assertTrue($busy->inFlight, 'fixture: a turn is running');
        $id = $this->start('exit 0', 'Mid-turn job', self::OWNER);
        $this->awaitEnded($id);

        [$next] = $busy->update(new BackgroundTickMsg());

        self::assertSame($busy->queuedPrompts(), $next->queuedPrompts(), 'nothing queued mid-turn');
        self::assertSame(\count($busy->history), \count($next->history), 'no notice mid-turn');
        self::assertNotNull($next->subscriptions(), 'the shell is still pending, so the poll stays armed');
        self::assertSame([$id], array_column($this->registry->takeEnded(self::OWNER), 'id'), 'and it is still there to announce');
    }

    public function testAChatWithNoSessionAnnouncesNothing(): void
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()->withRoot($this->root);
        $workspace = WorkspaceContext::new(root: $this->root)->withService(BackgroundShellRegistry::class, $this->registry);
        $chat = new Chat(backend: $engine, workspace: $workspace);
        $id = $this->start('exit 0', 'Before any session', self::OWNER);
        $this->awaitEnded($id);

        self::assertNull($chat->subscriptions(), 'a chat bound to no session claims no shell');
        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        self::assertSame($chat, $next);
        self::assertNull($cmd);
    }

    public function testAnotherSessionsShellDoesNotWakeThisOne(): void
    {
        $chat = $this->chat();
        $id = $this->start('exit 0', 'Not mine', 'some-other-session');
        self::assertNull($chat->subscriptions(), 'a shell this session cannot see arms nothing');
        $this->awaitEnded($id);

        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        self::assertSame($chat, $next, 'nothing moved');
        self::assertNull($cmd);
    }

    public function testAShellTheModelStoppedIsNotAnnounced(): void
    {
        $chat = $this->chat();
        $id = $this->start('sleep 120', 'Stopped job', self::OWNER);
        $this->registry->stop($id, self::OWNER);

        self::assertNull($chat->subscriptions(), 'nothing left to tell');
        [$next, $cmd] = $chat->update(new BackgroundTickMsg());

        self::assertSame($chat, $next);
        self::assertNull($cmd);
    }

    private function chat(string $draft = ''): Chat
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()->withSessionId(self::OWNER)->withRoot($this->root);
        $workspace = WorkspaceContext::new(root: $this->root)->withService(BackgroundShellRegistry::class, $this->registry);

        return (new Chat(inputBuf: $draft, backend: $engine, workspace: $workspace))->withCurrentSessionId(self::OWNER);
    }

    private function start(string $command, string $label, string $owner): string
    {
        $started = $this->registry->start($command, $label, [], $owner);
        self::assertTrue($started['ok'], (string) ($started['error'] ?? ''));

        return (string) $started['shell']['id'];
    }

    private function awaitEnded(string ...$ids): void
    {
        $deadline = microtime(true) + 8.0;
        foreach ($ids as $id) {
            while (($this->registry->status($id)['state'] ?? null) === 'running') {
                if (microtime(true) >= $deadline) {
                    self::fail('the shell did not end within 8 s');
                }
                usleep(20_000);
            }
        }
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove($path . '/' . $entry);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }
}
