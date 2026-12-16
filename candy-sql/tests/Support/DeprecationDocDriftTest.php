<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Pins the README deprecation story against the live src markers, both
 * directions and fail-closed: every `REMOVED-IN: 2.0.0` docblock marker
 * under src/ must be documented — the get*-era forwarders in the dated
 * "Accessor deprecation" table, the rest in "Deprecations and 2.0.0
 * removals" — and every documented row must have a live marker.
 *
 * There is deliberately NO frozen count constant anywhere in this file:
 * the census is re-derived from src/ on every run, so adding a marker
 * without a README row goes red by member, and dropping one while its
 * row stays behind goes red the same way (candy-sql-010).
 */
final class DeprecationDocDriftTest extends TestCase
{
    private const MARKER = 'REMOVED-IN: 2.0.0';

    /**
     * Live markers as `Class::member` keys (FQN; member empty for
     * class-level markers like the `Database` class docblock and the
     * `Db\Version` alias). The owning class is the last class-like
     * declaration before the marker, or — for a class docblock — the
     * declaration the marker sits above. `Db/Version.php` declares no
     * class at all: its key comes from the aliased FQN in its
     * `class_alias()` line.
     *
     * @return list<string>
     */
    private static function srcCensus(): array
    {
        $found = [];

        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iter as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $lines = file((string) $file->getPathname());

            $namespace = '';
            $currentClass = null;
            foreach ($lines as $i => $line) {
                if (preg_match('/^namespace\s+([^;\s{]+)/', $line, $m) === 1) {
                    $namespace = $m[1];
                    continue;
                }
                if (self::isComment($line)) {
                    if (!str_contains($line, self::MARKER)) {
                        continue;
                    }
                    $decl = self::declarationAfter($lines, (int) $i);
                    if ($decl !== null && preg_match('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $decl, $m) === 1) {
                        self::assertNotNull($currentClass, 'method marker at ' . $file->getPathname() . ':' . ($i + 1) . ' outside any class');
                        $found[] = (string) $currentClass . '::' . $m[1];
                        continue;
                    }
                    if ($decl !== null && preg_match('/\b(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $decl, $m) === 1) {
                        $found[] = $namespace . '\\' . $m[1];
                        continue;
                    }
                    if ($decl !== null && str_contains($decl, 'class_alias(')) {
                        self::assertSame(1, preg_match('/class_alias\(\s*[^,]+,\s*\'([^\']+)\'/', $decl, $m), 'unparseable class_alias in ' . $file->getPathname());
                        $found[] = str_replace('\\\\', '\\', $m[1]);
                        continue;
                    }
                    self::fail('marker at ' . $file->getPathname() . ':' . ($i + 1) . ' annotates an unrecognised declaration');
                }
                if (preg_match('/\b(?:final\s+|abstract\s+)?(?:readonly\s+)?(?:class|interface|trait|enum)\s+([A-Za-z_][A-Za-z0-9_]*)/', $line, $m) === 1) {
                    $currentClass = $namespace . '\\' . $m[1];
                }
            }
        }

        return $found;
    }

    /** Docblock/comment/blank lines never carry the annotated declaration. */
    private static function isComment(string $line): bool
    {
        return preg_match('#^\s*(\*|//|/\*\*?)#', $line) === 1 || trim($line) === '';
    }

    /** First non-comment line after $markerIndex, or null at end of file. */
    private static function declarationAfter(array $lines, int $markerIndex): ?string
    {
        for ($k = $markerIndex + 1; $k < count($lines); $k++) {
            if (!self::isComment($lines[$k])) {
                return $lines[$k];
            }
        }

        return null;
    }

    /**
     * Documented symbols: accessor-table rows keyed `short:Class::get*`
     * (that table prints short class names), deprecations-table rows keyed
     * by their full symbol with the `()` call-suffix stripped.
     *
     * @return array<string, string> key => provenance label
     */
    private static function readmeRows(): array
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

        $accessor = null;
        $deprecations = null;
        foreach (preg_split('/^## /m', $readme) as $chunk) {
            if (str_starts_with($chunk, 'Accessor deprecation')) {
                $accessor = $chunk;
            }
            if (str_starts_with($chunk, 'Deprecations and 2.0.0 removals')) {
                $deprecations = $chunk;
            }
        }

        self::assertNotNull($accessor, 'README needs the dated "Accessor deprecation" section');
        self::assertNotNull($deprecations, 'README needs the "Deprecations and 2.0.0 removals" section');

        $rows = [];

        $accessorRows = [];
        preg_match_all(
            '/^\| `[^`]*` \| `(?P<class>[^`]+)` \| `(?P<legacy>get[A-Za-z]+)\(\)` \| `(?P<bare>[a-z][A-Za-z]+)\(\)` \|$/m',
            (string) $accessor,
            $accessorRows,
            PREG_SET_ORDER,
        );
        foreach ($accessorRows as $row) {
            $rows['short:' . $row['class'] . '::' . $row['legacy']] = 'accessor table';
        }

        $deprecationRows = [];
        preg_match_all(
            '/^\| `(?P<symbol>[^`]+)`[^|]*\| `src\/[^`]+\.php` \| .* \| 2\.0\.0 \|$/m',
            (string) $deprecations,
            $deprecationRows,
            PREG_SET_ORDER,
        );
        foreach ($deprecationRows as $row) {
            $key = $row['symbol'];
            if (str_ends_with($key, '()')) {
                $key = substr($key, 0, -2);
            }
            $rows[$key] = 'deprecations table';
        }

        return $rows;
    }

    public function testEveryLiveMarkerIsDocumented(): void
    {
        $documented = self::readmeRows();

        $missing = [];
        foreach (self::srcCensus() as $key) {
            if (isset($documented[$key]) || isset($documented['short:' . self::shortTail($key)])) {
                continue;
            }
            $missing[] = $key;
        }

        $this->assertSame([], $missing, 'live REMOVED-IN markers with no README row');
    }

    public function testEveryDocumentedRowHasALiveMarker(): void
    {
        $census = self::srcCensus();

        $stale = [];
        foreach (array_keys(self::readmeRows()) as $key) {
            if (str_starts_with($key, 'short:')) {
                $needle = substr($key, strlen('short:'));
                $hit = false;
                foreach ($census as $member) {
                    if (self::shortTail($member) === $needle) {
                        $hit = true;
                        break;
                    }
                }
                if (!$hit) {
                    $stale[] = $key;
                }
                continue;
            }
            if (!in_array($key, $census, true)) {
                $stale[] = $key;
            }
        }

        $this->assertSame([], $stale, 'README rows with no live REMOVED-IN marker in src/');
    }

    public function testTheTwoTablesTogetherCoverTheCensusExactlyOnce(): void
    {
        $this->assertCount(
            count(self::srcCensus()),
            self::readmeRows(),
            'the accessor table plus the deprecations table must cover the live marker census with no overlap',
        );
    }

    /** `SugarCraft\Sql\Admin\QueryLogger::getEntries` → `QueryLogger::getEntries` */
    private static function shortTail(string $fqnKey): string
    {
        $pos = (int) strrpos($fqnKey, '\\');

        return substr($fqnKey, $pos + 1) === $fqnKey
            ? $fqnKey
            : substr($fqnKey, $pos + 1);
    }
}
