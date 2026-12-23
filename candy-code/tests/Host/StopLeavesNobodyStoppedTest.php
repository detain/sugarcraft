<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Whatever Stop and Esc end holds a lock here when it is ended. It is stopped
 * for that first, and a stopped process keeps its locks: were the loop to turn
 * before the kill, the next thing it did could wait for the lock, and nobody
 * would ever send the kill. That froze a server for good, on OPcache's lock.
 */
final class StopLeavesNobodyStoppedTest extends TestCase
{
    private string $dir;

    /** How many commands of the terminal have not answered yet. */
    private int $open = 0;

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !ProcessTree::available()) {
            self::markTestSkipped('needs pcntl_fork() and /proc');
        }
        $this->dir = sys_get_temp_dir() . '/cc_stop_locks_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/project', 0o700, true);
        mkdir($this->dir . '/workflows', 0o700, true);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    public function testATurnOnTheServer(): void
    {
        $host = $this->host();
        $host->submit('go');
        $this->endWhileItHoldsTheLock(static fn () => $host->cancel(), $host->pump(...));
        self::assertFalse($host->isBusy());
    }

    public function testAWorkflowRunOnTheServer(): void
    {
        file_put_contents($this->dir . '/workflows/ship.yaml', "name: ship\nstages:\n  - {name: build, prompt: go}\n");
        $host = $this->host();
        $host->submit('/workflow run --wait ship');
        $this->endWhileItHoldsTheLock(static fn () => $host->cancel(), $host->pump(...));
        self::assertFalse($host->isBusy());
    }

    public function testATurnInTheTerminal(): void
    {
        $this->pressEscEscOn('go');
    }

    public function testAShellCommandInTheTerminal(): void
    {
        $this->pressEscEscOn("!exec 9>>'{$this->dir}/lock'; flock 9; echo \$\$ > '{$this->dir}/holder'; sleep 20");
    }

    private function pressEscEscOn(string $line): void
    {
        [$chat, $cmd] = (new Chat(inputBuf: $line, backend: $this->backend()))->withSize(100, 30)->update(new KeyMsg(KeyType::Enter));
        $this->start($cmd);
        $this->endWhileItHoldsTheLock(static function () use ($chat): void {
            [$chat] = $chat->update(new KeyMsg(KeyType::Escape));
            [$chat] = $chat->update(new KeyMsg(KeyType::Escape));
            self::assertFalse($chat->inFlight);
        });
        $this->until(fn (): bool => $this->open === 0, null);
    }

    private function start(?\Closure $cmd): void
    {
        $msg = $cmd === null ? null : $cmd();
        if ($msg instanceof BatchMsg) {
            array_map($this->start(...), $msg->cmds);
        } elseif ($msg instanceof AsyncCmd) {
            ++$this->open;
            $over = function (): void {
                --$this->open;
            };
            $msg->promise->then($over, $over);
        }
    }

    /** @param (\Closure(): void)|null $each what the program does in every tick */
    private function endWhileItHoldsTheLock(\Closure $end, ?\Closure $each = null): void
    {
        $holder = fn (): int => (int) @file_get_contents($this->dir . '/holder');
        $this->until(static fn (): bool => $holder() > 0, $each);
        $lock = fopen($this->dir . '/lock', 'c');
        self::assertIsResource($lock);
        self::assertFalse(flock($lock, LOCK_EX | LOCK_NB), 'it holds the lock');

        $end();
        $this->until(static function () use ($holder, $lock): bool {
            if ((ProcessTree::stat($holder())['state'] ?? 'gone') === 'T') {
                self::fail('the loop turns while the holder of the lock is stopped');
            }

            return flock($lock, LOCK_EX | LOCK_NB);
        }, $each);
        fclose($lock);
        // The reap has its own few ticks.
        $this->until(static fn (): bool => ProcessTree::stat($holder()) === null, $each);
    }

    private function backend(): EngineBackend
    {
        $dir = $this->dir;

        return EngineBackend::new(new ScriptedProvider([static function (CompleteRequest $request) use ($dir): CompleteResponse {
            $lock = fopen($dir . '/lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                throw new \RuntimeException('no lock');
            }
            file_put_contents($dir . '/holder', (string) getmypid());
            // Nobody writes: the wait ends with the process.
            $pair = (array) stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_timeout($pair[0], 20);
            fread($pair[0], 1);

            return new CompleteResponse(content: 'done');
        }]), 'm')->withRoot($this->dir . '/project');
    }

    private function host(): SessionHost
    {
        $store = new EnhancedSessionStore($this->dir . '/session.db');
        $store->createSession('a', 'p', 'm');

        return SessionHost::new('a', WorkspaceContext::new(
            root: $this->dir . '/project',
            sessionStore: $store,
            backend: $this->backend(),
            workflowEngine: new WorkflowEngine(new WorkflowRegistry($this->dir . '/workflows'), new AgentWorkerPool(null, forkedExecutor: new EngineExecutor())),
        ), customCommands: []);
    }

    /**
     * @param \Closure(): bool $done
     * @param (\Closure(): void)|null $each
     */
    private function until(\Closure $done, ?\Closure $each): void
    {
        $met = false;
        $error = null;
        $poll = Loop::addPeriodicTimer(0.001, static function () use ($done, $each, &$met, &$error): void {
            try {
                $each === null || $each();
                $met = $done();
            } catch (\Throwable $e) {
                $error = $e;
            }
            if ($met || $error !== null) {
                Loop::stop();
            }
        });
        $guard = Loop::addTimer(15.0, static fn () => Loop::stop());
        Loop::run();
        Loop::cancelTimer($poll);
        Loop::cancelTimer($guard);
        if ($error instanceof \Throwable) {
            throw $error;
        }
        self::assertTrue($met, 'it came to that');
    }
}
