<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Render;

use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Text;
use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Render\ParagraphBatch;
use SugarCraft\Markdown\Renderer;

/**
 * The paragraph-flood bench pin (sugar-markdown-002).
 *
 * The audit recorded `str_repeat("para\n\n", N)` costing ~67–70 µs per block:
 * 50k paragraphs in 3.4 s, 125k in 8.8 s, and 250k and 500k over a 15 s alarm
 * (extrapolated ~34 s for the 3 MB document) — a trivially generated document
 * that freezes any host rendering untrusted Markdown. The shape is the
 * discriminator: the same bytes as ONE line rendered 10–40× faster, so the cost
 * was per block, and the per-block work was league's line machinery — a cursor,
 * a clone per active parser and a ten-deep block-start trial for every line,
 * whether or not the line opens anything.
 *
 * What the batch removes is that machinery, so the wall clock here is the
 * measurement the fix is for. Two ceilings are pinned, both stated against the
 * recorded figures rather than against a ratio of this box's speed:
 *
 *  - the 3 MB document renders under the recorded >30 s worst case;
 *  - the per-block cost is under 40 µs, so the recorded ~70 µs/block order is
 *    gone rather than merely halved (measured 27 µs/block on the lane's box,
 *    against 65 µs/block on the parent of this change).
 *
 * A wall-clock pin is machine-dependent, so the machine-independent half of the
 * claim is pinned separately: the flood document must actually be answered by
 * the batch at all. That is the structural fact the bench rests on, and it is
 * asserted at a size that costs milliseconds.
 */
final class ParagraphBatchFloodTest extends TestCase
{
    /** The audit's worst recorded shape: 500,000 paragraphs of `para`, 3,000,000 bytes. */
    private const FLOOD_BLOCKS = 500_000;

    /** The recorded worst case this pin holds the render under, in seconds. */
    private const RECORDED_WORST_SECONDS = 30.0;

    /** Per-block ceiling: comfortably under the recorded ~70 µs, above the measured 27 µs. */
    private const MAX_MICROSECONDS_PER_BLOCK = 40.0;

    public function testThreeMegabyteParagraphFloodRendersUnderTheRecordedWorstCase(): void
    {
        $document = str_repeat("para\n\n", self::FLOOD_BLOCKS);
        $this->assertSame(self::FLOOD_BLOCKS * 6, strlen($document));

        $renderer = Renderer::ansi();
        $started  = microtime(true);
        $rendered = $renderer->render($document);
        $seconds  = microtime(true) - $started;
        $perBlock = $seconds * 1e6 / self::FLOOD_BLOCKS;

        unset($document);
        $this->assertStringStartsWith("para\n\npara\n\n", $rendered);
        $this->assertSame(self::FLOOD_BLOCKS * 6 - 2, strlen($rendered));
        $this->assertLessThan(
            self::RECORDED_WORST_SECONDS,
            $seconds,
            sprintf('%.2f s for %d paragraphs — the recorded worst case is %.0f s', $seconds, self::FLOOD_BLOCKS, self::RECORDED_WORST_SECONDS),
        );
        $this->assertLessThan(
            self::MAX_MICROSECONDS_PER_BLOCK,
            $perBlock,
            sprintf('%.1f µs per paragraph block; the audit recorded ~70 µs', $perBlock),
        );
    }

    public function testTheFloodShapeIsAnsweredByTheBatchAndNotByLeague(): void
    {
        // The machine-independent half: the document the bench renders must
        // take the batch. If a future widening of the refusal alphabet sends
        // plain paragraphs back to league, this fails without a stopwatch.
        $renderer = Renderer::ansi();
        $renderer->render('seed');
        $bundle = (new \ReflectionProperty(Renderer::class, 'bundle'))->getValue($renderer);
        $batch  = new ParagraphBatch($bundle->environment);

        $document = $batch->parse(str_repeat("para\n\n", 2000));
        $this->assertNotNull($document);

        $paragraphs = 0;
        foreach ($document->children() as $child) {
            $this->assertInstanceOf(Paragraph::class, $child);
            $this->assertCount(1, $child->children());
            $first = $child->firstChild();
            $this->assertInstanceOf(Text::class, $first);
            $this->assertSame('para', $first->getLiteral());
            $paragraphs++;
        }
        $this->assertSame(2000, $paragraphs);
    }

    public function testStreamAndRenderAgreeOnAFlood(): void
    {
        // The law the flood must not break: the streaming channel is
        // byte-identical to the one-shot render for the same bytes, however
        // the chunks are split.
        $document = str_repeat("para\n\n", 20_000);
        $renderer = Renderer::ansi();

        $oneShot = $renderer->render($document);
        foreach ([1, 7, 4096, 1 << 20] as $size) {
            $streamed = implode('', iterator_to_array(
                $renderer->stream(str_split($document, $size)),
                false,
            ));
            $this->assertSame($oneShot, $streamed, "chunk size {$size}");
        }
    }
}
