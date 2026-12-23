<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A barcode display component.
 *
 * Renders a simple bar code as horizontal lines of varying thickness.
 * Supports Code128-like encoding for demonstration purposes.
 *
 * Mirrors barcode display concepts adapted to PHP with wither-style immutable setters.
 */
final class Barcode implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $sizerHeight = null;

    /**
     * Bar thickness characters (narrow to wide).
     */
    private const BAR_NARROW = '▏';
    private const BAR_MEDIUM = '▎';
    private const BAR_WIDE = '▍';
    private const SPACE = ' ';

    /**
     * Ceiling on the number of bar rows. The render cost is (content length ×
     * height) string appends, so an uncapped withHeight() let one knob turn a
     * short SKU into a megabyte of output per repaint (finding
     * sugar-dashboard-259). Clamped at the door, like the QRCode grid cap
     * beside it.
     */
    private const MAX_HEIGHT = 256;

    /**
     * Ceiling on the encoded payload, in bytes. Past this the pattern is
     * already wider than any scanner window; the cap refuses the pathological
     * request rather than the realistic one (finding sugar-dashboard-259).
     */
    private const MAX_CONTENT = 512;

    /**
     * Memo for the last full render of THIS instance — the encode is
     * deterministic in content, so a repaint of an unchanged bar rebuilt
     * identical bytes (finding sugar-dashboard-259). Immutability makes the
     * memo safe: withers hand out fresh objects.
     */
    private ?string $renderMemoKey = null;

    private ?string $renderMemo = null;

    /**
     * @internal test seam — counts real render builds, never production logic.
     */
    private static int $renderBuilds = 0;

    /**
     * Sample patterns for character encoding (simplified Code128-like).
     */
    private const PATTERNS = [
        '0' => 'nNwW',
        '1' => 'nNwW',
        '2' => 'nNwW',
        '3' => 'nNwW',
        '4' => 'nNwW',
        '5' => 'nNwW',
        '6' => 'nNwW',
        '7' => 'nNwW',
        '8' => 'nNwW',
        '9' => 'nNwW',
        'A' => 'NnWw',
        'B' => 'NnWw',
        'C' => 'NnWw',
    ];

    private readonly string $content;
    private readonly int $height;

    public function __construct(
        string $content,
        int $height = 3,
        private readonly bool $showText = true,
        private readonly ?Color $barColor = null,
    ) {
        // One choke for both ceilings: new(), withContent() and withHeight()
        // all rebuild through here, so no caller can smuggle a payload past
        // the caps. Only the ceilings clamp — a zero or negative height still
        // paints what it always painted.
        $this->content = strlen($content) > self::MAX_CONTENT ? substr($content, 0, self::MAX_CONTENT) : $content;
        $this->height = min(self::MAX_HEIGHT, $height);
    }

    /**
     * Create a new barcode with default styling.
     */
    public static function new(string $content): self
    {
        return new self(
            content: $content,
            height: 3,
            showText: true,
            barColor: Color::hex('#000000'),
        );
    }

    /**
     * Set the allocated dimensions for this barcode.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->sizerHeight = $height;
        return $clone;
    }

    /**
     * Encode content into bar patterns.
     */
    private function encodeContent(string $content): string
    {
        $encoded = '';
        $hash = crc32($content);

        // Generate bar pattern based on content
        $patternLength = strlen($content) * 3 + 2; // Start + chars + stop
        for ($i = 0; $i < $patternLength; $i++) {
            $seed = ($hash + $i * 17) % 100;
            if ($seed < 30) {
                $encoded .= 'n'; // Narrow bar
            } elseif ($seed < 60) {
                $encoded .= 'N'; // Narrow space
            } elseif ($seed < 80) {
                $encoded .= 'w'; // Wide bar
            } else {
                $encoded .= 'W'; // Wide space
            }
        }

        return $encoded;
    }

    /**
     * Render a single bar of the specified thickness.
     */
    private function renderBar(string $type, ColorProfile $profile): string
    {
        $char = match ($type) {
            'n' => self::BAR_NARROW,
            'w' => self::BAR_WIDE,
            default => self::BAR_MEDIUM,
        };

        if ($this->barColor !== null) {
            return $this->barColor->toFg($profile) . $char;
        }

        return $char;
    }

    /**
     * Render a space.
     */
    private function renderSpace(string $type): string
    {
        // Use different space widths for narrow vs wide
        return match ($type) {
            'n' => ' ',
            'N' => '  ',
            'w' => '   ',
            'W' => '    ',
            default => ' ',
        };
    }

    /**
     * Render the barcode.
     */
    public function render(): string
    {
        // ColorMode::profile() used to be read once per bar element; it is a
        // pure accessor, so one read per paint covers every leg below
        // (finding sugar-dashboard-259).
        $profile = ColorMode::profile();

        // Emptiness of the SGR is not a proxy for "no color": a degraded
        // profile can emit an empty sequence for a set color, and the reset
        // legs below still have to fire.
        $tinted = $this->barColor !== null;
        $barFg = $tinted ? $this->barColor->toFg($profile) : '';
        $memoKey = $this->content . "\0" . $this->height . "\0" . ($this->showText ? '1' : '0')
            . "\0" . $barFg . "\0" . $profile->name;
        if ($this->renderMemo !== null && $this->renderMemoKey === $memoKey) {
            return $this->renderMemo;
        }

        self::$renderBuilds++;

        $encoded = $this->encodeContent($this->content);

        // Render bars based on pattern
        $barRows = [];
        $elements = strlen($encoded);
        for ($i = 0; $i < $elements; $i++) {
            $type = $encoded[$i];
            if (strpos('nNwW', $type) !== false) {
                $isBar = ctype_lower($type);
                $thickness = strtolower($type);

                if ($isBar) {
                    $barRows[] = $this->renderBar($thickness, $profile);
                } else {
                    $barRows[] = $this->renderSpace($thickness);
                }
            }
        }

        // Build the barcode lines. Every row is the same element run plus the
        // trailing reset, so the row is assembled once and repeated.
        $barLine = implode('', $barRows) . ($tinted ? Ansi::reset() : '');
        $result = $this->height > 0 ? str_repeat($barLine . "\n", $this->height) : '';

        // Add text label below if enabled
        if ($this->showText) {
            $result .= $barFg . $this->content . ($tinted ? Ansi::reset() : '');
        }

        $this->renderMemoKey = $memoKey;
        $this->renderMemo = rtrim($result, "\n");

        return $this->renderMemo;
    }

    /**
     * Calculate the natural dimensions of this barcode.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = strlen($this->content) * 8; // Approximate width
        $height = $this->height + ($this->showText ? 1 : 0);
        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the barcode height (in character rows).
     *
     * The floor is this wither's; the ceiling is the constructor's, so a
     * pathological row count is refused down to MAX_HEIGHT before render()
     * ever multiplies it against the payload.
     */
    public function withHeight(int $height): self
    {
        $next = new self(
            content: $this->content,
            height: max(1, $height),
            showText: $this->showText,
            barColor: $this->barColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Show or hide the text label.
     */
    public function withShowText(bool $show): self
    {
        $next = new self(
            content: $this->content,
            height: $this->height,
            showText: $show,
            barColor: $this->barColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the bar color.
     */
    public function withBarColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            height: $this->height,
            showText: $this->showText,
            barColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set new content.
     */
    public function withContent(string $content): self
    {
        $next = new self(
            content: $content,
            height: $this->height,
            showText: $this->showText,
            barColor: $this->barColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }
}
