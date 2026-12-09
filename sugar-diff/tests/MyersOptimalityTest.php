<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffAlgorithm;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\LineKind;

/**
 * Randomised optimality harness for {@see \SugarCraft\Diff\Myers}: on a
 * fixed seed and a tiny alphabet, every case is checked against a
 * brute-force LCS-length oracle. Equal count must hit the oracle exactly
 * (a shortest edit script), and the side reconstruction must match the
 * inputs (the script byte-applies). The default table runs through the
 * same checks as a control; the bounded budget is deliberately left far
 * above these inputs so neither engine degrades here.
 *
 * The seed makes the whole family deterministic — a red is reproducible
 * from the case index alone.
 */
final class MyersOptimalityTest extends TestCase
{
    private const ITERATIONS = 400;
    private const ALPHABET = ['a', 'b', 'c', 'd'];
    private const MAX_ROWS = 10;

    public function test_every_random_case_carries_the_exact_lcs_length_and_applies(): void
    {
        mt_srand(0xC0FFEE);

        for ($case = 0; $case < self::ITERATIONS; $case++) {
            [$before, $after] = $this->randomPair();

            foreach (DiffAlgorithm::cases() as $algorithm) {
                $diff = Diff::compute($before, $after, DiffOptions::new()->withAlgorithm($algorithm));
                $rows = $diff->lines();

                $equal = 0;
                $oldSide = [];
                $newSide = [];
                foreach ($rows as $row) {
                    if ($row->kind === LineKind::Equal) {
                        $equal++;
                        $oldSide[] = $row->text;
                        $newSide[] = $row->text;
                    } elseif ($row->kind === LineKind::Delete) {
                        $oldSide[] = $row->text;
                    } else {
                        $newSide[] = $row->text;
                    }
                }

                self::assertSame(
                    $this->lcsLength($oldSide, $newSide),
                    $equal,
                    "case {$case} engine {$algorithm->name} is not a shortest edit script",
                );
                self::assertSame(
                    $this->sideLines($before),
                    $oldSide,
                    "case {$case} engine {$algorithm->name} does not apply to the before side",
                );
                self::assertSame(
                    $this->sideLines($after),
                    $newSide,
                    "case {$case} engine {$algorithm->name} does not apply to the after side",
                );
            }
        }
    }

    /**
     * Two terminated-text sides over the tiny alphabet, with the row counts
     * (including zero, the whole empty side) inside the brute-force range.
     *
     * @return array{0:string,1:string}
     */
    private function randomPair(): array
    {
        $beforeRows = $this->randomRows();
        $afterRows = $this->randomRows();

        $render = static fn (array $rows): string => $rows === [] ? '' : implode("\n", $rows) . "\n";

        return [$render($beforeRows), $render($afterRows)];
    }

    /** @return list<string> */
    private function randomRows(): array
    {
        $count = mt_rand(0, self::MAX_ROWS);
        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $rows[] = self::ALPHABET[mt_rand(0, count(self::ALPHABET) - 1)];
        }

        return $rows;
    }

    /** @param list<string> $rows @return list<string> */
    private function sideLines(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return explode("\n", rtrim($text, "\n"));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function lcsLength(array $a, array $b): int
    {
        $n = count($a);
        $m = count($b);
        $table = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $table[$i][$j] = $a[$i] === $b[$j]
                    ? $table[$i + 1][$j + 1] + 1
                    : max($table[$i + 1][$j], $table[$i][$j + 1]);
            }
        }

        return $table[0][0];
    }
}
