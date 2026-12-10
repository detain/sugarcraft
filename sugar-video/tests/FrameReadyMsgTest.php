<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Msg\FrameReadyMsg;

/**
 * P3-3 async thumbnail carrier: sec + frame (null is an ordinary answer).
 *
 * @covers \SugarCraft\Video\Msg\FrameReadyMsg
 */
final class FrameReadyMsgTest extends TestCase
{
    public function testCarriesTheRequestedSecondAndTheDeliveredFrame(): void
    {
        $frame = new RgbFrame(str_repeat(chr(3), 12), 2, 2);
        $msg = new FrameReadyMsg(4.5, $frame);

        $this->assertInstanceOf(Msg::class, $msg);
        $this->assertSame(4.5, $msg->sec);
        $this->assertSame($frame, $msg->frame);
    }

    public function testNullFrameIsAnOrdinaryCarrierState(): void
    {
        $msg = new FrameReadyMsg(0.0, null);

        $this->assertSame(0.0, $msg->sec);
        $this->assertNull($msg->frame);
    }
}
