<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Instruments;

use SugarCraft\Charts\Plot\Chart\Sparkline as ChartSparkline;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Charts\Plot\Foundation\Sizer;

/**
 * A panel-ready strip chart that delegates all glyph math to the canonical
 * sugar-charts sparkline.
 *
 * The dashboard ships no second sparkline algorithm: this class owns only
 * the instrument identity (a named panel slot) and forwards values, sizing
 * and rendering to {@see ChartSparkline}. Pushing keeps the rolling buffer
 * semantics of the wrapped chart; withValues() replaces the whole window
 * because a value object should not accumulate hidden history between
 * frames when the caller hands over a fresh series.
 */
final class Sparkline implements SizedItem
{
    private function __construct(
        private readonly string $title,
        private readonly int $width,
        private readonly ChartSparkline $chart,
    ) {}

    public static function new(string $title = '', int $width = 40): self
    {
        return new self(
            title: $title,
            width: $width,
            chart: ChartSparkline::new($width),
        );
    }

    public function title(): string
    {
        return $this->title;
    }

    public function withTitle(string $title): self
    {
        return new self($title, $this->width, $this->chart);
    }

    /**
     * Append one sample to the rolling window.
     */
    public function push(float $value): self
    {
        return new self($this->title, $this->width, $this->chart->push($value));
    }

    /**
     * Replace the whole window with the given series.
     *
     * @param list<float|int> $values
     */
    public function withValues(array $values): self
    {
        return new self($this->title, $this->width, ChartSparkline::new($this->width)->pushAll($values));
    }

    public function withWidth(int $width): self
    {
        return new self($this->title, $width, $this->chart->withWidth($width));
    }

    public function withFill(bool $fill = true): self
    {
        return new self($this->title, $this->width, $this->chart->withFill($fill));
    }

    public function withDataPoints(bool $show = true): self
    {
        return new self($this->title, $this->width, $this->chart->withDataPoints($show));
    }

    public function setSize(int $width, int $height): Sizer
    {
        return new self($this->title, $width, $this->chart->setSize($width, $height));
    }

    /**
     * @return array{0:int,1:int}
     */
    public function innerSize(): array
    {
        return $this->chart->innerSize();
    }

    public function render(): string
    {
        return $this->chart->render();
    }
}
