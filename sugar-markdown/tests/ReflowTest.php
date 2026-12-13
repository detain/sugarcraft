<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Markdown\Reflow;
use SugarCraft\Markdown\Renderer;

/**
 * Reflow: parse once, render at many widths.
 *
 * The contract this family pins is that a reflowed render is BYTE-IDENTICAL
 * to the full pipeline (`renderSection`) at the same width — the held tree is
 * genuinely the parsed form of the same input, and the walk is genuinely
 * width-parameterised at render time (no cached layout state bleeds between
 * widths, no re-parse happens: `document()` returns the same object).
 */
final class ReflowTest extends TestCase
{
    private const LONG_PARAGRAPH = 'Lorem ipsum dolor sit amet, consectetur adipiscing elit, '
        . 'sed do eiusmod tempor incididunt ut labore et dolore magna aliqua. '
        . 'Ut enim ad minim veniam, quis nostrud exercitation ullamco laboris '
        . 'nisi ut aliquip ex ea commodo consequat.';

    private static function plainLines(string $output): array
    {
        return \array_map(
            static fn(string $line): string => Ansi::strip($line),
            \explode("\n", $output),
        );
    }

    public function testTheHeldTreeIsParsedExactlyOnce(): void
    {
        $reflow = Reflow::parse("# Title\n\n" . self::LONG_PARAGRAPH . "\n");

        $this->assertSame(
            $reflow->document(),
            $reflow->document(),
            'document() must hand back the SAME tree every call — reflow never re-parses',
        );

        // Widening, shrinking, and returning must be byte-stable: no parse or
        // layout state accumulates across renders.
        $wide = $reflow->renderAt(100);
        $narrow = $reflow->renderAt(40);
        $this->assertSame($narrow, $reflow->renderAt(40));
        $this->assertSame($wide, $reflow->renderAt(100));
        $this->assertNotSame($narrow, $wide);
    }

    public function testReflowChangesWrapWidthWithoutTruncating(): void
    {
        $reflow = Reflow::parse(self::LONG_PARAGRAPH . "\n", new Renderer(emitHyperlinks: false));

        $narrow = self::plainLines($reflow->renderAt(40));
        foreach ($narrow as $line) {
            $this->assertLessThanOrEqual(40, \mb_strlen($line), 'no physical line may exceed the wrap width');
        }

        $wide = self::plainLines($reflow->renderAt(90));
        $this->assertLessThan(\count($narrow), \count($wide), 'a wider render needs fewer lines');

        // Nothing is dropped or clipped on the way: every word appears in both.
        foreach (\explode(' ', \str_replace([",", "."], '', self::LONG_PARAGRAPH)) as $word) {
            $this->assertStringContainsString($word, \implode(' ', $narrow));
            $this->assertStringContainsString($word, \implode(' ', $wide));
        }
    }

    public function testReflowOutputIsByteIdenticalToAFreshFullPipelineRender(): void
    {
        $markdown = "# Heading\n\n> quoted " . \str_repeat('filler ', 20) . "\n\n"
            . self::LONG_PARAGRAPH . "\n\n- one\n- two\n";
        $base = new Renderer(emitHyperlinks: false);
        $reflow = Reflow::parse($markdown, $base);

        foreach ([40, 60, 80] as $width) {
            $this->assertSame(
                $base->withWordWrap($width)->renderSection($markdown),
                $reflow->renderAt($width),
                "renderAt({$width}) must match a fresh parse+render at the same width byte for byte",
            );
        }

        // null = unwrapped, still pipeline-identical.
        $this->assertSame(
            $base->withWordWrap(null)->renderSection($markdown),
            $reflow->renderAt(null),
        );
    }

    public function testTheBaseRendererWidthIsHonouredByRender(): void
    {
        $base = (new Renderer(emitHyperlinks: false))->withWordWrap(50);
        $reflow = Reflow::parse(self::LONG_PARAGRAPH . "\n", $base);

        $this->assertSame($reflow->renderAt(50), $reflow->render());
        $this->assertSame($base, $reflow->renderer());
    }

    public function testZeroAndNegativeWidthsAreRefused(): void
    {
        $reflow = Reflow::parse("hi\n");

        try {
            $reflow->renderAt(0);
            $this->fail('zero columns must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('positive column count', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $reflow->renderAt(-5);
    }

    public function testHostileInputReflowsToTheSameBytesAsAFreshRender(): void
    {
        $markdown = "bad \xC3\x28 bytes and <script>alert(1)</script> inline\n\n"
            . \str_repeat('still long enough to need wrapping somewhere here ', 4) . "\n";
        $base = new Renderer(emitHyperlinks: false);
        $reflow = Reflow::parse($markdown, $base);

        $this->assertSame(
            $base->withWordWrap(40)->renderSection($markdown),
            $reflow->renderAt(40),
            'the scrub lives in the parse; reflow must not double-scrub or drop it',
        );
    }

    public function testLinkReferenceDefinitionsRideTheHeldTree(): void
    {
        $markdown = "[a]: https://example.invalid \"title\"\n\n"
            . \str_repeat('see [a] plus padding ', 8) . "\n";
        $base = new Renderer(emitHyperlinks: false);
        $reflow = Reflow::parse($markdown, $base);

        $this->assertSame(
            $base->withWordWrap(40)->renderSection($markdown),
            $reflow->renderAt(40),
            'the seeded reference map parsed with the tree must survive reflow',
        );
    }
}
