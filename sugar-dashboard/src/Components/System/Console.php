<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\System;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A styled console output component.
 *
 * Features:
 * - Multiple stream types (stdout, stderr, info, success, warning, error, debug)
 * - Timestamp display (optional)
 * - Stream filtering
 * - Retention cap: maxEntries trims the OLDEST entries from the roster
 *   itself, not just from the render, so a streaming console bounds its
 *   state (finding sugar-dashboard-065). The cap is ON by default at
 *   {@see self::DEFAULT_MAX_ENTRIES}; maxEntries: null is the explicit
 *   opt-out into unbounded history (finding sugar-dashboard-264)
 * - Word-wrap support
 * - ANSI color codes
 *
 * Ingest shape: the canonical System roster is TYPED - a list of
 * {@see ConsoleEntry} objects validated at the constructor door. Raw
 * array records belong to {@see LogViewer}, the display-only viewer
 * that parses them itself (finding sugar-dashboard-267).
 *
 * Mirrors console output patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class Console implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * Default retention window: the newest N entries survive in state.
     * Unbounded history requires the explicit maxEntries: null opt-out
     * (finding sugar-dashboard-264).
     */
    public const DEFAULT_MAX_ENTRIES = 1000;

    private ?int $width = null;
    private ?int $height = null;

    /** @var list<ConsoleEntry> */
    private array $entries;

    /** @var list<ConsoleEntry> Original unfiltered entries */
    private array $originalEntries;

    /**
     * @param list<ConsoleEntry> $entries Typed roster; raw arrays are rejected at the door.
     */
    public function __construct(
        array $entries = [],
        private readonly ?int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly bool $showTimestamps = false,
        private readonly bool $wordWrap = true,
        private readonly ?ConsoleStream $minStream = null,
        private readonly bool $showPrefix = true,
        private readonly ?int $timestampWidth = null,
        private readonly ?Color $timestampColor = null,
        private readonly ?Color $prefixColor = null,
    ) {
        if ($maxEntries === null) {
            $history = $entries;
        } elseif ($maxEntries < 1) {
            $history = [];
        } else {
            // Console history is insertion-ordered, so the newest entries are
            // the tail: the cap trims OLDEST entries out of STATE, which is
            // what keeps 10k streamed appends bounded (finding 065).
            $history = array_slice($entries, -$maxEntries);
        }
        self::validateRoster($history, 'Console');
        $this->originalEntries = $history;
        $this->entries = $this->filterEntries($history);
    }

    /**
     * Fail at the boundary: the roster holds ConsoleEntry, nothing else.
     *
     * @param list<mixed> $entries
     * @return list<ConsoleEntry>
     */
    private static function validateRoster(array $entries, string $origin): array
    {
        foreach ($entries as $i => $entry) {
            if (!$entry instanceof ConsoleEntry) {
                throw new \InvalidArgumentException(
                    "{$origin}: roster entry #{$i} must be a ConsoleEntry, " . get_debug_type($entry) . ' given'
                );
            }
        }
        return $entries;
    }

    /**
     * Create a new console with default styling.
     */
    public static function new(): self
    {
        return new self(
            entries: [],
            maxEntries: self::DEFAULT_MAX_ENTRIES,
            showTimestamps: false,
            wordWrap: true,
            minStream: null,
            showPrefix: true,
            timestampWidth: null,
            timestampColor: Color::hex('#6C7086'),
            prefixColor: null,
        );
    }

    /**
     * Set the allocated dimensions for this console.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Filter entries by minimum stream level.
     *
     * @param list<ConsoleEntry> $entries
     * @return list<ConsoleEntry>
     */
    private function filterEntries(array $entries): array
    {
        if ($this->minStream === null) {
            return $entries;
        }

        $minOrder = $this->minStream->sortOrder();
        return array_values(array_filter(
            $entries,
            fn(ConsoleEntry $e) => $e->stream->sortOrder() >= $minOrder
        ));
    }

    /**
     * Render the console as a string.
     */
    public function render(): string
    {
        $contentWidth = $this->getContentWidth();

        if ($contentWidth <= 0 || $this->height !== null && $this->height <= 0) {
            return '';
        }

        $output = '';
        $maxLines = $this->height ?? count($this->entries);
        $timestampWidth = $this->calculateTimestampWidth();
        $prefixWidth = $this->showPrefix ? 8 : 0; // "[ERROR]" is 7 chars
        $availableWidth = $contentWidth - $timestampWidth - $prefixWidth - 2;

        $lineCount = 0;
        foreach ($this->entries as $entry) {
            if ($lineCount >= $maxLines) {
                break;
            }

            $lines = $this->renderEntry($entry, $timestampWidth, $prefixWidth, $availableWidth);
            foreach ($lines as $line) {
                if ($lineCount >= $maxLines) {
                    break;
                }
                if ($output !== '') {
                    $output .= "\n";
                }
                $output .= $line;
                $lineCount++;
            }
        }

        return $output;
    }

    /**
     * Render a single console entry.
     *
     * @return list<string>
     */
    private function renderEntry(
        ConsoleEntry $entry,
        int $timestampWidth,
        int $prefixWidth,
        int $messageWidth
    ): array {
        $color = $entry->color ?? $entry->stream->defaultColor();
        $prefix = $entry->stream->prefix();

        $timestampStr = '';
        if ($this->showTimestamps) {
            $timestampStr = str_pad('', $timestampWidth);
        }

        $prefixStr = '';
        if ($this->showPrefix && $prefix !== '') {
            $prefixStr = $this->showTimestamps ? str_pad($prefix, $prefixWidth) : $prefix;
            if ($this->prefixColor !== null) {
                $prefixStr = $this->prefixColor->toFg(ColorMode::profile()) . $prefixStr . Ansi::reset();
            } else {
                $prefixStr = $color->toFg(ColorMode::profile()) . $prefixStr . Ansi::reset();
            }
        }

        $colorStr = $color->toFg(ColorMode::profile());

        if ($this->wordWrap && $messageWidth > 0) {
            $messageLines = $this->wrapMessage($entry->message, $messageWidth);
            $result = [];

            foreach ($messageLines as $i => $messageLine) {
                $line = '';
                if ($timestampStr !== '') {
                    $line .= $timestampStr . ' ';
                }
                $line .= $prefixStr;
                if ($line !== '' && !str_ends_with($line, ' ')) {
                    $line .= ' ';
                }
                $line .= $colorStr . $messageLine . Ansi::reset();

                $result[] = $line;
            }

            return $result;
        }

        $message = Width::truncate($entry->message, $messageWidth);
        $line = $timestampStr;
        if ($line !== '' && !str_ends_with($line, ' ')) {
            $line .= ' ';
        }
        $line .= $prefixStr;
        if ($line !== '' && !str_ends_with($line, ' ')) {
            $line .= ' ';
        }
        $line .= $colorStr . $message . Ansi::reset();

        return [$line];
    }

    /**
     * Wrap a message to fit within the given width.
     *
     * @return list<string>
     */
    private function wrapMessage(string $message, int $width): array
    {
        if ($width <= 0 || Width::string($message) <= $width) {
            return [$message];
        }

        $words = preg_split('/(\s+)/', $message, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($words === false) {
            return [$message];
        }

        $result = [];
        $currentLine = '';
        $currentWidth = 0;

        foreach ($words as $word) {
            $wordWidth = Width::string($word);

            if ($wordWidth > $width) {
                // A single unbroken word (a CJK run, a long token) wider than
                // the slot must be cut at cell boundaries, not left to overflow.
                if ($currentWidth > 0) {
                    $result[] = $currentLine;
                    $currentLine = '';
                    $currentWidth = 0;
                }
                // Width::wrapWords owns the cut, as in Accordion::wrapText.
                // Width::truncate answers '' when the first cluster is wider
                // than the slot, so the hand-rolled loop never advanced and
                // render() spun forever on a 1-cell slot holding a CJK or
                // emoji glyph (STEP-57 review round 1, CRITICAL-1). The
                // cutAtWidth inside wrapWords always takes the first cluster,
                // so every cut makes progress, and it walks the token once by
                // byte offset instead of re-measuring the whole remainder
                // after every cut.
                $pieces = Width::wrapWords($word, $width) ?: [''];
                $currentLine = (string) array_pop($pieces);
                foreach ($pieces as $chunk) {
                    $result[] = $chunk;
                }
                $currentWidth = Width::string($currentLine);
                continue;
            }

            if ($currentWidth > 0 && $currentWidth + $wordWidth > $width) {
                $result[] = $currentLine;
                $currentLine = $word;
                $currentWidth = $wordWidth;
            } else {
                $currentLine .= $word;
                $currentWidth += $wordWidth;
            }
        }

        if ($currentLine !== '') {
            $result[] = $currentLine;
        }

        return $result === [] ? [''] : $result;
    }

    /**
     * Calculate the timestamp column width.
     */
    private function calculateTimestampWidth(): int
    {
        if (!$this->showTimestamps) {
            return 0;
        }
        return $this->timestampWidth ?? 0;
    }

    /**
     * Get the content width for rendering.
     */
    private function getContentWidth(): int
    {
        return $this->width ?? 80;
    }

    /**
     * Calculate the natural dimensions of this console.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->width ?? 80;
        $height = count($this->entries);

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Add console entries.
     *
     * @param list<ConsoleEntry> $entries
     */
    public function withEntries(array $entries): self
    {
        // Route through the constructor so the retention cap trims STATE —
        // a raw roster swap let 10k entries back in past a maxEntries of 10
        // (finding sugar-dashboard-065: the cap was enforced nowhere).
        $next = new self(
            entries: $entries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Add a single console entry.
     */
    public function withEntry(ConsoleEntry $entry): self
    {
        // Bounded push (finding 065): append, then trim the OLDEST beyond the
        // retention cap — O(cap) work per append, not a whole-history
        // array_merge plus re-filter.
        $history = $this->originalEntries;
        $history[] = $entry;
        if ($this->maxEntries !== null) {
            $excess = count($history) - max(0, $this->maxEntries);
            if ($excess > 0) {
                $history = array_slice($history, $excess);
            }
        }
        $next = new self(
            entries: $history,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the maximum number of entries to keep.
     *
     * The cap trims the OLDEST entries out of state (finding 065). Passing
     * null is the explicit opt-out into unbounded retention - the only way
     * state grows without a ceiling (finding sugar-dashboard-264).
     */
    public function withMaxEntries(?int $max): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $max,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide timestamps.
     */
    public function withTimestamps(bool $show): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $show,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Enable or disable word-wrapping.
     */
    public function withWordWrap(bool $wordWrap): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the minimum stream level to display.
     */
    public function withMinStream(?ConsoleStream $stream): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $stream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide stream prefixes.
     */
    public function withShowPrefix(bool $show): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $show,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the timestamp column width.
     */
    public function withTimestampWidth(?int $width): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $width,
            timestampColor: $this->timestampColor,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the timestamp color.
     */
    public function withTimestampColor(?Color $color): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $color,
            prefixColor: $this->prefixColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the prefix color.
     */
    public function withPrefixColor(?Color $color): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            minStream: $this->minStream,
            showPrefix: $this->showPrefix,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
            prefixColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}