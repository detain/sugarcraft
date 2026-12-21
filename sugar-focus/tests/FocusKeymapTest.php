<?php

declare(strict_types=1);

namespace SugarCraft\Focus\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SugarCraft\Focus\FocusKeymap;
use SugarCraft\Focus\FocusRing;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function chr;
use function count;
use function in_array;
use function json_decode;
use function json_encode;
use function ltrim;
use function sort;
use function strval;

use const JSON_THROW_ON_ERROR;

final class FocusKeymapTest extends TestCase
{
    public function testNewMapIsEmpty(): void
    {
        $map = FocusKeymap::new();

        self::assertTrue($map->isEmpty());
        self::assertSame(0, $map->count());
        self::assertSame([], $map->regions());
        self::assertSame(0, $map->totalBindings());
    }

    public function testOfRegistersRegionsInOrder(): void
    {
        $map = FocusKeymap::of('editor', 'preview', 'log');

        self::assertSame(['editor', 'preview', 'log'], $map->regions());
        self::assertSame(3, $map->count());
        self::assertFalse($map->isEmpty());
        self::assertSame(0, $map->totalBindings());
    }

    public function testOfRefusesAnEmptyRegionList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('FocusKeymap::of() requires at least one region; use new() for an empty map.');

        FocusKeymap::of();
    }

    public function testOfRefusesRepeatedRegions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A region can only be registered once.');

        FocusKeymap::of('editor', 'editor');
    }

    public function testAddRegionSeedsEmptyTablesAndKeepsOrder(): void
    {
        $map = FocusKeymap::new()
            ->addRegion('editor')
            ->addRegion('preview', 'log');

        self::assertSame(['editor', 'preview', 'log'], $map->regions());
        self::assertSame([], $map->keysFor('editor'));
        self::assertSame([], $map->bindingsFor('editor'));
        self::assertNull($map->actionFor('editor', 'tab'));
    }

    public function testRegionSetMirrorsRegistrationOrderAsASetOfTrues(): void
    {
        $map = FocusKeymap::of('editor', 'preview', 'log')
            ->removeRegion('preview')
            ->addRegion('palette');

        self::assertSame(array_fill_keys($map->regions(), true), $map->regionSet());
        self::assertSame(['editor', 'log', 'palette'], array_keys($map->regionSet()));
        self::assertSame([], FocusKeymap::new()->regionSet());
    }

    public function testAddRegionRefusesEmptyName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A region name cannot be empty.');

        FocusKeymap::new()->addRegion('');
    }

    public function testAddRegionRefusesDuplicateName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A region can only be registered once.');

        FocusKeymap::of('editor')->addRegion('editor');
    }

    public function testRemoveRegionForgetsItsBindingsAndKeepsOrder(): void
    {
        $map = FocusKeymap::of('editor', 'preview', 'log')
            ->bind('preview', 'j', 'scrollDown');

        $after = $map->removeRegion('preview');

        self::assertSame(['editor', 'log'], $after->regions());
        self::assertFalse($after->hasRegion('preview'));
        self::assertNull($after->actionFor('preview', 'j'));
        self::assertSame(2, $after->count());
    }

    public function testRemoveRegionRefusesUnknown(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The region is not registered in this keymap.');

        FocusKeymap::of('editor')->removeRegion('ghost');
    }

    public function testBindStoresAndRoutes(): void
    {
        $map = FocusKeymap::of('editor')->bind('editor', 'tab', 'submit');

        self::assertSame('submit', $map->actionFor('editor', 'tab'));
        self::assertTrue($map->isBound('editor', 'tab'));
        self::assertSame(['tab'], $map->keysFor('editor'));
        self::assertSame(['tab' => 'submit'], $map->bindingsFor('editor'));
        self::assertSame(1, $map->totalBindings());
    }

    public function testBindingTheSameActionAgainIsTheSameMap(): void
    {
        $map = FocusKeymap::of('editor')->bind('editor', 'tab', 'submit');
        $again = $map->bind('editor', 'tab', 'submit');

        self::assertSame($map, $again);

        $changed = $map->bind('editor', 'tab', 'insertTab');
        self::assertNotSame($map, $changed);
        self::assertSame('submit', $map->actionFor('editor', 'tab'));
        self::assertSame('insertTab', $changed->actionFor('editor', 'tab'));
    }

    public function testBindRefusesUnknownRegion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The region is not registered in this keymap.');

        FocusKeymap::of('editor')->bind('ghost', 'tab', 'submit');
    }

    public function testBindRefusesEmptyKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A keymap binding needs a non-empty key.');

        FocusKeymap::of('editor')->bind('editor', '', 'submit');
    }

    public function testBindRefusesEmptyAction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A keymap binding needs a non-empty action.');

        FocusKeymap::of('editor')->bind('editor', 'tab', '');
    }

    public function testUnbindClearsOneKey(): void
    {
        $map = FocusKeymap::of('editor')
            ->bind('editor', 'tab', 'submit')
            ->bind('editor', 'enter', 'newline');

        $after = $map->unbind('editor', 'tab');

        self::assertNull($after->actionFor('editor', 'tab'));
        self::assertSame('newline', $after->actionFor('editor', 'enter'));
        self::assertSame(['enter'], $after->keysFor('editor'));
        self::assertSame(1, $after->totalBindings());
    }

    public function testUnbindOfAnUnboundKeyIsTheSameMap(): void
    {
        $map = FocusKeymap::of('editor')->bind('editor', 'tab', 'submit');

        self::assertSame($map, $map->unbind('editor', 'enter'));
    }

    public function testUnbindRefusesUnknownRegion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The region is not registered in this keymap.');

        FocusKeymap::of('editor')->unbind('ghost', 'tab');
    }

    public function testReplaceSwapsTheWholeTableAndLeavesOtherRegions(): void
    {
        $map = FocusKeymap::of('editor', 'preview')
            ->bind('editor', 'tab', 'submit')
            ->bind('preview', 'j', 'scrollDown');

        $after = $map->replace('editor', ['ctrl+s' => 'save', 'ctrl+q' => 'quit']);

        self::assertNull($after->actionFor('editor', 'tab'));
        self::assertSame('save', $after->actionFor('editor', 'ctrl+s'));
        self::assertSame('scrollDown', $after->actionFor('preview', 'j'));
        self::assertSame(3, $after->totalBindings());
    }

    public function testReplaceWithAnEmptyTableClearsTheRegion(): void
    {
        $map = FocusKeymap::of('editor')->bind('editor', 'tab', 'submit');
        $after = $map->replace('editor', []);

        self::assertTrue($after->hasRegion('editor'));
        self::assertSame([], $after->keysFor('editor'));
        self::assertSame(0, $after->totalBindings());
    }

    public function testReplaceRefusesUnknownRegion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The region is not registered in this keymap.');

        FocusKeymap::of('editor')->replace('ghost', ['tab' => 'submit']);
    }

    public function testReplaceRefusesAMalformedTable(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Bindings must be an associative array of non-empty keys to non-empty actions.');

        FocusKeymap::of('editor')->replace('editor', ['tab' => true]);
    }

    public function testMergeOverlaysOneRegionWithoutDisturbingOthers(): void
    {
        $map = FocusKeymap::of('editor', 'dialog')
            ->bind('editor', 'tab', 'submit')
            ->bind('dialog', 'esc', 'cancel');

        $after = $map->mergeRegionBindings('dialog', ['esc' => 'close', 'enter' => 'confirm']);

        self::assertSame('close', $after->actionFor('dialog', 'esc'));
        self::assertSame('confirm', $after->actionFor('dialog', 'enter'));
        self::assertSame('submit', $after->actionFor('editor', 'tab'));
        self::assertSame(3, $after->totalBindings());
    }

    public function testMergeAcceptsAListTableKeyedPositionallyFromZero(): void
    {
        // A list table is lenient by design: PHP keys it 0, 1, ... and the
        // digit-string coercion applies identically on lookup, so the
        // positional entries land as the '0'/'1' bindings they are stored as.
        $map = FocusKeymap::of('dialog')->mergeRegionBindings('dialog', ['save', 'cancel']);

        self::assertSame('save', $map->actionFor('dialog', '0'));
        self::assertSame('cancel', $map->actionFor('dialog', '1'));
    }

    public function testQueriesAnswerAboutUnknownRegionsInsteadOfBlaming(): void
    {
        $map = FocusKeymap::of('editor');

        self::assertNull($map->actionFor('ghost', 'tab'));
        self::assertFalse($map->isBound('ghost', 'tab'));
        self::assertSame([], $map->keysFor('ghost'));
        self::assertSame([], $map->bindingsFor('ghost'));
    }

    public function testDigitStringKeysRoundTripThroughEveryDoor(): void
    {
        $map = FocusKeymap::of('editor')->bind('editor', '5', 'gotoLine');

        self::assertSame(['5'], $map->keysFor('editor'));
        self::assertSame('gotoLine', $map->actionFor('editor', '5'));
        self::assertSame(['5' => 'gotoLine'], $map->bindingsFor('editor'));

        // PHP array-key coercion stores the digit-string name as int 5;
        // both spellings find the same action, and the JSON round-trip
        // (object keys are strings) resolves identically.
        self::assertTrue($map->isBound('editor', '5'));

        $round = FocusKeymap::fromJson(json_encode($map, JSON_THROW_ON_ERROR));
        self::assertNotNull($round);
        self::assertSame(['5'], $round->keysFor('editor'));
        self::assertSame('gotoLine', $round->actionFor('editor', '5'));
    }

    public function testJsonRoundTripPreservesRegionsAndBindings(): void
    {
        $map = FocusKeymap::of('editor', 'preview')
            ->bind('editor', 'tab', 'submit')
            ->bind('preview', 'j', 'scrollDown');

        $text = json_encode($map, JSON_THROW_ON_ERROR);
        $decoded = FocusKeymap::fromJson($text);

        self::assertNotNull($decoded);
        self::assertSame($map->regions(), $decoded->regions());
        self::assertSame('submit', $decoded->actionFor('editor', 'tab'));
        self::assertSame('scrollDown', $decoded->actionFor('preview', 'j'));
        self::assertSame(2, $decoded->totalBindings());
    }

    public function testFromJsonNullOnUnparseableText(): void
    {
        self::assertNull(FocusKeymap::fromJson('not json at all {'));
    }

    public function testFromJsonThrowsOnWellFormedCorruption(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The snapshot binds keys for a region its list does not name.');

        FocusKeymap::fromJson('{"regions":["a"],"bindings":{"b":{"k":"v"}}}');
    }

    public function testRestoreRejectsAnOutOfOrderRegionList(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The snapshot regions must be an ordered list of names.');

        FocusKeymap::restore(['regions' => ['a', 2 => 'c']]);
    }

    public function testRestoreAcceptsIntRegionNamesAndBindingsWithoutAList(): void
    {
        $map = FocusKeymap::restore(['regions' => [5]]);

        self::assertSame(['5'], $map->regions());
        self::assertTrue($map->hasRegion('5'));

        $bound = FocusKeymap::restore(['regions' => ['editor'], 'bindings' => ['editor' => ['tab' => 'submit']]]);
        self::assertSame('submit', $bound->actionFor('editor', 'tab'));
    }

    public function testRestoreValidatesActionStrings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every snapshot binding needs a non-empty string action.');

        FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => ['k' => 1]]]);
    }

    public function testForgedNamesNeverReachExceptionMessagesRaw(): void
    {
        $forged = "\x1b[2NmALICE\x07";

        try {
            FocusKeymap::of('editor')->bind('ghost' . $forged, 'tab', 'submit');
            self::fail('expected an unknown-region refusal');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringStartsWith('The region is not registered in this keymap.', $msg, 'the fixed-sentence core is unchanged');
            self::assertStringNotContainsString(chr(27), $msg, 'no raw ESC reaches the message');
            self::assertStringNotContainsString(chr(7), $msg, 'no raw BEL reaches the message');
            self::assertStringContainsString('Unknown region: "ghost\033[2NmALICE\a"', $msg, 'the offender is named, fully escaped');
        }

        try {
            FocusKeymap::of('editor')->addRegion($forged, $forged);
            self::fail('expected a duplicate-region refusal');
        } catch (InvalidArgumentException $e) {
            // DUPLICATE_REGION is not one of the named-context messages; its
            // core stays a bare fixed sentence.
            self::assertSame('A region can only be registered once.', $e->getMessage());
        }
    }

    public function testRestoreContextLegsNameTheOffendingRegionAndKey(): void
    {
        $hostile = chr(27) . '[31mBOB' . chr(7);

        try {
            FocusKeymap::restore(['regions' => ['a'], 'bindings' => [$hostile => ['k' => 'v']]]);
            self::fail('expected the unlisted-region refusal');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringStartsWith('The snapshot binds keys for a region its list does not name.', $msg, 'the fixed-sentence core is unchanged');
            self::assertStringContainsString('Unlisted region: "\033[31mBOB\a"', $msg, 'the hostile region arrives as an escaped descriptor');
            self::assertStringNotContainsString(chr(27), $msg);
            self::assertStringNotContainsString(chr(7), $msg);
        }

        try {
            FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => [$hostile => 1]]]);
            self::fail('expected the malformed-action refusal');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringStartsWith('Every snapshot binding needs a non-empty string action.', $msg, 'the fixed-sentence core is unchanged');
            self::assertStringContainsString('Key with the malformed action: "\033[31mBOB\a"', $msg, 'the hostile key arrives as an escaped descriptor');
            self::assertStringNotContainsString(chr(27), $msg);
            self::assertStringNotContainsString(chr(7), $msg);
        }

        try {
            FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => 'not-a-map']]);
            self::fail('expected the malformed-key-map refusal');
        } catch (InvalidArgumentException $e) {
            self::assertStringStartsWith('Each snapshot key map must be an associative array of non-empty keys to actions.', $e->getMessage(), 'the fixed-sentence core is unchanged');
            self::assertStringContainsString('Region with the malformed key map: "a"', $e->getMessage(), 'the offending region is named');
        }
    }

    public function testTheRingJoinRoutesKeysThroughCurrentFocus(): void
    {
        $ring = FocusRing::of('editor', 'preview');
        $keys = FocusKeymap::of(...$ring->enabledIds())
            ->bind('editor', 'tab', 'submit')
            ->bind('preview', 'tab', 'toggle');

        self::assertSame('submit', $keys->actionFor((string) $ring->current(), 'tab'));

        $moved = $ring->next();
        self::assertSame('preview', $moved->current());
        self::assertSame('toggle', $keys->actionFor((string) $moved->current(), 'tab'));
    }

    /**
     * The gated join, pinned three ways: an empty ring routes nothing, a
     * parked ring routes nothing, and a live ring delegates to actionFor().
     */
    public function testActionForRingAnswersNullOnAnEmptyRing(): void
    {
        $ring = FocusRing::new();
        $keys = FocusKeymap::of('editor')->bind('editor', 'tab', 'submit');

        self::assertTrue($ring->isEmpty(), 'the ring has no regions at all');
        self::assertNull($ring->current(), 'nothing is focused');
        self::assertNull($keys->actionForRing($ring, 'tab'), 'an empty ring routes nothing');
        self::assertSame('submit', $keys->actionFor('editor', 'tab'), 'the ungated query still answers about the region');
    }

    public function testActionForRingAnswersNullWhenFocusIsParked(): void
    {
        $ring = FocusRing::of('editor', 'preview')->disable('editor');
        $keys = FocusKeymap::of('editor', 'preview')
            ->bind('editor', 'tab', 'submit')
            ->bind('preview', 'ctrl+s', 'save');

        self::assertSame('editor', $ring->current(), 'disable() parks focus on the region it just hid');
        self::assertFalse($ring->isEnabled('editor'), 'the parked region sits behind the wall');
        self::assertTrue($ring->isParked(), 'and the ring names that state');
        self::assertNull($keys->actionForRing($ring, 'tab'), 'a parked panel cannot fire its shortcuts');
        self::assertSame('submit', $keys->actionFor('editor', 'tab'), 'the ungated query is deliberately unchanged by the wall');

        $moved = $ring->next();
        self::assertSame('preview', $moved->current(), 'traversal steps over the parked region');
        self::assertSame('save', $keys->actionForRing($moved, 'ctrl+s'), 'the live region routes normally');
    }

    public function testActionForRingDelegatesToActionForOnTheLiveRegion(): void
    {
        $ring = FocusRing::of('editor', 'preview');
        $keys = FocusKeymap::of('editor', 'preview')
            ->bind('editor', 'tab', 'submit')
            ->bind('preview', 'ctrl+s', 'save');

        self::assertSame('submit', $keys->actionForRing($ring, 'tab'), 'of() focuses the first region');
        self::assertNull($keys->actionForRing($ring, 'ctrl+s'), 'editor binds no ctrl+s');
        self::assertNull($keys->actionForRing($ring->next(), 'tab'), 'preview binds no tab — delegation, never a fallback to another region');
        self::assertSame('save', $keys->actionForRing($ring->next(), 'ctrl+s'), 'the live region answers for its own table');
    }

    public function testTheModalRitualNeedsNoKeymapUndo(): void
    {
        $ring = FocusRing::of('editor', 'preview');
        $keys = FocusKeymap::of('editor', 'preview', 'dialog')
            ->bind('editor', 'esc', 'quit')
            ->bind('dialog', 'esc', 'close');

        // Open the dialog: the ring traps, the keymap routes by region —
        // editor's esc was never touched, so closing needs no restoration.
        // disable()/enable() take ONE id (surplus positional args are silently
        // dropped, never an error), so the wall is built one call at a time.
        $trapped = $ring->disable('editor')->disable('preview')->register('dialog')->focus('dialog');
        self::assertFalse($trapped->isEnabled('editor'), 'the wall holds editor off traversal');
        self::assertFalse($trapped->isEnabled('preview'), 'the wall holds preview off traversal');
        self::assertSame(['dialog'], $trapped->enabledIds(), 'only the dialog remains traversable');
        self::assertSame('close', $keys->actionFor((string) $trapped->current(), 'esc'));
        self::assertSame('quit', $keys->actionFor('editor', 'esc'));

        // Tab against the trapped ring must not carry focus past the wall.
        self::assertSame('dialog', $trapped->next()->current(), 'traversal stays inside the dialog');

        $closed = $trapped->enable('editor')->enable('preview')->unregister('dialog')->focus('editor');
        self::assertTrue($closed->isEnabled('editor'), 'closing lifts the wall off editor');
        self::assertTrue($closed->isEnabled('preview'), 'closing lifts the wall off preview');
        self::assertSame('quit', $keys->actionFor((string) $closed->current(), 'esc'));
    }

    public function testRestoreOfASerializedEmptyMapRoundTrips(): void
    {
        $map = FocusKeymap::of('editor', 'preview');

        $decoded = FocusKeymap::restore(json_decode(json_encode($map, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));

        self::assertSame($map->regions(), $decoded->regions());
        self::assertSame(0, $decoded->totalBindings());
    }

    public function testSerializedEmptyMapRoundTripsThroughFromJson(): void
    {
        $decoded = FocusKeymap::fromJson(json_encode(FocusKeymap::new(), JSON_THROW_ON_ERROR));

        self::assertNotNull($decoded);
        self::assertSame([], $decoded->regions());
        self::assertCount(0, $decoded);
        self::assertSame(0, $decoded->totalBindings());
    }

    public function testRestoreRejectsASnapshotWithoutARegionsKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The snapshot regions must be an ordered list of names.');

        FocusKeymap::restore(['bindings' => []]);
    }

    public function testRestoreRejectsAnEmptyRegionName(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => ['', $hostile]]);
            self::fail('expected the empty-region-name refusal on the restore path');
        } catch (InvalidArgumentException $e) {
            self::assertSame('A region name cannot be empty.', $e->getMessage(), 'the bare message carries no forged name');
            self::assertStringNotContainsString(chr(27), $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A region name cannot be empty.');

        FocusKeymap::restore(['regions' => ['']]);
    }

    public function testRestoreRejectsADuplicateRegionName(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => [$hostile, $hostile]]);
            self::fail('expected the duplicate-region refusal on the restore path');
        } catch (InvalidArgumentException $e) {
            self::assertSame('A region can only be registered once.', $e->getMessage(), 'the bare message carries no forged name');
            self::assertStringNotContainsString(chr(27), $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A region can only be registered once.');

        FocusKeymap::restore(['regions' => ['a', 'a']]);
    }

    public function testRestoreRejectsNonArrayBindings(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => [$hostile], 'bindings' => $hostile]);
            self::fail('expected the bindings-shape refusal');
        } catch (InvalidArgumentException $e) {
            self::assertSame('The snapshot bindings must be a map of region names to key maps.', $e->getMessage(), 'the bare message carries no forged text');
            self::assertStringNotContainsString(chr(27), $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The snapshot bindings must be a map of region names to key maps.');

        FocusKeymap::restore(['regions' => ['a'], 'bindings' => 'nope']);
    }

    public function testRestoreRejectsANonArrayKeyMap(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => [$hostile], 'bindings' => [$hostile => 42]]);
            self::fail('expected the key-map-shape refusal');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringStartsWith('Each snapshot key map must be an associative array of non-empty keys to actions.', $msg, 'the fixed-sentence core is unchanged');
            self::assertStringContainsString('Region with the malformed key map: "\033[31mEVE\a"', $msg, 'the hostile region arrives as an escaped descriptor');
            self::assertStringNotContainsString(chr(27), $msg);
            self::assertStringNotContainsString(chr(7), $msg);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each snapshot key map must be an associative array of non-empty keys to actions. Region with the malformed key map: "a"');

        FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => 42]]);
    }

    public function testRestoreRejectsAnEmptyBindingKey(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => ['' => 'v', $hostile => 'v']]]);
            self::fail('expected the empty-key refusal on the restore path');
        } catch (InvalidArgumentException $e) {
            self::assertSame('A keymap binding needs a non-empty key.', $e->getMessage(), 'the bare message carries no forged key');
            self::assertStringNotContainsString(chr(27), $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A keymap binding needs a non-empty key.');

        FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => ['' => 'v']]]);
    }

    public function testRestoreRejectsAnEmptyStringAction(): void
    {
        $hostile = chr(27) . '[31mEVE' . chr(7);

        try {
            FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => [$hostile => '']]]);
            self::fail('expected the empty-action refusal');
        } catch (InvalidArgumentException $e) {
            $msg = $e->getMessage();
            self::assertStringStartsWith('Every snapshot binding needs a non-empty string action.', $msg, 'the fixed-sentence core is unchanged');
            self::assertStringContainsString('Key with the malformed action: "\033[31mEVE\a"', $msg, 'the hostile key arrives as an escaped descriptor');
            self::assertStringNotContainsString(chr(27), $msg);
            self::assertStringNotContainsString(chr(7), $msg);
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Every snapshot binding needs a non-empty string action. Key with the malformed action: "k"');

        FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => ['k' => '']]]);
    }

    public function testTotalBindingsCountsAcrossRegions(): void
    {
        $map = FocusKeymap::of('a', 'b')
            ->bind('a', 'x', '1')
            ->bind('a', 'y', '2')
            ->bind('b', 'x', '3');

        self::assertSame(3, $map->totalBindings());
        self::assertSame(2, $map->count());
    }

    // ─── SF-09 roster gate: every map-returning member is walk-covered ───

    /**
     * The pinned, alphabetically sorted list of public methods whose declared
     * return type is the keymap itself (factories included, the nullable
     * fromJson() shape included — it still mints maps). A mutator added
     * without joining this list and the walk plan below reddens the roster
     * assert: the gate has bite (a scratch method was proven red when the
     * band was authored). Accessors are outside it, and the plan is keyed in
     * the same sorted order, so a rostered member missing a walk step
     * reddens the second assert — staleness cuts both ways.
     */
    public function testKeymapReturningRosterIsPinnedAndWalkCovered(): void
    {
        $roster = [];
        foreach ((new ReflectionClass(FocusKeymap::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = (string) $method->getReturnType();
            if (in_array(ltrim($type, '?'), ['self', 'static', FocusKeymap::class], true)) {
                $roster[] = $method->getName();
            }
        }
        sort($roster);

        $pinned = [
            'addRegion',
            'bind',
            'fromJson',
            'mergeRegionBindings',
            'new',
            'of',
            'removeRegion',
            'replace',
            'restore',
            'unbind',
        ];
        self::assertSame($pinned, $roster, 'a new keymap-returning member must join this roster and the walk plan');
        self::assertSame($pinned, array_keys(self::keymapWalkPlan()), 'the walk plan must cover exactly the roster');

        $base = FocusKeymap::of('a', 'b', 'c')
            ->bind('a', 'tab', 'submit')
            ->bind('b', 'j', 'scrollDown');

        foreach (self::keymapWalkPlan() as $name => $step) {
            $result = $step($base);
            self::assertNotNull($result, $name);
            self::assertBookkeepingConsistent($result, $name);
        }

        // The identity-no-op arm: bind of the stored action and unbind of an
        // unbound key return this very map (the class docblock's promise —
        // hosts may compare with === to learn nothing moved), while a real
        // rebind mints a new one whose bookkeeping still holds.
        self::assertSame($base, $base->bind('a', 'tab', 'submit'), 'bind of the stored action is identity');
        self::assertSame($base, $base->unbind('c', 'never-bound'), 'unbind of an unbound key is identity');
        $rebound = $base->bind('a', 'tab', 'insertTab');
        self::assertNotSame($base, $rebound, 'a real rebind is a new map');
        self::assertBookkeepingConsistent($rebound, 'rebind');

        // The swap() arm: replacing one region's table must leave the other
        // regions' tables and the registration order byte-identical — the
        // bookkeeping invariant the private swap() exists to keep.
        $untouched = ['b' => $base->bindingsFor('b'), 'c' => $base->bindingsFor('c')];
        $swapped = $base->replace('a', ['ctrl+s' => 'save']);
        self::assertSame($base->regions(), $swapped->regions(), 'swap() must not disturb regionOrder');
        self::assertSame($untouched['b'], $swapped->bindingsFor('b'), "replace('a') must not disturb b's table");
        self::assertSame($untouched['c'], $swapped->bindingsFor('c'), "replace('a') must not disturb c's table");
    }

    /** @return array<string, callable(FocusKeymap): ?FocusKeymap> one small mutation per roster member */
    private static function keymapWalkPlan(): array
    {
        return [
            'addRegion' => static fn (FocusKeymap $m): FocusKeymap => $m->addRegion('d'),
            'bind' => static fn (FocusKeymap $m): FocusKeymap => $m->bind('c', 'enter', 'newline'),
            'fromJson' => static fn (FocusKeymap $m): ?FocusKeymap => FocusKeymap::fromJson('{"regions":["a","b"],"bindings":{"a":{"k":"v"}}}'),
            'mergeRegionBindings' => static fn (FocusKeymap $m): FocusKeymap => $m->mergeRegionBindings('b', ['j' => 'scrollUp', 'k' => 'scrollDown']),
            'new' => static fn (FocusKeymap $m): FocusKeymap => FocusKeymap::new(),
            'of' => static fn (FocusKeymap $m): FocusKeymap => FocusKeymap::of('x', 'y'),
            'removeRegion' => static fn (FocusKeymap $m): FocusKeymap => $m->removeRegion('c'),
            'replace' => static fn (FocusKeymap $m): FocusKeymap => $m->replace('a', ['ctrl+s' => 'save']),
            'restore' => static fn (FocusKeymap $m): FocusKeymap => FocusKeymap::restore(['regions' => ['a'], 'bindings' => ['a' => ['tab' => 'submit']]]),
            // Bind first, then unbind: the unbind of a key that is actually
            // stored takes the real swap() path, where a no-op would return
            // $this and prove nothing about the bookkeeping.
            'unbind' => static fn (FocusKeymap $m): FocusKeymap => $m->bind('a', 'enter', 'newline')->unbind('a', 'enter'),
        ];
    }

    /**
     * Read the private regionOrder/bindings and assert they agree with each
     * other and with the public queries: exactly one table per registered
     * region, in registration order, no phantom entries, every stored key
     * non-empty and every stored action a string. This is the white-box half
     * of the gate: it holds regardless of whether runtime assertions are
     * enabled (zend.assertions may be -1 under phpunit).
     */
    private static function assertBookkeepingConsistent(FocusKeymap $map, string $context = ''): void
    {
        $orderRef = new ReflectionProperty(FocusKeymap::class, 'regionOrder');
        /** @var list<string> $regionOrder */
        $regionOrder = $orderRef->getValue($map);
        $bindingsRef = new ReflectionProperty(FocusKeymap::class, 'bindings');
        /** @var array<string, array<array-key, string>> $bindings */
        $bindings = $bindingsRef->getValue($map);
        $tag = $context === '' ? '' : $context . ': ';

        self::assertIsList($regionOrder, $tag . 'regionOrder must be a positional list');
        // Digit-string region names arrive as int keys through array_keys()
        // — the same coercion the src docblock documents — so names are
        // compared as strings, positionally, exactly as the list stores them.
        self::assertSame(
            $regionOrder,
            array_map(strval(...), array_keys($bindings)),
            $tag . 'bindings must carry exactly one table per region, in registration order',
        );
        self::assertSame($regionOrder, $map->regions(), $tag . 'public regions() reads back the stored order');
        self::assertCount(count($regionOrder), $map, $tag . 'count() agrees with the stored order');

        $total = 0;
        foreach ($bindings as $table) {
            foreach ($table as $key => $action) {
                self::assertNotSame('', strval($key), $tag . 'stored keys are never empty');
                self::assertIsString($action, $tag . 'stored actions are strings');
                $total += 1;
            }
        }
        self::assertSame($total, $map->totalBindings(), $tag . 'totalBindings() agrees with the stored tables');
    }
}
