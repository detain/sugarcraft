<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Util;
use PHPUnit\Framework\TestCase;

final class UtilTest extends TestCase
{
    public function testTagKeyReturnsEmptyStringForEmptyTags(): void
    {
        $this->assertSame('', Util::tagKey([]));
    }

    public function testTagKeyFormatsSingleTagAsKeyEqualsValue(): void
    {
        $this->assertSame('method=GET', Util::tagKey(['method' => 'GET']));
    }

    public function testTagKeyJoinsMultipleTagsWithPipe(): void
    {
        $this->assertSame('a=1|b=2', Util::tagKey(['a' => '1', 'b' => '2']));
    }

    public function testTagKeySortsTagsByKeyForStableOutput(): void
    {
        $unordered = ['z' => 'last', 'a' => 'first', 'm' => 'middle'];
        $this->assertSame('a=first|m=middle|z=last', Util::tagKey($unordered));
    }

    public function testTagKeyProducesSameResultRegardlessOfInputOrder(): void
    {
        $tags1 = ['method' => 'GET', 'route' => '/api'];
        $tags2 = ['route' => '/api', 'method' => 'GET'];
        $this->assertSame(Util::tagKey($tags1), Util::tagKey($tags2));
    }

    public function testTagKeyHandlesValuesWithSpecialCharacters(): void
    {
        $this->assertSame('host=localhost:8080', Util::tagKey(['host' => 'localhost:8080']));
    }

    public function testTagKeySeparatorsInsideValuesDoNotForgeExtraPairs(): void
    {
        // The adversarial pair from the audit: unescaped serialization
        // made BOTH of these render the string 'x=a|y=b', collapsing two
        // distinct series into one storage/cardinality slot.
        $forged = Util::tagKey(['x' => 'a|y=b']);
        $genuine = Util::tagKey(['x' => 'a', 'y' => 'b']);

        $this->assertNotSame($forged, $genuine);
        $this->assertSame('x=a\\|y\\=b', $forged);
        $this->assertSame('x=a|y=b', $genuine);
    }

    public function testTagKeyEscapesSeparatorsInsideKeys(): void
    {
        $this->assertSame('a\\|b=c', Util::tagKey(['a|b' => 'c']));
        $this->assertSame('a\\=b=c', Util::tagKey(['a=b' => 'c']));
    }

    public function testNonFiniteTokenSpellsSpecialsCanonically(): void
    {
        // finding 018: sprintf('%.6f', -INF) is "INF" — the sign flips and
        // no line backend may ship that. The shared table is the one
        // source of truth; pin every branch byte-exactly.
        $this->assertSame('NaN', Util::nonFiniteToken(NAN));
        $this->assertSame('+Inf', Util::nonFiniteToken(\INF));
        $this->assertSame('-Inf', Util::nonFiniteToken(-\INF));
        $this->assertNull(Util::nonFiniteToken(0.0));
        $this->assertNull(Util::nonFiniteToken(-0.0));
        $this->assertNull(Util::nonFiniteToken(1e15));
        $this->assertNull(Util::nonFiniteToken(9.9e-7));
    }

    public function testNeedsExponentFormBoundaries(): void
    {
        // The two "fixed six decimals would lie" regions: at or past 1e15
        // (%.6f prints six digits of noise) and sub-microsecond magnitudes
        // (%.6f collapses them to 0.000000). Zero is deliberately exempt —
        // rendering it in exponent form would be the uglier lie.
        $this->assertTrue(Util::needsExponentForm(1e15));
        $this->assertTrue(Util::needsExponentForm(-1e15));
        $this->assertTrue(Util::needsExponentForm(1e16));
        $this->assertTrue(Util::needsExponentForm(9.9e-7));
        $this->assertTrue(Util::needsExponentForm(-9.9e-7));
        $this->assertFalse(Util::needsExponentForm(0.0));
        $this->assertFalse(Util::needsExponentForm(1e-6));
        $this->assertFalse(Util::needsExponentForm(999999999999999.0));
    }

    public function testTagKeyEscapesBackslashSoItCannotUnEscapeSeparators(): void
    {
        // The escape character itself must be escaped (first): value 'a\'
        // serializes to the doubled-backslash form, so it can never make
        // a following separator ambiguous or undo a pair escape.
        $this->assertSame('x=a\\\\', Util::tagKey(['x' => 'a\\']));
        $this->assertNotSame(
            Util::tagKey(['x' => 'a\\|y\\=b']),
            Util::tagKey(['x' => 'a|y=b']),
        );
    }

    /**
     * sugar-metrics-003: the overlay helper exists because array_merge()
     * renumbers integer keys — and PHP coerces numeric-string tag keys to
     * int at literal-construction time, so the renumbering is unavoidable
     * there. Pin the preservation AND the overlay-wins semantics.
     */
    public function testMergeTagSetsPreservesNumericKeysWhereArrayMergeRenumbersThem(): void
    {
        $merged = Util::mergeTagSets(['5' => 'a'], ['200' => 'b', '5' => 'c']);
        $this->assertSame(['5' => 'c', '200' => 'b'], $merged);
        $this->assertNotSame(array_merge(['5' => 'a'], ['200' => 'b']), $merged);
    }

    /**
     * sugar-metrics-039 pinned the fold BEFORE the emit-scope memo existed, so
     * these vectors are the byte-identical contract the memo must keep: each
     * row is the pre-memo output for the same input, read twice in the order a
     * tagged emit calls it (backend storage key, then cardinality key), so the
     * second read of every row is the memo hit.
     */
    public function testTagKeyFoldIsByteIdenticalToThePinnedVectors(): void
    {
        $vectors = [
            'empty' => [[], ''],
            'single' => [['method' => 'GET'], 'method=GET'],
            'sorted pair' => [['a' => '1', 'b' => '2'], 'a=1|b=2'],
            'unordered trio' => [['z' => 'last', 'a' => 'first', 'm' => 'middle'], 'a=first|m=middle|z=last'],
            'forged pair in value' => [['x' => 'a|y=b'], 'x=a\\|y\\=b'],
            'genuine pair' => [['x' => 'a', 'y' => 'b'], 'x=a|y=b'],
            'separator in key' => [['a|b' => 'c'], 'a\\|b=c'],
            'equals in key' => [['a=b' => 'c'], 'a\\=b=c'],
            'trailing backslash' => [['x' => 'a\\'], 'x=a\\\\'],
            'already escaped pair' => [['x' => 'a\\|y\\=b'], 'x=a\\\\\\|y\\\\\\=b'],
            'nul byte' => [['k' => "a\0b"], 'k=a\\0b'],
            'literal backslash-zero' => [['k' => 'a\\0b'], 'k=a\\\\0b'],
            'numeric keys' => [['5' => 'a', '200' => 'b'], '5=a|200=b'],
            'colon in value' => [['host' => 'localhost:8080'], 'host=localhost:8080'],
            'utf-8 passes through' => [["\u{e9}" => "\u{fc}"], "\u{e9}=\u{fc}"],
            'newline in value survives' => [['nl' => "a\nb"], "nl=a\nb"],
            'three-tag emit fixture' => [
                ['method' => 'GET', 'route' => '/api/users', 'status' => '200'],
                'method=GET|route=/api/users|status=200',
            ],
        ];
        foreach ($vectors as $case => [$tags, $expected]) {
            $this->assertSame($expected, Util::tagKey($tags), $case);
            $this->assertSame($expected, Util::tagKey($tags), $case . ' (memo hit)');
        }
    }

    public function testTagKeyMemoReturnsTheIdenticalFoldForARepeatedTagSet(): void
    {
        $tags = ['method' => 'GET', 'route' => '/api/users', 'status' => '200'];
        $first = Util::tagKey($tags);
        $this->assertSame($first, Util::tagKey($tags), 'the memo must answer with the same bytes');
    }

    public function testTagKeyMemoRefoldsWhenACallSiteMutatesTheTagSet(): void
    {
        // The memo compares VALUES (===), not array identity: a caller that
        // edits one tag between two emits of the same variable must never
        // borrow the previous fold.
        $tags = ['route' => '/a'];
        $this->assertSame('route=/a', Util::tagKey($tags));
        $tags['route'] = '/b';
        $this->assertSame('route=/b', Util::tagKey($tags));
    }

    public function testTagKeyMemoCannotLeakAcrossInterleavedTagSets(): void
    {
        $a = ['series' => 'a'];
        $b = ['series' => 'b'];
        // Each call must answer with ITS OWN set, whichever set the memo is
        // currently holding.
        $interleaved = [Util::tagKey($a), Util::tagKey($b), Util::tagKey($a), Util::tagKey($b)];
        $this->assertSame(['series=a', 'series=b', 'series=a', 'series=b'], $interleaved);
        $this->assertSame(['series=b', 'series=a'], [Util::tagKey($b), Util::tagKey($a)]);
    }

    public function testTagKeyMemoToleratesAPermutedRepetitionOfTheSameTagSet(): void
    {
        // A reordered set is not === the memo entry, so it re-folds — and
        // lands on the same canonical bytes, because the fold ksorts.
        $this->assertSame('a=1|b=2', Util::tagKey(['a' => '1', 'b' => '2']));
        $this->assertSame('a=1|b=2', Util::tagKey(['b' => '2', 'a' => '1']));
        $this->assertSame('a=1|b=2', Util::tagKey(['a' => '1', 'b' => '2']));
    }

    public function testTagKeyMemoDoesNotForgeLookalikeTagSets(): void
    {
        // The adversarial pair, called back to back so the second one meets
        // the memo entry the first left: distinct sets must stay distinct.
        $forged = Util::tagKey(['x' => 'a|y=b']);
        $genuine = Util::tagKey(['x' => 'a', 'y' => 'b']);
        $this->assertNotSame($forged, $genuine);
        $this->assertSame($forged, Util::tagKey(['x' => 'a|y=b']));
        $this->assertSame($genuine, Util::tagKey(['x' => 'a', 'y' => 'b']));
    }

    public function testDecimalPointReportsTheProcessLocaleSeparator(): void
    {
        // sugar-metrics-040: the hoist must hand back exactly what the
        // per-call localeconv() it replaces used to hand back.
        $this->assertSame((string) (localeconv()['decimal_point'] ?? ''), Util::decimalPoint());
    }

    public function testDecimalPointSnapshotsTheSeparatorAtFirstRead(): void
    {
        $hoisted = Util::decimalPoint();
        $saved = setlocale(LC_NUMERIC, 0);
        $switched = @setlocale(LC_NUMERIC, ['de_DE.UTF-8', 'de_DE@euro', 'de_DE', 'deu', 'German', 'C']);
        try {
            $this->assertSame(
                $hoisted,
                Util::decimalPoint(),
                'the hoisted separator is read once per process — a mid-run LC_NUMERIC switch must not re-read it',
            );
        } finally {
            setlocale(LC_NUMERIC, (string) $saved);
        }
        if ($switched === false) {
            $this->markTestSkipped('no locale on this host is settable — the read-once pin above is vacuous here');
        }
    }

    /**
     * The structural half of sugar-metrics-040: the render path may touch
     * localeconv() from exactly one place, and that place is the hoist. A
     * backend that re-inlines its own call reddens this before it reddens a
     * benchmark nobody reads.
     */
    public function testLocaleconvIsCalledFromExactlyOneSourceFile(): void
    {
        $srcDir = \dirname(__DIR__) . '/src';
        if (is_dir($srcDir) === false) {
            $this->markTestSkipped('sugar-metrics source is not present in this checkout');
        }
        $callSites = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile() === false || $file->getExtension() !== 'php') {
                continue;
            }
            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            foreach ($tokens as $token) {
                // PHP 8 lexes \localeconv() as one T_NAME_FULLY_QUALIFIED and
                // an unqualified localeconv() as T_STRING; the docblock
                // mentions that must NOT count are T_DOC_COMMENT.
                if (is_array($token)
                    && ($token[0] === T_STRING || $token[0] === T_NAME_FULLY_QUALIFIED)
                    && strcasecmp(ltrim($token[1], '\\'), 'localeconv') === 0
                ) {
                    $callSites[] = $file->getFilename();
                }
            }
        }
        $this->assertSame(['Util.php'], $callSites, 'one localeconv() call site serves the whole library (sugar-metrics-040)');
    }

    /**
     * sugar-metrics-041: the `(string)` fold of a bucket boundary is the
     * exposition's `le` identity, and the boundaries are constant for the
     * instance lifetime — so the ctor precomputes the map and every hot loop
     * reads it. A loop that re-casts per observation is the regression this
     * pin reddens; the byte contract the map must honour is pinned by the
     * exposition arms of the sibling backend suites.
     */
    public function testHistogramHotLoopsReadThePrecomputedBucketFold(): void
    {
        foreach (['histogram', 'emptyBuckets', 'render'] as $method) {
            $body = self::methodBody(PrometheusFileBackend::class, $method);
            $this->assertStringContainsString('$this->bucketKeys', $body, $method . '() must use the precomputed fold');
            $this->assertStringNotContainsString(
                '(string) $b',
                $body,
                $method . '() must not re-cast a boundary per observation',
            );
        }
    }

    /**
     * sugar-metrics-042: a label value that carries none of the bytes the
     * three escape passes can act on is returned from one scan. The guard's
     * contract is that it never skips work that would have changed bytes, so
     * this pin runs a reference implementation of the full path (spelled out
     * here, independent of the code under test) against every single-byte
     * payload in three positions and against deterministic multi-byte
     * payloads.
     */
    public function testEscapeLabelFastPathAgreesWithTheFullSweepForEveryByte(): void
    {
        $subjects = [];
        for ($byte = 0; $byte <= 0xFF; $byte++) {
            $c = \chr($byte);
            $subjects[] = $c;
            $subjects[] = 'a' . $c . 'b';
            $subjects[] = 'value' . $c;
        }
        mt_srand(20261218);
        for ($i = 0; $i < 2000; $i++) {
            $subjects[] = \chr(mt_rand(0, 255)) . \chr(mt_rand(0, 255)) . \chr(mt_rand(0, 255)) . \chr(mt_rand(0, 255));
        }

        $escape = new \ReflectionMethod(PrometheusFileBackend::class, 'escapeLabel');
        foreach ($subjects as $subject) {
            $this->assertSame(self::referenceLabelEscape($subject), $escape->invoke(null, $subject), 'payload ' . bin2hex($subject));
        }
    }

    public function testEscapeLabelSweepsTheDocumentedPayloadShapes(): void
    {
        $escape = new \ReflectionMethod(PrometheusFileBackend::class, 'escapeLabel');
        $cases = [
            'clean ascii' => ['GET', 'GET'],
            'path' => ['/api/users', '/api/users'],
            'space survives' => ['a b', 'a b'],
            'quote' => ['say "hi"', 'say \\"hi\\"'],
            'backslash' => ['back\\slash', 'back\\\\slash'],
            'newline' => ["line\nbreak", 'line\\nbreak'],
            'nul' => ["ne\0sted", 'ne_sted'],
            'c1 via utf-8' => ["c1\xC2\x85nel", 'c1_nel'],
            'invalid byte repaired' => ["latin\xE9one", "latin\xEF\xBF\xBDone"],
            'truncated sequence' => ["cut\xE2\x80", "cut\xEF\xBF\xBD"],
            'valid utf-8 passes' => ['emoji🎉', 'emoji🎉'],
        ];
        foreach ($cases as $label => [$input, $expected]) {
            $this->assertSame($expected, $escape->invoke(null, $input), $label);
        }
    }

    public function testEscapeLabelGuardsTheSweepsWithASingleScan(): void
    {
        $body = self::methodBody(PrometheusFileBackend::class, 'escapeLabel');
        $guard = strpos($body, 'preg_match(self::LABEL_SWEEP_NEEDED');
        $sweeps = strpos($body, 'str_replace([');
        self::assertIsInt($guard, 'the single-scan guard must stay in escapeLabel() (sugar-metrics-042)');
        self::assertIsInt($sweeps);
        self::assertLessThan($sweeps, $guard, 'the scan that can skip the sweeps must come first');
    }

    /**
     * The pre-guard path, verbatim: the three spec escapes, then the control
     * sweep, then the UTF-8 repair — the oracle the fast path must match.
     */
    private static function referenceLabelEscape(string $s): string
    {
        $s = str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $s);
        $s = (string) preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '_', $s);
        if (mb_check_encoding($s, 'UTF-8') === false) {
            $prev = mb_substitute_character();
            mb_substitute_character(0xFFFD);
            $s = (string) mb_convert_encoding($s, 'UTF-8', 'UTF-8');
            mb_substitute_character($prev);
        }

        return $s;
    }

    /**
     * Source text of one method, for the structural pins above.
     *
     * @param class-string $class
     */
    private static function methodBody(string $class, string $method): string
    {
        $ref = new \ReflectionMethod($class, $method);
        $lines = file((string) $ref->getFileName());
        self::assertIsArray($lines);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }
}
