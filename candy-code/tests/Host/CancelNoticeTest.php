<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Host\CancelNotice;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Support\DrivesWorkflowRunsTrait;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;
use SugarCraft\Code\Tui\MessagePicker\OpenMessagePickerMsg;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * A workflow cancelled by a person: the screen says which stages still run and
 * how to end them, and that does end them, in a terminal and on a server.
 */
final class CancelNoticeTest extends TestCase
{
    use DrainsSharedLoopTrait;
    use DrivesPlansTrait;
    use DrivesWorkflowRunsTrait;

    /** An engine whose agents wait for the loop's next turn, as a model does. */
    private function waiting(): WorkflowEngine
    {
        file_put_contents($this->root . '/workflows/saved.yaml', "name: saved\nstages:\n  - {name: build, prompt: build}\n  - {name: say, always: true, prompt: say}\n  - {name: log, always: true, prompt: log}\n");
        $this->observer = static function (string $reached): void {
            if (str_starts_with($reached, 'run ') && \Fiber::getCurrent() !== null) {
                Loop::get()->stop();
                \Fiber::suspend();
            }
        };

        return $this->engine();
    }

    /** Run the loop until the next agent waits, or $until holds. */
    private function turn(?\Closure $until = null): void
    {
        $loop = Loop::get();
        $watch = $loop->addPeriodicTimer(0.01, static function () use ($until, $loop): void {
            if ($until?->__invoke() === true) {
                $loop->stop();
            }
        });
        $limit = $loop->addTimer(10.0, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($watch);
        $loop->cancelTimer($limit);
    }

    private static function escapeTwice(Chat $chat): Chat
    {
        [$once] = $chat->update(new KeyMsg(KeyType::Escape, ''));
        [$twice] = $once->update(new KeyMsg(KeyType::Escape, ''));

        return $twice;
    }

    private static function newestRow(Chat $chat): string
    {
        $rows = array_column($chat->history, 'content');

        return (string) end($rows);
    }

    public function testEscapeEscapeCancelsTheRunAndOnceMoreItsClosingStages(): void
    {
        [$running, $cmd] = $this->submitWorkflowCommand(new Chat(inputBuf: '/workflow run saved', workflowEngine: $this->waiting(), backend: new EchoBackend()));
        $landed = null;
        $cmd()->promise->then(static function ($msg) use (&$landed): void {
            $landed = $msg;
        });
        $this->turn();

        $cancelled = self::escapeTwice($running);
        self::assertSame(Lang::t('chat.workflow.cancelled_closing', ['stages' => '`say`, `log`', 'minutes' => '5']), self::newestRow($cancelled));

        $this->turn();
        self::assertSame(['build', 'say'], $this->prompts());
        $ended = self::escapeTwice($cancelled);
        self::assertSame(Lang::t('chat.workflow.closing_ended'), self::newestRow($ended));

        $this->turn(static function () use (&$landed): bool {
            return $landed !== null;
        });
        [$settled] = $ended->update($landed);
        self::assertSame(['build', 'say'], $this->prompts(), '"log" is not run');
        self::assertStringContainsString("Workflow 'saved' cancelled", self::newestRow($settled));

        $idle = self::escapeTwice($settled);
        self::assertSame(self::newestRow($settled), self::newestRow($idle), 'the presses have their old meaning again');
    }

    /** All tabs share one engine; the presses of another tab are about that tab. */
    public function testOnlyTheChatThatCancelledTheRunEndsItsClosingStages(): void
    {
        $engine = $this->waiting();
        [$running, $cmd] = $this->submitWorkflowCommand(new Chat(inputBuf: '/workflow run saved', workflowEngine: $engine, backend: new EchoBackend()));
        $landed = null;
        $cmd()->promise->then(static function ($msg) use (&$landed): void {
            $landed = $msg;
        });
        $this->turn();
        $cancelled = self::escapeTwice($running);
        $this->turn();

        [$once] = (new Chat(workflowEngine: $engine, backend: new EchoBackend()))->update(new KeyMsg(KeyType::Escape, ''));
        [$other, $cmd] = $once->update(new KeyMsg(KeyType::Escape, ''));
        self::assertSame([], $other->history);
        self::assertNotNull($cmd);
        self::assertInstanceOf(OpenMessagePickerMsg::class, $cmd());

        // The chat that did still can, also after something was typed in it.
        [$typed] = $cancelled->update(new KeyMsg(KeyType::Char, '!'));
        [$typed] = $typed->update(new KeyMsg(KeyType::Backspace, ''));
        self::assertSame(Lang::t('chat.workflow.closing_ended'), self::newestRow(self::escapeTwice($typed)));
        $this->turn(static function () use (&$landed): bool {
            return $landed !== null;
        });
        self::assertSame(['build', 'say'], $this->prompts());
    }

    /** The session stays taken, or a client could not cancel a second time. */
    public function testASessionIsHeldByTheClosingStagesUntilTheSecondCancel(): void
    {
        $host = SessionHost::new('s', WorkspaceContext::new(backend: new EchoBackend(), workflowEngine: $this->waiting()), customCommands: []);
        $said = static fn (): string => implode("\n", array_map(static fn (Message $m): string => $m->content, $host->history()));
        self::assertSame(TurnTicket::HANDLED, $host->submit('/workflow run saved')->admitted);
        $this->turn();

        self::assertTrue($host->cancel());
        self::assertTrue($host->isBusy());
        self::assertStringContainsString('`say`, `log`', $said());
        $this->turn();
        self::assertSame(['build', 'say'], $this->prompts());

        self::assertTrue($host->cancel());
        self::assertFalse($host->isBusy());
        $this->turn(static fn (): bool => str_contains($said(), "Workflow 'saved' cancelled"));
        self::assertStringContainsString("Workflow 'saved' cancelled", $said());
        self::assertSame(['build', 'say'], $this->prompts());
    }

    /** Nobody could end them after that, and they would hold the engine for every other session. */
    public function testAForcedCloseEndsTheClosingStagesToo(): void
    {
        $hub = SessionHub::new(WorkspaceContext::new(backend: new EchoBackend(), workflowEngine: $this->waiting()));
        $over = static fn (SessionHost $host): \Closure => static fn (): bool => str_contains(implode("\n", array_column($host->history(), 'content')), "Workflow 'saved' cancelled");
        $one = $hub->create('one');
        $one->submit('/workflow run saved');
        $this->turn();

        self::assertTrue($hub->close('one', force: true));
        $this->turn($over($one));
        self::assertSame(['build'], $this->prompts(), 'no closing stage is run');

        $other = $hub->create('two');
        $other->submit('/workflow run saved');
        $this->turn();
        self::assertTrue($other->isBusy());
        self::assertSame(['build', 'build'], $this->prompts(), 'the engine is free');
        $hub->closeAll();
        $this->turn($over($other));
        self::assertSame(['build', 'build'], $this->prompts());
    }

    /** A session that has just asked for a run of its own, and has not heard yet that the engine is taken. */
    public function testAnotherSessionsCancelLeavesThemAlone(): void
    {
        $hub = SessionHub::new(WorkspaceContext::new(backend: new EchoBackend(), workflowEngine: $this->waiting()));
        $one = $hub->create('one');
        $one->submit('/workflow run saved');
        $this->turn();

        $hub->create('two')->submit('/workflow run saved');
        self::assertTrue($hub->close('two', force: true));
        self::assertStringNotContainsString('`say`', implode('', array_column($one->history(), 'content')));
        self::assertTrue($one->cancel());
        $this->turn();
        self::assertSame(['build', 'say'], $this->prompts());

        $hub->create('three')->submit('/workflow run saved');
        self::assertTrue($hub->close('three', force: true));
        $this->turn();
        self::assertSame(['build', 'say', 'log'], $this->prompts(), 'the first session\'s closing stages go on');
        $hub->closeAll();
    }

    /** Left alone they finish, and the session is free again. */
    public function testTheSessionIsFreeOnceTheClosingStagesAreDone(): void
    {
        $host = SessionHost::new('s', WorkspaceContext::new(backend: new EchoBackend(), workflowEngine: $this->waiting()), customCommands: []);
        $host->submit('/workflow run saved');
        $this->turn();
        $host->cancel();
        $this->turn();
        $this->turn();
        $this->turn(static fn (): bool => !$host->isBusy());

        self::assertFalse($host->isBusy());
        self::assertSame(['build', 'say', 'log'], $this->prompts());
    }

    public function testThereIsNothingToSayWithoutARun(): void
    {
        foreach ([null, CancellationSource::new()] as $of) {
            self::assertNull(CancelNotice::closing(null, $of));
            self::assertNull(CancelNotice::closing($this->engine(), $of));
            self::assertFalse(CancelNotice::endClosing(null, $of));
            self::assertFalse(CancelNotice::endClosing($this->engine(), $of));
        }
    }
}
