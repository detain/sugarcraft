<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Table\PageNextMsg;
use SugarCraft\Table\PagePrevMsg;
use SugarCraft\Table\RowFirstMsg;
use SugarCraft\Table\RowLastMsg;
use SugarCraft\Table\RowNextMsg;
use SugarCraft\Table\RowPrevMsg;
use SugarCraft\Table\RowSelectedMsg;
use SugarCraft\Table\ScrollByMsg;
use SugarCraft\Table\ScrollColumnMsg;
use SugarCraft\Table\Table;
use SugarCraft\Table\TableKeyMap;
use SugarCraft\Table\ToggleCheckMsg;

/**
 * The vocabulary layer alone: which events resolve to which intents, and the
 * pass-through law (null = the Table was never addressed). State transitions
 * live in TableTeaUpdateTest; this file never touches a Table — it reads the
 * Table class's constants and method source, but builds no instance.
 *
 * ST-14 / sugar-table-019: the rosters walked here are DERIVED. The cursor and
 * scroll constants come off `getConstants()`, the `forName()` and
 * `scrollYForKey()` arms off the method source through reflection, the message
 * set off `src/*Msg.php`. Literals could only ever restate the author's
 * attention: three separate truths (a constant, the arm that answers it, the
 * expectation written here) were pinned to each other by nothing, so a new
 * `CURSOR_*`/`KEY_*` constant with no arm, a renamed spelling and a new intent
 * class all kept the suite green. Walking the derived sets turns each into a
 * failure, and the two vocabularies stay cross-pinned after the ST-18 split
 * because the loops read the post-split rosters, not a frozen copy of them.
 */
final class TableKeyMapTest extends TestCase
{
    /**
     * The one shipped message that is an OUTPUT rather than ingress grammar:
     * the Table emits it, a host never sends it, so it stays outside isIntent().
     * A new `src/*Msg.php` class must join TableKeyMap::isIntent() or this list.
     */
    private const OUTPUT_MSGS = [RowSelectedMsg::class];

    // ---- the cursor roster, derived ----------------------------------------

    public function testTheCursorStringRosterResolvesOntoCursorIntents(): void
    {
        $arms = self::forNameArms();

        foreach (self::cursorRoster() as $name => $spelling) {
            $arm = \strtolower($spelling);
            $this->assertArrayHasKey($arm, $arms, $name . ' has no forName() arm — a CURSOR_* constant must resolve');
            $msg = TableKeyMap::forName($spelling);
            $this->assertInstanceOf($arms[$arm], $msg, $name . ' resolves to the wrong intent');
            $this->assertTrue(TableKeyMap::isIntent($msg), $name . ' resolves outside the intent grammar');
        }
    }

    public function testTheCursorRosterAndTheForNameArmsAreOneList(): void
    {
        $roster = \array_map('strtolower', \array_values(self::cursorRoster()));
        $arms = \array_keys(self::forNameArms());
        \sort($roster);
        \sort($arms);

        $this->assertSame(
            $roster,
            $arms,
            'The CURSOR_* constants and forName()\'s arms have drifted apart: a spelling the roster carries but no arm answers, or an arm no constant names.',
        );
    }

    public function testForNameIsCaseInsensitiveAcrossTheRoster(): void
    {
        foreach (self::cursorRoster() as $name => $spelling) {
            $press = TableKeyMap::forName($spelling);
            $this->assertInstanceOf(Msg::class, $press, $name . ' must resolve as written');
            $this->assertInstanceOf($press::class, TableKeyMap::forName(\strtoupper($spelling)), $name . ' must resolve whatever the case');
            $this->assertInstanceOf($press::class, TableKeyMap::forName(\ucfirst($spelling)), $name . ' must fold the PascalCase spelling');
        }
    }

    public function testForNameRefusesNamesOutsideItsRoster(): void
    {
        $this->assertNull(TableKeyMap::forName('Enter'));
        $this->assertNull(TableKeyMap::forName(''));
        $this->assertNull(TableKeyMap::forName('ctrl+c'));
    }

    // ---- the scroll roster, derived ----------------------------------------

    public function testTheScrollRosterIsRefusedByTheCursorMap(): void
    {
        // ST-18 split: Table::KEY_* is scroll-only, so forName() answers none
        // of it. Walked off the class, so the seventh scroll spelling is
        // refused on the day it appears instead of being silently folded.
        foreach (self::scrollRoster() as $name => $spelling) {
            $this->assertNull(TableKeyMap::forName($spelling), $name);
            $this->assertNull(TableKeyMap::forName(\ucfirst($spelling)), $name);
        }
    }

    public function testEveryScrollConstantHasAScrollDispatchArm(): void
    {
        $arms = \array_values(\array_unique(self::constantArmsOf(Table::class, 'scrollYForKey')));
        $declared = \array_keys(self::scrollRoster());
        \sort($arms);
        \sort($declared);

        $this->assertSame(
            $declared,
            $arms,
            'The Table::KEY_* constants and scrollYForKey()\'s arms have drifted apart — scrollYForKey() falls through to `default` for a key it does not arm, which is a silent no-op for the host that pressed it.',
        );
    }

    // ---- the key-event vocabulary ------------------------------------------

    public function testNamedKeysResolveToTheCursorVocabulary(): void
    {
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Up)));
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Down)));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Left)));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Right)));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::PageUp)));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::PageDown)));
        $this->assertInstanceOf(RowFirstMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Home)));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::End)));
        $this->assertInstanceOf(ToggleCheckMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Space)));
    }

    public function testLeftRightDeltaCarriesDirection(): void
    {
        $this->assertSame(-1, (TableKeyMap::resolve(new KeyMsg(KeyType::Left)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertSame(1, (TableKeyMap::resolve(new KeyMsg(KeyType::Right)) ?? throw new \RuntimeException('mapped'))->delta);
    }

    public function testVimRunesResolveAndShiftCarriesTheCapitalRune(): void
    {
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j')));
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'k')));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'h')));
        $this->assertInstanceOf(ScrollColumnMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'l')));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'G', false, false, true)));
        $this->assertInstanceOf(ToggleCheckMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, ' ')));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'n')));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'p')));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'x')));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'g')));
    }

    public function testReleasesAndChordsAreNotAddressedToTheTable(): void
    {
        $this->assertNull(TableKeyMap::resolve(new KeyReleaseMsg(KeyType::Down)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Down, '', false, true)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j', true)));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Char, 'j', false, true)));
        // Shift on a named key stays outside the vocabulary; on Char the
        // rune itself carries it (tested above with 'G').
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Down, '', false, false, true)));
    }

    public function testKeyRepeatStillResolvesLikeAPress(): void
    {
        // Repeat is a key event the table may answer; only releases opt out.
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve(new KeyRepeatMsg(KeyType::Down)));
    }

    public function testWheelNotchesBecomeScrollByAndNothingElse(): void
    {
        $this->assertInstanceOf(ScrollByMsg::class, TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press)));
        $this->assertSame(-1, (TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertSame(1, (TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press)) ?? throw new \RuntimeException('mapped'))->delta);
        $this->assertNull(TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Motion)));
        $this->assertNull(TableKeyMap::resolve(new MouseWheelMsg(0, 0, MouseButton::Left, MouseAction::Press)));
    }

    public function testRawClicksAreNeverResolvedByTheMap(): void
    {
        // Coordinates are terminal-absolute; only the host can name a row.
        $this->assertNull(TableKeyMap::resolve(new MouseClickMsg(4, 10, MouseButton::Left, MouseAction::Press)));
        $this->assertNull(TableKeyMap::resolve(new MouseClickMsg(4, 10, MouseButton::Left, MouseAction::Release)));
        $this->assertNull(TableKeyMap::resolve(new MouseMotionMsg(4, 10, MouseButton::Left, MouseAction::Motion)));
    }

    // ---- the intent grammar, derived from src/ -----------------------------

    public function testIsIntentClassifiesEveryMessageThePackageShips(): void
    {
        $shipped = self::shippedMsgClasses();
        $named = self::isIntentNamedClasses();

        foreach ($shipped as $class) {
            $this->assertTrue(
                \in_array($class, $named, true) || \in_array($class, self::OUTPUT_MSGS, true),
                $class . ' is unclassified: a new src/*Msg.php is either table grammar (add it to TableKeyMap::isIntent()) or an output (add it to OUTPUT_MSGS).',
            );
        }

        foreach ($named as $class) {
            $this->assertContains($class, $shipped, $class . ' is named by isIntent() but no longer ships under src/.');
        }
    }

    public function testIsIntentAnswersTheRosterItsBodyNames(): void
    {
        $named = self::isIntentNamedClasses();

        foreach (self::shippedMsgClasses() as $class) {
            $this->assertSame(
                \in_array($class, $named, true),
                TableKeyMap::isIntent(self::instance($class)),
                $class . ' answers isIntent() differently from the roster its body names.',
            );
        }
    }

    public function testIntentsResolveToThemselves(): void
    {
        foreach (self::isIntentNamedClasses() as $class) {
            $intent = self::instance($class);
            $this->assertSame($intent, TableKeyMap::resolve($intent), $class . ' must pass through by identity');
        }
    }

    public function testMessagesTheTableDoesNotOwnAreNotIntents(): void
    {
        $foreign = [
            new KeyMsg(KeyType::Down),
            new MouseWheelMsg(1, 1, MouseButton::WheelDown, MouseAction::Press),
            new QuitMsg(),
            new RowSelectedMsg(0),
        ];
        foreach ($foreign as $msg) {
            $this->assertFalse(TableKeyMap::isIntent($msg), $msg::class . ' is not an intent');
        }
    }

    public function testForeignMessagesResolveToNull(): void
    {
        $this->assertNull(TableKeyMap::resolve(new QuitMsg()));
        $this->assertNull(TableKeyMap::resolve(new KeyMsg(KeyType::Enter)));
    }

    // ---- the derivation helpers ---------------------------------------------

    /**
     * The TEA cursor roster (`TableKeyMap::CURSOR_*`) as written in src/.
     *
     * @return array<string, string> constant name => spelling
     */
    private static function cursorRoster(): array
    {
        return self::constantsWithPrefix(TableKeyMap::class, 'CURSOR_');
    }

    /**
     * The imperative scroll roster (`Table::KEY_*`) as written in src/.
     *
     * @return array<string, string> constant name => spelling
     */
    private static function scrollRoster(): array
    {
        return self::constantsWithPrefix(Table::class, 'KEY_');
    }

    /**
     * @return array<string, string> constant name => value
     */
    private static function constantsWithPrefix(string $class, string $prefix): array
    {
        $roster = [];
        foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
            if (\is_string($value) && \str_starts_with($name, $prefix)) {
                $roster[$name] = $value;
            }
        }
        \ksort($roster);

        self::assertNotEmpty($roster, $class . ' carries no ' . $prefix . '* constant — the prefix these guards walk has been renamed, so the roster is walking nothing.');

        return $roster;
    }

    /**
     * The source text of one method, lifted through reflection so the walk
     * follows the method wherever it moves in the file.
     */
    private static function methodSource(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = \file((string) $ref->getFileName());
        self::assertNotFalse($lines, 'unreadable source for ' . $class . '::' . $method);

        return \implode('', \array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    /**
     * forName()'s arms as lowercase spelling => intent class.
     *
     * @return array<string, class-string<Msg>>
     */
    private static function forNameArms(): array
    {
        $ok = \preg_match_all("/^\s*'([a-z]+)' => new ([A-Za-z]+)\(\),$/m", self::methodSource(TableKeyMap::class, 'forName'), $sets, \PREG_SET_ORDER);
        self::assertGreaterThan(0, $ok === false ? 0 : $ok, 'forName() no longer answers with a literal-spelling new-Intent match; this walk reads its arms off that shape.');

        $ns = (new \ReflectionClass(TableKeyMap::class))->getNamespaceName();
        $derived = [];
        foreach ($sets as $set) {
            $class = $ns . '\\' . $set[2];
            self::assertTrue(\class_exists($class), $class . ' is named by a forName() arm but does not exist');
            self::assertArrayNotHasKey($set[1], $derived, 'forName() arms ' . $set[1] . ' twice');
            $derived[$set[1]] = $class;
        }

        return $derived;
    }

    /**
     * The `self::CONST =>` arms inside one method.
     *
     * @return list<string> constant names
     */
    private static function constantArmsOf(string $class, string $method): array
    {
        $ok = \preg_match_all('/self::([A-Z][A-Z_]*)\s*=>/', self::methodSource($class, $method), $found);
        self::assertGreaterThan(0, $ok === false ? 0 : $ok, $class . '::' . $method . '() no longer matches the `self::CONST =>` arm shape this walk reads.');

        return $found[1];
    }

    /**
     * Every message class the package ships, off the filesystem — the same
     * `glob(__DIR__ . '/../src/*.php')` idiom BareAccessorEraTest walks.
     *
     * @return list<class-string<Msg>>
     */
    private static function shippedMsgClasses(): array
    {
        $files = \glob(__DIR__ . '/../src/*Msg.php') ?: [];
        self::assertNotEmpty($files, 'no src/*Msg.php to walk — the intent guard has lost its target.');

        $ns = (new \ReflectionClass(TableKeyMap::class))->getNamespaceName();
        $classes = [];
        foreach ($files as $file) {
            $class = $ns . '\\' . \basename($file, '.php');
            self::assertTrue(\class_exists($class), $class . ' is a src/*Msg.php file that does not declare that class.');
            $classes[] = $class;
        }
        \sort($classes);

        return $classes;
    }

    /**
     * The classes isIntent()'s body names, off its source.
     *
     * @return list<class-string<Msg>>
     */
    private static function isIntentNamedClasses(): array
    {
        $ok = \preg_match_all('/\$msg instanceof ([A-Za-z]+)/', self::methodSource(TableKeyMap::class, 'isIntent'), $found);
        self::assertGreaterThan(0, $ok === false ? 0 : $ok, 'isIntent() no longer matches the `$msg instanceof X` shape this walk reads.');

        $ns = (new \ReflectionClass(TableKeyMap::class))->getNamespaceName();
        $classes = \array_map(static fn (string $short): string => $ns . '\\' . $short, $found[1]);
        \sort($classes);

        return $classes;
    }

    /**
     * A representative instance of a message class, built from its own
     * constructor signature so a new intent needs no edit here.
     */
    private static function instance(string $class): Msg
    {
        $ref = new \ReflectionClass($class);
        $args = [];
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            if ($param->isOptional()) {
                $args[] = $param->getDefaultValue();
                continue;
            }

            $args[] = match ((string) $param->getType()) {
                'int' => 0,
                'string' => 'id',
                default => throw new \RuntimeException($class . ' gained a required ' . (string) $param->getType() . ' parameter; this sample builder needs an arm for it.'),
            };
        }

        return $ref->newInstance(...$args);
    }
}
