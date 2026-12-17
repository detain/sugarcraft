<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Support\LogSafety;

/**
 * Pins for the lib's single operator-log neutralizer (027): control
 * bytes can neither terminate a log line nor bloat one, and the clip is
 * byte-exact because no multibyte marker may split a kept sequence.
 *
 * @covers \SugarCraft\GitServer\Support\LogSafety
 */
final class LogSafetyTest extends TestCase
{
    public function testControlRunsCollapseToSingleSpacesSoNothingOpensANewLine(): void
    {
        self::assertSame(
            'a b c [2Jd',
            LogSafety::token("a\x00\x01b\r\nc\x1B[2Jd\x7F"),
            'LF, CR, C0 controls, and DEL all fold into separator spaces'
        );
    }

    public function testClipIsByteExactAtTheDeclaredCeiling(): void
    {
        $clipped = LogSafety::token(\str_repeat('x', LogSafety::MAX_TOKEN_BYTES + 137));
        self::assertSame(LogSafety::MAX_TOKEN_BYTES, \strlen($clipped));

        // A legitimate token at exactly the ceiling survives whole — the
        // guard bounds hostile size, it must not truncate honest names.
        $exact = \str_repeat('y', LogSafety::MAX_TOKEN_BYTES);
        self::assertSame($exact, LogSafety::token($exact));
    }

    public function testAClientClaimThatErasesItselfStillPrintsAPlaceholder(): void
    {
        self::assertSame('<empty>', LogSafety::token(''));
        self::assertSame('<empty>', LogSafety::token("\x00\x1F \x7F"), 'the log line keeps its arity: no field ever vanishes');
    }

    /**
     * GS-018: the log_format vocabulary lives at the boundary, not in a
     * caller's match arm — trim and case-fold the knob, fall back to the
     * default only when it is empty, and refuse anything else by name.
     */
    public function testNormalizeFormatAcceptsTheRosterAndFoldsWhitespaceCase(): void
    {
        self::assertSame('text', LogSafety::normalizeFormat('text'));
        self::assertSame('json', LogSafety::normalizeFormat(" \tJSON\n"));
        self::assertSame(LogSafety::DEFAULT_FORMAT, LogSafety::normalizeFormat(''), 'an empty knob falls back to the shipped default');
    }

    public function testNormalizeFormatRefusesUnknownShapesLoudly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LogSafety::normalizeFormat('syslog');
    }

    public function testNormalizeFormatRefusalEchoesTheOffendingValueNeutralized(): void
    {
        // bin serve prints the load-time exception straight to STDERR, so
        // a control byte inside the knob must not forge a second line on
        // the refusal path either.
        try {
            LogSafety::normalizeFormat("js\non");
            self::fail('a non-roster format must refuse');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString("\n", $e->getMessage(), 'the refusal is one physical line');
            self::assertStringContainsString('js on', $e->getMessage(), 'the value is still named, neutralized');
        }
    }

    /** The map: text passes the pre-shaped line through, json renders the same facts. */
    public function testEntryRendersTheSameFactsInBothShapes(): void
    {
        $fields = ['event' => 'access', 'peer' => '127.0.0.1', 'method' => 'GET', 'path' => '/r.git', 'status' => 404, 'bytes' => 20, 'elapsed_ms' => 0.5];

        self::assertSame('access 127.0.0.1 GET /r.git 404 20 0.5ms', LogSafety::entry('text', 'access 127.0.0.1 GET /r.git 404 20 0.5ms', $fields));

        $decoded = \json_decode(LogSafety::entry('json', 'ignored in json shape', $fields), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame($fields, $decoded, 'the json shape carries exactly the same facts');
        self::assertStringNotContainsString("\n", LogSafety::entry('json', '', $fields), 'one entry is one physical line');
    }

    public function testEntryRefusesAnOffRosterFormatThroughTheSameDoor(): void
    {
        // The render door and the parse door share one vocabulary: a
        // listener built with a garbage format cannot serve a first line
        // quietly in some third shape.
        $this->expectException(\InvalidArgumentException::class);
        LogSafety::entry('logstash', 'text line', []);
    }
}
