<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Dashboard\Keys\InputAction;
use SugarCraft\Dashboard\Keys\InputModel;
use SugarCraft\Dashboard\Keys\MouseChords;
use SugarCraft\Dashboard\Layout\FocusManager;

/**
 * The mouse half of the input funnel: Core decodes SGR mouse reports into
 * MouseMsg subclasses; MouseChords names each gesture a dashboard can bind,
 * and InputModel routes those names through the same dispatch table the
 * keyboard chords use — so a wheel step and a Tab land on the very same
 * focus action. Gestures with no meaning for the roster (release, motion,
 * side buttons) stay inert, and the keyboard surface is byte-unchanged by
 * the routing: its pins live in InputModelTest and KeyHintTest.
 */
final class MouseInputTest extends TestCase
{
    private function ring(): FocusManager
    {
        return (new FocusManager('root'))
            ->register('0')
            ->register('1')
            ->register('2');
    }

    public function testTheDefaultMouseTableIsTheChordDefaults(): void
    {
        self::assertSame(MouseChords::defaultActions(), InputModel::new()->mouseActions());
    }

    public function testWheelDownStepsTheRingForward(): void
    {
        $model = InputModel::new()->withFocus($this->ring());

        [$next, $effect] = $model->handle(new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press));

        self::assertSame(InputAction::FocusNext, $effect);
        self::assertSame('root', $next->focus()?->focusedId(), 'the first wheel step lands on the seeded root slot');
    }

    public function testWheelUpRetreatsTheRing(): void
    {
        $model = InputModel::new()->withFocus($this->ring());
        [$atPanel, $forward] = $model
            ->handle(new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press))[0]
            ->handle(new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press));
        self::assertSame(InputAction::FocusNext, $forward);
        self::assertSame('0', $atPanel->focus()?->focusedId());

        [$back, $effect] = $atPanel->handle(new MouseWheelMsg(1, 1, MouseButton::WheelUp, MouseAction::Press));

        self::assertSame(InputAction::FocusPrevious, $effect);
        self::assertSame('root', $back->focus()?->focusedId());
    }

    public function testLeftClickSelectsTheNextPanel(): void
    {
        $model = InputModel::new()->withFocus($this->ring());

        [$next, $effect] = $model->handle(new MouseClickMsg(2, 3, MouseButton::Left, MouseAction::Press));

        self::assertSame(InputAction::FocusNext, $effect);
        self::assertSame('root', $next->focus()?->focusedId());
    }

    public function testRightClickOpensThePalette(): void
    {
        [, $effect] = InputModel::new()->handle(new MouseClickMsg(2, 3, MouseButton::Right, MouseAction::Press));

        self::assertSame(InputAction::OpenPalette, $effect);
    }

    public function testMiddleClickRefreshes(): void
    {
        [, $effect] = InputModel::new()->handle(new MouseClickMsg(2, 3, MouseButton::Middle, MouseAction::Press));

        self::assertSame(InputAction::Refresh, $effect);
    }

    public function testReleaseMotionAndSideButtonsAreInert(): void
    {
        $model = InputModel::new()->withFocus($this->ring());

        foreach ([
            new MouseReleaseMsg(1, 1, MouseButton::Left, MouseAction::Release),
            new MouseMotionMsg(1, 1, MouseButton::None, MouseAction::Motion),
            new MouseClickMsg(1, 1, MouseButton::Backward, MouseAction::Press),
            new MouseClickMsg(1, 1, MouseButton::Forward, MouseAction::Press),
            new MouseMsg(1, 1, MouseButton::None, MouseAction::Press),
        ] as $gesture) {
            [$same, $effect] = $model->handle($gesture);

            self::assertNull($effect, $gesture::class . ' must not fire an action');
            self::assertSame($model, $same, 'an inert gesture answers the very same instance');
            self::assertNull($same->focus()?->focusedId(), 'an inert gesture must not spin the ring');
        }
    }

    public function testAWheelGestureCanBeRemapped(): void
    {
        $model = InputModel::new()->withMouseActions(['WheelUp' => 'refresh']);

        self::assertSame('refresh', $model->mouseActions()['WheelUp']);

        [, $effect] = $model->handle(new MouseWheelMsg(1, 1, MouseButton::WheelUp, MouseAction::Press));

        self::assertSame(InputAction::Refresh, $effect);
    }

    public function testAGestureCanBeBoundAway(): void
    {
        $model = InputModel::new()->withFocus($this->ring())->withMouseActions(['MouseLeft' => null]);

        self::assertNull($model->mouseActions()['MouseLeft']);

        [$same, $effect] = $model->handle(new MouseClickMsg(1, 1, MouseButton::Left, MouseAction::Press));

        self::assertNull($effect);
        self::assertSame($model, $same);
    }

    public function testAMouseChordCarriesTheHelpVerbTheHintPrints(): void
    {
        // The printed '?' hint's verb is routable from the mouse surface:
        // binding a gesture to 'help' dispatches through the very same
        // table the keyboard chord uses — the advertised help affordance
        // has a real binding behind it (finding sugar-dashboard-218 cure;
        // no DEFAULT gesture owns 'help' on purpose, see MouseChords).
        $model = InputModel::new()->withMouseActions(['MouseRight' => 'help']);

        [$shown, $effect] = $model->handle(new MouseClickMsg(2, 3, MouseButton::Right, MouseAction::Press));

        self::assertSame(InputAction::ShowHelp, $effect);
        self::assertTrue($shown->helpVisible());

        [, $keyLeg] = $shown->handle(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'));
        self::assertSame(InputAction::HideHelp, $keyLeg, 'mouse-opened help answers the printed ? affordance');
    }

    public function testRemappingRefusesUnknownChords(): void
    {
        $this->expectException(InvalidArgumentException::class);

        InputModel::new()->withMouseActions(['Nope' => 'quit']);
    }

    public function testRemappingRefusesUnknownActionIds(): void
    {
        $this->expectException(InvalidArgumentException::class);

        InputModel::new()->withMouseActions(['WheelUp' => 'warp.drive']);
    }

    public function testDerivationsCarryTheMouseTable(): void
    {
        $model = InputModel::new()
            ->withMouseActions(['WheelUp' => 'refresh'])
            ->withFocus($this->ring())
            ->withHelpVisible(true);

        self::assertSame('refresh', $model->mouseActions()['WheelUp']);
        self::assertSame('palette', $model->mouseActions()['MouseRight'], 'untouched gestures keep their defaults');
    }

    public function testConfigChordsParseIntoTokenAndAction(): void
    {
        self::assertSame(['WheelUp', 'refresh'], MouseChords::parse('WheelUp:refresh'));
        self::assertSame(['MouseLeft', 'focus.next'], MouseChords::parse(' MouseLeft : focus.next '));
    }

    public function testConfigChordParsingRefusesEveryMalformedShape(): void
    {
        $refused = 0;
        foreach (['WheelUp', 'Nope:quit', 'WheelUp:', 'WheelUp:refresh:extra'] as $chord) {
            try {
                MouseChords::parse($chord);
            } catch (InvalidArgumentException) {
                $refused++;
            }
        }

        self::assertSame(4, $refused, 'each malformed shape must throw at the boundary');
    }

    public function testTheChordRosterIsStable(): void
    {
        self::assertSame(
            ['MouseLeft', 'MouseRight', 'MouseMiddle', 'MouseRelease', 'WheelUp', 'WheelDown', 'MouseMotion'],
            MouseChords::allChords(),
        );
        self::assertTrue(MouseChords::isValidChord('WheelDown'));
        self::assertFalse(MouseChords::isValidChord('wheel_down'), 'chord names are case-sensitive');
        self::assertFalse(MouseChords::isValidChord(''));
    }

    public function testTokenForNamesEveryBindableGesture(): void
    {
        self::assertSame('WheelUp', MouseChords::tokenFor(new MouseWheelMsg(1, 1, MouseButton::WheelUp, MouseAction::Press)));
        self::assertSame('WheelDown', MouseChords::tokenFor(new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press)));
        self::assertSame('MouseLeft', MouseChords::tokenFor(new MouseClickMsg(1, 1, MouseButton::Left, MouseAction::Press)));
        self::assertSame('MouseRight', MouseChords::tokenFor(new MouseClickMsg(1, 1, MouseButton::Right, MouseAction::Press)));
        self::assertSame('MouseMiddle', MouseChords::tokenFor(new MouseClickMsg(1, 1, MouseButton::Middle, MouseAction::Press)));
        self::assertSame('MouseRelease', MouseChords::tokenFor(new MouseReleaseMsg(1, 1, MouseButton::Left, MouseAction::Release)));
        self::assertSame('MouseMotion', MouseChords::tokenFor(new MouseMotionMsg(1, 1, MouseButton::None, MouseAction::Motion)));
    }

    public function testTheKeyboardPathStillWorksThroughTheSharedDispatch(): void
    {
        [$model, $effect] = InputModel::new()->handle(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, 'q'));

        self::assertSame(InputAction::Quit, $effect);
        self::assertSame($model->bindings()->tokens('quit'), ['q']);
    }
}
