<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Discord;

use CandyCode\Bundles\Discord\Discord\Buttons;
use PHPUnit\Framework\TestCase;

/**
 * Grammar pins for the same-chat text fallback parser (docs/SPEC.md §7.5).
 *
 * Owner ruling D-3(b) (candy-discord-031): the verdict word is REQUIRED —
 * a bare `/approve <askId>` is not an answer and must parse to null so the
 * router refuses it with the usage line instead of defaulting to `once`.
 */
final class ButtonsApproveGrammarTest extends TestCase
{
    public function testExplicitOnceVerdictParses(): void
    {
        self::assertSame(['askId' => 'ask_9', 'verdict' => 'once'], Buttons::parseTextApprove('/approve ask_9 once'));
    }

    public function testExplicitAlwaysVerdictParses(): void
    {
        self::assertSame(['askId' => 'ask_9', 'verdict' => 'always'], Buttons::parseTextApprove('/approve ask_9 always'));
    }

    public function testDenyVerdictMapsToRejectAndIsCaseInsensitive(): void
    {
        self::assertSame(['askId' => 'ask_9', 'verdict' => 'reject'], Buttons::parseTextApprove(' /APPROVE ask_9 DENY '));
    }

    public function testBareApproveWithIdButNoVerdictIsNotAnAnswer(): void
    {
        // D-3(b): a missing verdict must never resolve to a silent affirmative.
        self::assertNull(Buttons::parseTextApprove('/approve ask_9'));
    }

    public function testBareApproveWithoutIdIsNotAnAnswer(): void
    {
        self::assertNull(Buttons::parseTextApprove('/approve'));
    }

    public function testUnknownVerdictIsNotAnAnswer(): void
    {
        self::assertNull(Buttons::parseTextApprove('/approve ask_9 maybe'));
    }

    public function testProseIsNotAnAnswer(): void
    {
        self::assertNull(Buttons::parseTextApprove('please approve this'));
    }
}
