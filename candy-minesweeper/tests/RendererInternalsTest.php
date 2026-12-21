<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Scanner;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Renderer;

/**
 * Source-shape and state pins for the Renderer hot path + scanner cache
 * (candy-minesweeper-039 / -041). These guard invariants the goldens cannot
 * see: the per-cell rung must not re-probe the terminal background, and a
 * palette flip must not let the board-identity cache serve a stale scan.
 */
final class RendererInternalsTest extends TestCase
{
    /**
     * 039: COLORFGBG is a per-frame answer — it cannot move between two cells
     * of one render — so the getenv + preg pair must live once in interior(),
     * not inside the per-cell rung. Pinned as a source shape (the sibling
     * CatchHygieneTest idiom): a future re-inline into cellStyleData would
     * quietly restore 2,500 probes per 50×50 repaint while every golden still
     * passed, because the bytes are identical either way.
     */
    public function testPerCellRungDoesNotProbeTheBackground(): void
    {
        $src = (string) file_get_contents(\dirname(__DIR__) . '/src/Renderer.php');

        $cell = self::methodBody($src, 'cellStyleData');
        self::assertStringNotContainsString(
            'lightBackground(',
            $cell,
            'candy-minesweeper-039: the per-cell rung must not re-probe the background',
        );
        self::assertStringNotContainsString(
            'getenv(',
            $cell,
            'candy-minesweeper-039: no getenv survives inside the per-cell path',
        );

        self::assertSame(
            1,
            substr_count(self::methodBody($src, 'interior'), 'lightBackground('),
            'candy-minesweeper-039: interior() resolves the background exactly once per frame',
        );
    }

    /**
     * 041: the palette is a scanner INPUT — msw-16 swaps the post-mortem
     * wrong-flag dingbat '✗' for an ASCII 'x' on the downgrade — so the
     * board-identity cache key alone cannot tell a flip apart from an
     * unchanged board. A flip must clear the cache so the next scan re-derives
     * against the new answer.
     *
     * Pinned through the private $scannerCache directly: the behavioral
     * re-derive path (renderWithScanner) is currently blocked by an unrelated
     * pre-existing red (sugar-cellbuffer-STEP-104 made the rune/width contract
     * total, so Cell::new rejects the zone sentinel the marked copy carries).
     * Asserting the cache is dropped on a flip is exactly the invalidation the
     * fix introduces, independent of that sibling regression.
     */
    public function testPaletteFlipInvalidatesTheScannerCache(): void
    {
        $board = Game::withDifficulty(Difficulty::Easy, static fn (int $max): int => 0)->board;
        $cache = new \ReflectionProperty(Renderer::class, 'scannerCache');

        // Seed a cached scan for this board, the way scanner() would.
        $cache->setValue(null, [$board, Scanner::new()->scan('')]);
        self::assertIsArray($cache->getValue(), 'sanity: a scan is cached for the board');

        Renderer::setBoardColourOverride(false);
        self::assertNull(
            $cache->getValue(),
            'candy-minesweeper-041: a palette flip must drop the cached scan, not serve stale marks',
        );

        // A flip back is the same input change and must clear too (the arm is
        // unconditional — cheapest correct). Restore the capable answer the
        // suite bootstrap pins so no later test inherits the downgrade.
        $cache->setValue(null, [$board, Scanner::new()->scan('')]);
        Renderer::setBoardColourOverride(true);
        self::assertNull($cache->getValue(), 'the clear is unconditional on either flip direction');
    }

    /**
     * Slice a method's text: from its signature to the next `function `
     * declaration. Both methods under test carry no inner closures, so the
     * next keyword is genuinely the following member.
     */
    private static function methodBody(string $src, string $name): string
    {
        $start = strpos($src, 'function ' . $name . '(');
        self::assertNotFalse($start, "sanity: {$name}() is present in Renderer.php");
        $rest = substr((string) $src, (int) $start);
        $next = strpos($rest, 'function ', 1);

        return $next === false ? $rest : substr($rest, 0, $next);
    }
}
