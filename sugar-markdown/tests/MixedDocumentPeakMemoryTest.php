<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Markdown\Renderer;

/**
 * Peak memory of one 2 MB mixed-document render (sugar-markdown-007).
 *
 * The audit recorded 12,158 ms and a 177 MB peak for this shape — about 85×
 * the input bytes, which is the number that puts a rich document at risk
 * inside a 1 GiB `memory_limit`. This pin is the ceiling consumers can hold
 * the renderer to: 60× the input, so it sits under the recorded figure and
 * under a 128 MB budget with room for the caller's own data.
 *
 * Measured at the tip this lane was cut: 85 MB median over three cold
 * renders (89 MB worst), 41× the input. The reduction from 177 MB is mostly
 * the sheet and parser reuse that landed before it (one
 * `StyleSheet::base()` per session, one `ParserBundle` per renderer family,
 * `cached()` renderers); the cascade memo added here takes the per-block
 * Style allocations from 72,674 to 15,578 and about a tenth of the wall
 * clock with them, but moves the peak by nothing measurable — the peak is
 * not the styles.
 *
 * What it IS: the CommonMark AST. Parsing 2 MB retains ~79 MB of nodes for
 * as long as the parse is in flight, and the render walks that tree, so the
 * document's own parse is ~93% of the peak no renderer-side style cache can
 * reach. The honest ceiling for a caller is therefore proportional to the
 * AST, not to the output: a 2 MB document costs tens of megabytes whatever
 * the theme. See the README throughput note.
 */
final class MixedDocumentPeakMemoryTest extends TestCase
{
    private const INPUT_BYTES = 2 * 1024 * 1024;

    /** Ceiling this pin holds the render to, as a multiple of the input bytes. */
    private const MAX_PEAK_FACTOR = 60;

    /**
     * One mixed unit: a heading, styled inline prose with a link, a nested
     * list, a quote, a highlighted fence and a table — the shape the audit's
     * bench B1 used, so the per-unit costs are comparable.
     */
    private const UNIT = <<<'MARKDOWN'
        ## Heading two

        A paragraph of prose with a **bold span**, an *italic span* and a
        [link](https://example.com/target) that the renderer has to style.

        - first list item with some more words to wrap around
        - second list item
        - third list item

        > a blockquote line that carries a sentence of its own

        ```python
        def greet(name):
            return "hello " + name
        ```

        | col a | col b |
        | --- | --- |
        | one | two |

        MARKDOWN;

    private static function mixedDocument(): string
    {
        return substr(str_repeat(self::UNIT, intdiv(self::INPUT_BYTES, strlen(self::UNIT)) + 2), 0, self::INPUT_BYTES);
    }

    public function testATwoMegabyteMixedRenderPeaksUnderSixtyTimesItsInput(): void
    {
        $document = self::mixedDocument();
        $this->assertSame(self::INPUT_BYTES, strlen($document));

        // PHP's memory_limit is emalloc-tracked, which is the axis a caller's
        // 1 GiB ceiling governs — so the assertion measures that, not RSS.
        // Ask for room first: a low ambient limit would fatal the run rather
        // than fail this test, and an uncatchable fatal is a worse report.
        $limit = self::bytesOf(ini_get('memory_limit'));
        if ($limit > 0 && $limit < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }

        $renderer = Renderer::ansi();
        // Load the theme, the parser family and the extension set out of the
        // measurement: this pin is about what a document costs, not what
        // first contact with the library costs.
        $renderer->render("# warm\n\nprose\n");

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $rendered = $renderer->render($document);
        $peak = memory_get_peak_usage() - $base;

        $this->assertGreaterThan(self::INPUT_BYTES, strlen($rendered), 'the mixed document really was rendered');
        $this->assertLessThan(
            self::MAX_PEAK_FACTOR * self::INPUT_BYTES,
            $peak,
            sprintf(
                'peak %.1f MB for a 2 MB mixed document: %.0fx the input, against the 85x (177 MB) the audit recorded',
                $peak / 1048576,
                $peak / self::INPUT_BYTES,
            ),
        );
    }

    /** `ini_get('memory_limit')` as bytes: -1 (and junk) reads as unlimited. */
    private static function bytesOf(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return -1;
        }

        $unit = strtolower(substr($limit, -1));
        $bytes = (int) $limit;

        return match ($unit) {
            'g' => $bytes * 1024 * 1024 * 1024,
            'm' => $bytes * 1024 * 1024,
            'k' => $bytes * 1024,
            default => $bytes,
        };
    }
}
