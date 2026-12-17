<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\NavStack\NavKeyMap;

/**
 * The keyboard vocabulary itself: default chords, the dispatch choke,
 * the immutable setter family, the door refusals, and the help-as-data
 * surface. Movement semantics are NOT tested here — they live in the
 * Breadcrumb and are pinned in BreadcrumbHandleKeyTest.
 */
final class NavKeyMapTest extends TestCase
{
    public function testDefaultsBindTheBareFocusFamily(): void
    {
        $map = NavKeyMap::new();

        $this->assertSame(NavKeyMap::FOCUS_FIRST, $map->match(new KeyMsg(KeyType::Home)));
        $this->assertSame(NavKeyMap::FOCUS_PREVIOUS, $map->match(new KeyMsg(KeyType::Left)));
        $this->assertSame(NavKeyMap::FOCUS_NEXT, $map->match(new KeyMsg(KeyType::Right)));
        $this->assertSame(NavKeyMap::FOCUS_LAST, $map->match(new KeyMsg(KeyType::End)));
    }

    public function testDefaultsRefuseChordedAndUnboundKeys(): void
    {
        $map = NavKeyMap::new();

        $this->assertNull($map->match(new KeyMsg(KeyType::Right, ctrl: true)));
        $this->assertNull($map->match(new KeyMsg(KeyType::Left, shift: true)));
        $this->assertNull($map->match(new KeyMsg(KeyType::Down)));
        $this->assertNull($map->match(new KeyMsg(KeyType::Char, 'q')));
        $this->assertNull($map->match(new KeyMsg(KeyType::Enter)));
    }

    public function testEmptyMapClaimsNothing(): void
    {
        $map = new NavKeyMap();

        $this->assertNull($map->match(new KeyMsg(KeyType::Right)));
        $this->assertSame([], $map->help());

        foreach (NavKeyMap::ACTION_ORDER as $action) {
            $this->assertFalse($map->isBound($action), $action . ' must start unbound');
        }
    }

    public function testWithActionReplacesTheChordsOfItsAction(): void
    {
        $map = NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
            ['type' => KeyType::Char, 'rune' => 'n'],
        ]);

        $this->assertSame(NavKeyMap::FOCUS_NEXT, $map->match(new KeyMsg(KeyType::Char, 'n')));
        // The replaced chord is genuinely gone, not shadowed.
        $this->assertNull($map->match(new KeyMsg(KeyType::Right)));
    }

    public function testWithActionsMergesInOneRebuild(): void
    {
        $map = NavKeyMap::new()->withActions([
            NavKeyMap::FOCUS_NEXT => [['type' => KeyType::Right, 'ctrl' => true]],
            NavKeyMap::FOCUS_PREVIOUS => [['type' => KeyType::Left, 'ctrl' => true]],
        ]);

        $this->assertSame(NavKeyMap::FOCUS_NEXT, $map->match(new KeyMsg(KeyType::Right, ctrl: true)));
        $this->assertSame(NavKeyMap::FOCUS_PREVIOUS, $map->match(new KeyMsg(KeyType::Left, ctrl: true)));
        // Bare arrows fell out of the vocabulary — the overrides replaced
        // whole lists, they did not append.
        $this->assertNull($map->match(new KeyMsg(KeyType::Right)));
        $this->assertSame(NavKeyMap::FOCUS_FIRST, $map->match(new KeyMsg(KeyType::Home)));
    }

    public function testWithoutActionFreesTheVocabulary(): void
    {
        $map = NavKeyMap::new()->withoutAction(NavKeyMap::FOCUS_LAST);

        $this->assertFalse($map->isBound(NavKeyMap::FOCUS_LAST));
        $this->assertNull($map->match(new KeyMsg(KeyType::End)));
        $this->assertSame(NavKeyMap::FOCUS_FIRST, $map->match(new KeyMsg(KeyType::Home)));
    }

    public function testOmittedModifierIsAWildcardLeg(): void
    {
        // Documented entry shape: a LISTED modifier must match exactly;
        // an omitted one is a wildcard. Neuter this law and the chorded
        // char below stops matching.
        $map = NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
            ['type' => KeyType::Char, 'rune' => 'n'],
        ]);

        $this->assertSame(NavKeyMap::FOCUS_NEXT, $map->match(new KeyMsg(KeyType::Char, 'n', ctrl: true)));
    }

    public function testMatchOrderIsDeterministicOnCollisions(): void
    {
        // Two actions claiming the same key: ACTION_ORDER first entry wins,
        // never a race on insertion order.
        $map = new NavKeyMap([
            NavKeyMap::FOCUS_NEXT => [['type' => KeyType::Right]],
            NavKeyMap::FOCUS_FIRST => [['type' => KeyType::Right]],
        ]);

        $this->assertSame(NavKeyMap::FOCUS_FIRST, $map->match(new KeyMsg(KeyType::Right)));
    }

    public function testHelpLegendNamesTheDispatchedActionOnCollision(): void
    {
        // sugar-navstack-024: two actions claim the same chord spelling.
        // The legend must name the action match() actually dispatches —
        // the first in ACTION_ORDER — never the later one.
        $map = new NavKeyMap([
            NavKeyMap::FOCUS_LAST => [['type' => KeyType::Right]],
            NavKeyMap::FOCUS_NEXT => [['type' => KeyType::Right]],
        ]);

        $matched = $map->match(new KeyMsg(KeyType::Right));

        $this->assertSame(NavKeyMap::FOCUS_NEXT, $matched);
        $this->assertSame(
            NavKeyMap::PURPOSES[$matched],
            $map->help()['→'],
            "the legend row must carry the dispatched action's purpose",
        );
        // The collision drops the row count below the bound-chord count:
        // one row survives, the first writer's.
        $this->assertSame(['→' => 'Focus the next crumb'], $map->help());
    }

    public function testDescribeSpellsChordsForHumans(): void
    {
        $map = NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
            ['type' => KeyType::Right, 'ctrl' => true],
            ['type' => KeyType::Char, 'rune' => 'n'],
        ]);

        $this->assertSame(['home'], $map->describe(NavKeyMap::FOCUS_FIRST));
        $this->assertSame(['ctrl+→', 'n'], $map->describe(NavKeyMap::FOCUS_NEXT));
        // withAction replaces ONE action's list — the others keep the
        // defaults it was derived from, spelling included.
        $this->assertSame(['end'], $map->describe(NavKeyMap::FOCUS_LAST));
    }

    public function testHelpIsDataOneRowPerChordInActionOrder(): void
    {
        $this->assertSame([
            'home' => 'Focus the first crumb',
            '←' => 'Focus the previous crumb',
            '→' => 'Focus the next crumb',
            'end' => 'Focus the last crumb',
        ], NavKeyMap::new()->help());
    }

    public function testSettersNeverTouchTheReceiver(): void
    {
        $original = NavKeyMap::new();
        $moved = $original->withAction(NavKeyMap::FOCUS_NEXT, [
            ['type' => KeyType::Down],
        ]);

        $this->assertNotSame($original, $moved);
        $this->assertSame(NavKeyMap::FOCUS_NEXT, $original->match(new KeyMsg(KeyType::Right)));
        $this->assertNull($moved->match(new KeyMsg(KeyType::Right)));
        $this->assertSame(NavKeyMap::FOCUS_NEXT, $moved->match(new KeyMsg(KeyType::Down)));
    }

    public function testConstructorDoorRefusesUnknownActions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown nav action: nope.');

        new NavKeyMap(['nope' => [['type' => KeyType::Right]]]);
    }

    public function testSetterDoorsRefuseUnknownAndMalformedChords(): void
    {
        $map = NavKeyMap::new();

        try {
            $map->withAction('nope', [['type' => KeyType::Right]]);
            $this->fail('unknown action must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown nav action: nope.', $e->getMessage());
        }

        try {
            $map->withAction(NavKeyMap::FOCUS_NEXT, []);
            $this->fail('an empty chord list must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Nav action focusNext needs at least one chord.', $e->getMessage());
        }

        try {
            $map->withAction(NavKeyMap::FOCUS_NEXT, [['type' => 'Right']]);
            $this->fail('a non-enum type must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(
                'Nav action focusNext chords need an array with a KeyType "type".',
                $e->getMessage(),
            );
        }
    }

    public function testCharEntriesRequireRuneAtBothDoors(): void
    {
        // sugar-navstack-011: a rune-less Char chord is a catch-all that
        // permanently removes every typed letter from the host's input
        // pipeline — refused at the doors, never wildcarded.
        try {
            new NavKeyMap([NavKeyMap::FOCUS_NEXT => [['type' => KeyType::Char, 'ctrl' => false]]]);
            $this->fail('a rune-less Char entry must be refused at the ctor');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Nav action focusNext Char chords need a "rune".', $e->getMessage());
        }

        try {
            NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [['type' => KeyType::Char]]);
            $this->fail('a rune-less Char entry must be refused at withAction()');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Nav action focusNext Char chords need a "rune".', $e->getMessage());
        }

        try {
            NavKeyMap::new()->withActions([NavKeyMap::FOCUS_NEXT => [['type' => KeyType::Char]]]);
            $this->fail('withActions() rebuilds through the ctor door — it must refuse too');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Nav action focusNext Char chords need a "rune".', $e->getMessage());
        }

        // The door is narrow: the same entry WITH a rune still builds and
        // matches, and the modifier-wildcard law above is untouched.
        $map = NavKeyMap::new()->withAction(NavKeyMap::FOCUS_NEXT, [
            ['type' => KeyType::Char, 'rune' => 'n'],
        ]);
        $this->assertSame(NavKeyMap::FOCUS_NEXT, $map->match(new KeyMsg(KeyType::Char, 'n')));
    }

    public function testRosterHelpersRefuseUnknownActions(): void
    {
        $map = NavKeyMap::new();

        try {
            $map->isBound('nope');
            $this->fail('isBound must gate unknown actions');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown nav action: nope.', $e->getMessage());
        }

        try {
            $map->describe('nope');
            $this->fail('describe must gate unknown actions');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown nav action: nope.', $e->getMessage());
        }

        try {
            $map->withoutAction('nope');
            $this->fail('withoutAction must gate unknown actions');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Unknown nav action: nope.', $e->getMessage());
        }
    }
}
