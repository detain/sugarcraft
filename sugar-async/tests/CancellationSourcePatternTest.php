<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;

/**
 * The polled pattern surface of CancellationSource: the soft boundary stop,
 * the named unit cancels drained once each, the steer mailbox with delivery
 * receipts, and the detach shape of a registered listener. Hard-cancel state
 * and callback firing are pinned by CancellationTokenTest.
 */
final class CancellationSourcePatternTest extends TestCase
{
    public function testSoftCancelIsVisibleAndDoesNotMarkHardCancelled(): void
    {
        $source = new CancellationSource();

        $source->cancelSoft();

        self::assertTrue($source->isSoftCancelled());
        self::assertFalse($source->isCancelled(), 'a boundary stop never fires the token');
        self::assertFalse($source->token()->isCancelled());
    }

    public function testHardCancelSubsumesTheSoftStop(): void
    {
        $source = new CancellationSource();
        $source->cancelSoft();
        $source->cancel();

        self::assertTrue($source->isCancelled());
        self::assertTrue($source->isSoftCancelled(), 'hard wins over soft');
    }

    public function testToolCancelIsQueuedOnceAndDrainedOldestFirst(): void
    {
        $source = new CancellationSource();
        $source->cancelTool('call_b');
        $source->cancelTool('call_a');
        $source->cancelTool('call_a');

        self::assertSame(['call_b', 'call_a'], $source->takeToolCancels());
        self::assertSame([], $source->takeToolCancels(), 'each request is delivered once');
    }

    public function testToolCancelIgnoresEmptyAndRemembersTheIdAfterDrain(): void
    {
        $source = new CancellationSource();
        $source->cancelTool('');

        self::assertSame([], $source->takeToolCancels());

        $source->cancelTool('call_x');
        $source->takeToolCancels();

        self::assertTrue($source->isToolCancelled('call_x'), 'the map survives the drain');
        self::assertFalse($source->isToolCancelled('call_y'));

        $source->cancelTool('call_x');
        self::assertSame([], $source->takeToolCancels(), 'a repeat costs nothing');
    }

    public function testAgentCancelCarriesTheCallIdAndIsQueuedOncePerAgent(): void
    {
        $source = new CancellationSource();
        $source->cancelAgent('', 'call_x');
        $source->cancelAgent('agent_1', '');

        self::assertSame([], $source->takeAgentCancels(), 'an empty id on either side is ignored');

        $source->cancelAgent('agent_1', 'call_a');
        $source->cancelAgent('agent_1', 'call_b');

        self::assertSame([['agentId' => 'agent_1', 'callId' => 'call_a']], $source->takeAgentCancels());
        self::assertTrue($source->isAgentCancelled('agent_1'));
        self::assertFalse($source->isAgentCancelled('agent_2'));
    }

    public function testSteerIsAcceptedInOrderWithFreshIdsAndDrainedOnce(): void
    {
        $source = new CancellationSource();

        self::assertNull($source->steer('   '), 'blank text is dropped');

        $first = $source->steer('use the short name');
        $second = $source->steer('and skip the tests', interrupt: true);

        self::assertSame('st_1', $first);
        self::assertSame('st_2', $second, 'the sequence never reuses an id');

        self::assertSame(
            [
                ['steerId' => 'st_1', 'text' => 'use the short name', 'interrupt' => false],
                ['steerId' => 'st_2', 'text' => 'and skip the tests', 'interrupt' => true],
            ],
            $source->takeSteers(),
        );
        self::assertSame([], $source->takeSteers(), 'each note is delivered once');
    }

    public function testANoteTheProgramWroteSaysSo(): void
    {
        $source = new CancellationSource();
        $id = $source->steer('the build finished', notice: true);

        self::assertSame([['steerId' => $id, 'text' => 'the build finished', 'interrupt' => false, 'notice' => true]], $source->takeSteers());
    }

    public function testSteerIsDroppedAfterAStopWasAskedFor(): void
    {
        $source = new CancellationSource();
        $source->cancelSoft();

        self::assertNull($source->steer('too late'), 'a winding-down turn is not steered into');

        $hard = new CancellationSource();
        $hard->cancel();

        self::assertNull($hard->steer('also too late'));
    }

    public function testSteerReceiptsAreRecordedByDeliveryStep(): void
    {
        $source = new CancellationSource();
        self::assertSame([], $source->acknowledgedSteers());

        $id = $source->steer('note');
        $source->acknowledgeSteer((string) $id, 4);

        self::assertSame(['st_1' => 4], $source->acknowledgedSteers());
    }

    public function testAnUnsubscribedListenerNeverRuns(): void
    {
        $source = new CancellationSource();
        $calls = 0;
        $subscription = $source->onCancel(static function () use (&$calls): void {
            $calls++;
        });

        $subscription->unsubscribe();
        $source->cancel();

        self::assertSame(0, $calls);
    }

    public function testAListenerRegisteredAfterTheCancelRunsAtOnce(): void
    {
        $source = new CancellationSource();
        $source->cancel();
        $calls = 0;

        $source->onCancel(static function () use (&$calls): void {
            $calls++;
        });

        self::assertSame(1, $calls);
    }
}
