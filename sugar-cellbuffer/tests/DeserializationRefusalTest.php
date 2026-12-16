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
use SugarCraft\CellBuffer\Support\SerializedPayload;

/**
 * The deserialization refusal surface (sugar-cellbuffer-006 + 027): every
 * `__unserialize` door of the value-object family fails closed on a forged
 * payload — a MISSING key and a WRONG-TYPED value are both named
 * InvalidArgumentExceptions, never an undefined-index warning, a TypeError
 * leaking from a readonly property, or a silent `(int)`/`(string)` cast
 * (`col:'banana'` refuses, `height:3.9` refuses). The shape law has one
 * home, the SerializedPayload trait, and nested sub-payloads are inflated
 * through the child's own hook rather than a re-spelled copy of its rules.
 *
 * This file is the acceptance-pin census; the per-type suites keep their
 * own historic pins (byte-identical messages where the step froze them).
 */
final class DeserializationRefusalTest extends TestCase
{
    private static function fresh(string $class): object
    {
        // The hook runs on a freshly allocated instance, exactly as
        // unserialize() does.
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    // ─── Region (006 probe: missing origin; cast family) ─────────────────

    public function testRegionMissingOriginRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Region payload missing key 'origin'");

        self::fresh(Region::class)->__unserialize(['width' => 2, 'height' => 3]);
    }

    public function testRegionNonArrayOriginRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Region key 'origin' must be an array, got string");

        self::fresh(Region::class)->__unserialize(['origin' => 'nope', 'width' => 2, 'height' => 3]);
    }

    public function testRegionStringWidthRefusesNotCasts(): void
    {
        // The acceptance probe: 'abc' width refuses — the old door's
        // `(int)` cast minted width 0 from it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Region key 'width' must be an int, got string");

        self::fresh(Region::class)->__unserialize(['origin' => ['col' => 0, 'row' => 0], 'width' => 'abc', 'height' => 3]);
    }

    public function testRegionFloatDimensionRefusesNotTruncates(): void
    {
        // height:3.9 is a truncation request, not a dimension.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Region key 'height' must be an int, got float");

        self::fresh(Region::class)->__unserialize(['origin' => ['col' => 0, 'row' => 0], 'width' => 2, 'height' => 3.9]);
    }

    public function testRegionDelegatesOriginShapeToPosition(): void
    {
        // The sub-payload law lives in Position: a forged origin missing
        // 'row' refuses with POSITION's name, proving delegation.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Position payload missing key 'row'");

        self::fresh(Region::class)->__unserialize(['origin' => ['col' => 0], 'width' => 2, 'height' => 3]);
    }

    // ─── Position (cast family) ──────────────────────────────────────────

    public function testPositionStringColRefusesNotCasts(): void
    {
        // `col:'banana'` refuses — the historic `(int)` cast minted 0.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Position key 'col' must be an int, got string");

        self::fresh(Position::class)->__unserialize(['col' => 'banana', 'row' => 0]);
    }

    public function testPositionMissingKeyStillRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Position payload missing key 'row'");

        self::fresh(Position::class)->__unserialize(['col' => 1]);
    }

    // ─── Hyperlink (006 probe: missing url) ──────────────────────────────

    public function testHyperlinkMissingUrlRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Hyperlink payload missing key 'url'");

        self::fresh(Hyperlink::class)->__unserialize(['id' => 'x']);
    }

    public function testHyperlinkWrongTypedUrlRefusesNotCasts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Hyperlink key 'url' must be a string, got int");

        self::fresh(Hyperlink::class)->__unserialize(['url' => 42, 'id' => '']);
    }

    public function testHyperlinkWireLawRidesTheConstructor(): void
    {
        // The dropped inline duplicate means the OSC 8 security checks now
        // run from ONE place: a control byte in the payload still refuses,
        // worded exactly as the constructor words it.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Hyperlink URL must not contain control characters');

        self::fresh(Hyperlink::class)->__unserialize(['url' => "a\x1b[31m", 'id' => '']);
    }

    // ─── Style (006 probe: attrs:'bold' is a named refusal, not TypeError)

    public function testStyleWrongTypedAttrsIsNamedRefusalNotTypeError(): void
    {
        try {
            self::fresh(Style::class)->__unserialize(['fg' => null, 'bg' => null, 'attrs' => 'bold']);
            $this->fail('wrong-typed attrs must refuse by name');
        } catch (\TypeError $e) {
            $this->fail('TypeError leaked instead of a named refusal: ' . $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("Style key 'attrs' must be an int, got string", $e->getMessage());
        }
    }

    public function testStyleWrongTypedFgIsNamedRefusalNotTypeError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Style key 'fg' must be an int or null, got string");

        self::fresh(Style::class)->__unserialize(['fg' => 'red', 'bg' => null, 'attrs' => 0]);
    }

    public function testStyleOptionalSlotKeyIsStillTyped(): void
    {
        // Optional never means untyped: a present-but-string fgSlot refuses
        // even though a MISSING fgSlot restores fine (legacy shape).
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Style key 'fgSlot' must be an int or null, got string");

        self::fresh(Style::class)->__unserialize(['fg' => null, 'bg' => null, 'attrs' => 0, 'fgSlot' => 'four']);
    }

    public function testStyleChannelLawRidesTheConstructor(): void
    {
        // Belt pairing is the constructor's law; the wire door reaches it
        // through delegation, worded identically to the open door.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Style foreground pairs palette slot 4 with RGB');

        self::fresh(Style::class)->__unserialize(['fg' => 0xFF0000, 'bg' => null, 'attrs' => 0, 'fgSlot' => 4]);
    }

    // ─── Cell (cast family + nested shape) ───────────────────────────────

    public function testCellStringWidthRefusesNotCasts(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cell key 'width' must be an int, got string");

        self::fresh(Cell::class)->__unserialize(['rune' => 'a', 'style' => null, 'link' => null, 'width' => 'banana']);
    }

    public function testCellWrongTypedRuneRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cell key 'rune' must be a string, got int");

        self::fresh(Cell::class)->__unserialize(['rune' => 97, 'style' => null, 'link' => null, 'width' => 1]);
    }

    public function testCellStyleSubPayloadLawLivesInStyle(): void
    {
        // A nested style missing 'attrs' refuses with STYLE's name — the
        // fifth/sixth inline duplicates are gone; each type owns its shape.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Style payload missing key 'attrs'");

        self::fresh(Cell::class)->__unserialize(['rune' => 'x', 'style' => ['fg' => null, 'bg' => null], 'link' => null, 'width' => 1]);
    }

    public function testCellLinkSubPayloadLawLivesInHyperlink(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Hyperlink payload missing key 'id'");

        self::fresh(Cell::class)->__unserialize(['rune' => 'x', 'style' => null, 'link' => ['url' => 'https://a.dev'], 'width' => 1]);
    }

    // ─── Buffer (027 probes: keyed grid, wrong-typed entries/dims) ───────

    public function testBufferRefusesAKeyedGrid(): void
    {
        // array_is_list re-check: cells are addressed by position, so a
        // grid with string keys cannot be a grid at all.
        $blank = ['rune' => ' ', 'style' => null, 'link' => null, 'width' => 1];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Buffer grid must be a list (sequential integer keys from 0), got a keyed array');

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 1, 'grid' => ['a' => $blank]]);
    }

    public function testBufferRefusesAGappedGrid(): void
    {
        // Sequential keys from 0 — a 0/2 hole is not a list either.
        $blank = ['rune' => ' ', 'style' => null, 'link' => null, 'width' => 1];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Buffer grid must be a list (sequential integer keys from 0), got a keyed array');

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 2, 'grid' => [0 => $blank, 2 => $blank]]);
    }

    public function testBufferMissingDimensionRefusesByNameNotZeroCast(): void
    {
        // The old door zero-cast a missing width into the 0xN dimension
        // refusal; the named key refusal is strictly more honest.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Buffer payload missing key 'width'");

        self::fresh(Buffer::class)->__unserialize(['height' => 1, 'grid' => []]);
    }

    public function testBufferWrongTypedHeightRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Buffer key 'height' must be an int, got string");

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 'one', 'grid' => []]);
    }

    public function testBufferMissingGridRefusesByNameNotEmptyCast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Buffer payload missing key 'grid'");

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 1]);
    }

    public function testBufferWrongTypedGridEntryRefusesByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Buffer cell payload must be an array, got string');

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 1, 'grid' => ['not-a-cell']]);
    }

    public function testBufferEntryShapeLawLivesInCell(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cell payload missing key 'rune'");

        self::fresh(Buffer::class)->__unserialize(['width' => 1, 'height' => 1, 'grid' => [['style' => null, 'link' => null, 'width' => 1]]]);
    }

    // ─── The one-home grep gate, asserted in code ────────────────────────

    public function testRequireKeyHasExactlyOneHomeInTheFamily(): void
    {
        // Acceptance grep: `grep -rc 'function requireKey' src/` must show
        // one file — the trait. Asserted over the source text so the pin
        // cannot drift with a rename of the src layout.
        $srcDir = \dirname(__DIR__) . '/src';
        $owners = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php')
                && str_contains((string) file_get_contents($file->getPathname()), 'function requireKey(')) {
                $owners[] = $file->getPathname();
            }
        }

        $this->assertSame(
            [$srcDir . '/Support/SerializedPayload.php'],
            $owners,
            'requireKey must live in exactly one file: the SerializedPayload trait',
        );
    }

    public function testEveryFamilyDoorUsesTheTrait(): void
    {
        foreach ([Position::class, Region::class, Hyperlink::class, Style::class, Cell::class, Buffer::class] as $class) {
            $this->assertContains(
                SerializedPayload::class,
                class_uses($class),
                "{$class} must route its deserialization refusals through the shared trait",
            );
        }
    }
}
