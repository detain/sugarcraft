<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\SseLineParser;

/**
 * P3-7: the framing delegation to SseReader is PROVEN byte-parity, not
 * asserted. Each scenario was driven through the OLD candy-code parser (the
 * pre-move implementation extracted verbatim into a scratch class and run
 * side by side at the move moment) and the resulting event sequence — every
 * dispatched event plus the trailing sticky null — is pinned here as the
 * expected value. The scenarios cover every branch the removed state machine
 * owned: terminators (LF, CR, CRLF, a CR split across chunks, a lone trailing
 * CR at end), the held-line rule, the data-less discard, comments,
 * one-leading-space stripping, unknown and case-sensitive field names, id
 * ignoring, multi-line joins, partial tails, multi-event chunks, chunk
 * boundaries (including a UTF-8 sequence split mid-codepoint — bytes pinned
 * as \x escapes), and an empty stream.
 *
 * This is the DIFFERENTIAL PIN the P3-7 brief demands for the wrapper: a
 * delegating regression cannot keep this file green. The 8KiB framing gate on
 * the wire side covers chunk-size and trailer lines only; the OLD SSE loop
 * had no line cap, and {@see testTheFramerCarriesNoLineCapSoLongSseLinesSurviveWhole}
 * pins that the delegation did not silently add one.
 */
final class SseLineParserDifferentialTest extends TestCase
{
    /**
     * @return array<string, list<list<string>>>
     */
    public static function scenarioChunks(): array
    {
        return [
            "single" => ["single", ["data: one\n\n"]],
            "multi-data" => ["multi-data", ["data: a\ndata: b\n\n"]],
            "named-event" => ["named-event", ["event: msg\ndata: x\n\n"]],
            "comment" => ["comment", [": keepalive\ndata: y\n\n"]],
            "no-space" => ["no-space", ["data:z\n\n"]],
            "two-spaces" => ["two-spaces", ["data:  two\n\n"]],
            "id-ignored" => ["id-ignored", ["id: 9\ndata: k\n\n"]],
            "unknown-field" => ["unknown-field", ["foo: bar\ndata: f\n\n"]],
            "blank-then-data" => ["blank-then-data", ["\n\n", "data: p\n\n"]],
            "event-no-data" => ["event-no-data", ["event: e1\n\ndata: q\n\n"]],
            "split-word" => ["split-word", ["data: he", "llo\n", "\n"]],
            "cr-cr" => ["cr-cr", ["data: r\r\r"]],
            "crlf" => ["crlf", ["data: c\r\n\r\n"]],
            "cr-split" => ["cr-split", ["data: x\r", "\ndata: y\n\n"]],
            "lone-cr-end" => ["lone-cr-end", ["data: z\r"]],
            "partial-tail" => ["partial-tail", ["data: t"]],
            "pending-end" => ["pending-end", ["event: u\ndata: v\n"]],
            "utf8-split" => ["utf8-split", ["data: \xE4", "\xB8\xAD\n\n"]],
            "cr-inside" => ["cr-inside", ["data: a\rb\n\n"]],
            "bare-field" => ["bare-field", ["data\n\n"]],
            "event-split" => ["event-split", ["event", ": w\ndata: s\n\n"]],
            "two-one-chunk" => ["two-one-chunk", ["data: 1\n\ndata: 2\n\n"]],
            "empty-stream" => ["empty-stream", []],
            "case-field" => ["case-field", ["DATA: caps\ndata: r\n\n"]],
            "two-waits" => ["two-waits", ["data: first\n\n", "data: second\n\n"]],
            "then-pending" => ["then-pending", ["data: tail\n\ndata: pending-no-blank"]],
            "just-cr" => ["just-cr", ["\r"]],
            "mixed-term" => ["mixed-term", ["data: a\n\rdata: b\n\r\n"]],
        ];
    }

    /**
     * Old-oracle event sequences; the last entry per scenario is the repeat
     * nextEvent() call after exhaustion: null forever, end of stream is sticky.
     *
     * @return array<string, list<array{event: string, data: string}|null>>
     */
    public static function oldOracleVectors(): array
    {
        return [
            "single" => [
                    ['event' => "", 'data' => "one"],
                    null,
            ],
            "multi-data" => [
                    ['event' => "", 'data' => "a\nb"],
                    null,
            ],
            "named-event" => [
                    ['event' => "msg", 'data' => "x"],
                    null,
            ],
            "comment" => [
                    ['event' => "", 'data' => "y"],
                    null,
            ],
            "no-space" => [
                    ['event' => "", 'data' => "z"],
                    null,
            ],
            "two-spaces" => [
                    ['event' => "", 'data' => " two"],
                    null,
            ],
            "id-ignored" => [
                    ['event' => "", 'data' => "k"],
                    null,
            ],
            "unknown-field" => [
                    ['event' => "", 'data' => "f"],
                    null,
            ],
            "blank-then-data" => [
                    ['event' => "", 'data' => "p"],
                    null,
            ],
            "event-no-data" => [
                    ['event' => "", 'data' => "q"],
                    null,
            ],
            "split-word" => [
                    ['event' => "", 'data' => "hello"],
                    null,
            ],
            "cr-cr" => [
                    ['event' => "", 'data' => "r"],
                    null,
            ],
            "crlf" => [
                    ['event' => "", 'data' => "c"],
                    null,
            ],
            "cr-split" => [
                    ['event' => "", 'data' => "x\ny"],
                    null,
            ],
            "lone-cr-end" => [
                    ['event' => "", 'data' => "z"],
                    null,
            ],
            "partial-tail" => [
                    ['event' => "", 'data' => "t"],
                    null,
            ],
            "pending-end" => [
                    ['event' => "u", 'data' => "v"],
                    null,
            ],
            "utf8-split" => [
                    ['event' => "", 'data' => "\xE4\xB8\xAD"],
                    null,
            ],
            "cr-inside" => [
                    ['event' => "", 'data' => "a"],
                    null,
            ],
            "bare-field" => [
                    ['event' => "", 'data' => ""],
                    null,
            ],
            "event-split" => [
                    ['event' => "w", 'data' => "s"],
                    null,
            ],
            "two-one-chunk" => [
                    ['event' => "", 'data' => "1"],
                    ['event' => "", 'data' => "2"],
                    null,
            ],
            "empty-stream" => [
                    null,
            ],
            "case-field" => [
                    ['event' => "", 'data' => "r"],
                    null,
            ],
            "two-waits" => [
                    ['event' => "", 'data' => "first"],
                    ['event' => "", 'data' => "second"],
                    null,
            ],
            "then-pending" => [
                    ['event' => "", 'data' => "tail"],
                    ['event' => "", 'data' => "pending-no-blank"],
                    null,
            ],
            "just-cr" => [
                    null,
            ],
            "mixed-term" => [
                    ['event' => "", 'data' => "a"],
                    ['event' => "", 'data' => "b"],
                    null,
            ],
        ];
    }

    /**
     * @param list<string> $chunks
     *
     * @dataProvider scenarioChunks
     */
    public function testTheDelegatedFramerReproducesTheOldParserExactly(string $name, array $chunks): void
    {
        $expected = self::oldOracleVectors()[$name];

        $index = 0;
        $parser = new SseLineParser(static function () use (&$index, $chunks): string {
            if ($index < count($chunks)) {
                $chunk = $chunks[$index];
                $index++;

                return $chunk;
            }

            return '';
        });

        $seen = [];
        while (($event = $parser->nextEvent()) !== null) {
            $seen[] = $event;
        }
        $seen[] = $parser->nextEvent();

        self::assertSame($expected, $seen, 'scenario ' . $name . ' diverged from the old framing oracle');
    }

    public function testTheFramerCarriesNoLineCapSoLongSseLinesSurviveWhole(): void
    {
        // The old loop bounded nothing: SSE lines past 8KiB rode through
        // intact (the wire-side 8KiB gate covers chunk-size/trailer lines
        // only). A capped delegation would silently drop this payload.
        $long = str_repeat('x', 9000);
        $parser = new SseLineParser(static fn(): string => 'data: ' . $long . "

");

        self::assertSame(
            ['event' => '', 'data' => $long],
            $parser->nextEvent(),
            'the wrapper must NOT install a line cap the old parser never had',
        );
    }
}
