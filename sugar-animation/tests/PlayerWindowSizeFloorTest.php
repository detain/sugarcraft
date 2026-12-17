<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;

/**
 * Pins for the negative-size defence line: a WindowSizeMsg with 0 rows must
 * floor the renderer's row budget at 0 rather than hand withConstraints -1,
 * and withConstraints itself must reject negatives loudly (the @param
 * int<0, max> contract is not enforced by PHP) while still accepting 0x0.
 */
final class PlayerWindowSizeFloorTest extends TestCase
{
    private function player(): Player
    {
        return Player::new([Frame::new([[0, 0, 0]], 10), Frame::new([[1, 1, 1]], 10)]);
    }

    public function testZeroRowWindowSizeMsgFloorsTheRendererRowAtZero(): void
    {
        [$resized] = $this->player()->update(new WindowSizeMsg(cols: 10, rows: 0));
        $renderer = $resized->renderer;
        $this->assertNotNull($renderer);
        $rows = (new \ReflectionProperty(Renderer::class, 'adaptiveRows'))->getValue($renderer);
        $cols = (new \ReflectionProperty(Renderer::class, 'adaptiveCols'))->getValue($renderer);
        $this->assertSame(0, $rows);
        $this->assertSame(10, $cols);
    }

    public function testWithConstraintsRejectsNegativesAndAcceptsTheZeroBoundary(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Renderer::withConstraints(-1, 5);
    }

    public function testZeroByZeroConstraintsRemainLegal(): void
    {
        $this->assertInstanceOf(Renderer::class, Renderer::withConstraints(0, 0));
    }

    /**
     * sugar-animation-051: a picture that fills no rows must not mint a
     * separator line. At rows:1 the picture budget is 0 (the status keeps the
     * single row), and view() collapses to the status line alone — exactly
     * one newline, no leading blank.
     */
    public function testOneRowWindowKeepsStatusWithoutALeadingBlankLine(): void
    {
        [$player, ] = $this->player()->update(new WindowSizeMsg(cols: 20, rows: 1));
        $view = $player->view();
        $this->assertNotSame('', $view, 'the status line still paints');
        $this->assertLessThanOrEqual(1, substr_count($view, "\n"), 'a zero-row picture mints no separator');
        $this->assertStringStartsNotWith("\n", $view, 'no leading blank line above the status');
    }

    /**
     * sugar-animation-051, rows:0 leg — the tear-down floor: the same
     * empty-picture path through the 0-row clamp must not grow a blank row.
     */
    public function testZeroRowWindowKeepsStatusWithoutALeadingBlankLine(): void
    {
        [$player, ] = $this->player()->update(new WindowSizeMsg(cols: 20, rows: 0));
        $view = $player->view();
        $this->assertLessThanOrEqual(1, substr_count($view, "\n"), 'a zero-row picture mints no separator');
        $this->assertStringStartsNotWith("\n", $view, 'no leading blank line above the status');
    }

    /**
     * Positive control for the same guard: with a real picture row (rows:2 →
     * one-row budget) the separator stays — picture line, status line, the
     * two newlines the status-line layout tests already count on. Built on a
     * well-formed RGB frame because this is the fixture's first test that
     * actually renders pixels; the 0/1-row pins never reach cell().
     */
    public function testTwoRowWindowStillGluesPictureAboveStatus(): void
    {
        $frames = [
            Frame::new([[[10, 20, 30]]], 10),
            Frame::new([[[40, 50, 60]]], 10),
        ];
        [$player, ] = (Player::new($frames))->update(new WindowSizeMsg(cols: 20, rows: 2));
        $view = $player->view();
        $this->assertSame(2, substr_count($view, "\n"), 'a non-empty picture keeps the separator glue');
    }
}
