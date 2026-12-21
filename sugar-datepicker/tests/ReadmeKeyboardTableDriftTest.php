<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\DatePicker\Model;

/**
 * sdp-S08 — README keyboard/deprecation-table drift guard.
 *
 * The README's keyboard table, its home/end/vim/chord prose and its
 * deprecated-spelling table are hand-maintained prose claiming to mirror two
 * machine-readable vocabularies: `Model::KEYMAP` (src/Model.php) and
 * {@see ApiAliasTest::aliasProvider()}. Before this file only the KEYMAP's
 * row COUNT was pinned (ModelTest), so a renamed chord, a new binding or a
 * drifted alias table stayed silently green — the failure class AGENTS.md
 * ("Docs are pinned by tests") and candy-code's KeyBindingDriftTest genre
 * exist to stop.
 *
 * Both directions close:
 *  - every KEYMAP row must be CLAIMED by at least one README table row (a
 *    shared key token) and must share a content word with that row's Action
 *    cell — deleting a KEYMAP row or adding a fake README row reddens the
 *    pair of legs, not just one;
 *  - every backticked key token in the README table's wire cells must be
 *    claimed by some KEYMAP row (or be a shared carrier token);
 *  - the "fourteen rows" prose count, the chord-policy key list, the
 *    terminal-compatibility exception list and the Home/End law are re-read
 *    against the live KEYMAP;
 *  - the README deprecation table must be set-equal to aliasProvider(),
 *    pair for pair.
 */
final class ReadmeKeyboardTableDriftTest extends TestCase
{
    /**
     * Spellings the README table uses that are not spelled out of the KEYMAP
     * label itself (wire names, the BC escape alias, the mouse seam).
     */
    private const WIRE_ALIASES = [
        'PageUp'     => ['pgup'],
        'PageDown'   => ['pgdn'],
        'Escape'     => ['esc', 'escape'],
        'Space'      => ['space', "rune=' '"],
        'Left click' => ['MouseClickMsg', 'MouseButton::Left'],
    ];

    /**
     * Carrier tokens the printable/space rows share through KeyType::Char.
     * They join the reverse-leg universe only — claiming on them would make
     * every Char-backed row claim every other one.
     */
    private const CARRIER_TOKENS = ['KeyType::Char'];

    /** A README row whose wire cell carries this marker is exempt from the
     *  KEYMAP claim legs: it documents a programmatic-only action with no
     *  key vocabulary to mirror. */
    private const PROGRAMMATIC_MARKER = 'programmatic only';

    private const NUMBER_WORDS = [
        0 => 'zero', 1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four',
        5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine',
        10 => 'ten', 11 => 'eleven', 12 => 'twelve', 13 => 'thirteen',
        14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen',
        18 => 'eighteen', 19 => 'nineteen', 20 => 'twenty',
    ];

    public function testEveryKeymapRowIsClaimedAndDescribedByAReadmeTableRow(): void
    {
        [$header, $rows] = $this->keyboardTable();
        $this->assertCount(3, $header, 'the keyboard table must keep its three columns');

        foreach (Model::KEYMAP as $keyRow) {
            $tokens = self::claimTokens((string) $keyRow['keys']);
            $claimed = [];
            foreach ($rows as $row) {
                $spans = array_merge($this->spansOf($row[1]), $this->spansOf($row[2]));
                if (array_intersect($tokens, $spans) !== []) {
                    $claimed[] = $row;
                }
            }
            $this->assertNotEmpty(
                $claimed,
                sprintf(
                    'KEYMAP row %s (%s) has no representation in the README keyboard table — '
                    . 'add the row to README or drop the pin here deliberately.',
                    $keyRow['keys'],
                    $keyRow['action'],
                ),
            );
            foreach ($claimed as $row) {
                $shared = array_intersect($this->contentWords($row[0]), $this->contentWords($keyRow['action']));
                $this->assertNotEmpty(
                    $shared,
                    sprintf(
                        'README action cell "%s" no longer describes KEYMAP row "%s" (%s)',
                        $row[0],
                        $keyRow['keys'],
                        $keyRow['action'],
                    ),
                );
            }
        }
    }

    public function testReadmeKeyboardTableRowNamesNoKeyOutsideTheKeymap(): void
    {
        [, $rows] = $this->keyboardTable();

        $universe = self::CARRIER_TOKENS;
        foreach (Model::KEYMAP as $keyRow) {
            $universe = array_merge($universe, self::claimTokens((string) $keyRow['keys']));
        }
        $universe = array_unique($universe);

        foreach ($rows as $row) {
            if (str_contains(strtolower($row[1]), self::PROGRAMMATIC_MARKER)) {
                continue;
            }
            foreach ([$row[1], $row[2]] as $cell) {
                foreach ($this->spansOf($cell) as $span) {
                    $this->assertContains(
                        $span,
                        $universe,
                        'README keyboard table token `' . $span . '` is claimed by no Model::KEYMAP row',
                    );
                }
            }
        }
    }

    public function testReadmeProseRowCountMatchesKeymap(): void
    {
        $count = count(Model::KEYMAP);
        $this->assertArrayHasKey($count, self::NUMBER_WORDS, 'extend NUMBER_WORDS past 20');
        $this->assertStringContainsString(
            self::NUMBER_WORDS[$count] . ' rows',
            $this->keyboardProse(),
            'the README prose row census must match count(Model::KEYMAP)',
        );
    }

    public function testChordAndExceptionProseNameOnlyKeymapVocabulary(): void
    {
        $prose = $this->keyboardProse();
        $vocab = $this->keymapVocabulary();

        $matched = preg_match(
            '/the action keys (.+?) and the printable bindings ([a-z\/]+) are host-reserved/',
            $prose,
            $m,
        );
        $this->assertSame(1, $matched, 'the chord-policy sentence must keep its parseable shape');
        $named = array_merge(
            array_map('trim', explode(',', $m[1])),
            explode('/', $m[2]),
        );
        foreach ($named as $token) {
            $this->assertContains(
                strtolower($token),
                $vocab,
                sprintf('chord-policy prose names "%s", which is not in Model::KEYMAP', $token),
            );
        }

        $matched = preg_match(
            '/arrows and ([A-Za-z\/]+) are the deliberate terminal-compatibility exception/',
            $prose,
            $m,
        );
        $this->assertSame(1, $matched, 'the terminal-compatibility exception sentence must stay parseable');
        foreach (explode('/', $m[1]) as $token) {
            $this->assertContains(strtolower($token), $vocab);
        }

        $matched = preg_match('/([A-Za-z]+)\/([A-Za-z]+) step one month/', $prose, $m);
        $this->assertSame(1, $matched, 'the PageUp/PageDown step sentence must stay parseable');
        foreach ([$m[1], $m[2]] as $token) {
            $this->assertContains(strtolower($token), $vocab);
        }
    }

    public function testHomeEndProseMatchesKeymapActions(): void
    {
        $this->assertStringContainsString(
            'Home and End land on the first/last selectable day',
            $this->keyboardProse(),
            'the README Home/End law must keep its first/last selectable-day wording',
        );

        $actions = [];
        foreach (Model::KEYMAP as $keyRow) {
            $actions[$keyRow['keys']] = $keyRow['action'];
        }
        $this->assertArrayHasKey('Home', $actions);
        $this->assertArrayHasKey('End', $actions);
        $this->assertStringContainsString('first selectable day', $actions['Home']);
        $this->assertStringContainsString('last selectable day', $actions['End']);
    }

    public function testDeprecationTableSetEqualsAliasProvider(): void
    {
        $table = $this->markdownTable(['Deprecated PascalCase', 'Canonical camelCase']);
        $this->assertNotEmpty($table, 'README must carry the full deprecated-spelling table');
        $rows = array_slice($table, 1);

        $fromReadme = [];
        foreach ($rows as $row) {
            $deprecated = $this->methodSpan($row[0]);
            $canonical = $this->methodSpan($row[1]);
            $this->assertArrayNotHasKey($deprecated, $fromReadme, 'duplicate README deprecation row');
            $fromReadme[$deprecated] = $canonical;
        }

        $provider = [];
        foreach (ApiAliasTest::aliasProvider() as $key => [$pascal, $camel]) {
            $this->assertSame($key, $pascal, 'aliasProvider keys must stay the PascalCase spelling');
            $provider[$pascal] = $camel;
        }

        ksort($provider);
        ksort($fromReadme);
        $this->assertSame(
            $provider,
            $fromReadme,
            'the README deprecation table and ApiAliasTest::aliasProvider() must be set-equal, pair for pair',
        );
    }

    // ------------------------------------------------------------------

    /** @return list<string> every README-table token a KEYMAP row may claim */
    private static function claimTokens(string $label): array
    {
        $tokens = [$label, strtolower($label)];
        foreach (explode('/', $label) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $tokens[] = $part;
            $tokens[] = strtolower($part);
            if (!str_contains($part, ' ')) {
                $tokens[] = 'KeyType::' . $part;
            }
        }
        foreach (self::WIRE_ALIASES[$label] ?? [] as $alias) {
            $tokens[] = $alias;
        }

        return array_values(array_unique($tokens));
    }

    /** @return list<string> lowercased labels and label parts */
    private function keymapVocabulary(): array
    {
        $vocab = [];
        foreach (Model::KEYMAP as $keyRow) {
            $label = strtolower((string) $keyRow['keys']);
            $vocab[] = $label;
            foreach (explode('/', $label) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $vocab[] = $part;
                }
            }
        }

        return array_values(array_unique($vocab));
    }

    /** @return list<string> content words (>= 3 chars, no stop words) */
    private function contentWords(string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [];
        $stop = ['the', 'and', 'for', 'to', 'of', 'or', 'on', 'in', 'not', 'its', 'with', 'both'];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $w): bool => strlen($w) >= 3 && !in_array($w, $stop, true),
        )));
    }

    /** @return list<string> the backticked spans inside one table cell */
    private function spansOf(string $cell): array
    {
        preg_match_all('/`([^`]+)`/', $cell, $m);

        return $m[1];
    }

    /** @return array{0: list<string>, 1: list<list<string>>} header + data rows */
    private function keyboardTable(): array
    {
        $table = $this->markdownTable(null, fn (array $cells): bool => count($cells) === 3 && str_contains($cells[0], 'Action'));
        $this->assertNotEmpty($table, 'the README must carry a three-column keyboard table');

        return [$table[0], array_slice($table, 1)];
    }

    /** The Keyboard-handling section prose, normalized (no backticks, no bold, single-spaced). */
    private function keyboardProse(): string
    {
        $lines = $this->sectionLines('## Keyboard handling');
        $prose = [];
        foreach ($lines as $line) {
            if (!str_starts_with(trim($line), '|')) {
                $prose[] = $line;
            }
        }

        return preg_replace('/\s+/', ' ', str_replace(['**', '`'], '', implode(' ', $prose))) ?? '';
    }

    /**
     * Data rows (header included) of the markdown table in README whose
     * header matches $headerCells exactly, or the first table whose header
     * satisfies $match.
     *
     * @param ?list<string> $headerCells
     */
    private function markdownTable(?array $headerCells, ?callable $match = null): array
    {
        $lines = explode("\n", $this->readmeText());
        $table = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            if (!str_starts_with(trim($lines[$i]), '|')) {
                continue;
            }
            $header = $this->tableCells($lines[$i]);
            $plain = array_map(static fn (string $c): string => trim(str_replace('`', '', $c)), $header);
            $isHeader = $headerCells !== null
                ? $plain === $headerCells
                : ($match !== null && $match($plain));
            if (!$isHeader) {
                continue;
            }
            $table[] = $header;
            for ($j = $i + 1; $j < $count && str_starts_with(trim($lines[$j]), '|'); $j++) {
                $cells = $this->tableCells($lines[$j]);
                if ($this->isSeparator($cells)) {
                    continue;
                }
                $table[] = $cells;
            }
            break;
        }

        return $table;
    }

    /** @return list<string> */
    private function tableCells(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\|/', '', $line) ?? $line;
        $line = preg_replace('/\|$/', '', $line) ?? $line;

        return array_map('trim', explode('|', $line));
    }

    /** @param list<string> $cells */
    private function isSeparator(array $cells): bool
    {
        foreach ($cells as $cell) {
            if (!preg_match('/^:?-{3,}:?$/', $cell)) {
                return false;
            }
        }

        return $cells !== [];
    }

    /** A table cell like `GoToPreviousMonth()` → GoToPreviousMonth */
    private function methodSpan(string $cell): string
    {
        $name = trim(str_replace(['`', '()'], '', $cell));
        $this->assertNotSame('', $name, 'deprecation table cells must name a method');

        return $name;
    }

    /** @return list<string> section body lines, up to the next h2 */
    private function sectionLines(string $heading): array
    {
        $lines = explode("\n", $this->readmeText());
        $start = null;
        foreach ($lines as $i => $line) {
            if (trim($line) === $heading) {
                $start = $i;
                break;
            }
        }
        $this->assertNotNull($start, sprintf('README must carry the "%s" section', $heading));

        $body = [];
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (str_starts_with($lines[$i], '## ')) {
                break;
            }
            $body[] = $lines[$i];
        }

        return $body;
    }

    private function readmeText(): string
    {
        $path = __DIR__ . '/../README.md';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
