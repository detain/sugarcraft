<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

use SugarCraft\Core\Util\Width;
use SugarCraft\TreeList\Support\AssertGlyph;

/**
 * Default box-drawing prefixer with line numbers and tree-style borders.
 *
 * Mirrors treilik/bubblelister.NewPrefixer() — the Go constructor whose
 * product the field set parallels (see the new() note). Behaviour-level
 * cite; the glyph set itself is the port's (sugar-treelist-046).
 *
 * Renders items with:
 * - ╭ / ├ / ╰ box-drawing separators chosen by the item's POSITION in the
 *   rendered list (first / middle / last), with │ on wrap continuations
 * - optional line numbers: 1-based ordinals by default (the legacy 0-based
 *   index keeps a numberZeroBased opt-out), or the unsigned distance from
 *   the cursor when numberRelative is on
 * - > current-item marker
 * - wrap continuation prefix
 *
 * All separator/marker glyph fields are validated at init: control bytes
 * (C0, DEL, C1, or malformed UTF-8) are refused loudly so the gutter can
 * never smuggle terminal escapes onto the screen. An empty string is a
 * legal value (it drops the decoration).
 *
 * The instance is shared across every item of a render pass (and across
 * clones of the model that set it): the position state below is re-sealed
 * by initPrefixer() for each item, so two models rendering alternately to
 * the same terminal never interleave stale positions. That sharing is also
 * the hazard the public fields carry: writing a field mutates EVERY model
 * fork attached to this instance at once (cross-clone coupling, documented
 * in the README knob table). The with*() setters are the safe door — they
 * return a configured clone for you to attach.
 *
 * Dated S-X06 exemption (sugar-treelist-007, 2026-12-20): the ten public
 * fields below stay writable for upstream Go exported-struct parity — the
 * Go NewPrefixer() product exposes them as exported struct fields and the
 * port keeps that door discoverable. Each field now carries an
 * `@deprecated` pointer at its with*() twin (the IDE/PHPStan squiggle is
 * the only enforcement), the with*() family routes through one private
 * mutate(), and at 2.0.0 the fields convert to readonly — that conversion
 * is a FUTURE-RELEASE leg of this same dated note, not a change today.
 */
final class DefaultPrefixer implements Prefixer
{
    /**
     * Show line numbers.
     *
     * @deprecated Write through {@see self::withNumber()} instead — a field
     *             write mutates the shared instance for EVERY attached model
     *             fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public bool $number = true;

    /**
     * Show each item's unsigned distance from the cursor.
     *
     * @deprecated Write through {@see self::withNumberRelative()} instead —
     *             a field write mutates the shared instance for EVERY
     *             attached model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public bool $numberRelative = false;

    /**
     * Legacy 0-based absolute index (default prints 1-based ordinals).
     *
     * @deprecated Write through {@see self::withNumberZeroBased()} instead —
     *             a field write mutates the shared instance for EVERY
     *             attached model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public bool $numberZeroBased = false;

    /**
     * Wrap with │ continuation.
     *
     * @deprecated Write through {@see self::withPrefixWrap()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public bool $prefixWrap = true;

    /**
     * Top-left corner (first item).
     *
     * @deprecated Write through {@see self::withFirstSep()} instead — a field
     *             write mutates the shared instance for EVERY attached model
     *             fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $firstSep = '╭';

    /**
     * Mid join (items between the ends).
     *
     * @deprecated Write through {@see self::withSeparator()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $separator = '├';

    /**
     * Bottom-left corner (last item).
     *
     * @deprecated Write through {@see self::withLastSep()} instead — a field
     *             write mutates the shared instance for EVERY attached model
     *             fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $lastSep = '╰';

    /**
     * Wrap continuation glyph.
     *
     * @deprecated Write through {@see self::withSeparatorWrap()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $separatorWrap = '│';

    /**
     * Marks the current item.
     *
     * @deprecated Write through {@see self::withCurrentMarker()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $currentMarker = '>';

    /**
     * Non-current items.
     *
     * @deprecated Write through {@see self::withEmptyMarker()} instead — a
     *             field write mutates the shared instance for EVERY attached
     *             model fork at once. Writable only for upstream Go
     *             exported-struct parity; readonly at 2.0.0
     *             (sugar-treelist-007).
     */
    public string $emptyMarker = ' ';

    private int $currentIndex  = 0;  // index of the item being rendered
    private int $cursorIndex   = 0;  // index of the real cursor position
    private int $totalItems    = 1;  // items in the rendered list (set by initPrefixer)
    private int $numWidth      = 1;       // width of number field
    private int $markWidth     = 1;       // width of current marker
    private int $sepWidth      = 1;       // width of separator
    private int $prefixWidth   = 0;       // total prefix width (set by initPrefixer)

    /**
     * @var list<string>|null the six glyph field values accepted by the last
     *      validation pass — the sugar-treelist-058 fast path: re-validating
     *      a constant tuple item after item is 6 regex scans × every row for
     *      bytes the renderer already refused once. ANY field write (with*()
     *      clone or the parity field door) changes the tuple and re-pays the
     *      full gate, so an unvalidated glyph can never reach a frame.
     */
    private ?array $validatedGlyphs = null;

    /**
     * House factory (sugar-treelist-027): stock knobs, mirroring the Go
     * NewPrefixer() constructor the field set parallels.
     */
    public static function new(): self
    {
        return new self();
    }

    public function initPrefixer(
        \Stringable $value,
        int $currentIndex,
        int $cursorIndex,
        int $lineOffset,
        int $width,
        int $height,
        int $totalItems,
    ): int {
        // Fail fast BEFORE emitting anything: a glyph field carrying control
        // bytes would reach the terminal verbatim (the old path never checked).
        // Validation lives in the shared Support\AssertGlyph owner so the
        // Default prefixer/suffixer can never drift apart. The tuple memo
        // (sugar-treelist-058) keeps that from becoming 6 regex scans per
        // item per frame for values this instance already accepted.
        $glyphs = [
            $this->firstSep,
            $this->separator,
            $this->lastSep,
            $this->separatorWrap,
            $this->currentMarker,
            $this->emptyMarker,
        ];
        if ($glyphs !== $this->validatedGlyphs) {
            AssertGlyph::field(self::class, 'firstSep', $this->firstSep);
            AssertGlyph::field(self::class, 'separator', $this->separator);
            AssertGlyph::field(self::class, 'lastSep', $this->lastSep);
            AssertGlyph::field(self::class, 'separatorWrap', $this->separatorWrap);
            AssertGlyph::field(self::class, 'currentMarker', $this->currentMarker);
            AssertGlyph::field(self::class, 'emptyMarker', $this->emptyMarker);
            $this->validatedGlyphs = $glyphs;
        }

        $this->currentIndex = $currentIndex;
        $this->cursorIndex  = $cursorIndex;
        $this->totalItems   = \max(1, $totalItems);

        // Compute number field width from the LARGEST number a pass can render.
        // Sizing on $currentIndex alone made item 9 reserve 6 prefix columns and
        // item 10 reserve 7 — ragged borders for every ≥10-item list. Absolute
        // mode renders indices up to totalItems-1 and relative mode renders
        // distances bounded by the same value, so one width serves both.
        if ($this->number) {
            // Size the column on the widest value this mode can actually
            // print. Absolute default mode prints ordinals 1..totalItems
            // (a ten-item list therefore reserves TWO cells — the 1-based
            // flip is a disclosed byte move); the legacy zero-based opt-out
            // and relative distances are both bounded by totalItems - 1.
            $maxPrinted = $this->numberRelative || $this->numberZeroBased
                ? \max(0, $totalItems - 1)
                : $totalItems;
            $this->numWidth = \max(1, \strlen((string) $maxPrinted));
        }

        // Separator widths. The reservation must cover the WIDEST glyph each
        // emitted column can actually carry: the line-0 join varies with item
        // position (firstSep/separator/lastSep), wrap continuations add
        // separatorWrap, and the marker column alternates currentMarker with
        // emptyMarker. Counting only separator + currentMarker — the old math —
        // let a multi-cell custom variant (e.g. firstSep='╭─') overflow the
        // viewport silently, because the Model honours the declared width
        // verbatim. Stock defaults are all single-cell: bytes unchanged.
        $this->sepWidth  = \max(
            Width::string($this->firstSep),
            Width::string($this->separator),
            Width::string($this->lastSep),
            Width::string($this->separatorWrap),
        );
        $this->markWidth = \max(
            Width::string($this->currentMarker),
            Width::string($this->emptyMarker),
        );

        // The prefix = [sep] [number] [mark] + 2 spaces
        $this->prefixWidth  = $this->sepWidth
                            + ($this->number ? $this->numWidth + 1 : 0)  // +1 for space after number
                            + $this->markWidth
                            + 2;

        return $this->prefixWidth;
    }

    public function prefix(int $currentLine, int $totalLines): string
    {
        $isFirst    = ($currentLine === 0);
        $isCurrent  = ($this->currentIndex === $this->cursorIndex); // true when rendering the cursor item

        // Separator — the join glyph reflects the item's position in the
        // rendered list. The old shape keyed ╭ on the LINE index, so every
        // single-line item got the top corner and ├/╰ were unreachable: the
        // advertised tree gutter never appeared. A one-item list is both ends
        // at once and renders as the top corner.
        if ($isFirst) {
            $sep = match (true) {
                $this->currentIndex <= 0 => $this->firstSep,
                $this->currentIndex >= $this->totalItems - 1 => $this->lastSep,
                default => $this->separator,
            };
        } else {
            $sep = $this->prefixWrap ? $this->separatorWrap : $this->separator;
        }

        // Line number
        $numStr = '';
        if ($this->number) {
            if ($this->numberRelative && $currentLine === 0) {
                // Distance from cursor, unsigned: rows above and below the
                // cursor mirror each other (2 1 0 1 2). Signed display would
                // widen negative rows and break column alignment.
                $numStr = \sprintf("%{$this->numWidth}d ", \abs($this->currentIndex - $this->cursorIndex));
            } elseif ($currentLine === 0) {
                // Ordinal by default: numbered terminal lists read as 1..N
                // (rows are counted, not zeroed). $numberZeroBased restores
                // the legacy absolute index for byte-parity hosts.
                $numStr = \sprintf(
                    "%{$this->numWidth}d ",
                    $this->numberZeroBased ? $this->currentIndex : $this->currentIndex + 1
                );
            } else {
                $numStr = \str_repeat(' ', $this->numWidth) . ' ';
            }
        }

        // Current marker (only on first line of current item)
        $mark = ($isCurrent && $currentLine === 0) ? $this->currentMarker : $this->emptyMarker;

        return "{$sep} {$numStr}{$mark} ";
    }

    // ------------------------------------------------------------------
    // Fluent knob setters (S-X06 / house with* vocabulary). Each returns a
    // configured CLONE through mutate(): attach the returned instance to
    // take effect. The public $fields stay writable for upstream Go
    // NewPrefixer parity, but a field write mutates the shared instance for
    // every attached model fork at once — these setters are the
    // coupling-safe door.
    // ------------------------------------------------------------------

    /**
     * Clone-and-carry door for the with*() family (sugar-treelist-008): one
     * place produces the configured clone, so a future setter cannot
     * silently mutate $this. The validated-glyph tuple memo rides the clone
     * unchanged — initPrefixer() re-pays the gate whenever the values
     * differ.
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

    public function withNumber(bool $show): self
    {
        return $this->mutate(['number' => $show]);
    }

    public function withNumberRelative(bool $relative): self
    {
        return $this->mutate(['numberRelative' => $relative]);
    }

    /** Opt back into the legacy 0-based absolute number column. */
    public function withNumberZeroBased(bool $zeroBased): self
    {
        return $this->mutate(['numberZeroBased' => $zeroBased]);
    }

    public function withPrefixWrap(bool $wrap): self
    {
        return $this->mutate(['prefixWrap' => $wrap]);
    }

    public function withFirstSep(string $glyph): self
    {
        AssertGlyph::field(self::class, 'firstSep', $glyph);
        return $this->mutate(['firstSep' => $glyph]);
    }

    public function withSeparator(string $glyph): self
    {
        AssertGlyph::field(self::class, 'separator', $glyph);
        return $this->mutate(['separator' => $glyph]);
    }

    public function withLastSep(string $glyph): self
    {
        AssertGlyph::field(self::class, 'lastSep', $glyph);
        return $this->mutate(['lastSep' => $glyph]);
    }

    public function withSeparatorWrap(string $glyph): self
    {
        AssertGlyph::field(self::class, 'separatorWrap', $glyph);
        return $this->mutate(['separatorWrap' => $glyph]);
    }

    public function withCurrentMarker(string $glyph): self
    {
        AssertGlyph::field(self::class, 'currentMarker', $glyph);
        return $this->mutate(['currentMarker' => $glyph]);
    }

    public function withEmptyMarker(string $glyph): self
    {
        AssertGlyph::field(self::class, 'emptyMarker', $glyph);
        return $this->mutate(['emptyMarker' => $glyph]);
    }
}
