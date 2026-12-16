<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Transcript;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\ActivityRuns;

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

    private static function call(string $id, string $name = 'grep'): Message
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
            self::call('c1'),
            self::call('c2', 'bash'),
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
            $runs = ActivityRuns::runs([self::call('a'), $breaker, self::call('b')]);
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
        self::assertSame([], ActivityRuns::runs([Message::user('x'), self::call('a')]));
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
        $base = [self::call('c1'), self::call('c2')];
        $grown = [...$base, self::call('c3'), Message::toolRunning(new ToolCall('bash', [], 'c4'))];

        self::assertSame('group.c1', ActivityRuns::runs($base)[0]->key);
        self::assertSame('group.c1', ActivityRuns::runs($grown)[0]->key);
        self::assertSame([3], ActivityRuns::runs($grown)[0]->running);
    }

    public function testHiddenRowsNeitherJoinNorBreak(): void
    {
        $hidden = Message::user('step record')->withUserVisible(false);
        $runs = ActivityRuns::runs([self::call('a'), $hidden, self::call('b')]);

        self::assertCount(1, $runs);
        self::assertSame([0, 2], $runs[0]->members);
    }

    public function testACompressedSectionMarkerBreaksARun(): void
    {
        self::assertSame([], ActivityRuns::runs([self::call('a'), self::call('b')], [1]));
    }

    public function testErrorsAndCallsThatNeverRanAreCountedApart(): void
    {
        $runs = ActivityRuns::runs([
            Message::assistant('')->withToolResults([ToolResult::error('bash', 'exit 1', 'c1')]),
            Message::assistant('')->withToolResults([ToolResult::denied('bash', \SugarCraft\Code\Permissions\DenialKind::Refused, 'no', 'c2')]),
            self::call('c3'),
        ]);

        self::assertSame(1, $runs[0]->errors);
        self::assertSame(1, $runs[0]->stopped);
        self::assertSame(3, $runs[0]->calls);
    }

    public function testVerboseOutputTurnsGroupingOff(): void
    {
        $history = [self::call('a'), self::call('b')];
        self::assertCount(1, ActivityRuns::forDisplay($history));

        SessionSettings::apply(['expandToolOutput' => true]);
        UiSettings::forget();
        self::assertSame([], ActivityRuns::forDisplay($history));
    }

    public function testNewestResultRunNamesTheGroupCtrlOOpens(): void
    {
        $history = [self::call('a'), self::call('b'), Message::assistant('done'), self::call('c'), self::call('d')];
        $runs = ActivityRuns::runs($history);

        self::assertSame('group.c', ActivityRuns::newestResultRun($history, $runs)?->key);
        self::assertNull(ActivityRuns::newestResultRun([...$history, Message::assistant('ok'), self::call('e')], ActivityRuns::runs([...$history, Message::assistant('ok'), self::call('e')])));
    }
}
