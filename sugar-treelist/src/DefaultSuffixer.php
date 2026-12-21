<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

use SugarCraft\Core\Util\Width;
use SugarCraft\TreeList\Support\AssertGlyph;

/**
 * Default suffixer — shows a < marker on the first line of the cursor item.
 *
 * Mirrors treilik/bubblelister.NewSuffixer() — the Go constructor whose
 * product the field set parallels (see the new() note). Behaviour-level
 * cite; the single-marker shape is the port's (sugar-treelist-046).
 *
 * The Model right-pads the content cell ONLY for lines where suffix()
 * returns a non-empty marker; every other line is emitted at its natural
 * width (there is no whole-viewport right-padding contract). The marker
 * glyph is validated at init: control bytes are refused, not smuggled.
 *
 * Like DefaultPrefixer, the instance is shared across attached model forks:
 * a public $currentMarker write mutates all of them at once (cross-clone
 * coupling). withCurrentMarker() returns a configured clone instead and
 * validates the glyph at the door, not just at init.
 *
 * Dated S-X06 exemption (sugar-treelist-007, 2026-12-20): the public
 * $currentMarker stays writable for upstream Go exported-struct parity —
 * the Go NewSuffixer() product exposes it as an exported struct field and
 * the port keeps that door discoverable. It now carries an `@deprecated`
 * pointer at its with*() twin (the IDE/PHPStan squiggle is the only
 * enforcement), the wither routes through one private mutate(), and at
 * 2.0.0 the field converts to readonly — that conversion is a
 * FUTURE-RELEASE leg of this same dated note, not a change today.
 */
final class DefaultSuffixer implements Suffixer
{
    /**
     * The cursor-row marker glyph.
     *
     * @deprecated Write through {@see self::withCurrentMarker()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $currentMarker = '<';

    private int $itemIndex   = 0;
    private int $cursorIndex = 0;
    private int $markerWidth = 1;
    private int $suffixWidth = 1;

    /**
     * @var string|null the marker value accepted by the last validation pass —
     *      the sugar-treelist-030 fast path, mirroring DefaultPrefixer's
     *      validated-glyphs tuple: re-validating a constant marker item after
     *      item is one regex scan × every row for bytes this instance already
     *      refused once. ANY field write (the parity field door or a with*()
     *      clone carrying a different marker) changes the value and re-pays
     *      the full gate, so an unvalidated glyph can never reach a frame.
     */
    private ?string $validatedMarker = null;

    /**
     * House factory (sugar-treelist-027): stock marker, mirroring the Go
     * NewSuffixer() constructor the field set parallels.
     */
    public static function new(): self
    {
        return new self();
    }

    public function initSuffixer(
        \Stringable $value,
        int $currentIndex,
        int $cursorIndex,
        int $lineOffset,
        int $width,
        int $height,
    ): int {
        // Fail fast BEFORE emitting anything — but only when the marker
        // differs from the value this instance last accepted
        // (sugar-treelist-030, mirroring the prefixer's tuple memo): a
        // public-field write of a bad marker between frames re-pays the
        // gate at the very next init and throws there, so no unvalidated
        // glyph ever reaches a row.
        if ($this->currentMarker !== $this->validatedMarker) {
            AssertGlyph::field(self::class, 'currentMarker', $this->currentMarker);
            $this->validatedMarker = $this->currentMarker;
        }

        $this->itemIndex   = $currentIndex;
        $this->cursorIndex = $cursorIndex;
        $this->markerWidth = Width::string($this->currentMarker);
        $this->suffixWidth = $this->markerWidth;

        return $this->suffixWidth;
    }

    public function suffix(int $currentLine, int $totalLines): string
    {
        if ($this->itemIndex === $this->cursorIndex && $currentLine === 0) {
            return $this->currentMarker;
        }
        // No suffix for this line — and the Model therefore does NOT right-pad
        // it. Rows without a non-empty suffix end at their content width.
        return '';
    }

    /**
     * Fluent knob setter (house with* vocabulary): returns a clone carrying
     * the marker; the glyph is refused at the door if it smuggles control
     * bytes. The public $currentMarker stays writable for upstream parity.
     */
    public function withCurrentMarker(string $marker): self
    {
        AssertGlyph::field(self::class, 'currentMarker', $marker);
        return $this->mutate(['currentMarker' => $marker]);
    }

    /**
     * Clone-and-carry door for the with*() family (sugar-treelist-008): one
     * place produces the configured clone, so a future setter cannot
     * silently mutate $this. The validated-marker memo rides the clone
     * unchanged — initSuffixer() re-pays the gate on a changed value.
     *
     * @param array<string, mixed> $changes field name => new value
     */
    private function mutate(array $changes): self
    {
        $clone = clone $this;
        foreach ($changes as $name => $value) {
            $clone->$name = $value;
        }
        return $clone;
    }
}
