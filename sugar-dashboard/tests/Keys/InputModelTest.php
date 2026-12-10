<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Dashboard\Keys\InputAction;
use SugarCraft\Dashboard\Keys\InputModel;
use SugarCraft\Dashboard\Layout\FocusManager;
use PHPUnit\Framework\TestCase;

/**
 * P5-7 (D6): the input model the gap list named ("keyboard and mouse
 * input, help and key hints") — the piece examples/dashboard-live.php
 * hand-rolls as an if-chain of raw rune comparisons. The model turns Core
 * KeyMsgs into semantic actions over a chord roster (sugar-core
 * Keys\KeyBindings), applies focus moves to the ring internally, and hands
 * everything else to the host as effects. Default chords follow the worked
 * demo's conventions; the model hard-wires nothing a host cannot rebind.
 */
final class InputModelTest extends TestCase
{
    private function ring(): FocusManager
    {
        return (new FocusManager('root'))
            ->register('0')
            ->register('1')
            ->register('2');
    }

    public function testTheDefaultRosterFollowsTheWorkedDemoConventions(): void
    {
        $model = InputModel::new();

        self::assertSame(['q'], $model->bindings()->tokens('quit'));
        self::assertSame(['?'], $model->bindings()->tokens('help'));
        self::assertSame(['r', 'f5'], $model->bindings()->tokens('refresh'));
        self::assertSame(['tab', 'down', 'right'], $model->bindings()->tokens('focus.next'));
        self::assertSame(['shift+tab', 'up', 'left'], $model->bindings()->tokens('focus.prev'));
        self::assertSame(['ctrl+p'], $model->bindings()->tokens('palette'));
        self::assertSame(['ctrl+t'], $model->bindings()->tokens('toggle.theme'));
        self::assertSame([], $model->bindings()->tokens('nonexistent.action'));
    }

    public function testTheActionRosterIsClosedToTheDefaultSurface(): void
    {
        self::assertSame(
            ['quit', 'help', 'refresh', 'focus.next', 'focus.prev', 'palette', 'toggle.theme'],
            InputModel::new()->bindings()->actions(),
        );
    }

    public function testAPlainCharIsIdleEvenWhenOtherActionsAreBoundElsewhere(): void
    {
        $model = InputModel::new();
        [$same, $effect] = $model->handle(new KeyMsg(KeyType::Char, 'x'));

        self::assertNull($effect);
        self::assertSame($model, $same, 'handle() is total: a miss answers the very same instance');
    }

    public function testTheQChordQuit(): void
    {
        [$model, $effect] = InputModel::new()->handle(new KeyMsg(KeyType::Char, 'q'));

        self::assertSame(InputAction::Quit, $effect);
    }

    public function testInterruptAndQuitMessagesAnswerTheirOwnEffects(): void
    {
        [, $interrupted] = InputModel::new()->handle(new \SugarCraft\Core\Msg\InterruptMsg());
        self::assertSame(InputAction::Quit, $interrupted);

        [, $quit] = InputModel::new()->handle(new \SugarCraft\Core\Msg\QuitMsg());
        self::assertSame(InputAction::Quit, $quit);
    }

    public function testFocusChordsAdvanceAndRetreatTheRingInternally(): void
    {
        // FocusManager's documented contract (P3-11 era): a fresh manager
        // seeds the root id but focuses NOTHING; the first step lands on the
        // root slot, the next on the first registered panel. The model must
        // apply that traversal to its own ring, not a private cursor.
        $model = InputModel::new()->withFocus($this->ring());
        self::assertNull($model->focus()?->focusedId(), 'a fresh manager focuses nothing');

        [$next, $effect] = $model->handle(new KeyMsg(KeyType::Tab));
        self::assertSame(InputAction::FocusNext, $effect);
        self::assertSame('root', $next->focus()?->focusedId(), 'the first Tab lands on the seeded root slot');

        [$twice, $twiceEffect] = $next->handle(new KeyMsg(KeyType::Down));
        self::assertSame(InputAction::FocusNext, $twiceEffect, 'the arrows are focus.next chords too');
        self::assertSame('0', $twice->focus()?->focusedId(), 'the next step enters the first registered panel');

        [$prev, $prevEffect] = $twice->handle(new KeyMsg(KeyType::Tab, shift: true));
        self::assertSame(InputAction::FocusPrevious, $prevEffect);
        self::assertSame('root', $prev->focus()?->focusedId(), 'Shift+Tab retreats through the ring');

        [$unfocused, $noRing] = InputModel::new()->handle(new KeyMsg(KeyType::Right));
        self::assertSame(InputAction::FocusNext, $noRing, 'the intent is reported even without a ring');
        self::assertNull($unfocused->focus());
    }

    public function testNonFocusActionsLeaveTheRingUntouched(): void
    {
        $model = InputModel::new()->withFocus($this->ring());

        [$advanced, $effect] = $model->handle(new KeyMsg(KeyType::Char, 'q'));

        self::assertSame(InputAction::Quit, $effect);
        self::assertNull($advanced->focus()?->focusedId(), 'quit must not spin the ring');
    }

    public function testHelpChordTogglesTheHelpSurface(): void
    {
        [$shown, $showEffect] = InputModel::new()->handle(new KeyMsg(KeyType::Char, '?'));
        self::assertSame(InputAction::ShowHelp, $showEffect);
        self::assertTrue($shown->helpVisible());

        [$hidden, $hideEffect] = $shown->handle(new KeyMsg(KeyType::Char, '?'));
        self::assertSame(InputAction::HideHelp, $hideEffect);
        self::assertFalse($hidden->helpVisible());

        [$closed, $closedEffect] = $hidden->handle(new KeyMsg(KeyType::Escape));
        self::assertNull($closedEffect, 'with help already hidden, escape is idle');
        self::assertFalse($closed->helpVisible());

        [, $openEscapeEffect] = $shown->handle(new KeyMsg(KeyType::Escape));
        self::assertSame(InputAction::HideHelp, $openEscapeEffect, 'escape closes an open help sheet');
    }

    public function testRefreshPaletteAndThemeChordsSurfacesEffectsForTheHost(): void
    {
        [, $refresh] = InputModel::new()->handle(new KeyMsg(KeyType::Char, 'r'));
        self::assertSame(InputAction::Refresh, $refresh);

        [, $functionKey] = InputModel::new()->handle(new KeyMsg(KeyType::F5));
        self::assertSame(InputAction::Refresh, $functionKey);

        [, $palette] = InputModel::new()->handle(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        self::assertSame(InputAction::OpenPalette, $palette);

        [, $theme] = InputModel::new()->handle(new KeyMsg(KeyType::Char, 't', ctrl: true));
        self::assertSame(InputAction::ToggleTheme, $theme);
    }

    public function testAHostRosterReplacesTheDefaultsWholesale(): void
    {
        $bindings = KeyBindings::new()
            ->bind('quit', ['x'], 'exit the dashboard')
            ->bind('refresh', ['r'], 'reload the panels');

        $model = InputModel::new()->withBindings($bindings);

        self::assertSame($bindings, $model->bindings());

        [, $legacy] = $model->handle(new KeyMsg(KeyType::Char, 'q'));
        self::assertNull($legacy, 'the default q chord is gone once the host owns the roster');

        [, $rebound] = $model->handle(new KeyMsg(KeyType::Char, 'x'));
        self::assertSame(InputAction::Quit, $rebound);
    }

    public function testUnknownActionChordsAreIdle(): void
    {
        $model = InputModel::new()->withBindings(
            KeyBindings::new()->bind('warp.drive', ['g'], 'not a dashboard action'),
        );

        [, $effect] = $model->handle(new KeyMsg(KeyType::Char, 'g'));

        self::assertNull($effect);
    }

    public function testTheModelIsImmutableThroughItsDerivers(): void
    {
        $model = InputModel::new();

        self::assertNotSame($model, $model->withFocus($this->ring()));
        self::assertNotSame($model, $model->withBindings(KeyBindings::new()));
        self::assertNotSame($model, $model->withHelpVisible(true));
        self::assertFalse($model->helpVisible(), 'the root model never mutates behind a deriver');
    }

    public function testEveryDefaultActionCarriesHelp(): void
    {
        $bindings = InputModel::new()->bindings();

        foreach ($bindings->actions() as $action) {
            self::assertNotSame('', $bindings->help($action), "action {$action} ships without help text");
        }
    }
}
