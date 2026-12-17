<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\MouseAction as CoreAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Mouse\PrimitiveAction;
use SugarCraft\Mouse\MouseEvent;
use SugarCraft\Mouse\Zones\Zone;

final class MouseEventTest extends TestCase
{
    public function testPressFactorySetsCorrectFields(): void
    {
        $event = MouseEvent::press(1, 2, 3);

        self::assertSame(1, $event->x);
        self::assertSame(2, $event->y);
        self::assertSame(3, $event->button);
        self::assertSame(PrimitiveAction::Press, $event->action);
    }

    public function testPressFactoryDefaultButton(): void
    {
        $event = MouseEvent::press(5, 6);
        self::assertSame(0, $event->button);
    }

    public function testReleaseFactorySetsCorrectFields(): void
    {
        $event = MouseEvent::release(1, 2, 3);

        self::assertSame(1, $event->x);
        self::assertSame(2, $event->y);
        self::assertSame(3, $event->button);
        self::assertSame(PrimitiveAction::Release, $event->action);
    }

    public function testReleaseFactoryDefaultButton(): void
    {
        $event = MouseEvent::release(5, 6);
        self::assertSame(0, $event->button);
    }

    public function testDragFactorySetsCorrectFields(): void
    {
        $event = MouseEvent::drag(1, 2, 3);

        self::assertSame(1, $event->x);
        self::assertSame(2, $event->y);
        self::assertSame(3, $event->button);
        self::assertSame(PrimitiveAction::Drag, $event->action);
    }

    public function testDragFactoryDefaultButton(): void
    {
        $event = MouseEvent::drag(5, 6);
        self::assertSame(0, $event->button);
    }

    public function testScrollFactorySetsCorrectFields(): void
    {
        // Scroll events use the button field to encode scroll direction.
        $event = MouseEvent::scroll(3, 4, 2);

        self::assertSame(3, $event->x);
        self::assertSame(4, $event->y);
        self::assertSame(2, $event->button);
        self::assertSame(PrimitiveAction::Scroll, $event->action);
    }

    public function testScrollFactoryDefaultButton(): void
    {
        $event = MouseEvent::scroll(3, 4);
        self::assertSame(0, $event->button);
    }

    /**
     * fromMouseEvent() button leg — the exhaustive table: every X10 number
     * PrimitiveAction spells maps to its named core button. Striking or
     * re-pointing any arm reddens this pin.
     */
    public function testFromMouseEventMapsEverySpelledButton(): void
    {
        $table = [
            PrimitiveAction::BUTTON_LEFT => MouseButton::Left,
            PrimitiveAction::BUTTON_MIDDLE => MouseButton::Middle,
            PrimitiveAction::BUTTON_RIGHT => MouseButton::Right,
            PrimitiveAction::BUTTON_WHEEL_UP => MouseButton::WheelUp,
            PrimitiveAction::BUTTON_WHEEL_DOWN => MouseButton::WheelDown,
        ];

        foreach ($table as $x10 => $expected) {
            $msg = MouseEvent::fromMouseEvent(new MouseEvent(4, 9, $x10, PrimitiveAction::Press));
            self::assertSame($expected, $msg->button, "X10 button $x10");
            self::assertSame(4, $msg->x);
            self::assertSame(9, $msg->y);
        }
    }

    /**
     * No silent fallback on the inverse leg: a button number this package
     * never spells cannot name a core button, so the bridge throws (the
     * forward bridge's lenient Left default is a wire-decoder convenience,
     * not a contract to reuse here).
     */
    public function testFromMouseEventRejectsUnspelledButton(): void
    {
        foreach ([3, 66, -1] as $bogus) {
            $this->expectException(\InvalidArgumentException::class);
            MouseEvent::fromMouseEvent(new MouseEvent(1, 1, $bogus, PrimitiveAction::Press));
        }
    }

    /**
     * fromMouseEvent() action leg — each primitive action becomes the
     * concrete core message type carrying the matching wire action, with
     * Scroll emitted in the exact shape core's own reader produces
     * (MouseWheelMsg with action Press, direction in the button).
     */
    public function testFromMouseEventSelectsConcreteMessageTypes(): void
    {
        $press = MouseEvent::fromMouseEvent(MouseEvent::press(1, 2, 0));
        self::assertInstanceOf(MouseClickMsg::class, $press);
        self::assertSame(CoreAction::Press, $press->action);

        $release = MouseEvent::fromMouseEvent(MouseEvent::release(1, 2, 2));
        self::assertInstanceOf(MouseReleaseMsg::class, $release);
        self::assertSame(CoreAction::Release, $release->action);
        self::assertSame(MouseButton::Right, $release->button);

        $drag = MouseEvent::fromMouseEvent(MouseEvent::drag(1, 2, 1));
        self::assertInstanceOf(MouseMotionMsg::class, $drag);
        self::assertSame(CoreAction::Motion, $drag->action);
        self::assertSame(MouseButton::Middle, $drag->button);

        $scroll = MouseEvent::fromMouseEvent(MouseEvent::scroll(1, 2, PrimitiveAction::BUTTON_WHEEL_DOWN));
        self::assertInstanceOf(MouseWheelMsg::class, $scroll);
        self::assertSame(CoreAction::Press, $scroll->action, 'core fills wheel reports with Press; the type is the discriminator');
        self::assertSame(MouseButton::WheelDown, $scroll->button);
    }

    /**
     * Round-trip: fromMouseEvent is the exact inverse of
     * Zone::toMouseEvent() across the full action × spelled-button grid.
     * This is the exhaustive pin — a drifted arm in either bridge breaks an
     * entry here, and the coordinates survive unchanged.
     */
    public function testFromMouseEventRoundTripsThroughToMouseEvent(): void
    {
        $buttons = [
            PrimitiveAction::BUTTON_LEFT,
            PrimitiveAction::BUTTON_MIDDLE,
            PrimitiveAction::BUTTON_RIGHT,
            PrimitiveAction::BUTTON_WHEEL_UP,
            PrimitiveAction::BUTTON_WHEEL_DOWN,
        ];

        foreach (PrimitiveAction::cases() as $action) {
            foreach ($buttons as $button) {
                $event = new MouseEvent(7, 3, $button, $action);
                $translated = Zone::toMouseEvent(MouseEvent::fromMouseEvent($event));
                self::assertSame($event->x, $translated->x);
                self::assertSame($event->y, $translated->y);
                self::assertSame($event->button, $translated->button, "button round trip for {$action->name}/$button");
                self::assertSame($action, $translated->action, "action round trip for {$action->name}/$button");
            }
        }
    }
}
