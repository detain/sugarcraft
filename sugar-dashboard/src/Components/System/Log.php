<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\System;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A log viewer component with severity level filtering and display.
 *
 * Displays log entries with timestamps, severity colors, and message
 * content. Supports filtering by minimum level, max entries limit,
 * and word-wrapping of long messages.
 *
 * Retention is ON by default: the constructor caps history at
 * {@see self::DEFAULT_MAX_ENTRIES} entries (newest timestamps survive),
 * so an all-day streamer cannot grow state without bound; passing
 * maxEntries: null is the explicit opt-out (finding sugar-dashboard-264).
 *
 * Ingest shape: the canonical System roster is TYPED - a list of
 * {@see LogEntry} objects validated at the constructor door. Raw array
 * records belong to {@see LogViewer}, the display-only viewer that
 * parses them itself (finding sugar-dashboard-267).
 *
 * Mirrors log viewer patterns from termui/logview but adapted to PHP
 * with wither-style immutable setters.
 */
final class Log implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * Default retention window: the newest N entries by timestamp survive
     * in state. Unbounded history requires the explicit maxEntries: null
     * opt-out (finding sugar-dashboard-264).
     */
    public const DEFAULT_MAX_ENTRIES = 1000;

    private ?int $width = null;
    private ?int $height = null;

    /** @var list<LogEntry> */
    private array $entries;

    /** @var list<LogEntry> Original unfiltered entries */
    private array $originalEntries;

    /**
     * @param list<LogEntry> $entries Typed roster; raw arrays are rejected at the door.
     */
    public function __construct(
        array $entries = [],
        private readonly ?int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly ?LogLevel $minLevel = null,
        private readonly bool $showTimestamps = true,
        private readonly bool $wordWrap = true,
        private readonly ?int $timestampWidth = null,
        private readonly ?Color $timestampColor = null,
    ) {
        if ($maxEntries !== null) {
            // The cap is a RETENTION rule on state, not a display clip: keep
            // the newest maxEntries by timestamp in the history itself, so
            // every later level change re-filters a bounded roster instead of
            // re-sorting 10k entries per append (finding sugar-dashboard-065).
            // Trimming happens BEFORE the level filter: raising minLevel must
            // never resurrect entries the cap already forgot.
            usort($entries, fn(LogEntry $a, LogEntry $b) => $b->timestamp <=> $a->timestamp);
            $entries = $maxEntries < 1 ? [] : array_slice($entries, 0, $maxEntries);
        }
        self::validateRoster($entries, 'Log');
        $this->originalEntries = $entries;
        $this->entries = $this->filterAndSortEntries($entries);
    }

    /**
     * Fail at the boundary: the roster holds LogEntry, nothing else.
     *
     * @param list<mixed> $entries
     * @return list<LogEntry>
     */
    private static function validateRoster(array $entries, string $origin): array
    {
        foreach ($entries as $i => $entry) {
            if (!$entry instanceof LogEntry) {
                throw new \InvalidArgumentException(
                    "{$origin}: roster entry #{$i} must be a LogEntry, " . get_debug_type($entry) . ' given'
                );
            }
        }
        return $entries;
    }

    /**
     * Create a new log viewer with default styling.
     */
    public static function new(): self
    {
        return new self(
            entries: [],
            maxEntries: self::DEFAULT_MAX_ENTRIES,
            minLevel: null,
            showTimestamps: true,
            wordWrap: true,
            timestampWidth: null,
            timestampColor: Color::hex('#6C7086'),
        );
    }

    /**
     * Set the allocated dimensions for this log viewer.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Filter entries by level and sort by timestamp.
     *
     * @param list<LogEntry> $entries
     * @return list<LogEntry>
     */
    private function filterAndSortEntries(array $entries): array
    {
        $filtered = $entries;

        // Filter by minimum level
        if ($this->minLevel !== null) {
            $minOrder = $this->minLevel->sortOrder();
            $filtered = array_values(array_filter(
                $filtered,
                fn(LogEntry $e) => $e->level->sortOrder() >= $minOrder
            ));
        }

        // Sort by timestamp descending (newest first)
        usort($filtered, fn(LogEntry $a, LogEntry $b) => $b->timestamp <=> $a->timestamp);

        // Limit entries
        if ($this->maxEntries !== null && count($filtered) > $this->maxEntries) {
            $filtered = array_slice($filtered, 0, $this->maxEntries);
        }

        return $filtered;
    }

    /**
     * Render the log viewer as a string.
     */
    public function render(): string
    {
        $contentWidth = $this->getContentWidth();

        if ($contentWidth <= 0 || $this->height !== null && $this->height <= 0) {
            return '';
        }

        $output = '';
        $maxLines = $this->height !== null ? $this->height : count($this->entries);
        $timestampWidth = $this->calculateTimestampWidth();
        $levelWidth = 5; // "FATAL" is longest
        $availableWidth = $contentWidth - $timestampWidth - $levelWidth - 3; // 3 for separators and spaces

        $lineCount = 0;
        foreach ($this->entries as $entry) {
            if ($lineCount >= $maxLines) {
                break;
            }

            $lines = $this->renderEntry($entry, $timestampWidth, $levelWidth, $availableWidth);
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
     * Render a single log entry.
     *
     * @return list<string>
     */
    private function renderEntry(
        LogEntry $entry,
        int $timestampWidth,
        int $levelWidth,
        int $messageWidth
    ): array {
        $levelColor = $entry->level->defaultColor();
        $levelStr = str_pad($entry->level->value, $levelWidth);

        $timestampStr = '';
        if ($this->showTimestamps) {
            $timestampStr = str_pad($entry->timestamp, $timestampWidth);
            if ($this->timestampColor !== null) {
                $timestampStr = $this->timestampColor->toFg(ColorMode::profile()) . $timestampStr . Ansi::reset();
            }
        }

        $levelStr = $levelColor->toFg(ColorMode::profile()) . $levelStr . Ansi::reset();

        if ($this->wordWrap && $messageWidth > 0) {
            $messageLines = $this->wrapMessage($entry->message, $messageWidth);
            $result = [];

            foreach ($messageLines as $i => $messageLine) {
                if ($i === 0) {
                    $result[] = $timestampStr . ' ' . $levelStr . ' ' . $messageLine;
                } else {
                    // Continuation lines have indentation
                    $indent = str_repeat(' ', $timestampWidth + $levelWidth + 3);
                    $result[] = $indent . $messageLine;
                }
            }

            return $result;
        }

        $message = Width::truncate($entry->message, $messageWidth);
        return [$timestampStr . ' ' . $levelStr . ' ' . $message];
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
        if ($this->timestampWidth !== null) {
            return $this->timestampWidth;
        }

        if (!$this->showTimestamps) {
            return 0;
        }

        // Default timestamp format is "YYYY-MM-DD HH:MM:SS" = 19 chars
        return 19;
    }

    /**
     * Get the content width for rendering.
     */
    private function getContentWidth(): int
    {
        return $this->width ?? 0;
    }

    /**
     * Calculate the natural dimensions of this log viewer.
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
     * Add log entries to the viewer.
     *
     * @param list<LogEntry> $entries
     */
    public function withEntries(array $entries): self
    {
        // Route through the constructor so the retention cap trims STATE;
        // a raw swap used to let an unbounded history back in behind a
        // display-only cap (finding sugar-dashboard-065).
        $next = new self(
            entries: $entries,
            maxEntries: $this->maxEntries,
            minLevel: $this->minLevel,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Add a single log entry.
     */
    public function withEntry(LogEntry $entry): self
    {
        $clone = clone $this;
        $clone->originalEntries[] = $entry;
        if ($clone->maxEntries !== null) {
            // Keep the retention rule on STATE: newest N by timestamp survive,
            // so the display re-sort below is O(cap log cap) per append, never
            // a whole-history usort (finding sugar-dashboard-065).
            if (count($clone->originalEntries) > $clone->maxEntries) {
                usort($clone->originalEntries, fn(LogEntry $a, LogEntry $b) => $b->timestamp <=> $a->timestamp);
                $clone->originalEntries = $clone->maxEntries < 1
                    ? []
                    : array_slice($clone->originalEntries, 0, $clone->maxEntries);
            }
        }
        $clone->entries = $clone->filterAndSortEntries($clone->originalEntries);
        return $clone;
    }

    /**
     * Set the maximum number of entries to keep.
     *
     * The cap is a RETENTION rule: shrinking it forgets the oldest entries
     * beyond the new window (the constructor trim runs over the retained
     * history), and growing it later can only reveal what the window still
     * holds — the point of the cap is bounded state, so forgotten entries
     * are gone, not hidden (finding sugar-dashboard-065 contract).
     *
     * Passing null is the explicit opt-out into unbounded retention -
     * the only way state grows without a ceiling (finding 264).
     */
    public function withMaxEntries(?int $max): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $max,
            minLevel: $this->minLevel,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the minimum log level to display.
     */
    public function withMinLevel(?LogLevel $level): self
    {
        $next = new self(
            entries: $this->originalEntries,
            maxEntries: $this->maxEntries,
            minLevel: $level,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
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
            minLevel: $this->minLevel,
            showTimestamps: $show,
            wordWrap: $this->wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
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
            minLevel: $this->minLevel,
            showTimestamps: $this->showTimestamps,
            wordWrap: $wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $this->timestampColor,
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
            minLevel: $this->minLevel,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            timestampWidth: $width,
            timestampColor: $this->timestampColor,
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
            minLevel: $this->minLevel,
            showTimestamps: $this->showTimestamps,
            wordWrap: $this->wordWrap,
            timestampWidth: $this->timestampWidth,
            timestampColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
