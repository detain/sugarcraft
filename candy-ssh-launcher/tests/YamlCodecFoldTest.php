<?php

declare(strict_types=1);

namespace SugarCraft\SshLauncher\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Codec\BlockListYaml;
use SugarCraft\SshLauncher\Config;
use SugarCraft\SshLauncher\Lang;

/**
 * P4-11 leg 2 equivalence pins: the block-list YAML dialect now parses
 * through sugar-codec's BlockListYaml, and Config re-localises every
 * English codec refusal back into the exact localized message the
 * hand-rolled reader used to throw. These tests pin that byte-equality
 * per family - the fixture strings reproduce the shape the pre-fold
 * suite exercised, and the expected text is rebuilt here with the SAME
 * Lang::t() calls the pre-fold throw sites used, so any drift in the
 * fold (param slices, sanitization, family dispatch) goes red loudly.
 *
 * The hostile payloads matter most: a sanitized "found" fragment can
 * itself end with - or even be a copy of - a codec template sentence.
 * The re-localiser cuts by position (first-occurrence for closed
 * slots, last-occurrence for open-ended tails) so such payloads
 * round-trip verbatim; a greedy regex with a non-greedy slot would
 * truncate them at the embedded anchor. These pins are the proof.
 */
final class YamlCodecFoldTest extends TestCase
{
    /**
     * Parse raw YAML through the app loader and return the refusal text.
     */
    private static function refusal(string $raw): string
    {
        try {
            Config::parse($raw, 'x.yaml');
        } catch (\RuntimeException $failure) {
            return $failure->getMessage();
        }

        self::fail('expected a RuntimeException for: ' . $raw);
    }

    /**
     * Same payload against the codec directly (English, un-localized).
     */
    private static function codecRefusal(string $raw): string
    {
        try {
            BlockListYaml::parse($raw);
        } catch (\RuntimeException $failure) {
            return $failure->getMessage();
        }

        self::fail('expected a codec RuntimeException for: ' . $raw);
    }

    public function testTheFoldStillParsesTheDocumentedSubset(): void
    {
        $raw = "# a comment\n"
            . "---\n"
            . "- name: prod\n"
            . "  host: prod.example\n"
            . "  user: deploy\n"
            . "  port: 2222\n"
            . "  options:\n"
            . "    - ServerAliveInterval=30\n"
            . "    - \"Compression=yes\"\n"
            . "- name: lab\n"
            . "  host: lab.example\n"
            . "  user: root\n";

        $expectedRows = BlockListYaml::parse($raw);
        $endpoints = Config::parse($raw, 'x.yaml');

        self::assertCount(2, $endpoints);
        // The codec row tree the app received is exactly what a direct
        // codec parse yields - the fold changed no value semantics.
        self::assertSame('prod', $expectedRows[0]['name']);
        self::assertSame(['ServerAliveInterval=30', 'Compression=yes'], $expectedRows[0]['options']);
        self::assertSame('root', $expectedRows[1]['user']);
        // ...and the Endpoints were built from those same rows.
        self::assertSame('prod', $endpoints[0]->name);
        self::assertSame(2222, $endpoints[0]->port);
        self::assertSame(['ServerAliveInterval=30', 'Compression=yes'], $endpoints[0]->options);
        self::assertSame('lab', $endpoints[1]->name);
    }

    public function testContinuationBeforeAnyBlockKeepsItsLiteralLocalizedText(): void
    {
        $raw = "  host: h.example\n- name: w\n  host: ok.example\n";

        self::assertSame(Lang::t('config.yaml_continuation'), self::refusal($raw));
        // The codec's literal-only sentence is the family anchor itself.
        self::assertSame(
            "block-list yaml: continuation before any '- name:' block",
            self::codecRefusal($raw),
        );
    }

    public function testBlockMappingRefusalMatchesThePreFoldMessage(): void
    {
        $raw = "- name: w\n  host: h\n  options:\n      idle: 60\n";

        self::assertSame(Lang::t('config.yaml_block_mapping', [
            'field' => 'options',
            'line'  => '4',
            'found' => 'idle: 60',
        ]), self::refusal($raw));
    }

    public function testBlockMappingFoundEndingWithTheTemplateTailRoundTrips(): void
    {
        // Hostile: the sanitized found fragment IS a copy of the block
        // mapping template's tail. The pre-fold reader passed the whole
        // trimmed line into 'found'; the fold must still do that, and a
        // first-occurrence cut would have truncated it.
        $hostile = "x: y \u{2014} this field must be a list of `- value` items";
        $raw = "- name: w\n  host: h\n  options:\n    " . $hostile . "\n";

        self::assertSame(Lang::t('config.yaml_block_mapping', [
            'field' => 'options',
            'line'  => '4',
            'found' => $hostile,
        ]), self::refusal($raw));
    }

    public function testUnparseableRefusalMatchesThePreFoldMessage(): void
    {
        $raw = "- name: w\n  host: h\nthis line is garbage\n";

        self::assertSame(Lang::t('config.yaml_unparseable', [
            'line'  => '3',
            'found' => 'this line is garbage',
        ]), self::refusal($raw));
    }

    public function testUnparseableFoundCopyingACodecSentenceRoundTrips(): void
    {
        // Hostile again: the garbage line's content is itself a forged
        // unparseable sentence. Everything after 'line %d: ' is found,
        // verbatim to the end - no greedy boundary exists to lose it.
        $forged = 'forged block-list yaml: unparseable line 99: deep';
        $raw = "- name: w\n  host: h\n" . $forged . "\n";

        self::assertSame(Lang::t('config.yaml_unparseable', [
            'line'  => '3',
            'found' => $forged,
        ]), self::refusal($raw));
    }

    public function testInlineFlowRefusalNamesTheRawValueByteExact(): void
    {
        // The pre-fold site passed RAW $v (un-sanitized) into {value}.
        $raw = "- name: w\n  options:\n    - [a, b]\n";

        self::assertSame(Lang::t('config.yaml_inline_flow', [
            'value' => '[a, b]',
        ]), self::refusal($raw));
    }

    public function testInlineFlowValueEmbeddingTheFixedTailRoundTrips(): void
    {
        // Hostile: the raw value itself spells the template's fixed tail.
        // The message ends with the template occurrence, so the LAST one
        // is the boundary and the earlier embedded copy rides in the
        // param - byte-exact, exactly what the pre-fold throw produced.
        $value = '[a (use a nested list)';
        $raw = "- name: w\n  options:\n    - " . $value . "\n";

        self::assertSame(Lang::t('config.yaml_inline_flow', [
            'value' => $value,
        ]), self::refusal($raw));
    }

    public function testUnterminatedQuoteRefusalNamesTheSanitizedValue(): void
    {
        $raw = "- name: w\n  host: \"unclosed\n";

        self::assertSame(Lang::t('config.yaml_unterminated_quote', [
            'found' => '"unclosed',
        ]), self::refusal($raw));
    }

    public function testListCapComesFromTheCodecAndRefusalKeepsItsShape(): void
    {
        self::assertSame(1000, Config::MAX_LIST_ITEMS);
        self::assertSame(BlockListYaml::MAX_LIST_ITEMS, Config::MAX_LIST_ITEMS);

        $items = '';
        for ($i = 0; $i < 1001; $i++) {
            $items .= "    - o{$i}\n";
        }
        $raw = "- name: w\n  host: h\n  options:\n" . $items;

        self::assertSame(Lang::t('config.list_too_long', [
            'field' => 'options',
            'limit' => '1000',
        ]), self::refusal($raw));
    }

    /**
     * Family dispatch census: each real codec message begins with its own
     * anchor and contains NONE of the other five - so the first anchored
     * family always names the family that threw, and an unknown English
     * RuntimeException can only ever ride through unchanged (loud).
     */
    public function testAnchorsAreUniqueAcrossTheSixFamilies(): void
    {
        $samples = [
            'block_mapping' => "- name: w\n  host: h\n  options:\n      idle: 60\n",
            'continuation'  => "  host: h.example\n- name: w\n  host: ok.example\n",
            'inline_flow'   => "- name: w\n  options:\n    - [a, b]\n",
            'list_too_long' => "- name: w\n  host: h\n  options:\n"
                . implode('', array_map(static fn (int $i): string => "    - o{$i}\n", range(0, 1000))),
            'unterminated_quote' => "- name: w\n  host: \"unclosed\n",
            'unparseable'   => "- name: w\n  host: h\nthis line is garbage\n",
        ];
        $anchors = [
            "block-list yaml: continuation before any '- name:' block",
            'block-list yaml: block mapping under `',
            'block-list yaml: field [',
            'block-list yaml: inline flow collection not supported: ',
            'block-list yaml: unterminated quote in value: ',
            'block-list yaml: unparseable line ',
        ];

        foreach ($samples as $family => $raw) {
            $message = self::codecRefusal($raw);
            $hits = array_values(array_filter(
                $anchors,
                static fn (string $anchor): bool => strpos($message, $anchor) !== false,
            ));
            self::assertCount(1, $hits, "family {$family} must match exactly one anchor, got: {$message}");
            self::assertSame(0, strpos($message, $hits[0]), "family {$family} anchor must open the message");
        }
    }
}
