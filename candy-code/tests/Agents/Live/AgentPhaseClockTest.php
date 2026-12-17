<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AgentPhaseClock;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Hooks\HookClock;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\AgentViewHeader;

/**
 * A delegated run's time per phase: the child-side clock that charges it, the
 * parent-side fold that keeps it, and the Agent View header that shows it.
 */
final class AgentPhaseClockTest extends TestCase
{
    private float $now = 100.0;

    private float $hooks = 0.0;

    public function testEachPhaseAccumulatesItsOwnTime(): void
    {
        $clock = $this->clock();

        $this->now += 2.0;                 // the first request, before any byte
        $clock->streamed();
        $this->now += 3.0;                 // streaming the reply
        $clock->toolStarted();
        $this->now += 4.0;                 // the tool
        $clock->toolFinished();
        $this->now += 1.0;                 // the next request
        $clock->requestSent();
        $this->now += 0.5;
        $clock->streamed();
        $this->now += 1.5;

        $this->assertSame([
            SubAgentActivity::STAT_WAIT_SECONDS => 3.5,
            SubAgentActivity::STAT_STREAM_SECONDS => 4.5,
            SubAgentActivity::STAT_TOOL_SECONDS => 4.0,
            SubAgentActivity::STAT_HOOK_SECONDS => 0.0,
            SubAgentActivity::STAT_PARENT_SECONDS => 0.0,
        ], $clock->seconds());
    }

    public function testHookTimeInsideAToolIsTakenOutOfTheTool(): void
    {
        $clock = $this->clock();
        $clock->toolStarted();
        $this->now += 5.0;
        $this->hooks += 1.25;              // PreToolUse and PostToolUse inside the span
        $clock->toolFinished();

        $seconds = $clock->seconds();
        $this->assertSame(3.75, $seconds[SubAgentActivity::STAT_TOOL_SECONDS]);
        $this->assertSame(1.25, $seconds[SubAgentActivity::STAT_HOOK_SECONDS]);
    }

    public function testAFrameWriteIsChargedToTheParentAndThePhaseResumes(): void
    {
        $clock = $this->clock();
        $clock->streamed();
        $this->now += 1.0;
        $returned = $clock->during(SubAgentActivity::STAT_PARENT_SECONDS, function (): string {
            $this->now += 2.0;             // the parent is not draining the socket

            return 'written';
        });
        $this->now += 1.0;

        $this->assertSame('written', $returned);
        $this->assertSame(SubAgentActivity::STAT_STREAM_SECONDS, $clock->phase(), 'the interrupted phase resumes');
        $seconds = $clock->seconds();
        $this->assertSame(2.0, $seconds[SubAgentActivity::STAT_STREAM_SECONDS]);
        $this->assertSame(2.0, $seconds[SubAgentActivity::STAT_PARENT_SECONDS]);
    }

    public function testOverlappingToolsStayInTheToolPhaseUntilTheLastEnds(): void
    {
        $clock = $this->clock();
        $clock->toolStarted();
        $clock->toolStarted();
        $this->now += 1.0;
        $clock->toolFinished();
        $this->assertSame(SubAgentActivity::STAT_TOOL_SECONDS, $clock->phase());
        $this->now += 1.0;
        $clock->toolFinished();
        $this->assertSame(SubAgentActivity::STAT_WAIT_SECONDS, $clock->phase());
        $this->assertSame(2.0, $clock->seconds()[SubAgentActivity::STAT_TOOL_SECONDS]);
    }

    public function testAByteDuringAToolDoesNotEndTheTool(): void
    {
        $clock = $this->clock();
        $clock->toolStarted();
        $clock->streamed();

        $this->assertSame(SubAgentActivity::STAT_TOOL_SECONDS, $clock->phase());
    }

    public function testTheHookClockTotalsTimeAcrossChainsAndThrows(): void
    {
        $before = HookClock::spent();
        $this->assertSame('ok', HookClock::measure(static function (): string {
            // A spin, not a sleep: the chain only has to take measurable time.
            $until = hrtime(true) + 1_000_000;
            while (hrtime(true) < $until) {
            }

            return 'ok';
        }));
        try {
            HookClock::measure(static function (): never {
                throw new \RuntimeException('hook threw');
            });
        } catch (\RuntimeException) {
        }

        $this->assertGreaterThan($before, HookClock::spent());
    }

    public function testTheParentFoldKeepsTheNewestTotalsAndAnOlderFrameKeepsThem(): void
    {
        $first = $this->frame(2, [SubAgentActivity::STAT_WAIT_SECONDS => 1.0, SubAgentActivity::STAT_TOOL_SECONDS => 2.0]);
        $state = AgentLiveState::fromActivity($first, 10.0);
        $this->assertSame(1.0, $state->phases[SubAgentActivity::STAT_WAIT_SECONDS]);
        $this->assertSame(0.0, $state->phases[SubAgentActivity::STAT_HOOK_SECONDS], 'every phase is present once any is');

        $state = $state->apply($this->frame(3, [SubAgentActivity::STAT_WAIT_SECONDS => 4.0, SubAgentActivity::STAT_TOOL_SECONDS => 2.5]), 11.0);
        $this->assertSame(4.0, $state->phases[SubAgentActivity::STAT_WAIT_SECONDS]);
        $this->assertSame(2.5, $state->phases[SubAgentActivity::STAT_TOOL_SECONDS]);

        $state = $state->apply($this->frame(4, []), 12.0);
        $this->assertSame(4.0, $state->phases[SubAgentActivity::STAT_WAIT_SECONDS], 'a frame without phases keeps the last ones');
    }

    public function testTheAgentViewHeaderShowsThePhasesAndDropsThemFirst(): void
    {
        $state = AgentLiveState::fromActivity($this->frame(2, [
            SubAgentActivity::STAT_WAIT_SECONDS => 12.0,
            SubAgentActivity::STAT_STREAM_SECONDS => 3.25,
            SubAgentActivity::STAT_TOOL_SECONDS => 75.0,
            SubAgentActivity::STAT_HOOK_SECONDS => 0.7,
            SubAgentActivity::STAT_PARENT_SECONDS => 0.0,
        ], step: 3), 10.0);
        $phases = Lang::t('tui.agent_view.phases', ['wait' => '12s', 'stream' => '3.2s', 'tool' => '1:15', 'hook' => '0.7s', 'parent' => '0.0s']);
        $this->assertSame($phases, AgentViewHeader::phases($state));

        $wide = self::plain(AgentViewHeader::render('coder', $state, [], 200, Theme::dark(), 0, 20.0));
        $this->assertStringContainsString($phases, $wide);

        $narrow = self::plain(AgentViewHeader::render('coder', $state, [], 70, Theme::dark(), 0, 20.0));
        $this->assertStringNotContainsString($phases, $narrow, 'the longest figure goes first on a narrow row');
        $this->assertStringContainsString(Lang::t('tui.agent_view.step', ['step' => 3]), $narrow);

        $none = AgentLiveState::fromActivity($this->frame(2, []), 10.0);
        $this->assertSame('', AgentViewHeader::phases($none), 'a run whose frames carried no phases shows none');
    }

    private function clock(): AgentPhaseClock
    {
        return AgentPhaseClock::new(fn (): float => $this->now, fn (): float => $this->hooks);
    }

    /**
     * @param array<string, float> $phases
     */
    private function frame(int $seq, array $phases, int $step = 1): SubAgentActivity
    {
        return new SubAgentActivity(
            SubAgentActivity::OP_PROGRESS,
            'run_a',
            'coder',
            '',
            $seq,
            '',
            parentCallId: 'tc_1',
            stats: ['step' => $step, 'startedAt' => 5.0] + $phases,
        );
    }

    private static function plain(string $painted): string
    {
        return (string) preg_replace('/\e\[[0-9;:]*m|\e\]8;;[^\a]*\a|[\x{F0000}-\x{10FFFF}]/u', '', $painted);
    }
}
