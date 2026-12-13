<?php

/**
 * Test suite guarding the pump's mouse routing opt-in (BO #18).
 *
 * The pump runs an attached handler first, then — and only when the host
 * gave the frame an absolute top row through withMouseFrameTop() — routes
 * a left press or a wheel notch to the prompt's own handleMouseRow() /
 * handleMouseScroll() arms. Without the opt-in the old handler-only
 * behavior is byte-for-byte what it was; with it, a click that submits
 * ends the run, and every ignored shape (release, drag, right button,
 * sideways wheel, chrome row, out-of-frame row) leaves the pump spinning
 * until a real terminator arrives.
 */

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Input\Event;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\Event\MouseEvent;
use SugarCraft\Input\KeyModifier;
use SugarCraft\Readline\MultiSelectPrompt;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\ReadlineResult;
use SugarCraft\Readline\SelectionPrompt;
use SugarCraft\Readline\Tests\Support\MouseFeedDriver;

final class ReadlineMouseRouteTest extends TestCase
{
    /** @var list<string> */
    private const FRUITS = ['Apple', 'Banana', 'Cherry', 'Date'];

    public function testOptedInClickOnARowEndsTheRunWithTheRowCommitted(): void
    {
        // The frame starts at absolute row 1; choices paint from frame
        // row 2, so a press on terminal row 5 is the third choice — the
        // routed submit ends the run without any keystroke.
        $result = $this->driveMousePump(
            [self::mousePress(5, 5)],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );

        $this->assertTrue($result->prompt->isSubmitted());
        $this->assertSame('Cherry', $result->value);
    }

    public function testClicksAreInertWithoutTheFrameTopOptIn(): void
    {
        // Same geometry, no opt-in: the press must not even aim, so the
        // run only ends on the following Enter — which commits the
        // un-moved first row.
        $result = $this->driveMousePump(
            [self::mousePress(5, 5), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            null,
        );

        $this->assertSame('Apple', $result->value);
    }

    public function testAttachedHandlerRunsAlongsideTheRouting(): void
    {
        $seen = [];
        $readline = (new Readline(new MouseFeedDriver([self::mousePress(5, 5)])))
            ->onMouse(static function (MouseEvent $event) use (&$seen): void {
                $seen[] = $event->y;
            })
            ->withMouseFrameTop(1);

        $result = $this->runOn($readline, SelectionPrompt::new('Fruits:', self::FRUITS));

        $this->assertSame([5], $seen, 'the handler sees the event the pump routed');
        $this->assertSame('Cherry', $result->value, 'and routing still happened');
    }

    public function testHandlerFiresEvenWithoutTheOptIn(): void
    {
        // The pre-existing registration stays exactly as advertised:
        // handlers ADD to the pump, opt-in or not.
        $seen = 0;
        $readline = (new Readline(new MouseFeedDriver([self::mousePress(5, 5), self::keyboardEnter()])))
            ->onMouse(static function (MouseEvent $event) use (&$seen): void {
                $seen++;
            });

        $result = $this->runOn($readline, SelectionPrompt::new('Fruits:', self::FRUITS));

        $this->assertSame(1, $seen);
        $this->assertSame('Apple', $result->value, 'but nothing was routed');
    }

    public function testWheelNotchesMoveTheCursorThroughThePrompt(): void
    {
        $result = $this->driveMousePump(
            [
                self::mouseWheel(97, 4, 9),
                self::mouseWheel(97, 4, 9),
                self::keyboardEnter(),
            ],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );

        $this->assertTrue($result->prompt->isSubmitted());
        $this->assertSame('Cherry', $result->value, 'two notches down aim the third choice');
    }

    public function testUpNotchAtTheTopIsHarmlessAndKeepsSpinning(): void
    {
        $result = $this->driveMousePump(
            [self::mouseWheel(96, 4, 9), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );

        $this->assertSame('Apple', $result->value, 'clamped up stays on the first row');
    }

    public function testReleasesDragsRightClicksAndSidewaysWheelsRiseToNothing(): void
    {
        $ignored = [
            'release' => new MouseEvent(5, 5, MouseEvent::BUTTON_LEFT, MouseEvent::ACTION_RELEASE, KeyModifier::none()),
            'drag'    => new MouseEvent(5, 5, MouseEvent::BUTTON_LEFT, MouseEvent::ACTION_DRAG, KeyModifier::none()),
            'right'   => self::mousePress(5, 5, MouseEvent::BUTTON_RIGHT),
            'sideways'=> self::mouseWheel(98, 5, 5),
        ];

        foreach ($ignored as $label => $noise) {
            $result = $this->driveMousePump(
                [$noise, self::keyboardEnter()],
                SelectionPrompt::new('Fruits:', self::FRUITS),
                1,
            );
            $this->assertSame('Apple', $result->value, $label . ' must not aim or commit a row');
        }
    }

    public function testChromeAndOutOfFrameClicksAreBenign(): void
    {
        $bar = $this->driveMousePump(
            [self::mousePress(5, 2), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );
        $this->assertSame('Apple', $bar->value, 'the label row carries no choice');

        $below = $this->driveMousePump(
            [self::mousePress(5, 99), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );
        $this->assertSame('Apple', $below->value, 'a row under the painted choices does nothing');

        $above = $this->driveMousePump(
            [self::mousePress(5, 0), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );
        $this->assertSame('Apple', $above->value, 'events above the frame top are not ours');
    }

    public function testClickThroughThePumpTogglesMultiSelectMarks(): void
    {
        // The multi frame keeps a hint row extra: choices start at frame
        // row 3, so with a top of 0 the presses on rows 3 and 4 mark the
        // first two choices before the Enter commits them.
        $result = $this->driveMousePump(
            [self::mousePress(4, 3), self::mousePress(4, 4), self::keyboardEnter()],
            MultiSelectPrompt::new('Fruits:', self::FRUITS),
            0,
        );

        $this->assertTrue($result->prompt->isSubmitted());
        $this->assertSame(['Apple', 'Banana'], $result->value);
    }

    public function testKeyboardFlowsUnaffectedByTheOptIn(): void
    {
        $result = $this->driveMousePump(
            [self::mouseWheel(97, 4, 9), self::mouseWheel(97, 4, 9), self::keyboardEnter()],
            SelectionPrompt::new('Fruits:', self::FRUITS),
            1,
        );

        $this->assertSame('Cherry', $result->value, 'the wheel replaces the need for arrow keys');
    }

    public function testMouseFrameTopIsAnImmutableKnob(): void
    {
        $plain = new Readline();

        $this->assertNotSame($plain, $plain->withMouseFrameTop(1));
        $this->assertNotSame($plain, $plain->withMouseFrameTop(1)->withMouseFrameTop(null));
    }

    /**
     * @param list<Event> $events
     */
    private function driveMousePump(array $events, object $prompt, ?int $frameTop): ReadlineResult
    {
        $readline = new Readline(new MouseFeedDriver($events));
        if ($frameTop !== null) {
            $readline = $readline->withMouseFrameTop($frameTop);
        }

        return $this->runOn($readline, $prompt);
    }

    private function runOn(Readline $readline, object $prompt): ReadlineResult
    {
        $output = \fopen('php://memory', 'w+');
        $this->assertIsResource($output);
        try {
            return $readline->run($prompt, $output);
        } finally {
            \fclose($output);
        }
    }

    private static function mousePress(int $x, int $y, int $button = MouseEvent::BUTTON_LEFT): MouseEvent
    {
        return new MouseEvent($x, $y, $button, MouseEvent::ACTION_PRESS, KeyModifier::none());
    }

    private static function mouseWheel(int $code, int $x, int $y): MouseEvent
    {
        // The decoder normalizes wheel notches to button codes 96 (up) and
        // 97 (down); 98 is sideways and must never move a row cursor.
        return new MouseEvent($x, $y, $code, MouseEvent::ACTION_SCROLL, KeyModifier::none());
    }

    private static function keyboardEnter(): KeyEvent
    {
        return new KeyEvent('Enter', KeyModifier::none(), "\r");
    }
}
