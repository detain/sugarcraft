<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Ansi;

/**
 * Full screen management for TUI applications.
 *
 * Features:
 * - Enter/leave alternate screen buffer
 * - Show/hide cursor
 * - Clear screen (full or partial)
 * - Save/restore cursor position
 * - Screen size negotiation (explicit size > host COLUMNS/LINES > 80×24)
 *
 * Mirrors screen management from bubble-screen but adapted
 * to PHP with wither-style immutable setters.
 */
final class Screen implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public const DEFAULT_WIDTH = 80;
    public const DEFAULT_HEIGHT = 24;

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item $content,
        private readonly bool $alternateScreen = true,
        private readonly bool $showCursor = false,
        private readonly bool $enableMouse = false,
    ) {}

    /**
     * Create a new screen with default settings.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item $content): self
    {
        return new self(
            content: $content,
            alternateScreen: true,
            showCursor: false,
            enableMouse: false,
        );
    }

    /**
     * Set the allocated dimensions for this screen.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render one frame: clear, home, content.
     *
     * Alternate-screen entry, cursor hiding and mouse tracking are the
     * setup()/teardown() session bracket, never per-frame bytes — a render
     * that enters and leaves the alternate screen every frame strobes the
     * terminal on real hardware (finding M-30).
     */
    public function render(): string
    {
        $result = '';

        // Clear screen
        $result .= Ansi::eraseScreen();

        // Home cursor
        $result .= Ansi::cursorTo(1, 1);

        // Render content
        $content = $this->content;
        if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
            $content = $content->setSize($this->resolvedWidth(), $this->resolvedHeight());
        }
        // The frame prints exactly its rows (finding sugar-dashboard-030):
        // content taller than the screen used to append past getHeight and
        // scroll the terminal on every frame.
        $result .= Layout::clipToHeight($content->render(), $this->resolvedHeight());

        return $result;
    }

    /**
     * Session preamble: enter the alternate screen, hide the cursor, enable
     * mouse tracking. Emit ONCE before the first render().
     */
    public function setup(): string
    {
        $sequence = '';

        if ($this->alternateScreen) {
            $sequence .= Ansi::altScreenEnter();
        }

        if (!$this->showCursor) {
            $sequence .= Ansi::cursorHide();
        }

        if ($this->enableMouse) {
            $sequence .= Ansi::mouseAllOn();
        }

        return $sequence;
    }

    /**
     * Session trailer matching setup(): disable mouse tracking, restore the
     * cursor and leave the alternate screen. Pair with the same
     * configuration the preamble was built from.
     */
    public function teardown(): string
    {
        $sequence = '';

        // Reverse order of setup(): the mouse modes were the LAST thing
        // armed, so they are the FIRST thing dropped (finding
        // sugar-dashboard-027: without this the user's shell keeps
        // swallowing clicks as SGR sequences after any abnormal exit —
        // the paired-mode law candy-code enforces for kitty pushes,
        // re-here at the mouse layer).
        if ($this->enableMouse) {
            $sequence .= Ansi::mouseAllOff();
        }

        if (!$this->showCursor) {
            $sequence .= Ansi::cursorShow();
        }

        if ($this->alternateScreen) {
            $sequence .= Ansi::altScreenLeave();
        }

        return $sequence;
    }

    /**
     * Resolve the width of the screen: explicit setSize() wins; otherwise the
     * host's COLUMNS handoff (the same env channel the unattended
     * dashboard-live demo uses — the lib still never ioctls the terminal
     * itself, finding sugar-dashboard-136); else the 80×24 terminal default.
     */
    private function resolvedWidth(): int
    {
        return $this->width ?? self::negotiatedSize('COLUMNS', self::DEFAULT_WIDTH);
    }

    /**
     * Resolve the height (see resolvedWidth() for the negotiation law).
     */
    private function resolvedHeight(): int
    {
        return $this->height ?? self::negotiatedSize('LINES', self::DEFAULT_HEIGHT);
    }

    private static function negotiatedSize(string $envVar, int $default): int
    {
        $raw = (string) (getenv($envVar) ?: ($_SERVER[$envVar] ?? ''));

        return ctype_digit($raw) && (int) $raw > 0 ? (int) $raw : $default;
    }

    /**
     * Calculate the natural dimensions of this screen.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        return [$this->resolvedWidth(), $this->resolvedHeight()];
    }

    // ─── Static helpers ────────────────────────────────────────────

    /**
     * Clear the entire screen.
     */
    public static function clear(): string
    {
        return Ansi::eraseScreen() . Ansi::cursorTo(1, 1);
    }

    /**
     * Move cursor to a specific position.
     */
    public static function moveCursor(int $x, int $y): string
    {
        return Ansi::cursorTo($y + 1, $x + 1);
    }

    /**
     * Hide the cursor.
     */
    public static function hide(): string
    {
        return Ansi::cursorHide();
    }

    /**
     * Show the cursor.
     */
    public static function show(): string
    {
        return Ansi::cursorShow();
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * D-16 (finding sugar-dashboard-012): the box is owned by setSize(), not
     * by the constructor, so every rebuild in the wither family has to put it
     * back — otherwise ->setSize(80,24)->with*() renders at natural size
     * while ->with*()->setSize(80,24) does not, and the composition order
     * decides whether the allocation survives. The GridLayout/TileLayout
     * in-lib exemplar, factored into one call because the family carries
     * eighty-odd wither sites.
     */
    private function carried(self $built): static
    {
        if ($this->width !== null && $this->height !== null) {
            return $built->setSize($this->width, $this->height);
        }

        return $built;
    }

    /**
     * Enable or disable alternate screen buffer.
     */
    public function withAlternateScreen(bool $enable): static
    {
        return $this->carried(new self(
            content: $this->content,
            alternateScreen: $enable,
            showCursor: $this->showCursor,
            enableMouse: $this->enableMouse,
        ));
    }

    /**
     * Enable or disable cursor visibility.
     */
    public function withShowCursor(bool $show): static
    {
        return $this->carried(new self(
            content: $this->content,
            alternateScreen: $this->alternateScreen,
            showCursor: $show,
            enableMouse: $this->enableMouse,
        ));
    }

    /**
     * Enable or disable mouse tracking.
     */
    public function withEnableMouse(bool $enable): static
    {
        return $this->carried(new self(
            content: $this->content,
            alternateScreen: $this->alternateScreen,
            showCursor: $this->showCursor,
            enableMouse: $enable,
        ));
    }

    /**
     * Set new content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item $content): static
    {
        return $this->carried(new self(
            content: $content,
            alternateScreen: $this->alternateScreen,
            showCursor: $this->showCursor,
            enableMouse: $this->enableMouse,
        ));
    }

    /**
     * Enable alternate screen buffer.
     */
    public function withAlternateScreenEnabled(): static
    {
        return $this->withAlternateScreen(true);
    }

    /**
     * Disable alternate screen buffer.
     */
    public function withAlternateScreenDisabled(): static
    {
        return $this->withAlternateScreen(false);
    }
}
