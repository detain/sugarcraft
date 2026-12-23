<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

use SugarCraft\Charts\Plot\Foundation\Theme;
use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\Alert;
use SugarCraft\Toast\Position as ToastPosition;
use SugarCraft\Toast\Toast as ToastEngine;
use SugarCraft\Toast\ToastType;

/**
 * A toast / notification component.
 *
 * Displays a message notification:
 * - Multiple toast types (info, success, warning, error)
 * - Optional title
 * - Auto-dismiss timer display (visual only)
 * - Customizable icon and colors
 *
 * Rendering is delegated to the shared sugar-toast engine
 * ({@see \SugarCraft\Toast\Toast}) so sugar-dashboard no longer reimplements its
 * own box drawing: a per-type {@see \SugarCraft\Toast\Alert} carries the
 * background/foreground/border colours (sugar-toast PR #1289) and the engine
 * composites the styled box, which this class trims to the box itself.
 *
 * "Alert" names three types in this corner of the stack and this paragraph
 * is the engine's: `SugarCraft\Toast\Alert` is sugar-toast's queue-payload
 * DTO (the record the engine composes, no rendering of its own),
 * {@see \SugarCraft\Dashboard\Components\Modal\Alert} is the bordered
 * modal message box, and
 * {@see \SugarCraft\Dashboard\Components\Feedback\InlineAlert} is the
 * inline non-modal sibling — the one renamed off plain `Alert`
 * (sugar-dashboard-040) so each concept carries its own name.
 *
 * The palette is the one part of a toast a host restyles, so it sits behind a
 * single seam: {@see self::colorsFor()} resolves a {@see Level} to its
 * [background, foreground, border] triple, and every preset routes through it
 * with an optional {@see Theme}. {@see withTheme()} is the same seam seen from
 * an already-built toast. With no theme the resolver returns the historical
 * literals byte for byte.
 *
 * The public vocabulary — {@see Notification}, {@see Level},
 * {@see NoticePosition} — stays stable; only the rendered bytes change (the
 * engine draws its own severity icon and per-cell layout).
 *
 * Adapter: `fromNotification()` / `fromQueue()` bridge Notification DTOs
 * into styled toast output.
 */
final class Toast implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * Palette of the unseverityed {@see self::new()} preset, same shape as
     * {@see Level::palette()}: dark box, light text, muted border.
     *
     * @var array{0: string, 1: string, 2: string}
     */
    private const NEUTRAL_PALETTE = ['#1F2937', '#F9FAFB', '#374151'];

    private ?int $width = null;
    private ?int $height = null;

    private readonly ToastType $type;

    /** @var list<string>|null D-152 per-width line memo (see renderLines) */
    private ?array $lineMemo = null;
    private ?int $memoWidth = null;

    /**
     * @param string $icon Caller's own body-prefix glyph. Deliberately NOT the
     *                     severity icon — the engine paints that from `$type`
     *                     — which is why this stays a constructor slot: it is
     *                     the lever {@see withIcon()} pulls, and the reason
     *                     finding 251 resolves on its "honor in the Alert"
     *                     branch rather than by deletion.
     */
    public function __construct(
        private readonly string $message,
        private readonly ?string $title = null,
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $foregroundColor = null,
        private readonly ?Color $borderColor = null,
        private readonly string $icon = '',
        private readonly int $maxWidth = 60,
        // Severity fed to the sugar-toast engine; drives the drawn icon and
        // icon colour. The neutral default maps to Info. Widened door
        // (finding sugar-dashboard-041): the library-wide {@see Level} VO —
        // or its string spelling — is accepted here too and coerced once.
        ToastType|Level|string $type = Level::Info,
    ) {
        $this->type = $type instanceof ToastType ? $type : Level::coerce($type)->toToastType();
    }

    /**
     * Bridge a Notification DTO into a styled Toast.
     *
     * Maps the sugar-dashboard {@see Level} onto the sugar-toast {@see ToastType}
     * (both share the same string values) and applies the per-level palette
     * through the {@see self::colorsFor()} seam, so a themed host can restyle
     * the queue's own toasts without rebuilding them.
     */
    public static function fromNotification(Notification $notification, ?Theme $theme = null): self
    {
        return self::build(
            message: $notification->message,
            title: $notification->title,
            colors: self::colorsFor($notification->level, $theme),
            type: self::typeForLevel($notification->level),
        );
    }

    /**
     * Bridge a NotificationQueue, rendering its current head as a toast.
     *
     * The theme argument forwards to {@see fromNotification()}; a null theme
     * keeps the built-in palette.
     */
    public static function fromQueue(NotificationQueue $queue, ?Theme $theme = null): ?self
    {
        $current = $queue->current();
        if ($current === null) {
            return null;
        }
        return self::fromNotification($current, $theme);
    }

    /**
     * Map a sugar-dashboard {@see Level} onto the sugar-toast {@see ToastType}.
     *
     * The two enums are string-backed with identical case values
     * (info/warning/error/success), so the mapping is a value lookup — and it
     * is total in both directions, which is what lets {@see withTheme()} read
     * the severity back off an already-built toast.
     */
    public static function typeForLevel(Level $level): ToastType
    {
        return $level->toToastType();
    }

    /**
     * Create a new toast with default styling.
     *
     * Default: dark background, white text. Rendered through the sugar-toast
     * engine, which draws the neutral Info severity icon.
     */
    public static function new(string $message, ?Theme $theme = null): self
    {
        return self::build(
            message: $message,
            title: null,
            colors: self::colorsFor(null, $theme),
            type: ToastType::Info,
        );
    }

    /**
     * Create an info-style toast.
     */
    public static function info(string $message, ?Theme $theme = null): self
    {
        return self::build(
            message: $message,
            title: null,
            colors: self::colorsFor(Level::Info, $theme),
            type: ToastType::Info,
        );
    }

    /**
     * Create a success-style toast.
     */
    public static function success(string $message, ?Theme $theme = null): self
    {
        return self::build(
            message: $message,
            title: null,
            colors: self::colorsFor(Level::Success, $theme),
            type: ToastType::Success,
        );
    }

    /**
     * Create a warning-style toast.
     */
    public static function warning(string $message, ?Theme $theme = null): self
    {
        return self::build(
            message: $message,
            title: null,
            colors: self::colorsFor(Level::Warning, $theme),
            type: ToastType::Warning,
        );
    }

    /**
     * Create an error-style toast.
     */
    public static function error(string $message, ?Theme $theme = null): self
    {
        return self::build(
            message: $message,
            title: null,
            colors: self::colorsFor(Level::Error, $theme),
            type: ToastType::Error,
        );
    }

    /**
     * The one place a preset becomes a toast, so the palette table on
     * {@see Level} is read once per construction rather than re-listed per
     * factory.
     *
     * @param array{0: Color, 1: Color, 2: Color} $colors [background, foreground, border]
     */
    private static function build(string $message, ?string $title, array $colors, ToastType $type): self
    {
        [$backgroundColor, $foregroundColor, $borderColor] = $colors;

        return new self(
            message: $message,
            title: $title,
            backgroundColor: $backgroundColor,
            foregroundColor: $foregroundColor,
            borderColor: $borderColor,
            maxWidth: 60,
            type: $type,
        );
    }

    /**
     * Resolve the box palette for a severity, theme-override aware.
     *
     * The no-theme leg returns exactly the historical hex literals, which is
     * what keeps the shipped toast goldens byte-stable. The theme leg maps
     * `background` to the box fill and `foreground` to the text, and picks the
     * border from the slot that names the severity (primary for info, warning
     * for warning, error for error, success for success) — so a themed toast
     * keeps its severity signal in the edge colour instead of flattening every
     * level to one accent.
     *
     * A null $level is the unseverityed {@see self::new()} preset, whose themed
     * border is the theme's primary — the same answer {@see withTheme()} gives
     * an Info toast, so no factory spells the mapping for itself.
     *
     * @return array{0: Color, 1: Color, 2: Color} [background, foreground, border]
     */
    private static function colorsFor(?Level $level, ?Theme $theme): array
    {
        if ($theme !== null) {
            return [
                $theme->background(),
                $theme->foreground(),
                match ($level) {
                    null, Level::Info => $theme->primary(),
                    Level::Warning => $theme->warning(),
                    Level::Error => $theme->error(),
                    Level::Success => $theme->success(),
                },
            ];
        }

        [$backgroundColor, $foregroundColor, $borderColor] = $level === null
            ? self::NEUTRAL_PALETTE
            : $level->palette();

        return [
            Color::hex($backgroundColor),
            Color::hex($foregroundColor),
            Color::hex($borderColor),
        ];
    }

    /**
     * Set the allocated dimensions for this toast.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the toast as a string via the sugar-toast engine.
     */
    public function render(): string
    {
        return implode("\n", $this->renderLines());
    }

    /**
     * Render the styled box to its exact lines through the sugar-toast
     * engine - once per allocation.
     *
     * @return list<string>
     */
    private function renderLines(): array
    {
        $useWidth = min($this->width ?? $this->maxWidth, $this->maxWidth);
        $useWidth = max($useWidth, 10);

        // D-152: the component is immutable between allocations (all fields
        // are readonly; setSize hands back a fresh clone), so the built lines
        // are memoised per width. render() and innerSize() used to drive the
        // full panel separately - 2-3 composites per frame.
        if ($this->memoWidth === $useWidth && $this->lineMemo !== null) {
            return $this->lineMemo;
        }

        // The engine's Alert has no title field, so a title becomes the first
        // paragraph (its own wrapped line via the "\n" break the engine's
        // word-wrap honours). A custom icon is folded into the body because
        // the engine draws only its own severity icon.
        $iconPrefix = $this->icon !== '' ? $this->icon . ' ' : '';
        $body = $this->title !== null
            ? $iconPrefix . $this->title . "\n" . $this->message
            : $iconPrefix . $this->message;

        $alert = (new Alert($this->type, $body))
            ->withBackgroundColor($this->backgroundColor)
            ->withForegroundColor($this->foregroundColor)
            ->withBorderColor($this->borderColor);

        $engine = ToastEngine::new($useWidth)
            ->withMinWidth(0)
            ->withPosition(ToastPosition::TopLeft)
            ->push($alert);

        // Single composite (D-152): render into a viewport tall enough to
        // hold any wrap (the body length bounds the line count), count the
        // non-blank rows, and TRIM the filler the compositor pads beneath a
        // TopLeft-anchored box.
        $bound = mb_strlen($body, 'UTF-8') + 4;
        $probeLines = explode("\n", $engine->View('', $useWidth, $bound));
        $height = self::boxHeightFrom($probeLines);
        // The exact-height re-render used to place the bottom border on the
        // viewport's last row, where the compositor flushes a closing SGR
        // reset (pinned by testColorResetAtEnd). Trimmed rows sit mid-
        // viewport, so the reset is appended by hand - coalesceSgr below
        // dedupes it should the compositor ever close the line itself.
        $trimmed = implode("\n", \array_slice($probeLines, 0, $height)) . \SugarCraft\Core\Util\Ansi::reset();

        // Collapse the per-cell SGR the engine emits (its color pass rebuilds
        // a fresh Style per cell, defeating the buffer's identity-based SGR
        // coalescing).
        $lines = explode("\n", self::coalesceSgr($trimmed));
        $this->memoWidth = $useWidth;
        $this->lineMemo = $lines;

        return $lines;
    }

    /**
     * Count the box rows in a composited render, ignoring the blank filler
     * rows padded beneath a TopLeft-anchored box.
     *
     * @param list<string> $lines
     */
    private static function boxHeightFrom(array $lines): int
    {
        $last = 0;
        foreach ($lines as $i => $line) {
            $visible = preg_replace('/\x1b\[[0-9;]*m/', '', $line);
            if ($visible !== '' && !ctype_space($visible)) {
                $last = $i;
            }
        }
        return $last + 1;
    }

    /**
     * Collapse runs of identical SGR escapes.
     *
     * The buffer serialiser only coalesces adjacent cells that share the same
     * Style *instance*; the engine's colour overlay assigns a freshly built
     * Style to every cell, so identical styling re-emits a full escape per
     * character. Dropping each SGR that repeats the currently-active one is a
     * visual no-op that restores contiguous text runs.
     */
    private static function coalesceSgr(string $s): string
    {
        $parts = preg_split('/(\x1b\[[0-9;]*m)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $s;
        }

        $out = '';
        $active = null;
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (preg_match('/^\x1b\[[0-9;]*m$/', $part) === 1) {
                if ($part === $active) {
                    continue;
                }
                $active = $part;
            }
            $out .= $part;
        }

        return $out;
    }

    /**
     * Calculate the natural dimensions of this toast.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = min($this->width ?? $this->maxWidth, $this->maxWidth);
        $useWidth = max($useWidth, 10);

        return [$useWidth, count($this->renderLines())];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the toast message.
     */
    public function withMessage(string $message): self
    {
        $next = new self(
            message: $message,
            title: $this->title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the toast title.
     */
    public function withTitle(?string $title): self
    {
        $next = new self(
            message: $this->message,
            title: $title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $color,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the foreground (text) color.
     */
    public function withForegroundColor(?Color $color): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $color,
            borderColor: $this->borderColor,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $color,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Apply a theme to this toast.
     *
     * The seam every other themed widget in this library already ships
     * (`Badge::withTheme`, `Card::withTheme`, `Panel::withTheme`, …); the toast
     * presets were the one family frozen to their hex literals (finding 136).
     * The severity is read back off `$this->type` — the two enums are
     * value-matched both ways — so a themed `Toast::error()` keeps a red edge,
     * now the theme's red, and only the colours change: message, title, icon,
     * allocation and width cap are carried untouched.
     */
    public function withTheme(Theme $theme): self
    {
        [$backgroundColor, $foregroundColor, $borderColor] = self::colorsFor(
            Level::fromToastType($this->type),
            $theme,
        );

        $themed = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $backgroundColor,
            foregroundColor: $foregroundColor,
            borderColor: $borderColor,
            icon: $this->icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );

        // setSize() keeps the allocation on non-ctor private fields, so the
        // rebuild alone would drop it and the themed toast would re-render at
        // the default cap. Carry it the same clone-and-re-apply way setSize
        // does. (The file-wide carry sweep for the other rebuild withers is
        // STEP-81's, finding 030.)
        $carried = clone $themed;
        $carried->width = $this->width;
        $carried->height = $this->height;

        return $carried;
    }

    /**
     * Set the icon.
     *
     * Folded into the message body ahead of the engine's own severity icon.
     */
    public function withIcon(string $icon): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
            icon: $icon,
            maxWidth: $this->maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the maximum width.
     */
    public function withMaxWidth(int $maxWidth): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
            icon: $this->icon,
            maxWidth: $maxWidth,
            type: $this->type,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
