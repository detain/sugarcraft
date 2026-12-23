<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A multi-step wizard component.
 *
 * Features:
 * - Multiple steps with titles
 * - Progress indicator
 * - Current step highlighting
 * - Optional step descriptions
 * - Customizable connector styles
 * - Step states (completed, current, upcoming)
 *
 * Mirrors wizard/stepper UI patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class Wizard implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /** @var list<WizardStep> */
    private array $steps;

    /**
     * @param list<WizardStep> $steps Validated at this boundary: a mixed
     *     array used to sail through and fatal at first render when the
     *     label loop touched `$step->title` on a plain string. `$currentStep`
     *     is range-checked here too: `withCurrentStep()` clamps, but the raw
     *     constructor used to accept an out-of-range index and paint every
     *     step as completed with no current step, so the current-step
     *     correspondence silently lied.
     */
    public function __construct(
        array $steps = [],
        private readonly int $currentStep = 0,
        private readonly ?Color $completedColor = null,
        private readonly ?Color $currentColor = null,
        private readonly ?Color $upcomingColor = null,
        private readonly string $completedChar = '✓',
        private readonly string $currentChar = '●',
        private readonly string $upcomingChar = '○',
        private readonly string $connectorChar = '─',
    ) {
        foreach ($steps as $index => $step) {
            if (!$step instanceof WizardStep) {
                throw new \InvalidArgumentException(sprintf(
                    'wizard step %d must be a %s, got %s',
                    $index,
                    WizardStep::class,
                    get_debug_type($step),
                ));
            }
        }

        $this->steps = array_values($steps);

        $stepCount = count($this->steps);
        $inRange = $stepCount === 0
            ? $currentStep === 0
            : $currentStep >= 0 && $currentStep < $stepCount;
        if (!$inRange) {
            throw new \InvalidArgumentException(sprintf(
                'wizard currentStep %d is out of range for %d step(s)',
                $currentStep,
                $stepCount,
            ));
        }
    }

    /**
     * Create a new wizard with the given step titles.
     *
     * @param string[] $stepTitles
     */
    public static function fromSteps(array $stepTitles): self
    {
        $steps = array_map(
            fn(string $title) => WizardStep::new($title),
            $stepTitles
        );

        return new self(
            steps: $steps,
            currentStep: 0,
            completedColor: Color::hex('#22C55E'),
            currentColor: Color::hex('#3B82F6'),
            upcomingColor: Color::hex('#9CA3AF'),
            completedChar: '✓',
            currentChar: '●',
            upcomingChar: '○',
            connectorChar: '─',
        );
    }

    /**
     * Set the allocated dimensions for this wizard.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the wizard as a string.
     */
    public function render(): string
    {
        $maxWidth = $this->width ?? 80;

        if ($this->steps === []) {
            // An empty wizard used to paint '' — indistinguishable from a
            // component that failed to render at all. Emit a visible empty
            // state so the host frame shows there are no steps.
            return Width::padCenter('  No steps defined  ', $maxWidth);
        }

        $lines = [];

        // Render the progress indicator line
        $progressLine = $this->renderProgressLine($maxWidth);
        $lines[] = $progressLine;

        // Render the step labels line
        $labelsLine = $this->renderLabelsLine($maxWidth);
        $lines[] = $labelsLine;

        // Render step descriptions if any
        foreach ($this->steps as $index => $step) {
            if ($step->description !== null && $step->description !== '') {
                $descLine = $this->renderDescriptionLine($step->description, $index, $maxWidth);
                $lines[] = $descLine;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Render the progress indicator line with step indicators and connectors.
     */
    private function renderProgressLine(int $maxWidth): string
    {
        $stepCount = count($this->steps);

        // Calculate segment width: each step indicator + connector
        // We allocate: char + space for indicator, then connector fills rest
        $result = '';

        for ($i = 0; $i < $stepCount; $i++) {
            $step = $this->steps[$i];
            $isCompleted = $i < $this->currentStep;
            $isCurrent = $i === $this->currentStep;
            $isUpcoming = $i > $this->currentStep;

            // Select colors and characters based on state
            if ($isCompleted) {
                $color = $this->completedColor;
                $char = $this->completedChar;
            } elseif ($isCurrent) {
                $color = $this->currentColor;
                $char = $this->currentChar;
            } else {
                $color = $this->upcomingColor;
                $char = $this->upcomingChar;
            }

            // Apply color
            if ($color !== null) {
                $result .= $color->toFg(ColorMode::profile());
            }

            // Add step indicator
            $result .= $char;

            // Reset color
            if ($color !== null) {
                $result .= Ansi::reset();
            }

            // Add connector to next step (except for last step)
            if ($i < $stepCount - 1) {
                // Calculate connector length based on remaining width
                $connectorLen = $this->calculateConnectorLength($maxWidth, $stepCount);
                if ($connectorLen > 0) {
                    if ($isCompleted || $isCurrent) {
                        $connectorColor = $isCompleted ? $this->completedColor : $this->currentColor;
                    } else {
                        $connectorColor = $this->upcomingColor;
                    }

                    if ($connectorColor !== null) {
                        $result .= $connectorColor->toFg(ColorMode::profile());
                    }
                    $result .= str_repeat($this->connectorChar, $connectorLen);
                    if ($connectorColor !== null) {
                        $result .= Ansi::reset();
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Calculate the connector length shared by every gap.
     *
     * Each step owns one of `$stepCount` equal slots of the allocation
     * (`intdiv($maxWidth, $stepCount)` cells); the connector fills whatever
     * is left of a slot after the one-cell indicator, floored at 0 so the
     * progress row can never exceed the allocation. The labels and
     * description rows place their content on the same slot pitch
     * (`1 + connector`), so the three lines stay aligned under one another.
     */
    private function calculateConnectorLength(int $maxWidth, int $stepCount): int
    {
        if ($stepCount <= 0) {
            return 0;
        }

        return max(0, intdiv($maxWidth, $stepCount) - 1);
    }

    /**
     * Render the labels line with step numbers/titles.
     *
     * Each label is placed on its step's dot column (`index × pitch`) and
     * clipped by display CELLS to the space before the next dot (or the
     * right margin for the last step), so the labels row tracks the progress
     * row instead of overrunning the allocation. The old formula padded by
     * the byte length of the step *number* and truncated every title to a
     * hardcoded 10 cells, which mis-aligned the labels and pushed the row
     * past `$maxWidth` (~94 cells at 3×80).
     */
    private function renderLabelsLine(int $maxWidth): string
    {
        $stepCount = count($this->steps);
        $pitch = 1 + $this->calculateConnectorLength($maxWidth, $stepCount);
        $result = '';

        for ($i = 0; $i < $stepCount; $i++) {
            $step = $this->steps[$i];
            $isCurrent = $i === $this->currentStep;
            $isUpcoming = $i > $this->currentStep;
            $isLast = $i === $stepCount - 1;

            // Build label (title, or the step number when there is none),
            // clipped to the slot before the next dot.
            $labelText = $step->title !== '' ? $step->title : (string) ($i + 1);
            $slotWidth = $isLast
                ? max(1, $maxWidth - $i * $pitch)
                : $pitch;
            $label = Width::truncateMiddle($labelText, $slotWidth, Width::ELLIPSIS);

            // Apply color
            $colored = false;
            if ($isCurrent && $this->currentColor !== null) {
                $result .= $this->currentColor->toFg(ColorMode::profile());
                $colored = true;
            } elseif ($isUpcoming && $this->upcomingColor !== null) {
                $result .= $this->upcomingColor->toFg(ColorMode::profile());
                $colored = true;
            }

            $result .= $label;

            if ($colored) {
                $result .= Ansi::reset();
            }

            // Pad to the next dot column so labels stay aligned under the
            // progress indicators.
            if (!$isLast) {
                $result .= str_repeat(' ', max(0, $pitch - Width::string($label)));
            }
        }

        return $result;
    }

    /**
     * Render a description line for a step, aligned under its dot.
     *
     * The offset is the step's dot column (`stepIndex × pitch`); the text is
     * clipped by display CELLS to the space from that column to the right
     * margin. The old code measured cells but cut with `mb_substr`
     * codepoints and subtracted 3 unconditionally, so a wide-glyph
     * description could overrun and a slot narrower than the marker trimmed
     * the WRONG end (a negative `mb_substr` length drops from the tail).
     */
    private function renderDescriptionLine(string $description, int $stepIndex, int $maxWidth): string
    {
        $stepCount = count($this->steps);
        $pitch = 1 + $this->calculateConnectorLength($maxWidth, $stepCount);
        $offset = $stepIndex * $pitch;
        $available = max(0, $maxWidth - $offset);

        // Cell-aware clip; truncateEllipsis guards a non-positive budget, so
        // a slot narrower than the marker yields a head clip, never a
        // negative-length tail trim.
        $clipped = Width::truncateEllipsis($description, $available, Width::ELLIPSIS);

        $result = str_repeat(' ', $offset) . $clipped;

        $isCurrent = $stepIndex === $this->currentStep;
        $isUpcoming = $stepIndex > $this->currentStep;
        $color = $isCurrent ? $this->currentColor : ($isUpcoming ? $this->upcomingColor : null);
        if ($color !== null) {
            $result = $color->toFg(ColorMode::profile()) . $result . Ansi::reset();
        }

        return $result;
    }

    /**
     * Calculate the natural dimensions of this wizard.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $maxWidth = $this->width ?? 80;

        if ($this->steps === []) {
            // Match render()'s visible empty state: one row at the allocation.
            return [$maxWidth, 1];
        }

        // Height = progress line + labels + any descriptions
        $height = 2; // Always have progress and labels
        foreach ($this->steps as $step) {
            if ($step->description !== null && $step->description !== '') {
                $height++;
            }
        }

        return [$maxWidth, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the wizard steps.
     *
     * @param WizardStep[] $steps
     */
    public function withSteps(array $steps): self
    {
        $next = new self(
            steps: $steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Add a step to the wizard.
     */
    public function addStep(WizardStep $step): self
    {
        $next = new self(
            steps: [...$this->steps, $step],
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the current step index.
     */
    public function withCurrentStep(int $step): self
    {
        $validStep = max(0, min($step, count($this->steps) - 1));
        $next = new self(
            steps: $this->steps,
            currentStep: $validStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the completed color.
     */
    public function withCompletedColor(?Color $color): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $color,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the current step color.
     */
    public function withCurrentColor(?Color $color): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $color,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the upcoming step color.
     */
    public function withUpcomingColor(?Color $color): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $color,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the completed character.
     */
    public function withCompletedChar(string $char): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $char,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the current character.
     */
    public function withCurrentChar(string $char): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $char,
            upcomingChar: $this->upcomingChar,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the upcoming character.
     */
    public function withUpcomingChar(string $char): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $char,
            connectorChar: $this->connectorChar,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the connector character.
     */
    public function withConnectorChar(string $char): self
    {
        $next = new self(
            steps: $this->steps,
            currentStep: $this->currentStep,
            completedColor: $this->completedColor,
            currentColor: $this->currentColor,
            upcomingColor: $this->upcomingColor,
            completedChar: $this->completedChar,
            currentChar: $this->currentChar,
            upcomingChar: $this->upcomingChar,
            connectorChar: $char,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
