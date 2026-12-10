<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Dashboard\Keys\Key;
use SugarCraft\Dashboard\Keys\KeyMap;
use PHPUnit\Framework\TestCase;

/**
 * P5-7 (D6): the dispatch half of the bridge. The README's contract —
 * "KeyMap … dispatches decoded input through handle()" — had no entry point
 * that ACCEPTED decoded input: handle() only speaks the lib's own Key
 * struct, while programs (see examples/dashboard-live.php) route Core
 * KeyMsgs. handleKeyMsg() closes that seam; these pins prove it honors the
 * exact registration semantics handle() already had: first registration
 * wins per combination, shift folds into printable glyphs, named keys keep
 * their shift as a modifier, and the unhandled leg returns the map itself.
 */
final class KeyMapMsgDispatchTest extends TestCase
{
    private function labeled(string $label): Item
    {
        return new class($label) implements Item {
            public function __construct(private readonly string $label)
            {
            }

            public function render(): string
            {
                return $this->label;
            }
        };
    }

    public function testAPrintableBindingDispatchesThroughTheMessageBridge(): void
    {
        $map = KeyMap::new($this->labeled('base'))->on('q', fn (): Item => $this->labeled('quit'));

        [$content, $handled] = $map->handleKeyMsg(new KeyMsg(KeyType::Char, 'q'));

        self::assertTrue($handled);
        self::assertSame('quit', $content->render());
    }

    public function testANamedKeyBindingMatchesWithoutPhysicalNormalization(): void
    {
        $map = KeyMap::new($this->labeled('base'))->on('tab', fn (): Item => $this->labeled('next'));

        [$content, $handled] = $map->handleKeyMsg(new KeyMsg(KeyType::Tab));

        self::assertTrue($handled);
        self::assertSame('next', $content->render());
    }

    public function testAChordBindingNeedsItsModifierAndAnUnmodifiedPressMissesIt(): void
    {
        $map = KeyMap::new($this->labeled('base'))->on('t', fn (): Item => $this->labeled('themed'), ctrl: true);

        [, $hit] = $map->handleKeyMsg(new KeyMsg(KeyType::Char, 't', ctrl: true));
        self::assertTrue($hit);

        [$content, $miss] = $map->handleKeyMsg(new KeyMsg(KeyType::Char, 't'));
        self::assertFalse($miss);
        self::assertSame($map, $content, 'the unhandled leg hands back the map itself');
    }

    public function testShiftedUppercaseRunesStillMatchPlainRegistrations(): void
    {
        // Terminals deliver 'Q' for shift+q: the glyph carries the shift, the
        // bridge must not demand a Shift modifier registration for it.
        $map = KeyMap::new($this->labeled('base'))->on('q', fn (): Item => $this->labeled('quit'));

        [, $handled] = $map->handleKeyMsg(new KeyMsg(KeyType::Char, 'Q'));

        self::assertTrue($handled);
    }

    public function testShiftOnANamedKeyIsADifferentRegistration(): void
    {
        $map = KeyMap::new($this->labeled('base'))
            ->on('tab', fn (): Item => $this->labeled('next'))
            ->on('tab', fn (): Item => $this->labeled('previous'), shift: true);

        [$next, $hitNext] = $map->handleKeyMsg(new KeyMsg(KeyType::Tab));
        self::assertTrue($hitNext);
        self::assertSame('next', $next->render());

        [$prev, $hitPrev] = $map->handleKeyMsg(new KeyMsg(KeyType::Tab, shift: true));
        self::assertTrue($hitPrev);
        self::assertSame('previous', $prev->render());
    }

    public function testTheGlobalCatchFireStillAnswersUnmatchedMessages(): void
    {
        $map = KeyMap::new($this->labeled('base'))->onAny(fn (Key $k): Item => $this->labeled('fell-through:' . $k->toString()));

        [$content, $handled] = $map->handleKeyMsg(new KeyMsg(KeyType::Char, 'z'));

        self::assertTrue($handled);
        self::assertSame('fell-through:Z', $content->render());
    }
}
