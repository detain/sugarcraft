<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\NavStack\Breadcrumb;
use SugarCraft\NavStack\NavKeyMap;
use SugarCraft\NavStack\NavStack;

/**
 * The keyboard integration end to end: a chord arrives, the active map
 * recognises it, and the NS-16 intent family moves — with render() as
 * the only thing that acknowledges. The law under test is the pairing:
 * handleKey() returns TRUE exactly when the chord matched AND the bar
 * has a visible crumb to act on; unclaimed keys and matched chords on a
 * nothing-visible bar fall through with FALSE (sugar-navstack-010
 * flipped the old claim-at-idle contract).
 */
final class BreadcrumbHandleKeyTest extends TestCase
{
    private function crumbStack(): NavStack
    {
        $stack = NavStack::new();
        $stack->push('Home');
        $stack->push('Sub');
        $stack->push('Leaf');

        return $stack;
    }

    /** A rendered bar whose frame carries all three crumbs. */
    private function shownBar(): Breadcrumb
    {
        $bar = Breadcrumb::new();
        $bar->render($this->crumbStack());

        return $bar;
    }

    /** Re-render the same stack so the raw intent is acknowledged. */
    private function shownFocus(Breadcrumb $bar): ?int
    {
        $bar->render($this->crumbStack());

        return $bar->focusedIndex();
    }

    public function testDefaultChordsDriveTheWholeFocusFamily(): void
    {
        $bar = $this->shownBar();

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Right)));
        $this->assertSame(0, $this->shownFocus($bar));

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::End)));
        $this->assertSame(2, $this->shownFocus($bar));

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Left)));
        $this->assertSame(1, $this->shownFocus($bar));

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Home)));
        $this->assertSame(0, $this->shownFocus($bar));
    }

    public function testFreshLeftStartsAtTheLastCrumb(): void
    {
        // NS-16 fresh-start semantics ride through the keyboard door:
        // with no intent, the previous-crumb chord lands on the LAST one.
        $bar = $this->shownBar();

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Left)));
        $this->assertSame(2, $this->shownFocus($bar));
    }

    public function testHandledIsTheChordNotTheMovement(): void
    {
        // At the first crumb, 'previous' clamps — but the chord still hit.
        $bar = $this->shownBar();
        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Home)));
        $this->assertSame(0, $this->shownFocus($bar));

        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Left)));
        $this->assertSame(0, $this->shownFocus($bar));
    }

    public function testUnclaimedKeysFallThrough(): void
    {
        $bar = $this->shownBar();
        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Right)));
        $this->assertSame(0, $this->shownFocus($bar));

        foreach ([new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Char, 'q'), new KeyMsg(KeyType::Enter)] as $miss) {
            $this->assertFalse($bar->handleKey($miss));
        }

        $this->assertSame(0, $this->shownFocus($bar));
    }

    public function testChordedArrowsBelongToTheHost(): void
    {
        $bar = $this->shownBar();

        $this->assertFalse($bar->handleKey(new KeyMsg(KeyType::Right, ctrl: true)));
        $this->assertNull($this->shownFocus($bar));
    }

    public function testUnrenderedBarRefusesTheChordItCannotActOn(): void
    {
        // sugar-navstack-010 (flipped from the old claim-at-idle pin
        // testUnrenderedBarClaimsTheChordWithNothingToMove): an empty
        // visible set means no focus intent can move, so the keyboard
        // door hands the chord back — handleKey returns FALSE and the
        // host keeps its own binding for the key.
        $bar = Breadcrumb::new();

        $this->assertFalse($bar->handleKey(new KeyMsg(KeyType::Right)));
        $this->assertNull($bar->focusedIndex());
    }

    public function testEmptyStackRenderRefusesTheChordToo(): void
    {
        // The refusal is keyed on the visible set, not on whether a
        // render happened: a bar that rendered an empty stack has
        // nothing to move either, and falls through the same way.
        $bar = Breadcrumb::new();
        $bar->render(NavStack::new());

        $this->assertSame([], $bar->visibleIndices());
        $this->assertFalse($bar->handleKey(new KeyMsg(KeyType::Home)));
        $this->assertFalse($bar->handleKey(new KeyMsg(KeyType::End)));
    }

    public function testWithNavKeyMapSwapsTheVocabulary(): void
    {
        $bar = $this->shownBar();
        $retuned = $bar->withNavKeyMap(
            NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
                ['type' => KeyType::Char, 'rune' => 'n'],
            ]),
        );

        // The swapped bar answers 'n', not Right…
        $this->assertTrue($retuned->handleKey(new KeyMsg(KeyType::Char, 'n')));
        $this->assertSame(0, $this->shownFocus($retuned));
        $this->assertFalse($retuned->handleKey(new KeyMsg(KeyType::Right)));

        // …and the original bar is untouched — canonical immutable swap.
        $this->assertTrue($bar->handleKey(new KeyMsg(KeyType::Right)));
        $this->assertNotSame($bar, $retuned);
    }

    public function testWithNavKeyMapNullRestoresTheDefaults(): void
    {
        $custom = NavKeyMap::new()->withoutAction(NavKeyMap::FOCUS_NEXT);
        $bar = $this->shownBar()->withNavKeyMap($custom);

        $this->assertFalse($bar->handleKey(new KeyMsg(KeyType::Right)));

        $restored = $bar->withNavKeyMap(null);
        $this->assertTrue($restored->handleKey(new KeyMsg(KeyType::Right)));
    }

    public function testNavKeyMapAccessorIsTheStableLazilyMintedMap(): void
    {
        $bar = $this->shownBar();

        $this->assertSame($bar->navKeyMap(), $bar->navKeyMap());
        $this->assertSame(NavKeyMap::FOCUS_NEXT, $bar->navKeyMap()->match(new KeyMsg(KeyType::Right)));

        $custom = new NavKeyMap();
        $this->assertSame($custom, $bar->withNavKeyMap($custom)->navKeyMap());
    }

    public function testKeyHelpRidesTheActiveMap(): void
    {
        $this->assertSame(
            NavKeyMap::new()->help(),
            $this->shownBar()->keyHelp(),
        );

        $retuned = $this->shownBar()->withNavKeyMap(
            NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
                ['type' => KeyType::Char, 'rune' => 'n'],
            ]),
        );
        $this->assertSame(['home' => 'Focus the first crumb', '←' => 'Focus the previous crumb', 'n' => 'Focus the next crumb', 'end' => 'Focus the last crumb'], $retuned->keyHelp());
    }

    public function testKeyboardAndDirectIntentShareOneChannel(): void
    {
        $viaKeys = $this->shownBar();
        $viaCalls = $this->shownBar();

        $viaKeys->handleKey(new KeyMsg(KeyType::Left));
        $viaCalls->focusPrevious();

        $this->assertSame($this->shownFocus($viaCalls), $this->shownFocus($viaKeys));
    }
}
