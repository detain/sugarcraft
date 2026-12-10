<?php

declare(strict_types=1);

/**
 * Pure-dialect pins for the flat key: value engine absorbed from
 * candy-kv/src/YamlDialectTest.php (the envelope/Store/CLI legs stay in
 * candy-kv until the fold step retires the dialect copy there).
 *
 * Every refusal is pinned by its exact message so a reworded law reddens a
 * named test instead of silently changing what users read.
 */

namespace SugarCraft\Codec\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Codec\FlatYaml;

final class FlatYamlTest extends TestCase
{
    /**
     * Round-trips the awkward scalars through the fallback engine: emit, then
     * re-parse, and demand the original bytes back.
     */
    public function testTrickyPairsRoundTripThroughTheFallbackEngine(): void
    {
        $pairs = [
            'winpath' => 'C:\\temp\\file.txt',
            'note' => "line one\nline two",
            'session:abc123' => '{"user":"bob"}',
            'content_type' => 'Content-Type: text/plain',
            'commentish' => 'value # not a comment',
            'empty' => '',
            'tilde' => '~',
            'nullstr' => 'null',
            'truestr' => 'true',
            'digits' => '3600',
            'lead_pad' => '  padded',
            'tail_pad' => 'padded  ',
            'tab' => "a\tb",
            'quotes' => 'He said "hi" & \'bye\'',
            'token' => 'token@pw',
            'percents' => '%docs%',
            'control' => "a\x01b",
            'unicode' => 'héllo — 世界 🎉',
        ];

        $this->assertSame([], FlatYaml::parseFallback(FlatYaml::buildFallback([])));
        $this->assertSame('', FlatYaml::buildFallback([]));

        $encoded = FlatYaml::buildFallback($pairs);
        $this->assertSame($pairs, FlatYaml::parseFallback($encoded));
    }

    public function testTheFallbackEmitterWritesOnePairPerLine(): void
    {
        $this->assertSame("a: one\nb: two\n", FlatYaml::buildFallback(['a' => 'one', 'b' => 'two']));
    }

    public function testAnEmptyDocumentParsesToAnEmptyArrayOnBothRoutes(): void
    {
        $this->assertSame([], FlatYaml::parse(''));
        $this->assertSame([], FlatYaml::parseFallback(''));
    }

    public function testTheFallbackReaderIsStringFaithful(): void
    {
        $this->assertSame(['k' => 'true'], FlatYaml::parseFallback('k: true'));
        $this->assertSame(['k' => '42'], FlatYaml::parseFallback('k: 42'));
    }

    public function testTheFullEngineRouteTypesscalarsWhenSymfonyIsPresent(): void
    {
        if (!class_exists(\Symfony\Component\Yaml\Yaml::class)) {
            $this->markTestSkipped('symfony/yaml is not installed; the parse() route runs the fallback dialect.');
        }
        $this->assertSame(['k' => true], FlatYaml::parse('k: true'));
        $this->assertSame(['k' => 42], FlatYaml::parse('k: 42'));
    }

    public function testTheEmitterOutputIsReadableByTheFallbackReader(): void
    {
        $text = FlatYaml::buildFallback(['a' => '1', 'b' => 'true']);
        $this->assertSame(['a' => '1', 'b' => 'true'], FlatYaml::parseFallback($text));
    }

    public function testASequenceEntryIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Syntax error');
        FlatYaml::parseFallback('- just a list item');
    }

    public function testALineWithoutAColonNamesItsLineNumber(): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback("good: 1\nalso-good: 2\nthis line has no colon at all");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('Syntax error on line 3', $failure);
        $this->assertStringContainsString('key: value', $failure);
    }

    public function testBlankAndWhitespaceOnlyLinesAreSkipped(): void
    {
        $this->assertSame(['a' => '1', 'b' => '2'], FlatYaml::parseFallback("a: 1\n   \n\tb: 2\n"));
    }

    public function testABareScalarDocumentIsRefusedByTheEngineRoute(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Syntax error');
        FlatYaml::parse('42');
    }

    public function testAColonInANonKeyValuePlaceIsRefusedExactly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Syntax error on line 1: not a key: value pair');
        FlatYaml::parseFallback('e:f: hey');
    }

    public function testAnIndentedFoldedContinuationIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Syntax error on line 2: not a key: value pair');
        FlatYaml::parseFallback("k: some\n  folded text");
    }

    public function testDecodeBinaryAcceptsValidBase64AndRefusesInvalidWithTheKeyNamed(): void
    {
        $this->assertSame('abc', FlatYaml::decodeBinary('YWJj', 'k'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Binary entry 'blob' does not hold valid base64.");
        FlatYaml::decodeBinary('***', 'blob');
    }

    public function testReservedKeyReasonReportsExactKeysAndPrefixes(): void
    {
        $this->assertNull(FlatYaml::reservedKeyReason('plain_key'));
        $this->assertStringContainsString(
            'the key "_ttl" is reserved by the export envelope and cannot round-trip',
            (string) FlatYaml::reservedKeyReason('_ttl', ['_ttl', '_binary']),
        );
        $this->assertStringContainsString(
            'the key "skate_ttl_7" collides with reserved metadata prefixes and cannot round-trip',
            (string) FlatYaml::reservedKeyReason('skate_ttl_7', [], ['skate_']),
        );
    }

    public function testMoreThanOneDocumentStartMarkerIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('more than one document start marker (---)');
        FlatYaml::parseFallback("---\na: 1\n---\nb: 2\n");
    }

    public function testADocumentEndMarkerBetweenEntriesIsSkippedByTheFallbackReader(): void
    {
        // Pinned as the source behaves: the end-marker law matches against the
        // whole subject, so a mid-file (...) line is skipped by the reader,
        // not refused. The fold step must not silently change this.
        $this->assertSame(['a' => '1', 'b' => '2'], FlatYaml::parseFallback("a: 1\n...\nb: 2\n"));
    }

    public function testMergeKeysAreRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('merge keys (<<) are not part of this dialect');
        FlatYaml::parseFallback("base: &b\n  a: 1\nuse:\n  <<: *b\n");
    }

    /**
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('indicatorCorpus')]
    public function testStructureIndicatorsInAValueAreRefusedAsYamlStructure(string $shown, string $spelled): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback('k: ' . $spelled);
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure, 'the indicator ' . $shown . ' must not parse');
        $this->assertStringContainsString('Syntax error on line 1', $failure);
        $this->assertStringContainsString('is YAML structure', $failure);
    }

    /**
     * @return array<string, array{0:string,1:string}>
     */
    public static function indicatorCorpus(): array
    {
        $star = \chr(42);
        $bang = \chr(33);
        return [
            'sequence' => ['- x', '- x'],
            'bare dash' => ['-', '-'],
            'flow map' => ['{a: 1}', '{a: 1}'],
            'flow seq' => ['[' . 'a]', '[' . 'a]'],
            'alias' => [$star . 'anc', $star . 'anc'],
            'anchor' => ['&anc v', '&anc v'],
            'folded' => ['>', '>'],
            'literal' => ['|', '|'],
            'directive' => ['%directive', '%directive'],
            'at reserved' => ['@reserved', '@reserved'],
            'backtick' => ['`reserved', '`reserved'],
            'tag' => [$bang . $bang . 'str x', $bang . $bang . 'str x'],
        ];
    }

    public function testAKeyStartingWithADashIsRefusedAsStructure(): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback('- a: b');
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('Syntax error on line 1', $failure);
        $this->assertStringContainsString('a key starting with "-" is YAML structure', $failure);
    }

    public function testNegativeNumbersStayPlainAndParse(): void
    {
        $this->assertSame(['k' => '-5', 'j' => '-3.25'], FlatYaml::parseFallback("k: -5\nj: -3.25"));
    }

    public function testFullEscapeCorpusDecodesToExactBytes(): void
    {
        $document = <<<'YAML'
            k: "\0\a\b\t\n\v\f\r\e\ \"\/\\\N\_\L\P\x41\u00e9\U0001F600"
            YAML;
        $expected = "\x00\x07\x08\t\n\x0B\x0C\r\x1B" . ' "/' . '\\'
            . "\u{0085}\u{00A0}\u{2028}\u{2029}" . 'A' . "\u{00E9}" . "\u{1F600}";
        $this->assertSame(['k' => $expected], FlatYaml::parseFallback($document . "\n"));
    }

    public function testASurrogatePairEscapeDecodes(): void
    {
        $this->assertSame(['k' => "\u{1F600}"], FlatYaml::parseFallback('k: "' . '\ud83d\ude00' . '"' . "\n"));
    }

    /**
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('surrogateRefusals')]
    public function testBrokenSurrogateEscapesAreRefused(string $needle, string $word): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback('k: "' . $needle . '"' . "\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('Syntax error on line 1', $failure);
        $this->assertStringContainsString($word, $failure);
    }

    /**
     * @return array<string, array{0:string,1:string}>
     */
    public static function surrogateRefusals(): array
    {
        return [
            'unpaired high' => ['\ud83d', 'unpaired high surrogate'],
            'lone low' => ['\udeee', 'lone low surrogate'],
            'beyond max' => ['\U00110000', 'beyond U+10FFFF'],
            'high then non-surrogate' => ['\ud83dx', 'unpaired high surrogate'],
            'trailing backslash' => ['a\\', 'unterminated quoted string'],
        ];
    }

    public function testUnknownAndMalformedEscapesAreRefused(): void
    {
        foreach (['a\qb' => 'unknown escape sequence', '\xZZZZ' => 'expected 2 hex digits', '\u{1}' => 'expected 4 hex digits'] as $needle => $word) {
            $failure = null;
            try {
                FlatYaml::parseFallback('k: "' . $needle . '"' . "\n");
            } catch (\RuntimeException $e) {
                $failure = $e->getMessage();
            }
            $this->assertNotNull($failure);
            $this->assertStringContainsString($word, $failure);
        }
    }

    public function testABinaryTagValueDecodesInline(): void
    {
        $this->assertSame(['ctl' => "a\x01b"], FlatYaml::parseFallback("ctl: !!binary YQFi\n"));
    }

    public function testAnyOtherTagIsRefused(): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback("k: !!str x\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('Syntax error on line 1', $failure);
    }

    public function testNullSentinelsParseToPhpNullAndQuotedSentinelsStayText(): void
    {
        $document = <<<'YAML'
            e:
            t: ~
            n: null
            N: Null
            q: "~"
            z: ""
            YAML;
        $this->assertSame(
            [null, null, null, null, '~', ''],
            array_values(FlatYaml::parseFallback($document . "\n")),
        );
    }

    public function testCommentRules(): void
    {
        $document = <<<'YAML'
            k: foo # bar
            j: plain#keep
            h: # c
            qt: "v" # tail
            YAML;
        $this->assertSame(
            ['foo', 'plain#keep', null, 'v'],
            array_values(FlatYaml::parseFallback($document . "\n")),
        );
    }

    public function testABareCarriageReturnIsRefusedOnBothRoutesAndNamedInPlace(): void
    {
        foreach (['parseFallback', 'parse'] as $route) {
            $failure = null;
            try {
                FlatYaml::$route("a: 1\rb: 2\r");
            } catch (\RuntimeException $e) {
                $failure = $e->getMessage();
            }
            $this->assertNotNull($failure, $route . ' must refuse a bare CR');
            $this->assertStringContainsString('carriage return', $failure);
            $this->assertStringContainsString('line 1', $failure);
        }
    }

    public function testWholeFileCrlfIsFine(): void
    {
        $this->assertSame(['a' => '1', 'b' => '2'], FlatYaml::parseFallback("a: 1\r\nb: 2\r\n"));
    }

    public function testADuplicateKeyRefusesNamingBothLines(): void
    {
        $failure = null;
        try {
            FlatYaml::parseFallback("k: 1\nj: 2\nk: 3");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('Syntax error on line 3', $failure);
        $this->assertStringContainsString('duplicate key "k" (first defined on line 1)', $failure);

        $engine = null;
        try {
            FlatYaml::parse("k: 1\nj: 2\nk: 3");
        } catch (\RuntimeException $e) {
            $engine = $e->getMessage();
        }
        $this->assertNotNull($engine);
        $this->assertStringContainsString('Syntax error', $engine);
    }

    /**
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fallbackErrorBranches')]
    public function testFallbackErrorBranchesCarryTheirExactMessages(string $document, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        FlatYaml::parseFallback($document);
    }

    /**
     * @return array<string, array{0:string,1:string}>
     */
    public static function fallbackErrorBranches(): array
    {
        return [
            'unterminated value' => ["k: \"abc\n", "Syntax error on line 1: unterminated quoted string"],
            'unterminated key' => ["\"abc: v\n", 'Syntax error on line 1: unterminated quoted string'],
            'text after quoted key' => ["\"k\" v\n", "Syntax error on line 1: expected ':' after the quoted key"],
            'colon glued after quote' => ["\"k\"x: v\n", "Syntax error on line 1: expected ':' after the quoted key"],
            'space before colon' => ["k : v\n", 'Syntax error on line 1: missing key'],
            'empty key' => [": v\n", 'Syntax error on line 1: not a key: value pair'],
            'sequence entry' => ["- a\n", 'Syntax error on line 1: sequence entries are not part of this dialect'],
            'tail after quoted value' => ["k: \"v\"x\n", 'Syntax error on line 1: unexpected text after the closing quote'],
            'bad binary base64' => ["k: !!binary ***\n", 'Syntax error on line 1: invalid base64 in a !!binary value'],
            'line numbering two' => ["good: 1\nk: \"abc\n", "Syntax error on line 2: unterminated quoted string"],
            'line numbering five' => ["a: 1\nb: 2\nc: 3\nd: 4\nj: \"tail\"x\n", 'Syntax error on line 5: unexpected text after the closing quote'],
        ];
    }
}
