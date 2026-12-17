<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\ActivityRun;
use SugarCraft\Code\Tui\Transcript\ActivityRuns;
use SugarCraft\Code\Tui\Transcript\StepNarration;

/**
 * The one grouping law the painter, Chat's Ctrl+O and the shell's row walk
 * share: which rows fold into one activity summary row.
 *
 * @internal
 */
final class ActivityRunsTest extends TestCase
{
    protected function tearDown(): void
    {
        SessionSettings::reset();
        UiSettings::forget();
    }

    private static function toolTurn(string $id, string $name = 'grep'): Message
    {
        return Message::assistant('')->withToolResults([ToolResult::ok($name, 'out', $id)]);
    }

    private static function thought(string $text): Message
    {
        return Message::assistant('', null, $text);
    }

    public function testConsecutiveCallsAndThoughtOnlyTurnsFormOneRun(): void
    {
        $runs = ActivityRuns::runs([
            Message::user('go'),
            self::thought('first I look'),
            self::toolTurn('c1'),
            self::toolTurn('c2', 'bash'),
        ]);

        self::assertCount(1, $runs);
        self::assertSame([1, 2, 3], $runs[0]->members);
        self::assertSame(1, $runs[0]->thoughts);
        self::assertSame(2, $runs[0]->calls);
        self::assertSame(['grep' => 1, 'bash' => 1], $runs[0]->tools);
    }

    public function testProseUserRowsAndNoticesBreakARun(): void
    {
        foreach ([
            'prose' => Message::assistant('Here is what I found.'),
            'user' => Message::user('and?'),
            'notice' => Message::notice('a notice'),
            'error turn' => Message::assistant('boom')->withError(),
        ] as $label => $breaker) {
            $runs = ActivityRuns::runs([self::toolTurn('a'), $breaker, self::toolTurn('b')]);
            self::assertSame([], $runs, $label . ' splits two lone calls, and a lone call never groups');
        }
    }

    public function testAThoughtWithProseStaysWithItsProse(): void
    {
        $withProse = Message::assistant('The answer is 4.', null, 'adding');
        self::assertFalse(ActivityRuns::isMember($withProse), 'its prose is the separator; the thought stays inline');
        self::assertTrue(ActivityRuns::isMember(self::thought('only thinking')));
    }

    public function testALoneItemIsNotGrouped(): void
    {
        self::assertSame([], ActivityRuns::runs([Message::user('x'), self::toolTurn('a')]));
        self::assertSame([], ActivityRuns::runs([self::thought('hmm')]));
    }

    public function testAThoughtAndItsCallAreTwoItems(): void
    {
        $row = Message::assistant('', null, 'check')->withToolResults([ToolResult::ok('clock', 'noon', 'c1')]);
        $runs = ActivityRuns::runs([$row]);

        self::assertCount(1, $runs);
        self::assertSame('group.' . Renderer::thoughtKey('check'), $runs[0]->key, 'the first painted line keys the group');
    }

    public function testTheKeyIsStableAsTheRunGrows(): void
    {
        $base = [self::toolTurn('c1'), self::toolTurn('c2')];
        $grown = [...$base, self::toolTurn('c3'), Message::toolRunning(new ToolCall('bash', [], 'c4'))];

        self::assertSame('group.c1', ActivityRuns::runs($base)[0]->key);
        self::assertSame('group.c1', ActivityRuns::runs($grown)[0]->key);
        self::assertSame([3], ActivityRuns::runs($grown)[0]->running);
    }

    public function testHiddenRowsNeitherJoinNorBreak(): void
    {
        $hidden = Message::user('step record')->withUserVisible(false);
        $runs = ActivityRuns::runs([self::toolTurn('a'), $hidden, self::toolTurn('b')]);

        self::assertCount(1, $runs);
        self::assertSame([0, 2], $runs[0]->members);
    }

    public function testTheModelsHiddenStepProseSplitsARun(): void
    {
        // The engine's real shape: the step's prose lives on its hidden step
        // record. It is painted, so the run on either side of it splits.
        $prose = Message::assistant('Config written. Now the two sources.')
            ->withToolCalls([new ToolCall('Write', [], 'w3')])
            ->withStepId('s_t_2')
            ->withUserVisible(false);
        $runs = ActivityRuns::runs([
            self::toolTurn('a1'), self::toolTurn('a2'),
            $prose,
            self::toolTurn('b1'), self::toolTurn('b2'),
        ]);

        self::assertCount(2, $runs);
        self::assertSame([0, 1], $runs[0]->members);
        self::assertSame([3, 4], $runs[1]->members);
    }

    public function testLiveStepProseSplitsARun(): void
    {
        $runs = ActivityRuns::runs([
            self::toolTurn('a1'), self::toolTurn('a2'),
            StepNarration::liveRow('Now the sources.'),
            self::toolTurn('b1'), self::toolTurn('b2'),
        ]);

        self::assertSame([[0, 1], [3, 4]], array_map(static fn(ActivityRun $run): array => $run->members, $runs));
    }

    public function testSteersNoticesAndBackgroundDeliveriesAreNeverFoldedAndSplitARun(): void
    {
        foreach ([
            // The rows HandlesPromptQueue writes, from the same strings.
            'steer' => Message::user(Lang::t('host.turn.steered', ['step' => 3, 'text' => 'also check the tests']))->withUiOnly(),
            'notice' => Message::notice('Instruction file loaded'),
            'background delivery' => Message::user(Lang::t('chat.background.delivered', ['step' => 4]))->withUiOnly(),
        ] as $label => $row) {
            self::assertFalse(ActivityRuns::isMember($row), $label . ' is never folded into a group');
            $runs = ActivityRuns::runs([
                self::toolTurn('a1'), self::toolTurn('a2'),
                $row,
                self::toolTurn('b1'), self::toolTurn('b2'),
            ]);
            self::assertSame([[0, 1], [3, 4]], array_map(static fn(ActivityRun $run): array => $run->members, $runs), $label . ' splits the run');
        }
    }

    public function testACompressedSectionMarkerBreaksARun(): void
    {
        self::assertSame([], ActivityRuns::runs([self::toolTurn('a'), self::toolTurn('b')], [1]));
    }

    public function testErrorsAndCallsThatNeverRanAreCountedApart(): void
    {
        $runs = ActivityRuns::runs([
            Message::assistant('')->withToolResults([ToolResult::error('bash', 'exit 1', 'c1')]),
            Message::assistant('')->withToolResults([ToolResult::denied('bash', \SugarCraft\Code\Permissions\DenialKind::Refused, 'no', 'c2')]),
            self::toolTurn('c3'),
        ]);

        self::assertSame(1, $runs[0]->errors);
        self::assertSame(1, $runs[0]->stopped);
        self::assertSame(3, $runs[0]->calls);
    }

    public function testVerboseOutputTurnsGroupingOff(): void
    {
        $history = [self::toolTurn('a'), self::toolTurn('b')];
        self::assertCount(1, ActivityRuns::forDisplay($history));

        SessionSettings::apply(['expandToolOutput' => true]);
        UiSettings::forget();
        self::assertSame([], ActivityRuns::forDisplay($history));
    }

    public function testNewestResultRunNamesTheGroupCtrlOOpens(): void
    {
        $history = [self::toolTurn('a'), self::toolTurn('b'), Message::assistant('done'), self::toolTurn('c'), self::toolTurn('d')];
        $runs = ActivityRuns::runs($history);

        self::assertSame('group.c', ActivityRuns::newestResultRun($history, $runs)?->key);
        self::assertNull(ActivityRuns::newestResultRun([...$history, Message::assistant('ok'), self::toolTurn('e')], ActivityRuns::runs([...$history, Message::assistant('ok'), self::toolTurn('e')])));
    }

    /**
     * The run value: its first member anchors the header, membership is by
     * history index, and only two or more items (thoughts plus calls) fold.
     */
    public function testARunKnowsItsAnchorItsMembersAndWhetherItFolds(): void
    {
        $run = new ActivityRun('group.t1', [3, 4, 6], [6], 1, 2, 0, 0, ['grep' => 2]);
        self::assertSame(3, $run->first());
        self::assertTrue($run->has(4));
        self::assertFalse($run->has(5), 'an index between members is not one');
        self::assertTrue($run->grouped());

        $single = new ActivityRun('group.c1', [2], [], 0, 1, 0, 0, ['grep' => 1]);
        self::assertFalse($single->grouped(), 'a lone call renders as before');
        self::assertTrue((new ActivityRun('group.t2', [2], [], 1, 1, 0, 0, ['clock' => 1]))->grouped(), 'a thought and its call are two items');
    }
}
