<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Position;
use SugarCraft\CellBuffer\Region;
use SugarCraft\CellBuffer\Style;
use SugarCraft\CellBuffer\Support\RepeatGate;
use SugarCraft\CellBuffer\Support\SerializedPayload;
use SugarCraft\CellBuffer\Support\SgrEmitter;

/**
 * The CB-30 moves left class_alias shims at the old Diff\ paths. Those shims
 * are retired: the canonical Support classes are the only names, so a
 * consumer that still imports Diff\RepeatGate or Diff\SgrEmitter fails loudly
 * instead of resolving through a façade.
 */
final class SupportMoveTest extends TestCase
{
    public function testCanonicalSupportClassesResolve(): void
    {
        self::assertTrue(class_exists(SgrEmitter::class));
        self::assertTrue(class_exists(RepeatGate::class));
        self::assertIsBool(RepeatGate::worth(6, 1));
        self::assertIsString(SgrEmitter::emit(null));
    }

    /**
     * Checks the source files rather than autoloading the names: a stale vendor
     * classmap can still list a deleted Diff\ shim, and an autoloading
     * class_exists() would then include a missing file and raise a warning.
     */
    public function testRetiredDiffShimsAreGone(): void
    {
        $srcDir = dirname(__DIR__) . '/src/Diff';
        self::assertFileDoesNotExist($srcDir . '/RepeatGate.php');
        self::assertFileDoesNotExist($srcDir . '/SgrEmitter.php');
        self::assertFalse(class_exists('SugarCraft\\CellBuffer\\Diff\\RepeatGate', false));
        self::assertFalse(class_exists('SugarCraft\\CellBuffer\\Diff\\SgrEmitter', false));
    }

    /**
     * STEP-111 moved the deserialization shape guards into one home: the
     * SerializedPayload trait. The four private requireKey copies the
     * family carried (Position/Style/Cell/Buffer) are retired — each door
     * must now inherit the guard from the trait, never declare its own.
     */
    public function testSerializedPayloadTraitResolvesAndOwnsTheGuard(): void
    {
        self::assertTrue(trait_exists(SerializedPayload::class));

        // PHP reports a trait-composed method as declared by the USING
        // class, so getDeclaringClass() cannot see the trait — the source
        // FILE is the one-home truth: each door's requireKey must be the
        // trait's body, and a re-spelled local copy would point at the
        // class's own file instead.
        $traitFile = (new \ReflectionClass(SerializedPayload::class))->getFileName();

        foreach ([Position::class, Region::class, Hyperlink::class, Style::class, Cell::class, Buffer::class] as $class) {
            self::assertContains(SerializedPayload::class, (array) class_uses($class),
                "{$class} must compose the shared SerializedPayload trait");
            self::assertSame(
                $traitFile,
                (new \ReflectionMethod($class, 'requireKey'))->getFileName(),
                "{$class} must reach requireKey through the trait, not declare its own copy",
            );
        }
    }
}
