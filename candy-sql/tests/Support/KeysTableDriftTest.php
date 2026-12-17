<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Sql\App\KeyMap;

/**
 * candy-sql-005 guard: the README keys tables and the live chord roster
 * cannot drift apart, in either direction and fail-closed.
 *
 * The cell-for-cell cross-check in tests/App/HelpOverlayTest pins README
 * against KeyMap — which is exactly how SQL-O11's live PgDn/PgUp browse
 * paging slipped through: the roster itself had gone stale against App
 * dispatch, and the README faithfully mirrored the stale roster. This
 * guard adds the legs that check was missing:
 *
 *  - both tables are re-parsed by their own column delimiter on every
 *    run, and a vanished table or an empty cell/action goes red — equal
 *    empty hands can no longer pass as agreement;
 *  - the roster is pinned against a live sweep of src/App.php: every
 *    KeyType constant the dispatch arms must be represented by a roster
 *    cell, and a mapped constant that stops being armed goes red too,
 *    so the sweep itself cannot fossilise.
 *
 * There is deliberately NO frozen row count anywhere in this file: both
 * censuses are re-derived on every run (the DeprecationDocDriftTest
 * idiom). Deleting a README row fails the shipped→README leg naming the
 * cell; planting a phantom row fails the README→shipped leg naming it.
 */
final class KeysTableDriftTest extends TestCase
{
    private const CLIENT_TABLE = '/^## Keys\n.*?\n\|[-]+\|[-]+\|\n(.*?)\n\n/s m';
    private const ADMIN_TABLE = '/^### Admin Dashboard Keys\n.*?\n\|[-]+\|[-]+\|\n(.*?)\n\n/s m';

    /**
     * KeyType constants src/App.php dispatches on (Char excluded — it is
     * the umbrella for rune chords, whose cells the roster/README equality
     * legs already hold together) mapped to the roster cells that carry
     * them. A dispatch constant with no roster cell, or a mapped constant
     * nothing arms any more, is red by name.
     *
     * @var array<string, list<string>>
     */
    private const DISPATCH_CELLS = [
        'Tab' => ['Tab'],
        'Up' => ['↑/↓ or j/k', '[j/k] [↑/↓]'],
        'Down' => ['↑/↓ or j/k', '[j/k] [↑/↓]'],
        'Left' => ['←/→ or h/l'],
        'Right' => ['←/→ or h/l'],
        'Enter' => ['Enter / Space (Tables pane)', 'Enter (query pane)', '[Enter] / [Esc]'],
        'Space' => ['Enter / Space (Tables pane)'],
        'Backspace' => ['Backspace'],
        'Escape' => ['q / Esc', '[Enter] / [Esc]'],
        'PageUp' => ['PgUp (Tables or Rows pane)'],
        'PageDown' => ['PgDn (Tables or Rows pane)'],
    ];

    public function testTheReadmeTablesParseFailClosed(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        foreach (['client' => self::CLIENT_TABLE, 'admin' => self::ADMIN_TABLE] as $label => $pattern) {
            $rows = $this->parseTable($readme, $pattern, $label);
            $this->assertNotSame([], $rows, "the $label keys table parsed empty");
        }
    }

    public function testEveryReadmeRowMapsToAShippedBinding(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertSameCells(
            $this->cells($this->parseTable($readme, self::CLIENT_TABLE, 'client')),
            $this->cells(KeyMap::CLIENT),
            'client table',
        );
        $this->assertSameCells(
            $this->cells($this->parseTable($readme, self::ADMIN_TABLE, 'admin')),
            $this->cells(KeyMap::ADMIN),
            'admin table',
        );
    }

    public function testEveryShippedBindingHasAReadmeRow(): void
    {
        // The mirror leg, named separately so a failure says which law
        // broke: a roster cell the README no longer documents.
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertSameCells(
            $this->cells($this->parseTable($readme, self::CLIENT_TABLE, 'client')),
            $this->cells(KeyMap::CLIENT),
            'client table',
        );
        $this->assertSameCells(
            $this->cells($this->parseTable($readme, self::ADMIN_TABLE, 'admin')),
            $this->cells(KeyMap::ADMIN),
            'admin table',
        );
    }

    public function testTheRosterCarriesEveryChordAppDispatchArms(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/App.php');
        preg_match_all('/KeyType::([A-Z][A-Za-z]*)/', $src, $m);
        $armed = array_values(array_unique(array_diff($m[1], ['Char'])));
        sort($armed);
        $mapped = array_keys(self::DISPATCH_CELLS);
        sort($mapped);
        $this->assertSame(
            $mapped,
            $armed,
            'src/App.php dispatch and the swept constant map drifted — re-derive DISPATCH_CELLS from the live sweep',
        );

        $roster = [...$this->cells(KeyMap::CLIENT), ...$this->cells(KeyMap::ADMIN)];
        foreach ($armed as $constant) {
            $carriers = array_intersect(self::DISPATCH_CELLS[$constant], $roster);
            $this->assertNotSame(
                [],
                $carriers,
                "KeyType::$constant is armed in App dispatch but no roster cell (and so no README row) carries it",
            );
        }
    }

    /**
     * @param string $pattern table-body capture for this table
     * @return list<array{cell:string, action:string}>
     */
    private function parseTable(string $readme, string $pattern, string $label): array
    {
        $this->assertSame(1, preg_match($pattern, $readme, $block), "the $label keys table is missing or its delimiter band changed");
        $rows = [];
        foreach (explode("\n", trim($block[1])) as $lineNo => $line) {
            if (!str_starts_with($line, '|')) {
                $this->fail("non-table line inside the $label keys table: " . substr($line, 0, 40));
            }
            // Two-column table: exactly three delimiter pipes per row.
            $columns = explode('|', trim($line, '|'));
            $this->assertCount(2, $columns, "the $label keys table row " . ($lineNo + 1) . ' is not two columns');
            $cell = trim(str_replace('`', '', $columns[0]));
            $action = trim($columns[1]);
            $this->assertNotSame('', $cell, "empty key cell in the $label keys table row " . ($lineNo + 1));
            $this->assertNotSame('', $action, "empty action cell in the $label keys table row " . ($lineNo + 1));
            $rows[] = ['cell' => $cell, 'action' => $action];
        }

        return $rows;
    }

    /**
     * @param list<array{cell: string}> $rows
     * @return list<string>
     */
    private function cells(array $rows): array
    {
        $cells = array_column($rows, 'cell');
        sort($cells);
        return array_values($cells);
    }

    /**
     * Multiset equality reported by member and by side: name what drifted
     * and which side drifted, never a bare count.
     *
     * @param list<string> $readmeCells @param list<string> $rosterCells
     */
    private function assertSameCells(array $readmeCells, array $rosterCells, string $subject): void
    {
        $phantom = $this->multisetDiff($readmeCells, $rosterCells);
        $this->assertSame([], $phantom, "$subject: README rows with no shipped binding: " . implode(', ', $phantom));
        $undocumented = $this->multisetDiff($rosterCells, $readmeCells);
        $this->assertSame([], $undocumented, "$subject: shipped bindings with no README row: " . implode(', ', $undocumented));
    }

    /**
     * @param list<string> $a @param list<string> $b
     * @return list<string> members of $a beyond their multiplicity in $b
     */
    private function multisetDiff(array $a, array $b): array
    {
        $counts = [];
        foreach ($b as $cell) {
            $counts[$cell] = ($counts[$cell] ?? 0) + 1;
        }
        $out = [];
        foreach ($a as $cell) {
            if (($counts[$cell] ?? 0) > 0) {
                $counts[$cell]--;
                continue;
            }
            $out[] = $cell;
        }

        return $out;
    }
}
