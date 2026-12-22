<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Workflow;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\WorkflowRunOnDisk;
use SugarCraft\Code\Tui\Runs\RunListState;
use SugarCraft\Code\Tui\Workflow\WorkflowViewKeys;

/** Whose the arrows are; what they do is {@see \SugarCraft\Code\Tests\App\WorkflowViewTest}'s. */
final class WorkflowViewKeysTest extends TestCase
{
    private WorkflowRunOnDisk $run;

    protected function setUp(): void
    {
        $this->run = new WorkflowRunOnDisk();
        $this->run->start('step-1', 'plan', says: 'Planning.');
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testTheStepListHasItsKeysOnlyWhileItIsWhatTheUserIsOn(): void
    {
        $chat = new Chat(backend: new EchoBackend());
        $main = App::new($this->createMock(ProviderInterface::class), 'm')->withChat($chat);
        $row = $this->run->openRow($chat->agentLive());
        $view = $main->openAgentView($row);
        $claimed = static fn (App $app): array => array_values(array_filter(['up', 'down', 'alt+n', 'alt+p', 'enter', 'escape', 'h'], static fn (string $key): bool => WorkflowViewKeys::claims($key, $app)));

        self::assertSame([], $claimed($main));
        self::assertSame(['up', 'down', 'alt+n', 'alt+p'], $claimed($view));
        self::assertSame(['alt+n', 'alt+p'], $claimed($view->withChat($chat->withDraft('a draft', 7))));
        self::assertSame([], $claimed($view->withAgentViewLeader(true)), 'the key after Ctrl+X is its chord');
        self::assertSame([], $claimed($view->withRunList(RunListState::open($view->runEntries()))));
        self::assertNull(WorkflowViewKeys::handle('down', $main));
    }
}
