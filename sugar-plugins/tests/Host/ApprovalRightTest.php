<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Host\ApprovalRight;

final class ApprovalRightTest extends TestCase
{
    /** The host reads these words off the wire, so they are part of the contract. */
    public function testTheWireWords(): void
    {
        self::assertSame(['none', 'open', 'named'], \array_column(ApprovalRight::cases(), 'value'));
    }

    public function testTheLowestRightWinsInAnyOrder(): void
    {
        self::assertSame(ApprovalRight::Named, ApprovalRight::lowest(ApprovalRight::Named, ApprovalRight::Named));
        self::assertSame(ApprovalRight::Open, ApprovalRight::lowest(ApprovalRight::Named, ApprovalRight::Open));
        self::assertSame(ApprovalRight::Open, ApprovalRight::lowest(ApprovalRight::Open, ApprovalRight::Named));
        self::assertSame(ApprovalRight::None, ApprovalRight::lowest(ApprovalRight::Named, ApprovalRight::None, ApprovalRight::Open));
    }

    public function testNobodyHasNoRight(): void
    {
        self::assertSame(ApprovalRight::None, ApprovalRight::lowest());
    }
}
