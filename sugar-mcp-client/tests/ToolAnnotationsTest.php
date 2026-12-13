<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\McpTool;
use SugarCraft\McpClient\ToolAnnotations;

/**
 * The typed view leg (BO #28). Two laws drive every pin:
 *
 *  - NO COERCION: an unverified claim is no claim, so a wrong-shaped value
 *    reads as null while raw() stays byte-identical (the verbatim-carry law
 *    in McpTool's constructor docblock is untouched by this view).
 *  - FORWARD COMPAT: hint keys from future spec revisions ride through
 *    extra() verbatim, exactly as the "hint keys from any future revision
 *    ride through the same verbatim law untouched" sentence promises.
 */
final class ToolAnnotationsTest extends TestCase
{
    public function testAllFiveKnownClaimsRoundTripTyped(): void
    {
        $raw = [
            'title' => 'Lookup',
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];
        $view = ToolAnnotations::fromArray($raw);

        self::assertSame('Lookup', $view->title());
        self::assertTrue($view->readOnlyHint());
        self::assertFalse($view->destructiveHint());
        self::assertTrue($view->idempotentHint());
        self::assertFalse($view->openWorldHint());
        self::assertSame(5, $view->count());
        self::assertSame($raw, $view->raw());
        self::assertTrue($view->isReadOnly());
    }

    public function testWrongShapedClaimsDegradeToNullAndNeverTouchRaw(): void
    {
        $raw = [
            'readOnlyHint' => 'yes',
            'title' => 5,
            'destructiveHint' => 1,
            'idempotentHint' => true,
        ];
        $view = ToolAnnotations::fromArray($raw);

        // The untrusted claims read as "no claim"…
        self::assertNull($view->title());
        self::assertNull($view->readOnlyHint());
        self::assertNull($view->destructiveHint());
        // …while the well-typed sibling still reads true.
        self::assertTrue($view->idempotentHint());
        self::assertSame(1, $view->count());
        // The verbatim law: the bag itself is NOT sanitised by the view.
        self::assertSame($raw, $view->raw());
        self::assertSame([], $view->extra());
    }

    public function testUnknownHintKeysRideThroughExtraVerbatim(): void
    {
        $raw = ['title' => 'T', 'sandboxHint' => true, 'weird' => ['nested' => 1]];
        $view = ToolAnnotations::fromArray($raw);

        self::assertSame(['sandboxHint' => true, 'weird' => ['nested' => 1]], $view->extra());
        self::assertSame($raw, $view->raw());
        self::assertSame('T', $view->title());
        // Unknown keys never join count(): only the five known claims count.
        self::assertSame(1, $view->count());
    }

    public function testEmptyRawCarriesNoClaims(): void
    {
        $view = ToolAnnotations::fromArray([]);

        self::assertNull($view->title());
        self::assertNull($view->readOnlyHint());
        self::assertNull($view->destructiveHint());
        self::assertNull($view->idempotentHint());
        self::assertNull($view->openWorldHint());
        self::assertSame(0, $view->count());
        self::assertSame([], $view->extra());
        self::assertSame([], $view->raw());
        self::assertFalse($view->isReadOnly());
    }

    public function testIsReadOnlyNeedsAnExplicitWellTypedTrue(): void
    {
        self::assertFalse(ToolAnnotations::fromArray([])->isReadOnly());
        self::assertFalse(ToolAnnotations::fromArray(['readOnlyHint' => false])->isReadOnly());
        // A string 'true' is not a bool: degraded to null, never honoured.
        self::assertFalse(ToolAnnotations::fromArray(['readOnlyHint' => 'true'])->isReadOnly());
        self::assertTrue(ToolAnnotations::fromArray(['readOnlyHint' => true])->isReadOnly());
    }

    public function testHasReportsPresenceNotTrust(): void
    {
        $view = ToolAnnotations::fromArray(['readOnlyHint' => 'yes']);

        self::assertTrue($view->has('readOnlyHint'));
        self::assertFalse($view->has('title'));
    }

    public function testMcpToolExposesTheTypedView(): void
    {
        $tool = McpTool::tryFromArray([
            'name' => 'lookup',
            'description' => 'look things up',
            'inputSchema' => ['type' => 'object'],
            'annotations' => ['title' => 'Lookup', 'readOnlyHint' => true],
        ], 'svc');

        self::assertInstanceOf(McpTool::class, $tool);
        $view = $tool->typedAnnotations();
        self::assertSame('Lookup', $view->title());
        self::assertTrue($view->isReadOnly());
        // The raw property is untouched: the view is derived, not stored.
        self::assertSame(['title' => 'Lookup', 'readOnlyHint' => true], $tool->annotations);
    }

    public function testToolsWithoutAnnotationsGetAnEmptyView(): void
    {
        $tool = McpTool::tryFromArray(['name' => 'ping', 'inputSchema' => []], 'svc');

        self::assertInstanceOf(McpTool::class, $tool);
        self::assertSame([], $tool->typedAnnotations()->raw());
        self::assertFalse($tool->typedAnnotations()->isReadOnly());
    }

    public function testWrongToplevelAnnotationsStayRefusedByTheExistingGate(): void
    {
        // The stdio gate's is_array arm keeps refusing a non-array
        // annotations bag; the typed view changes nothing about that law.
        self::assertNull(McpTool::tryFromArray([
            'name' => 'x',
            'inputSchema' => [],
            'annotations' => 'nope',
        ], 'svc'));
        self::assertNull(McpTool::tryFromWireDefinition([
            'name' => 'x',
            'inputSchema' => [],
            'annotations' => 7,
        ], 'svc'));
    }

    public function testRawIdentitySurvivesTheToolTrip(): void
    {
        $raw = ['title' => 'R', 'readOnlyHint' => true, 'futureHint' => 'x'];
        $tool = McpTool::tryFromArray([
            'name' => 'r',
            'inputSchema' => [],
            'annotations' => $raw,
        ], 'svc');

        self::assertInstanceOf(McpTool::class, $tool);
        self::assertSame($raw, $tool->typedAnnotations()->raw());
    }

    public function testExtraExcludesAllFiveKnownKeys(): void
    {
        $raw = [
            'title' => 'a',
            'readOnlyHint' => true,
            'destructiveHint' => true,
            'idempotentHint' => true,
            'openWorldHint' => true,
            'zeta' => 1,
            'alpha' => 2,
        ];

        self::assertSame(['zeta' => 1, 'alpha' => 2], ToolAnnotations::fromArray($raw)->extra());
    }
}
