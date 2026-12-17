<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Renderer;

/**
 * Pre-parse delimiter-flood refusal (sugar-markdown-001): a long enough
 * matched `*`/`_` emphasis run kills the whole process with an uncatchable
 * SIGSEGV (rc=139) inside league/commonmark 2.10.12's delimiter/emphasis
 * stack — the recorded `'*'×50000 + 'x' + '*'×50000` sandwich (~100 KB)
 * segfaults even the bare upstream converter with zero sugar-markdown code
 * in the frame, so no PHP-side catch can rescue a parse already begun. The
 * in-lib defence is a ceiling on one delimiter run
 * ({@see Renderer::MAX_DELIMITER_RUN} = 32,000) scanned over the scrubbed
 * bytes at both parse doors — render() and the parseSection() door under
 * stream() — which refuse with an InvalidArgumentException before the
 * parser starts.
 *
 * The ceiling sits deliberately: a 32,000-run sandwich renders cleanly and
 * 32,768 crashes at this tip (measured), so the number is the top of the
 * proven-safe envelope, eight times above the candy-mdview host gate
 * (DocumentGate::MAX_DELIMITER_RUN = 4,096) so this backstop never refuses
 * input the host already renders, and far above the ≤30k adversarial band
 * the regression pin below proves untouched.
 *
 * Decision note: the seat's reroute alternative (degrade-to-plain-text
 * above the ceiling) was NOT taken; the decision default — refuse with
 * InvalidArgumentException — is what lands here.
 *
 * Mutation proof (lane log, 2026-12-17): delete the refuseDelimiterFlood()
 * call in render() and re-run this file — the runner takes rc=139 (the
 * SIGSEGV) instead of reporting nine passing tests.
 */
final class DelimiterRunGuardTest extends TestCase
{
    /**
     * Adversarial-but-below-ceiling document: longest runs 30,000, mixed
     * with legitimate emphasis, headings and a list. The sha256 and length
     * constants below were captured on the pristine tip BEFORE the guard
     * existed — this is the regression pin proving the ceiling sits outside
     * the document's reach (accept band: ≤30k runs render byte-identical).
     */
    private static function pinInput(): string
    {
        return "# Flood report\n\n"
            . "Intro paragraph with *real* emphasis and **bold** and _under_score_ text.\n\n"
            . str_repeat('*', 30000) . 'sandwiched word' . str_repeat('*', 30000) . "\n\n"
            . str_repeat('_', 30000) . ' underscore mid ' . str_repeat('*', 29999) . "\n\n"
            . "- one\n- two\n\nFinal paragraph.\n";
    }

    private const PIN_SHA256 = 'a540394f9936853782c20a4dc595e92c54c29d967ca41f3ae504224115577482';

    private const PIN_LENGTH = 60149;

    public function testCrashInputRefusedAtRenderEntry(): void
    {
        // Pre-guard this line took the process down with rc=139 (mutation
        // proof, class docblock). Post-guard the refusal is a catchable
        // exception naming the ceiling.
        $this->expectException(\InvalidArgumentException::class);

        Renderer::plain()->render(str_repeat('*', 50000) . 'x' . str_repeat('*', 50000));
    }

    public function testCrashInputRefusalNamesTheCeiling(): void
    {
        try {
            Renderer::plain()->render(str_repeat('*', 50000) . 'x' . str_repeat('*', 50000));
            $this->fail('the delimiter-flood guard must refuse the recorded crash input');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString((string) Renderer::MAX_DELIMITER_RUN, $e->getMessage());
            $this->assertStringContainsString('emphasis-delimiter run', $e->getMessage());
        }
    }

    public function testUnderscoreSandwichRefusedToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Renderer::plain()->render(str_repeat('_', 50000) . 'x' . str_repeat('_', 50000));
    }

    public function testStreamDoorRefusesTheSameClass(): void
    {
        // stream() is lawfully byte-identical to render(); a flood that
        // render() refuses must not sneak through the section door.
        $this->expectException(\InvalidArgumentException::class);

        foreach (Renderer::plain()->stream([str_repeat('*', 50000) . 'x' . str_repeat('*', 50000)]) as $chunk) {
            $this->fail('the streaming parse door must refuse before parsing; got ' . strlen($chunk) . ' bytes');
        }
    }

    public function testCeilingEdgeRendersAndOnePastRefuses(): void
    {
        // The matched sandwich collapses to its literal centre: the runs
        // pair into (even) emphasis the ansi theme renders bare, so the
        // whole document is the single byte 'x'.
        $at = str_repeat('*', Renderer::MAX_DELIMITER_RUN)
            . 'x'
            . str_repeat('*', Renderer::MAX_DELIMITER_RUN);
        $this->assertSame('x', Renderer::plain()->render($at), 'the ceiling itself is inside reach');

        $past = str_repeat('*', Renderer::MAX_DELIMITER_RUN + 1)
            . 'x'
            . str_repeat('*', Renderer::MAX_DELIMITER_RUN + 1);
        $this->expectException(\InvalidArgumentException::class);
        Renderer::plain()->render($past);
    }

    public function testMdviewHostGateRunIsNeverRefused(): void
    {
        // candy-mdview's DocumentGate renders runs up to 4,096; the in-lib
        // backstop must sit AT OR ABOVE that door, never undercut it.
        $mdviewCeiling = 4096;
        $input = str_repeat('*', $mdviewCeiling) . 'x' . str_repeat('*', $mdviewCeiling);

        $this->assertSame('x', Renderer::plain()->render($input));
    }

    public function testThirtyThousandRunDocumentRendersByteIdenticalToPreGuard(): void
    {
        $rendered = Renderer::plain()->render(self::pinInput());

        $this->assertSame(
            self::PIN_SHA256,
            hash('sha256', $rendered),
            'a ≤30k-run adversarial document must be untouched by the guard'
        );
        $this->assertSame(self::PIN_LENGTH, strlen($rendered));
    }

    public function testUnpairedFloodIsRefusedByRunLengthNotPairing(): void
    {
        // Unpaired long runs do not crash upstream, but the refusal is
        // deliberately run-length-based: a 45k single-character run has
        // zero legitimate document use, and pairing cannot be proven
        // without parsing — which is the crash.
        $this->expectException(\InvalidArgumentException::class);

        Renderer::plain()->render(str_repeat('*', 45000) . " trailing text\n");
    }

    public function testGuardSitsAfterEncodingRepair(): void
    {
        // stripLoneC1 welds two 20,001-byte runs into one 40,002-byte run
        // by deleting the lone C1 byte between them; the scan must see the
        // scrubbed bytes (what the parser will get), not the raw ones, or
        // this document would reach the parser as a flood.
        $welded = str_repeat('*', 20001) . "\x9B" . str_repeat('*', 20001) . "x\n";

        $this->expectException(\InvalidArgumentException::class);

        Renderer::plain()->render($welded);
    }
}
