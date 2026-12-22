<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\View;

/** The cells that move by themselves, and what a moved clock asks of the frame that holds them. */
final class AnimatedCellsTest extends TestCase
{
    private float $now = 100.0;

    private AgentLiveRegistry $clock;

    protected function setUp(): void
    {
        $this->clock = AgentLiveRegistry::new(fn (): float => $this->now);
    }

    protected function tearDown(): void
    {
        AnimatedCells::reset();
    }

    public function testOutsideAPaintEverythingIsPlainText(): void
    {
        self::assertNull(AnimatedCells::spinner());
        self::assertSame('⠋', AgentLiveRegistry::spinnerGlyph(0));
        self::assertSame('12s', AnimatedCells::since(88.0, 100.0, self::seconds(...)));
        self::assertSame('7s', AnimatedCells::age(7, self::seconds(...)));
        self::assertSame(AnimatedCells::STILL, AnimatedCells::pending(), 'nothing painted, nothing owed');
    }

    public function testAPaintedFrameIsResolvedAgainAtALaterMoment(): void
    {
        $view = $this->painted(fn (): string => AgentLiveRegistry::spinnerGlyph($this->clock->spinnerFrame()) . ' a '
            . AnimatedCells::since(88.0, $this->clock->animatedNow(), self::seconds(...)) . ' b '
            . AnimatedCells::age(20, self::seconds(...)));
        self::assertSame(Width::of('⠋ a 12s b 20s'), Width::of($view->body), 'a placeholder is as wide as what it stands for');
        self::assertSame('⠋ a 12s b 20s', AnimatedCells::resolve($view)->body);
        self::assertSame(AnimatedCells::STILL, AnimatedCells::pending());

        $this->at(100.1);
        self::assertSame(AnimatedCells::CELLS, AnimatedCells::pending(), 'the glyph turned');
        self::assertSame('⠙ a 12s b 20s', AnimatedCells::resolve($view)->body);
        self::assertSame(AnimatedCells::STILL, AnimatedCells::pending(), 'and is on screen now');

        $this->at(101.0);
        self::assertSame('⠹ a 13s b 21s', AnimatedCells::resolve($view)->body);
    }

    public function testAFigureThatNeedsAnotherCellAsksForTheLayout(): void
    {
        AnimatedCells::resolve($this->painted(static fn (): string => AnimatedCells::age(9, self::seconds(...))));

        $this->at(101.0);
        self::assertSame(AnimatedCells::LAYOUT, AnimatedCells::pending());
    }

    public function testWhatDidNotReachTheScreenAsksForNothing(): void
    {
        $this->painted(static function (): string {
            AgentLiveRegistry::spinnerGlyph(0);

            return AnimatedCells::age(9, self::seconds(...));
        });
        AnimatedCells::resolve(new View('a row that covered both'));

        $this->at(101.0);
        self::assertSame(AnimatedCells::STILL, AnimatedCells::pending());
        self::assertFalse(AnimatedCells::countsWork($this->clock));
    }

    public function testOnlyAFigureOfRunningWorkKeepsTheClockGoing(): void
    {
        AnimatedCells::resolve($this->painted(static fn (): string => AnimatedCells::age(9, self::seconds(...), work: false)));
        self::assertFalse(AnimatedCells::countsWork($this->clock));

        AnimatedCells::resolve($this->painted(static fn (): string => AnimatedCells::age(9, self::seconds(...))));
        self::assertTrue(AnimatedCells::countsWork($this->clock));
        self::assertFalse(AnimatedCells::countsWork(AgentLiveRegistry::new()), 'another session\'s clock has its own screen');
    }

    /** A frame laid out twice, as the transcript-window check does, comes out the same both times. */
    public function testTheSameFigureDrawnTwiceKeepsItsCells(): void
    {
        $this->painted(static function (): string {
            $once = AnimatedCells::age(9, self::seconds(...));
            self::assertSame($once, AnimatedCells::age(9, self::seconds(...)));
            self::assertNotSame($once, AnimatedCells::age(8, self::seconds(...)));

            return $once;
        });
    }

    public function testTextTakenOutOfAFrameCarriesNoPlaceholder(): void
    {
        $view = $this->painted(static fn (): string => 'ran ' . AnimatedCells::age(9, self::seconds(...)));
        self::assertSame('ran 9s', AnimatedCells::plain($view->body));
    }

    /** Only what this paint wrote is replaced: the same character in text, and an earlier paint's cells, are not. */
    public function testOnlyThisPaintsOwnCellsAreReplaced(): void
    {
        $text = "\u{100000}\u{100001} \u{10FFFD}\u{0301} \u{100500}";
        $earlier = $this->painted(static fn (): string => AnimatedCells::age(9, self::seconds(...)))->body;
        $view = $this->painted(static fn (): string => $text . AnimatedCells::age(9, self::seconds(...)) . $text);

        self::assertSame("{$text}9s{$text}", AnimatedCells::resolve($view)->body);
        self::assertSame($earlier, AnimatedCells::plain($earlier), 'nor a cell some text kept from an older frame');
    }

    /** @param \Closure(): string $body */
    private function painted(\Closure $body): View
    {
        AnimatedCells::beginPaint($this->clock);
        try {
            return new View($body());
        } finally {
            AnimatedCells::endPaint();
        }
    }

    private function at(float $now): void
    {
        $this->now = $now;
        $this->clock->advance();
    }

    private static function seconds(float $seconds): string
    {
        return (int) $seconds . 's';
    }
}
