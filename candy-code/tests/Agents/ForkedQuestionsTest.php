<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Agents\ForkedQuestions;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\PermissionAskRelay;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The questions of forked agents as the process that has the user puts them:
 * one at a time, each known apart, each answer to the agent that asked. The
 * whole way from a session is in {@see \SugarCraft\Code\Tests\Host\WorkflowRunInTheSessionTest}.
 */
final class ForkedQuestionsTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    private string $dir;

    private ForkedQuestions $questions;

    private CancellationSource $run;

    /** @var array<string, PermissionAskRelay> by agent id */
    private array $relays = [];

    /** @var array<string, int> by agent id */
    private array $pids = [];

    /** @var list<PendingAsk> as they were put */
    private array $put = [];

    /** @var list<array{0: string, 1: bool}> the id of each settled question, and whether it was withdrawn */
    private array $settled = [];

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl_fork()');
        }
        $this->dir = sys_get_temp_dir() . '/cc_forked_questions_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0o700);
        $this->run = CancellationSource::new();
        $this->questions = new ForkedQuestions(function (PermissionAsked|PermissionResolved $event): void {
            if ($event instanceof PermissionAsked) {
                $this->put[] = $event->ask;
            } else {
                $this->settled[] = [$event->askId, $event->cancelled];
            }
        }, 'default', $this->dir, $this->run);
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        foreach ($this->relays as $id => $relay) {
            $relay->close();
            @unlink($this->dir . '/' . $id);
        }
        @rmdir($this->dir);
    }

    /** Two providers that number their calls alike, and so ask the same thing. */
    public function testTheQuestionsArePutOneByOneAndEachAnswerGoesToItsAgent(): void
    {
        $this->agent('left');
        $this->agent('right');
        $this->until(fn (): bool => $this->questions->isAsking('left') && $this->questions->isAsking('right'));
        self::assertCount(1, $this->put, 'the other one waits');

        $first = (string) $this->put[0]->askedBy()?->agentName;
        $this->put[0]->reply(PermissionReply::Once, byUser: true);
        self::assertFalse($this->questions->isAsking($first));
        $this->until(fn (): bool => \count($this->put) === 2);
        $second = (string) $this->put[1]->askedBy()?->agentName;
        $this->put[1]->reply(PermissionReply::Reject, 'not this one', byUser: true);

        self::assertEqualsCanonicalizing(['left', 'right'], [$first, $second]);
        self::assertSame('once', $this->verdictOf($first));
        self::assertSame('reject', $this->verdictOf($second));
        self::assertNotSame($this->put[0]->askId, $this->put[1]->askId, 'a client knows a question by its id');
        self::assertSame([[$this->put[0]->askId, false], [$this->put[1]->askId, false]], $this->settled);
    }

    public function testTheQuestionOfAnAgentThatIsOverIsWithdrawnAndTheNextOnePut(): void
    {
        $this->agent('left');
        $this->agent('right');
        $this->until(fn (): bool => $this->questions->isAsking('left') && $this->questions->isAsking('right'));
        $over = (string) $this->put[0]->askedBy()?->agentName;

        $this->questions->ended($over);

        self::assertSame([[$this->put[0]->askId, true]], $this->settled);
        self::assertFalse($this->questions->isAsking($over));
        self::assertSame('unanswered', $this->verdictOf($over));
        $this->questions->poll();
        self::assertCount(2, $this->put);
        self::assertNotSame($over, $this->put[1]->askedBy()?->agentName);
    }

    /** The user refused a call and stopped the run: that agent ends, and the other one is refused unseen. */
    public function testARefusalThatStopsTheRunIsTheLastQuestionPut(): void
    {
        $this->agent('left');
        $this->agent('right');
        $this->until(fn (): bool => $this->questions->isAsking('left') && $this->questions->isAsking('right'));
        $first = (string) $this->put[0]->askedBy()?->agentName;

        StopAtRefusal::begin($this->run);
        $this->put[0]->reply(PermissionReply::Reject, byUser: true);
        $this->questions->poll();

        self::assertCount(1, $this->put);
        self::assertCount(1, $this->settled);
        self::assertSame('reject, told to stop', $this->verdictOf($first));
        self::assertSame('reject, told to stop', $this->verdictOf($first === 'left' ? 'right' : 'left'), 'refused unseen is not done either');
    }

    /** What a forked child does with the questions of its siblings: they are not its to read. */
    public function testAChildLetsGoOfTheOthers(): void
    {
        $this->agent('left');
        $this->until(fn (): bool => $this->questions->isAsking('left'));

        $this->questions->leaveToParent();

        self::assertFalse($this->questions->isAsking('left'));
        self::assertNull($this->relays['left']->readStream());
        self::assertSame([], $this->settled);
    }

    // ── fixtures ───────────────────────────────────────────────────────

    /** An agent in a child of this process that asks once and leaves the answer in a file. */
    private function agent(string $name): void
    {
        $relay = PermissionAskRelay::open();
        self::assertNotNull($relay);
        $pid = $this->forkTracked();
        self::assertNotSame(-1, $pid);
        if ($pid === 0) {
            foreach ($this->relays as $other) {
                $other->close();
            }
            $verdict = ($relay->childApprover())(new ToolCall('call_0', 'Bash', ['command' => 'echo hello']), HookResult::ask('Bash?'));
            file_put_contents($this->dir . '/' . $name . '.tmp', ($verdict->reply?->value ?? 'unanswered') . (StopAtRefusal::timesHeard() > 0 ? ', told to stop' : ''));
            rename($this->dir . '/' . $name . '.tmp', $this->dir . '/' . $name);
            ForkedChild::exitNow();
        }
        $this->pids[$name] = $pid;
        $this->relays[$name] = $relay;
        $this->questions->forked(new SubAgent(id: $name, agent: RosterAgent::named($name), task: 'ask'), $relay);
    }

    /** @param \Closure(): bool $done */
    private function until(\Closure $done): void
    {
        while (true) {
            $this->questions->poll();
            if ($done()) {
                return;
            }
            $read = array_values(array_filter(array_map(static fn (PermissionAskRelay $relay): mixed => $relay->readStream(), $this->relays)));
            $write = $except = null;
            self::assertNotFalse(stream_select($read, $write, $except, 30));
            self::assertNotSame([], $read, 'no agent asked');
        }
    }

    private function verdictOf(string $name): string
    {
        $status = 0;
        pcntl_waitpid($this->pids[$name], $status);

        return (string) file_get_contents($this->dir . '/' . $name);
    }
}
