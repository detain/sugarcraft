<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Toast;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Feedback\Alert as FeedbackAlert;
use SugarCraft\Dashboard\Components\Toast\Level;
use SugarCraft\Toast\ToastType;

/**
 * The severity VO (finding sugar-dashboard-041): every bridge, coercion and
 * shared table that lets one enum answer "what severity is this?" for the
 * toast, feedback and modal alert families.
 */
final class LevelTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // fromString / toToastType / fromToastType bridges
    // ═══════════════════════════════════════════════════════════════

    /**
     * Round trip through the sugar-toast engine vocabulary: Level ->
     * ToastType -> Level must land back on the identical case, and the two
     * enums must agree on the shared string value at every hop.
     */
    public function testToastTypeBridgeRoundTripsEverySeverity(): void
    {
        foreach (Level::cases() as $level) {
            $type = $level->toToastType();

            $this->assertInstanceOf(ToastType::class, $type);
            $this->assertSame($level->value, $type->value, 'value-matched across the bridge');
            $this->assertSame($level, Level::fromToastType($type));
        }
    }

    /**
     * The other leg: the engine's own vocabulary round-trips back through
     * the VO — total in both directions, which is what withTheme() reads.
     */
    public function testToastTypeLegRoundTripsFromTheEngineSide(): void
    {
        foreach (ToastType::cases() as $type) {
            $this->assertSame($type, Level::fromToastType($type)->toToastType());
        }
    }

    /**
     * fromString maps each backing spelling onto its case — the string leg
     * Feedback\Alert's consts feed the same doors.
     */
    public function testFromStringMapsEachSpelling(): void
    {
        foreach (Level::cases() as $level) {
            $this->assertSame($level, Level::fromString($level->value));
        }
    }

    /**
     * The Feedback\Alert string consts ARE the enum's values — the "maps
     * through" half of the unification, pinned so a respelling on one side
     * cannot silently fork the vocabularies again.
     */
    public function testFeedbackAlertConstsMapThroughTheVo(): void
    {
        $this->assertSame(Level::Info->value, FeedbackAlert::Info);
        $this->assertSame(Level::Success->value, FeedbackAlert::Success);
        $this->assertSame(Level::Warning->value, FeedbackAlert::Warning);
        $this->assertSame(Level::Error->value, FeedbackAlert::Error);

        $this->assertSame(Level::Error, Level::fromString(FeedbackAlert::Error));
    }

    public function testFromStringRejectsUnknownSpelling(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Level::fromString('banana');
    }

    public function testFromStringIsCaseSensitive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Level::fromString('INFO');
    }

    public function testFromStringNamesTheValidSpellingsInItsError(): void
    {
        try {
            Level::fromString('banana');
            $this->fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            foreach (Level::cases() as $level) {
                $this->assertStringContainsString($level->value, $e->getMessage());
            }
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // coerce — the one normalizer behind every widened door
    // ═══════════════════════════════════════════════════════════════

    public function testCoercePassesThroughEachDoorShape(): void
    {
        foreach (Level::cases() as $level) {
            $this->assertSame($level, Level::coerce($level), 'the VO leg is a pass-through');
            $this->assertSame($level, Level::coerce($level->value), 'the string leg maps through fromString');
            $this->assertSame($level, Level::coerce($level->toToastType()), 'the engine leg maps through fromToastType');
        }
    }

    public function testCoerceRejectsGarbageStrings(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Level::coerce('');
    }

    // ═══════════════════════════════════════════════════════════════
    // palette — the one severity table the components read
    // ═══════════════════════════════════════════════════════════════

    /**
     * @return iterable<string, array{0: Level, 1: array{0: string, 1: string, 2: string}}>
     */
    public static function providePalettes(): iterable
    {
        yield 'info'    => [Level::Info,    ['#1E3A5F', '#E5E7EB', '#3B82F6']];
        yield 'warning' => [Level::Warning, ['#451A03', '#FEF3C7', '#F59E0B']];
        yield 'error'   => [Level::Error,   ['#450A0A', '#FEE2E2', '#EF4444']];
        yield 'success' => [Level::Success, ['#052E16', '#DCFCE7', '#22C55E']];
    }

    /**
     * The rows are the historical per-component literals byte for byte —
     * the move onto the VO must not restyle anything.
     *
     * @dataProvider providePalettes
     *
     * @param array{0: string, 1: string, 2: string} $expected
     */
    public function testPaletteRowsAreTheHistoricalTriples(Level $level, array $expected): void
    {
        $this->assertSame($expected, $level->palette());
    }

    public function testPaletteCoversEverySeverity(): void
    {
        $table = (new \ReflectionClass(Level::class))->getConstant('PALETTE');
        $this->assertIsArray($table);
        $this->assertSame(
            array_map(static fn (Level $l): string => $l->value, Level::cases()),
            array_keys($table),
            'the table is keyed by the enum spellings, no orphan rows',
        );
    }

    // ═══════════════════════════════════════════════════════════════
    // icon / isError / isHighlighted
    // ═══════════════════════════════════════════════════════════════

    public function testIconsAreTheSharedSeverityGlyphs(): void
    {
        $this->assertSame('ℹ', Level::Info->icon());
        $this->assertSame('⚠', Level::Warning->icon());
        $this->assertSame('✖', Level::Error->icon());
        $this->assertSame('✓', Level::Success->icon());
    }

    public function testIsErrorFlagsOnlyTheErrorSeverity(): void
    {
        foreach (Level::cases() as $level) {
            $this->assertSame($level === Level::Error, $level->isError());
        }
    }

    public function testIsHighlightedFlagsErrorAndWarning(): void
    {
        $this->assertTrue(Level::Error->isHighlighted());
        $this->assertTrue(Level::Warning->isHighlighted());
        $this->assertFalse(Level::Info->isHighlighted());
        $this->assertFalse(Level::Success->isHighlighted());
    }
}
