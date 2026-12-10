<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Dashboard\Keys\Category;
use SugarCraft\Dashboard\Keys\InputModel;
use SugarCraft\Dashboard\Keys\Key;
use SugarCraft\Dashboard\Keys\KeyIdentifier;
use SugarCraft\Dashboard\Keys\KeyMeta;
use PHPUnit\Framework\TestCase;

/**
 * P5-7 (D6): the rendering half of the README promise — "Keys\KeyRegistry is
 * the semantic-ID roster for status-bar and help rendering". The roster
 * classes (KeyMeta/Category) existed with zero producers; InputModel now
 * derives them from its live bindings, so a rebind that drops an action also
 * drops its hint line. KeyRegistry itself stays as-is — its static-registry
 * merge into sugar-core is plan row :105, not this step.
 */
final class KeyHintTest extends TestCase
{
    public function testHintsCoverEveryBoundActionAsLabelHelpPairsInRosterOrder(): void
    {
        $hints = InputModel::new()->keyHints();

        self::assertSame(
            [
                'Q quit the dashboard',
                '? toggle the key hints',
                'R refresh the panels',
                'Tab focus the next panel',
                'Shift+Tab focus the previous panel',
                'Ctrl+P open the command palette',
                'Ctrl+T cycle the theme',
            ],
            $hints,
        );
    }

    public function testHintsFollowTheRosterNotTheKeyboard(): void
    {
        // One line per ACTION, not per chord: focus.next carries three chords
        // but one hint, answering with its first binding's label.
        $model = InputModel::new()->withBindings(
            KeyBindings::new()->bind('quit', ['q'], 'exit')->bind('focus.next', ['tab', 'down'], 'cycle panels'),
        );

        self::assertSame(['Q exit', 'Tab cycle panels'], $model->keyHints());
    }

    public function testHelpRowsGroupByCategoryInDisplayOrder(): void
    {
        $rows = InputModel::new()->helpRows();

        self::assertSame(
            [
                '[' . Category::Navigation->label() . '] Tab: focus the next panel',
                '[' . Category::Navigation->label() . '] Shift+Tab: focus the previous panel',
                '[' . Category::Navigation->label() . '] Ctrl+P: open the command palette',
                '[' . Category::General->label() . '] Q: quit the dashboard',
                '[' . Category::General->label() . '] R: refresh the panels',
                '[' . Category::View->label() . '] ?: toggle the key hints',
                '[' . Category::View->label() . '] Ctrl+T: cycle the theme',
            ],
            $rows,
        );
    }

    public function testTheStatusStripNamesTheFocusedPanelAndLeadsWithTwoHints(): void
    {
        $idle = (new \SugarCraft\Dashboard\Layout\FocusManager('root'))->register('clock')->register('system');
        $model = InputModel::new()->withFocus($idle);

        self::assertSame('Focus: none (Q quit the dashboard  ? toggle the key hints)', $model->statusStrip());

        $focused = $model->withFocus($idle->focus('clock'));
        self::assertSame('Focus: clock (Q quit the dashboard  ? toggle the key hints)', $focused->statusStrip());
    }

    public function testTheStatusStripOmitsUnboundActions(): void
    {
        $model = InputModel::new()->withBindings(
            KeyBindings::new()->bind('focus.next', ['tab'], 'cycle panels'),
        );

        self::assertSame('Focus: none (Tab cycle panels)', $model->statusStrip());
    }

    public function testMetaIsConstructibleFromTheDashIdentifiers(): void
    {
        $meta = new KeyMeta(
            KeyIdentifier::focusNext(),
            new Key('tab'),
            'cycle panels forward',
            Category::Navigation->value,
        );

        self::assertSame('Tab', $meta->display());
        self::assertSame('[' . Category::Navigation->value . '] cycle panels forward', $meta->fullDescription());
    }

    public function testTheStaticKeyRegistryIsLeftUntouchedByTheInputModel(): void
    {
        // Independence pin: plan row :105 assigns KeyRegistry a merge-then-
        // delete fate in sugar-core; the P5-7 model must not deepen that
        // dependency. The roster walks InputModel::bindings() directly.
        $source = \file_get_contents(\dirname(__DIR__, 2) . '/src/Keys/InputModel.php');

        self::assertIsString($source);
        self::assertStringNotContainsString('KeyRegistry', $source);
    }
}
