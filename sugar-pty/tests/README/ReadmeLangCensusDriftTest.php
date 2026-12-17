<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\README;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pins the Internationalization census sentence in README.md to the LIVE
 * `lang/en.php` catalog.
 *
 * WHY: the sentence enumerates namespaces and states a total key count, and
 * until sugar-pty-019 both numerals were believed. S06/S07 minted new keys
 * (`child.*`, `pump.*`, `termination.*`) and the page kept saying FIFTEEN
 * namespaces / 81 keys while the catalog held eighteen / 92 — the classic
 * silent roster drift the candy-code ReadmeRosterDriftTest house shape
 * exists to kill: an enumeration has a cheap oracle (the catalog file
 * itself) and no loud failure mode, so the stale figure survives every
 * later key mint until a reader counts.
 *
 * READING RULE (from the exemplar): the README is the document and the test
 * bends to it — the locator is the human-written census sentence itself,
 * matched with preg_match_all and asserted to be unique, never a marker
 * comment. Nothing here asks the page to change grammar; it asks the
 * numerals and the namespace list to say what `lang/en.php` says.
 *
 * FIX ROUTE when this reddens: a key was minted (or removed) without the
 * sentence following it. Re-run the census in `lang/en.php` and update the
 * Internationalization paragraph of README.md to the new counts and
 * namespace list — do not edit this test to bless a stale page.
 *
 * @internal
 */
final class ReadmeLangCensusDriftTest extends TestCase
{
    private const README = __DIR__ . '/../../README.md';
    private const CATALOG = __DIR__ . '/../../lang/en.php';

    /**
     * The census sentence, flattened to one line: spelled-out namespace
     * count, backticked `ns.*` list, digit key total. `[^)]` keeps the
     * match inside the parenthetical so a second sentence cannot forge it.
     */
    private const CENSUS_PATTERN = '/catalog `lang\/en\.php`, ([A-Z]+(?:-[A-Z]+)*) key namespaces — ([^)]+?), (\d+) keys total/u';

    public function testTheCensusSentenceExistsExactlyOnce(): void
    {
        self::assertSame(1, preg_match_all(self::CENSUS_PATTERN, $this->flattenedReadme(), $m),
            'README.md must contain exactly one i18n census sentence matching the catalog `lang/en.php`, <WORDS> key namespaces — …, <N> keys total shape; a rewrite that moved or duplicated it moves this guard with it');
    }

    public function testTheSpelledOutNamespaceCountMatchesTheLiveCatalog(): void
    {
        preg_match(self::CENSUS_PATTERN, $this->flattenedReadme(), $m);
        $namespaces = $this->liveNamespaces();

        self::assertSame(
            strtoupper(self::englishWords(count($namespaces))),
            $m[1],
            'README.md claims ' . $m[1] . ' key namespaces but lang/en.php holds ' . count($namespaces)
            . ' (' . implode(', ', $namespaces) . '); update the census sentence to the live counts'
        );
    }

    public function testTheKeyTotalMatchesTheLiveCatalog(): void
    {
        preg_match(self::CENSUS_PATTERN, $this->flattenedReadme(), $m);
        $keys = $this->liveKeys();

        self::assertSame(
            (string) count($keys),
            $m[3],
            'README.md claims ' . $m[3] . ' keys total but lang/en.php holds ' . count($keys)
            . '; update the census sentence to the live counts'
        );
    }

    public function testTheNamespaceListIsTheLiveNamespaceSet(): void
    {
        preg_match(self::CENSUS_PATTERN, $this->flattenedReadme(), $m);
        preg_match_all('/`([a-z][a-z0-9-]*)\.\*`/', $m[2], $listed);
        $listed = $listed[1];
        sort($listed);

        $live = $this->liveNamespaces();

        self::assertSame($live, $listed,
            'README.md enumerates [' . implode(', ', $listed) . '] but the live namespaces are ['
            . implode(', ', $live) . ']; a minted or retired namespace must join or leave the census list');
    }

    private function flattenedReadme(): string
    {
        $text = (string) file_get_contents(self::README);
        self::assertNotSame('', $text, 'README.md is empty or unreadable');

        return (string) preg_replace('/\s+/', ' ', $text);
    }

    /**
     * Every leaf key of the catalog, dotted paths flattened.
     *
     * @return list<string>
     */
    private function liveKeys(): array
    {
        $catalog = require self::CATALOG;
        self::assertIsArray($catalog, 'lang/en.php must return an array');

        $flat = [];
        $walk = static function (array $node, string $prefix) use (&$walk, &$flat): void {
            foreach ($node as $key => $value) {
                $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
                if (is_array($value)) {
                    $walk($value, $path);
                } else {
                    $flat[] = $path;
                }
            }
        };
        $walk($catalog, '');

        return $flat;
    }

    /**
     * Distinct first segments of the live keys, sorted — the same grouping
     * the census sentence's `ns.*` grammar counts.
     *
     * @return list<string>
     */
    private function liveNamespaces(): array
    {
        $namespaces = [];
        foreach ($this->liveKeys() as $key) {
            $ns = explode('.', $key)[0];
            self::assertNotSame($key, $ns, 'catalog key "' . $key . '" carries no namespace prefix; the census grammar cannot count it');
            $namespaces[$ns] = true;
        }
        $out = array_keys($namespaces);
        sort($out);

        return $out;
    }

    /**
     * Cardinal words for 0..999 — the range a catalog census can plausibly
     * reach before the page would switch to digits anyway.
     */
    private static function englishWords(int $n): string
    {
        $units = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
            'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = [2 => 'twenty', 3 => 'thirty', 4 => 'forty', 5 => 'fifty', 6 => 'sixty', 7 => 'seventy', 8 => 'eighty', 9 => 'ninety'];

        if ($n < 0) {
            throw new RuntimeException('negative census count');
        }
        if ($n < 20) {
            return $units[$n];
        }
        if ($n < 100) {
            $word = $tens[intdiv($n, 10)];
            return $n % 10 === 0 ? $word : $word . '-' . $units[$n % 10];
        }
        if ($n < 1000) {
            $word = $units[intdiv($n, 100)] . ' hundred';
            $rest = $n % 100;
            return $rest === 0 ? $word : $word . ' ' . self::englishWords($rest);
        }

        throw new RuntimeException('census count ' . $n . ' beyond word range; update the README grammar and this helper together');
    }
}
