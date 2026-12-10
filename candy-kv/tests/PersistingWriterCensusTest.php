<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Structural census: every statement that can PERSIST a value into the
 * entries table must be visible to the codec.
 *
 * The envelope law only holds if there is no way to write a row that skips
 * Database::seal() (normal writes) or Database::sealPlaintextRows() (the
 * loud migration). This guard re-derives the writer roster from source
 * text on every run: a new INSERT INTO entries / UPDATE entries SET value
 * anywhere in src/ or bin/candy-kv fails closed until it is either routed
 * through the codec or deliberately rostered as a value-verbatim transport
 * with a stated reason. Modeled on the house ConfigWriteProducerDrift
 * pattern: it polices the SHAPE of the code, not its behavior, so it stays
 * green exactly as long as the architecture law it names holds.
 *
 * Excluded by construction (not value writers): the expires_at-only CAS in
 * rewriteLegacyExpiryRow (:332 region) and every DELETE/PRAGMA surface —
 * the regexes below key on the value column on purpose.
 */
final class PersistingWriterCensusTest extends TestCase
{
    /**
     * Every persisting statement the codec is allowed to know about, keyed
     * "<relative file>::<method>", each with the reason it is rostered.
     *
     * @var array<string, string>
     */
    private const ROSTER = [
        'src/Database.php::set' =>
            'normal write path: binds the value AFTER self::seal() wraps it',
        'src/Database.php::sealPlaintextRows' =>
            'loud migration: CAS-rewrites each plaintext row through the codec',
        'src/Database.php::rebuildForIntegerAffinity' =>
            'value-verbatim transport: INSERT ... SELECT copies the stored bytes '
            . '(sealed envelopes ride it unchanged)',
    ];

    /** Pattern arms that can put a VALUE into a row (or copy one verbatim). */
    private const WRITER_PATTERNS = [
        '/\bINSERT\s+INTO\s+entries\b/',
        '/\bINSERT\s+INTO\s+entries_migrated\b/',
        '/\bUPDATE\s+entries\s+SET\s+value\b/',
    ];

    public function testEveryPersistingValueStatementIsRostered(): void
    {
        $found = self::kvCensusPersistingWriters();

        $unrostered = [];
        foreach ($found as $site => $lines) {
            if (!isset(self::ROSTER[$site])) {
                $unrostered[] = $site . ' (lines ' . implode(', ', $lines) . ')';
            }
        }

        self::assertSame(
            [],
            $unrostered,
            "Un-rostered persisting value writers found: " . implode('; ', $unrostered)
            . ' — route them through the codec or roster them with a reason.',
        );
    }

    public function testTheRosterHasNotGoneStale(): void
    {
        $found = self::kvCensusPersistingWriters();

        $missing = [];
        foreach (array_keys(self::ROSTER) as $site) {
            if (!isset($found[$site])) {
                $missing[] = $site;
            }
        }

        self::assertSame(
            [],
            $missing,
            'Rostered writer sites vanished from the scan — either the SQL was '
            . 're-spelled (the census regexes must follow it) or the method was '
            . 'removed; update ' . self::class . ' deliberately, never silently.',
        );
    }

    /**
     * The transport leg of the roster is only benign while it copies the
     * value unchanged. Pin that shape: rebuildForIntegerAffinity moves the
     * column verbatim in its SELECT list and never touches the codec.
     */
    public function testRebuildTransportCopiesValuesVerbatim(): void
    {
        $body = self::kvCensusMethodBody('src/Database.php', 'rebuildForIntegerAffinity');

        self::assertMatchesRegularExpression(
            '/SELECT\s+key,\s*value,\s*binary/',
            $body,
            'rebuildForIntegerAffinity must carry value through untouched; '
            . 'any transformation here silently re-encodes sealed envelopes.',
        );
        self::assertStringNotContainsString(
            'seal(',
            $body,
            'the rebuild transport must not seal — envelopes ride it byte-identical.',
        );
    }

    /**
     * bin/candy-kv must keep reaching the database ONLY through the Store
     * API (every Store write funnels into Database::set, which seals).
     */
    public function testTheCliContainsNoDirectSql(): void
    {
        $cli = \file_get_contents(\dirname(__DIR__) . '/bin/candy-kv');
        self::assertIsString($cli);

        foreach (self::WRITER_PATTERNS as $pattern) {
            self::assertSame(
                0,
                \preg_match($pattern, $cli),
                'bin/candy-kv grew a direct SQL writer; the CLI must go through '
                . 'Store so the codec stays on every write path.',
            );
        }
    }

    /**
     * The set() seal site must stay where the census assumes it: the value
     * is sealed BEFORE the :value bind, and the binary COLUMN keeps the
     * caller's flag (only the value bytes change). This is the pin that
     * keeps the sealed-with-matching-flag law load-bearing for openRow.
     */
    public function testSetSealsTheValueNotTheFlag(): void
    {
        $body = self::kvCensusMethodBody('src/Database.php', 'set');

        $sealAt = \strpos($body, '$this->seal($key, $value, $binary)');
        $bindAt = \strpos($body, "bindValue(':value', \$value");
        $flagBind = \strpos($body, "bindValue(':binary', \$binary");

        self::assertNotFalse($sealAt, 'Database::set must seal through the codec.');
        self::assertNotFalse($bindAt);
        self::assertNotFalse($flagBind);
        self::assertLessThan($bindAt, $sealAt, 'seal() must run BEFORE the :value bind.');
        self::assertMatchesRegularExpression(
            '/bindValue\(\'\:binary\',\s*\$binary/',
            $body,
            'the binary COLUMN must stay the caller\'s flag — the envelope flag '
            . 'is the cross-check openRow uses to refuse transplants.',
        );
    }

    /**
     * Scan every src PHP file plus bin/candy-kv for persisting value
     * statements and key each hit as "<relative file>::<enclosing method>".
     *
     * @return array<string, list<int>> site => matching line numbers
     */
    private static function kvCensusPersistingWriters(): array
    {
        $files = self::kvCensusLaneSources();
        $sites = [];

        foreach ($files as $relative => $text) {
            $lines = \explode("\n", $text);
            foreach ($lines as $index => $line) {
                foreach (self::WRITER_PATTERNS as $pattern) {
                    if (\preg_match($pattern, $line) === 1) {
                        $method = self::kvCensusMethodAt($lines, $index);
                        $sites[$relative . '::' . $method][] = $index + 1;
                        break;
                    }
                }
            }
        }

        return $sites;
    }

    /**
     * @return array<string, string> relative path => file text
     */
    private static function kvCensusLaneSources(): array
    {
        $root = \dirname(__DIR__);
        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[\substr($file->getPathname(), \strlen($root) + 1)] =
                    (string) \file_get_contents($file->getPathname());
            }
        }

        // The CLI is policed too: it is a first-party writer surface.
        $files['bin/candy-kv'] = (string) \file_get_contents($root . '/bin/candy-kv');

        return $files;
    }

    /** Backscan from a hit to the nearest enclosing function declaration. */
    private static function kvCensusMethodAt(array $lines, int $hitIndex): string
    {
        for ($i = $hitIndex; $i >= 0; $i--) {
            if (\preg_match('/\bfunction\s+(\w+)\s*\(/', $lines[$i], $m) === 1) {
                return $m[1];
            }
        }

        return '<top-level>';
    }

    /** Slice one method's body out of a file for shape pins. */
    private static function kvCensusMethodBody(string $relative, string $method): string
    {
        $text = (string) \file_get_contents(\dirname(__DIR__) . '/' . $relative);
        $start = \strpos($text, 'function ' . $method . '(');
        self::assertNotFalse($start, "method {$method} vanished from {$relative}");

        $braceAt = \strpos(\substr($text, $start), '{');
        self::assertNotFalse($braceAt);
        $open = $start + $braceAt;
        $depth = 0;
        $length = \strlen($text);
        for ($i = $open; $i < $length; $i++) {
            $char = $text[$i];
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return \substr($text, $start, $i - $start + 1);
                }
            }
        }

        self::fail("unbalanced braces reading {$method} in {$relative}");
    }
}
