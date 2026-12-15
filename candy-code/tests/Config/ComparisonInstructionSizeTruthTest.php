<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Runtime;

/**
 * The shipped comparison sheet sells our instruction-size caps twice: the INS-18
 * row of the feature matrix and the `Size limits` row of the instructions table.
 * Both sentences quote the SAME three ceilings, and they must be derived from the
 * live instruction-side constants rather than remembered as literals:
 *
 *  - `InstructionFileLoader::MAX_DOCUMENT_BYTES` — the per-document read cap
 *    (61_440 = 60 KiB; 64 KiB framed minus 4 KiB of headroom for the framing);
 *  - `Runtime::MAX_INSTRUCTION_DOCUMENT_BYTES` — the per-document framed cap
 *    after escaping (65_536 = 64 KiB);
 *  - `Runtime::MAX_INSTRUCTION_BYTES` — the total budget across all documents
 *    (131_072 = 128 KiB).
 *
 * The rule-side pair (`RuleLoader::MAX_FILE_BYTES` and
 * `Runtime::MAX_STANDING_RULE_BYTES`, both 65_536) is a DIFFERENT family; a
 * review once judged the published caps false by looking only there. This guard
 * prices against the instruction trio so the sentence and the constants can
 * never drift apart silently again.
 *
 * Covers register row candy-code-152 (candy-code-STEP-144): a republished stale
 * number reddens here, not in the next audit.
 */
final class ComparisonInstructionSizeTruthTest extends TestCase
{
    private const COMPARISON_PATH = __DIR__ . '/../../COMPARISON.md';

    public function testTheTreeStillCarriesTheCeilingsThisGuardPrices(): void
    {
        $read = InstructionFileLoader::MAX_DOCUMENT_BYTES;
        $framed = (new ReflectionClassConstant(Runtime::class, 'MAX_INSTRUCTION_DOCUMENT_BYTES'))->getValue();
        $total = (new ReflectionClassConstant(Runtime::class, 'MAX_INSTRUCTION_BYTES'))->getValue();

        self::assertIsInt($read);
        self::assertIsInt($framed);
        self::assertIsInt($total);

        // The doc quotes KiB, so a non-integral KiB ceiling would make every
        // published sentence unpriceable by rounding.
        self::assertSame(0, $read % 1024, 'per-document read cap is not a whole number of KiB');
        self::assertSame(0, $framed % 1024, 'per-document framed cap is not a whole number of KiB');
        self::assertSame(0, $total % 1024, 'total instruction budget is not a whole number of KiB');

        // The documented ladder: the read cap leaves headroom under the framed
        // cap, and one doc can never eat the whole total on its own.
        self::assertLessThan($framed, $read, 'read cap must stay below the framed cap');
        self::assertLessThan($total, $framed, 'framed cap must stay below the total budget');
    }

    public function testTheComparisonRowsStateExactlyTheLiveCeilings(): void
    {
        [$read, $framed, $total] = self::liveCeilingsKiB();

        $insRow = self::comparisonRowWithPrefix('| INS-18 |');
        $sizeRow = self::comparisonRowWithPrefix('| **Size limits** |');

        $insExpected = sprintf('%d KiB read cap per doc, %d KiB framed, %d KiB total', $read, $framed, $total);
        $sizeExpected = sprintf('%d KiB/file read, %d KiB framed per doc, %d KiB total', $read, $framed, $total);

        self::assertNull(
            self::firstMismatch($insRow, $insExpected),
            'INS-18 row no longer states the live instruction ceilings'
        );
        self::assertNull(
            self::firstMismatch($sizeRow, $sizeExpected),
            'Size limits row no longer states the live instruction ceilings'
        );
    }

    public function testTheCheckerBitesAPlantedStaleCeiling(): void
    {
        [$read, $framed, $total] = self::liveCeilingsKiB();

        $sentence = sprintf('%d KiB read cap per doc, %d KiB framed, %d KiB total', $read, $framed, $total);
        $row = self::comparisonRowWithPrefix('| INS-18 |');

        // Control: the shipped row matches the live trio.
        self::assertNull(self::firstMismatch($row, $sentence));

        // Planted stale read cap: the guard must name the mismatch.
        $staleRead = sprintf('%d KiB read cap per doc, %d KiB framed, %d KiB total', $read + 1, $framed, $total);
        self::assertNotNull(self::firstMismatch($row, $staleRead));

        // Planted stale total: same bite.
        $staleTotal = sprintf('%d KiB read cap per doc, %d KiB framed, %d KiB total', $read, $framed, $total + 2);
        self::assertNotNull(self::firstMismatch($row, $staleTotal));
    }

    /**
     * @return array{int, int, int} the three live ceilings expressed in KiB
     */
    private static function liveCeilingsKiB(): array
    {
        return [
            intdiv(InstructionFileLoader::MAX_DOCUMENT_BYTES, 1024),
            intdiv((new ReflectionClassConstant(Runtime::class, 'MAX_INSTRUCTION_DOCUMENT_BYTES'))->getValue(), 1024),
            intdiv((new ReflectionClassConstant(Runtime::class, 'MAX_INSTRUCTION_BYTES'))->getValue(), 1024),
        ];
    }

    private static function comparisonRowWithPrefix(string $prefix): string
    {
        $matches = array_values(array_filter(
            file(self::COMPARISON_PATH, FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line): bool => str_starts_with($line, $prefix),
        ));

        self::assertCount(
            1,
            $matches,
            sprintf('expected exactly one COMPARISON.md row starting with %s', $prefix),
        );

        return $matches[0];
    }

    private static function firstMismatch(string $row, string $sentence): ?string
    {
        if (str_contains($row, $sentence)) {
            return null;
        }

        return sprintf('row does not contain "%s"; row: %s', $sentence, $row);
    }
}
