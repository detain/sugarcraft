<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionUnionType;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Parser\PenForwardingOscHandler;
use SugarCraft\Vterm\Snapshot;
use SugarCraft\Vterm\Terminal as RootTerminal;
use SugarCraft\Vterm\Terminal\Terminal as FullTerminal;

/**
 * SV-04 (finding sugar-vterm-004): the two Terminal façades share ONE
 * contract surface — code written against one must retarget to the other
 * by changing the import, not the call sites.
 *
 * Each test pins one parity point twice: reflection for the declared
 * shape, and a cross-assignment run (one closure, both terminals) for the
 * value story. The alt-screen asymmetry and the emulator-only reply
 * channel are documented divergences, not parity points; they stay out of
 * scope here.
 */
final class FacadeContractParityTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string}>
     */
    public static function facadeProvider(): iterable
    {
        yield 'root' => [RootTerminal::class];
        yield 'emulator' => [FullTerminal::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('facadeProvider')]
    public function testFeedDeclaresSelfReturnOnBothFacades(string $class): void
    {
        $type = (new ReflectionMethod($class, 'feed'))->getReturnType();

        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame('self', $type->getName(), "{$class}::feed return type diverges from the unified self shape");
        self::assertFalse($type->allowsNull());
    }

    public function testFeedChainIsTheTerminalItselfOnBothFacades(): void
    {
        // Cross-assignment: one closure typed against the façade union;
        // the chaining result is the very object fed, either way.
        $chain = static fn (RootTerminal|FullTerminal $t): RootTerminal|FullTerminal => $t->feed('A');

        $root = RootTerminal::new(10, 3);
        $full = FullTerminal::new(10, 3);

        self::assertSame($root, $chain($root));
        self::assertSame($full, $chain($full));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('facadeProvider')]
    public function testFeedCapturedDeclaresSelfReturnOnBothFacades(string $class): void
    {
        $type = (new ReflectionMethod($class, 'feedCaptured'))->getReturnType();

        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame('self', $type->getName(), "{$class}::feedCaptured must chain like feed()");
    }

    public function testFeedCapturedChainIsTheTerminalItselfOnBothFacades(): void
    {
        $chain = static fn (RootTerminal|FullTerminal $t): RootTerminal|FullTerminal => $t->feedCaptured("cap\n");

        $root = RootTerminal::new(10, 3);
        $full = FullTerminal::new(10, 3);

        self::assertSame($root, $chain($root));
        self::assertSame($full, $chain($full));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('facadeProvider')]
    public function testWindowTitleIsNullableStringOnBothFacades(string $class): void
    {
        $type = (new ReflectionMethod($class, 'windowTitle'))->getReturnType();

        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame('string', $type->getName());
        self::assertTrue($type->allowsNull(), "{$class}::windowTitle must be ?string");
    }

    public function testWindowTitleValueStoryIsRetargetable(): void
    {
        $read = static fn (RootTerminal|FullTerminal $t): ?string => $t->feed("\x1b]0;Parity\x07")->windowTitle();
        $readEmpty = static fn (RootTerminal|FullTerminal $t): ?string => $t->feed("\x1b]0;\x07")->windowTitle();

        $root = RootTerminal::new(10, 3);
        $full = FullTerminal::new(10, 3);

        // Fresh: null on both — "no title yet" answers the same way.
        self::assertNull($root->windowTitle());
        self::assertNull($full->windowTitle());

        self::assertSame('Parity', $read($root));
        self::assertSame('Parity', $read($full));

        // Set-but-empty stays '' on both — null means never-set only.
        self::assertSame('', $readEmpty(RootTerminal::new(10, 3)));
        self::assertSame('', $readEmpty(FullTerminal::new(10, 3)));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('facadeProvider')]
    public function testWindowTitleSanitizedIsNullableStringOnBothFacades(string $class): void
    {
        $type = (new ReflectionMethod($class, 'windowTitleSanitized'))->getReturnType();

        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame('string', $type->getName());
        self::assertTrue($type->allowsNull(), "{$class}::windowTitleSanitized must be ?string");
    }

    public function testWindowTitleSanitizedAnswersIdenticallyOnBothFacades(): void
    {
        $sanitize = static fn (RootTerminal|FullTerminal $t): ?string => $t->feed("\x1b]0;a\x7fb\x9dc\x07")->windowTitleSanitized();

        self::assertNull(RootTerminal::new(10, 3)->windowTitleSanitized());
        self::assertNull(FullTerminal::new(10, 3)->windowTitleSanitized());
        self::assertSame('abc', $sanitize(RootTerminal::new(10, 3)));
        self::assertSame('abc', $sanitize(FullTerminal::new(10, 3)));
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('facadeProvider')]
    public function testColsRowsAccessorsAreDeclaredOnBothFacades(string $class): void
    {
        foreach (['cols', 'rows'] as $accessor) {
            $method = new ReflectionMethod($class, $accessor);
            $type = $method->getReturnType();

            self::assertInstanceOf(ReflectionNamedType::class, $type);
            self::assertSame('int', $type->getName(), "{$class}::{$accessor}() must return int");
        }
    }

    public function testColsRowsReadTheSameDimensionsOnBothFacades(): void
    {
        $dims = static fn (RootTerminal|FullTerminal $t): array => [$t->cols(), $t->rows()];

        self::assertSame([80, 24], $dims(RootTerminal::new()));
        self::assertSame([80, 24], $dims(FullTerminal::new()));
        self::assertSame([37, 11], $dims(RootTerminal::new(37, 11)));
        self::assertSame([37, 11], $dims(FullTerminal::new(37, 11)));
    }

    public function testRootReadonlyPropsStayCompatibleWithAccessors(): void
    {
        $root = RootTerminal::new(42, 7);

        self::assertSame(42, $root->cols);
        self::assertSame(7, $root->rows);
        self::assertSame($root->cols, $root->cols());
        self::assertSame($root->rows, $root->rows());
    }

    public function testSnapshotOfDoorIsUnionTypedOverBothFacades(): void
    {
        $type = (new ReflectionMethod(Snapshot::class, 'of'))->getParameters()[0]->getType();

        self::assertInstanceOf(ReflectionUnionType::class, $type, 'Snapshot::of must accept either façade');
        $names = array_map(static fn ($t) => $t->getName(), $type->getTypes());
        $expected = [FullTerminal::class, RootTerminal::class];
        sort($names);
        sort($expected);
        self::assertSame($expected, $names);
    }

    public function testSnapshotOfRootFacadeKeepsTheFeedRevision(): void
    {
        $root = RootTerminal::new(10, 3);
        $root->feed('hi');

        $snap = Snapshot::of($root, time: 2.5);

        self::assertSame(2.5, $snap->time);
        self::assertSame(1, $snap->revision, 'root captures ride the feed counter');
        self::assertInstanceOf(Cursor::class, $snap->cursor);
    }

    public function testSnapshotOfEmulatorFacadeCapturesTheFrame(): void
    {
        $full = FullTerminal::new(10, 3);
        $full->feed('ok');

        $snap = Snapshot::of($full, time: 1.5);

        self::assertSame('o', $snap->grid->cell(0, 0)->char);
        self::assertSame('k', $snap->grid->cell(0, 1)->char);
        // The emulator's Cursor\Cursor is converted to the snapshot's
        // root Cursor value object — the one class Snapshot::$cursor holds.
        self::assertInstanceOf(Cursor::class, $snap->cursor);
        self::assertSame(0, $snap->cursor->row);
        self::assertSame(2, $snap->cursor->col);
        // The emulator has no feed counter: its captures record revision 0.
        self::assertSame(0, $snap->revision);
        self::assertSame(1.5, $snap->time);

        // Frozen against later feeds, exactly like the root path.
        $full->feed('MORE');
        self::assertSame(' ', $snap->grid->cell(0, 2)->char);
    }

    public function testEmulatorExposesTheGridBorrowDoor(): void
    {
        // Snapshot::of's union branch needs a public grid door on the
        // emulator side too; pin its existence and live-buffer identity.
        self::assertTrue((new ReflectionClass(FullTerminal::class))->hasMethod('grid'));

        $full = FullTerminal::new(10, 3);
        $full->feed('x');
        self::assertSame('x', $full->grid()->cell(0, 0)->char);
    }

    public function testPenForwardingHandlerMirrorsTheNullUntilSetShape(): void
    {
        // The storage half of the windowTitle() parity: null = never set,
        // '' = explicitly set empty — the emulator ScreenHandler shape.
        $osc = new PenForwardingOscHandler();
        self::assertNull($osc->lastTitle());

        $osc->title('');
        self::assertSame('', $osc->lastTitle());
    }
}
