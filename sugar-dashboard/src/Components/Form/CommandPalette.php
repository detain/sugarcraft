<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Form;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\QuickPick\QuickPick;

/**
 * A command palette component (Cmd+K style).
 *
 * Features:
 * - Modal overlay with search input
 * - Filtered list of commands/actions based on query
 * - Keyboard navigation between commands
 * - Display of keyboard shortcuts
 * - Query filtering over the command labels
 *
 * P3-12 Leg-2: the candidate list is backed by the canonical
 * {@see QuickPick} engine ({@see PaletteContainsMatcher} carries the
 * palette's documented CONTAINS semantics onto the engine's ranker
 * contract). Filter text is capped at the engine's MAX_FILTER_LENGTH
 * (256 codepoints) on the engine walk — queries beyond the cap match
 * their first 256 codepoints.
 *
 * Mirrors command palette UI concepts adapted to PHP with
 * wither-style immutable setters.
 */
final class CommandPalette implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    private readonly QuickPick $engine;

    /**
     * @param array<int, array{label: string, icon?: string, shortcut?: string, action?: string}> $commands
     */
    public function __construct(
        private readonly array $commands,
        private readonly string $query = '',
        private readonly int $selectedIndex = 0,
        private readonly ?Color $paletteColor = null,
        private readonly ?Color $selectedColor = null,
        private readonly ?Color $queryColor = null,
        private readonly ?Color $shortcutColor = null,
        private readonly string $placeholder = 'Type a command...',
        private readonly string $borderChar = '─',
        private readonly string $selectedChar = '▶',
    ) {
        $this->engine = $this->buildEngine($commands, $query);
    }

    /**
     * Create a new command palette with default styling.
     */
    public static function new(array $commands): self
    {
        return new self(
            commands: $commands,
            query: '',
            selectedIndex: 0,
            paletteColor: Color::hex('#1E1E2E'),
            selectedColor: Color::hex('#3B82F6'),
            queryColor: Color::hex('#FFFFFF'),
            shortcutColor: Color::ansi(8),
            placeholder: 'Type a command...',
            borderChar: '─',
            selectedChar: '▶',
        );
    }

    /**
     * Set the allocated dimensions for this command palette.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Build the canonical quickpick engine over the palette corpus.
     *
     * Items are {@see PaletteItem} wrappers, so the engine's filtered
     * {@see QuickPick::items()} list replays the ORIGINAL command arrays
     * in order. An empty query never reaches the ranker (the engine's
     * empty-guard runs the pass-through filter), so the full corpus comes
     * back in corpus order — byte-identical to the pre-delegation walk.
     *
     * @param array<int, array{label: string, icon?: string, shortcut?: string, action?: string}> $commands
     */
    private function buildEngine(array $commands, string $query): QuickPick
    {
        $items = [];
        $ordinal = 0;
        foreach ($commands as $command) {
            ++$ordinal;
            $items[] = PaletteItem::new($command, $ordinal);
        }

        $engine = QuickPick::new($items)->withRanker(new PaletteContainsMatcher());

        return $query === '' ? $engine : $engine->type($query);
    }

    /**
     * Get filtered commands based on the current query.
     *
     * @return array<int, array{label: string, icon?: string, shortcut?: string, action?: string}>
     */
    public function filteredCommands(): array
    {
        if ($this->query === '') {
            return $this->commands;
        }

        $filtered = [];
        foreach ($this->engine->items() as $item) {
            if ($item instanceof PaletteItem) {
                $filtered[] = $item->command();
            }
        }

        return $filtered;
    }

    /**
     * Render the command palette component.
     */
    public function render(): string
    {
        $filtered = $this->filteredCommands();

        if (empty($filtered)) {
            return $this->renderEmpty();
        }

        return $this->renderPalette($filtered);
    }

    /**
     * Render the command palette with commands.
     *
     * @param array<int, array{label: string, icon?: string, shortcut?: string, action?: string}> $filtered
     */
    private function renderPalette(array $filtered): string
    {
        $lines = [];

        // Header with border
        $lines[] = $this->renderHeader();

        // Search input
        $lines[] = $this->renderSearchInput();

        // Header bottom border
        $lines[] = $this->renderInputBorder();

        // Commands
        $safeIndex = max(0, min($this->selectedIndex, count($filtered) - 1));
        $maxVisible = $this->height !== null ? max(0, $this->height - 4) : count($filtered);
        $maxVisible = min($maxVisible, count($filtered));

        $startIndex = max(0, $safeIndex - $maxVisible + 1);
        $visibleCommands = array_slice($filtered, $startIndex, $maxVisible);

        foreach ($visibleCommands as $index => $command) {
            $actualIndex = $startIndex + $index;
            $lines[] = $this->renderCommand($command, $actualIndex === $safeIndex);
        }

        // Bottom border
        $lines[] = $this->renderBorder();

        return implode("\n", $lines);
    }

    /**
     * Render the header bar.
     */
    private function renderHeader(): string
    {
        $header = 'Commands';
        if ($this->paletteColor !== null) {
            return $this->paletteColor->toFg(ColorMode::profile()) . $header . Ansi::reset();
        }
        return $header;
    }

    /**
     * Render the search input line.
     */
    private function renderSearchInput(): string
    {
        $queryDisplay = $this->query !== '' ? $this->query : $this->placeholder;
        $prefix = '🔍 ';

        if ($this->query === '' && $this->queryColor !== null) {
            $queryDisplay = $this->placeholder;
        }

        $content = $prefix . $queryDisplay;

        if ($this->queryColor !== null) {
            $content = $this->queryColor->toFg(ColorMode::profile()) . $content . Ansi::reset();
        }

        return $content;
    }

    /**
     * Render the input area bottom border.
     */
    private function renderInputBorder(): string
    {
        $width = $this->width ?? 40;
        $border = $this->renderBorderLine($width);
        return $border;
    }

    /**
     * Render a single command line.
     *
     * @param array{label: string, icon?: string, shortcut?: string, action?: string} $command
     */
    private function renderCommand(array $command, bool $isSelected): string
    {
        $label = $command['label'];
        $icon = $command['icon'] ?? ' ';
        $shortcut = $command['shortcut'] ?? '';

        $prefix = $isSelected ? $this->selectedChar . ' ' : '  ';
        $content = $prefix . $icon . ' ' . $label;

        if ($shortcut !== '') {
            $labelWidth = Width::string($label);
            $padding = max(1, 25 - $labelWidth);
            $content .= str_repeat(' ', $padding);
            $shortcutText = $shortcut;
            if ($this->shortcutColor !== null) {
                $shortcutText = $this->shortcutColor->toFg(ColorMode::profile()) . $shortcut . Ansi::reset();
            }
            $content .= $shortcutText;
        }

        if ($isSelected && $this->selectedColor !== null) {
            $content = $this->selectedColor->toFg(ColorMode::profile()) . $content . Ansi::reset();
        }

        return $content;
    }

    /**
     * Render an empty state when no commands match.
     */
    private function renderEmpty(): string
    {
        $lines = [];
        $lines[] = $this->renderHeader();
        $lines[] = $this->renderSearchInput();
        $lines[] = $this->renderInputBorder();
        $lines[] = '  No commands found';
        $lines[] = $this->renderBorder();

        return implode("\n", $lines);
    }

    /**
     * Render a border line.
     */
    private function renderBorder(): string
    {
        $width = $this->width ?? 40;
        return $this->renderBorderLine($width);
    }

    /**
     * Render a border line of specified width.
     */
    private function renderBorderLine(int $width): string
    {
        $border = str_repeat($this->borderChar, $width);

        if ($this->paletteColor !== null) {
            return $this->paletteColor->toFg(ColorMode::profile()) . $border . Ansi::reset();
        }

        return $border;
    }

    /**
     * Calculate the natural dimensions of this command palette.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $filtered = $this->filteredCommands();

        // Calculate max width needed
        $maxWidth = 15; // Minimum width

        foreach ($filtered as $command) {
            $icon = $command['icon'] ?? ' ';
            $shortcut = $command['shortcut'] ?? '';
            // prefix + icon + space + label + padding + shortcut
            $cmdWidth = 2 + Width::string($icon) + 1 + Width::string($command['label']);
            if ($shortcut !== '') {
                $cmdWidth += max(1, 25 - Width::string($command['label'])) + Width::string($shortcut);
            }
            if ($cmdWidth > $maxWidth) {
                $maxWidth = $cmdWidth;
            }
        }

        // Account for header, search input, and borders
        $width = max($maxWidth, 25);
        $height = 4 + count($filtered); // header + search + top border + bottom border + commands

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the search query.
     */
    public function withQuery(string $query): self
    {
        // D-17: the allocation lives in setSize-owned fields outside
        // the ctor; rebuilds must re-apply it or the box is forgotten.
        $carried = new self(
            commands: $this->commands,
            query: $query,
            selectedIndex: 0, // Reset selection when query changes
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the selected command index.
     */
    public function withSelectedIndex(int $index): self
    {
        $filtered = $this->filteredCommands();
        $maxIndex = max(0, count($filtered) - 1);

        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: max(0, min($index, $maxIndex)),
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the commands.
     *
     * @param array<int, array{label: string, icon?: string, shortcut?: string, action?: string}> $commands
     */
    public function withCommands(array $commands): self
    {
        $carried = new self(
            commands: $commands,
            query: $this->query,
            selectedIndex: min($this->selectedIndex, max(0, count($commands) - 1)),
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the palette background color.
     */
    public function withPaletteColor(?Color $color): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $color,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the selected item highlight color.
     */
    public function withSelectedColor(?Color $color): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $color,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the query text color.
     */
    public function withQueryColor(?Color $color): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $color,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the shortcut text color.
     */
    public function withShortcutColor(?Color $color): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $color,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the placeholder text.
     */
    public function withPlaceholder(string $placeholder): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $placeholder,
            borderChar: $this->borderChar,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set custom border character.
     */
    public function withBorderChar(string $char): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $char,
            selectedChar: $this->selectedChar,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set custom selected item character.
     */
    public function withSelectedChar(string $char): self
    {
        $carried = new self(
            commands: $this->commands,
            query: $this->query,
            selectedIndex: $this->selectedIndex,
            paletteColor: $this->paletteColor,
            selectedColor: $this->selectedColor,
            queryColor: $this->queryColor,
            shortcutColor: $this->shortcutColor,
            placeholder: $this->placeholder,
            borderChar: $this->borderChar,
            selectedChar: $char,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }
}
