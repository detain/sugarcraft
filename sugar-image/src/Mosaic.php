<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use SugarCraft\Image\Concerns\ForceTrueColor;
use SugarCraft\Image\Renderer\AsciiColorMode;
use SugarCraft\Image\Renderer\AsciiRenderer;
use SugarCraft\Image\Renderer\AcceptsOptimization;
use SugarCraft\Image\Renderer\CanvasModeConfigurable;
use SugarCraft\Image\Renderer\ChafaRenderer;
use SugarCraft\Image\Renderer\ConfigFingerprintProvider;
use SugarCraft\Image\Renderer\IncrementalRenderer;
use SugarCraft\Image\Renderer\HalfBlockRenderer;
use SugarCraft\Image\Renderer\Iterm2Renderer;
use SugarCraft\Image\Renderer\KittyRenderer;
use SugarCraft\Image\Renderer\QuarterBlockRenderer;
use SugarCraft\Image\Renderer\Renderer;
use SugarCraft\Image\Renderer\SixelRenderer;
use SugarCraft\Image\Renderer\SymbolMapRenderer;
use SugarCraft\Image\Symbol\CanvasMode;
use SugarCraft\Image\Renderer\WorkFactorConfigurable;
use SugarCraft\Image\Dither;
use SugarCraft\Image\Scale;
use SugarCraft\Image\TmuxPassthrough;
use SugarCraft\Image\Passthrough\PassthroughDecorator;
use SugarCraft\Image\Passthrough\ScreenPassthrough;
use SugarCraft\Image\TmuxPassthroughDecorator;
use SugarCraft\ColorProfile\Probe\TerminalProbe;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\ColorProfile\Probe\Capability as PaletteCapability;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Public facade — the "Picker" from ratatui-image.
 *
 * Probe the terminal once at startup, cache the protocol + font size,
 * then mint renderers from a single state object. All rendering
 * routes through a {@see Renderer} instance.
 *
 * Usage:
 *
 * ```php
 * $mosaic = Mosaic::probe();          // detect best protocol
 * $ansi   = $mosaic->render($image, width: 40, height: 20);
 *
 * $mosaic = Mosaic::halfBlock();      // force half-block
 * $mosaic = Mosaic::sixel();
 * $mosaic = Mosaic::kitty();
 * $mosaic = Mosaic::iterm2();
 * ```
 */
final class Mosaic implements IncrementalRenderer
{
    /**
     * Approximate height:width ratio of a terminal cell (cells are ~twice as
     * tall as they are wide in a typical monospace font). Used by cover scaling
     * to crop to the cell box's true display aspect rather than treating cells
     * as square, and — through {@see CellGeometry} — by every auto-height
     * derivation, so the cover path and the aspect path cannot disagree.
     */
    private const CELL_ASPECT = CellGeometry::DEFAULT_CELL_ASPECT;

    /**
     * Height sentinel for {@see poster()}/{@see posterAsync()}/{@see posterFile()}
     * cache keys when the caller lets the aspect ratio derive the cell height —
     * the key must still be a stable integer.
     */
    private const AUTO_HEIGHT = -1;

    public function __construct(
        private readonly Renderer $renderer,
        private readonly Capability $capability,
        private readonly ?int $forcedWidth,
        private readonly ?int $forcedHeight,
        private readonly ?Scale $scale,
        /**
         * {@See Optimization} mask (Optimization::bits() fold).
         * 0 = None = every historical byte stream; a mask with
         * RepeatCells is handed to cell-mosaic backends through
         * {@see AcceptsOptimization} and always rides the poster cache key,
         * so a same-protocol mosaic never cross-serves optimised bytes.
         */
        private readonly int $optimizations = 0,
    ) {}

    /**
     * Probe the terminal and pick the best available protocol.
     *
     * Full capability resolution every call: environment variables, DA1
     * sixel query and XTWINOPS font-size probing via {@see Detect::probe()}.
     * Wrap in {@see Detect::cached()} at the application boundary when the
     * TTY round-trips should happen exactly once per process.
     *
     * Mirrors charmbracelet/x/mosaic Detect+best-backend selection.
     */
    public static function probe(): self
    {
        // Use Detect::probe() for full capability resolution including
        // DA1 querying (sixel) and XTWINOPS font-size probing.
        return self::fromCapability(Detect::probe());
    }

    /**
     * Memoised {@see auto()} answer for this process; null until the first call.
     */
    private static ?self $autoMemo = null;

    /**
     * Pick the best renderer from environment variables alone.
     *
     * The env stage of {@see auto()} without the tty: no query bytes, no
     * timeouts, no palette probe, and no tmux `allow-passthrough` toggle (that
     * toggle is a tmux process, which this pure entry point must not spawn).
     * Inside tmux the passthrough envelope is still applied, so the bytes
     * match what the probed path would emit for the same terminal. The toggle
     * is left as the user set it: tmux defaults `allow-passthrough` to off, and
     * with it off tmux discards every pixel frame without an error. Callers
     * that need the toggle flipped should use {@see probe()} or {@see auto()}.
     * A Kitty env claim is not enough here: {@see Detect::fromEnv()} reports
     * it unconfirmed, so this never picks the Kitty renderer from TERM alone.
     *
     * @param array<string,string>|null $env  null reads the process environment
     */
    public static function fromEnv(?array $env = null): self
    {
        return self::fromCapability(Detect::fromEnv($env), ensureTmux: false);
    }

    /**
     * Auto-detect the best renderer.
     *
     * NEVER throws: every failure route lands on a renderer, because the
     * text tier is always available. This is the safe, user-friendly entry
     * point for new users.
     *
     * Detection strategy: one path, two stages.
     *
     *  1. {@see Detect::probe()} is the authoritative stage — environment
     *     variables plus DA1/XTWINOPS TTY queries. If it identifies any
     *     graphics protocol (Kitty, iTerm2, Sixel) that answer wins. Chafa
     *     is NOT part of this stage: its capability slot is set only by
     *     {@see Capability::universal()}, so the chafa tier is reachable
     *     through {@see self::chafa()} or fromModeString('chafa'), never
     *     through auto-detection.
     *  2. Only when Detect finds no graphics protocol at all does the
     *     explicit fallback run: sugar-colorprofile's {@see TerminalProbe}
     *     environment-derived {@see ProbeReport}, which can still spot a
     *     Kitty-keyboard- or iTerm2-advertising terminal Detect's env table
     *     missed. Its result feeds the same {@see self::fromCapability()}
     *     selection; if the report yields nothing either, the Detect
     *     snapshot stands and the text tier is chosen — the symbol-map
     *     renderer on the terminal's Unicode coverage, HalfBlock only when
     *     the text-availability slot is off itself.
     *
     * Precedence: kitty → iterm2 → sixel → chafa (explicit opt-in only) →
     * symbols → halfblock. Symbols, not HalfBlock, is the practical floor:
     * a probed text-capable terminal always lands one rung above it.
     *
     * Memoised per process: the first call probes and later calls return the
     * same instance. {@see self::resetAutoMemo()} forces the next call to probe
     * again ({@see Detect::reset()} clears it too). {@see self::probe()} is not
     * memoised.
     *
     * @see Mosaic::diagnose() for structured probe report
     * @see Detect::probe() for the primary TTY-probing implementation
     */
    public static function auto(): self
    {
        return self::$autoMemo ??= self::autoProbe();
    }

    /**
     * Forget the memoised {@see auto()} result, so the next call probes the
     * terminal again. For tests and for an application that changed terminal
     * (a reattached multiplexer, say); the probe itself is the expensive part.
     */
    public static function resetAutoMemo(): void
    {
        self::$autoMemo = null;
    }

    /**
     * The uncached {@see auto()} body: one Detect::probe(), then the palette
     * fallback only when that found no graphics protocol.
     */
    private static function autoProbe(): self
    {
        try {
            $cap = Detect::probe();
        } catch (\Throwable) {
            // Detect::probe() is documented never to throw; this belt keeps
            // auto()'s own never-throws contract if that guarantee regresses.
            $cap = null;
        }

        if ($cap !== null && self::hasGraphicsProtocol($cap)) {
            return self::fromCapability($cap);
        }

        // No graphics protocol found by the authoritative stage — consult
        // sugar-colorprofile's env-derived report as the explicit fallback.
        return self::autoFromPalette($cap ?? Capability::unknown());
    }

    /**
     * Run the terminal capability probe and return a structured report.
     *
     * Useful for debugging: "why is my terminal not rendering Sixel?"
     *
     * @see TerminalProbe::run()
     */
    public static function diagnose(): ProbeReport
    {
        return TerminalProbe::run();
    }

    /**
     * Explicit fallback detection via sugar-colorprofile's TerminalProbe.
     *
     * Only consulted when {@see Detect::probe()} identified no graphics
     * protocol. The palette report can still see iTerm2 environment
     * advertisements Detect's env table misses. It is never a Kitty source:
     * its Kitty keyboard flag comes from TERM alone, and a Kitty graphics
     * claim needs the APC `a=q` reply that Detect already asked for (P1-13b).
     * Anything else keeps the Detect snapshot (whose bestBackend lands on the
     * Symbols rung).
     * Consumer wire: the rebuilt capabilities inherit the snapshot's
     * probed OSC 10/11 default colours — dropping them used to hand the
     * terminal a colour-blind text fallback two rungs down the ladder.
     */
    private static function autoFromPalette(Capability $fallbackCap): self
    {
        try {
            $report = TerminalProbe::run();
        } catch (\Throwable) {
            // TerminalProbe itself threw — keep the Detect snapshot.
            return self::fromCapability($fallbackCap);
        }

        // iTerm2 inline image support.
        if ($report->has(PaletteCapability::ITerm2)) {
            return self::fromCapability(
                Capability::iterm2($fallbackCap->cellSize, $fallbackCap->inTmux)
                    ->withDefaultColors($fallbackCap->defaultFg, $fallbackCap->defaultBg)
                    ->withTerminalFacts($fallbackCap->quirks, $fallbackCap->passthroughMode),
            );
        }

        return self::fromCapability($fallbackCap);
    }

    /** Force the Kitty graphics-protocol renderer. */
    public static function kitty(): self
    {
        return new self(
            new KittyRenderer(),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /** Force the iTerm2 / WezTerm inline-image renderer. */
    public static function iterm2(): self
    {
        return new self(
            new Iterm2Renderer(),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /** Force the half-block Unicode renderer (always available). */
    public static function halfBlock(): self
    {
        return new self(
            new HalfBlockRenderer(),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /** Force the quarter-block Unicode renderer (higher density than half-block). */
    public static function quarterBlock(): self
    {
        return new self(
            new QuarterBlockRenderer(),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /**
     * Force the ASCII / ANSI character-ramp renderer (one pixel per cell).
     *
     * ```php
     * $mosaic = Mosaic::ascii();                            // monochrome chars
     * $mosaic = Mosaic::ascii(AsciiColorMode::Ansi16);      // 16-colour chars
     * $mosaic = Mosaic::ascii(AsciiColorMode::Ansi256);     // 256-colour chars
     * $mosaic = Mosaic::ascii(AsciiColorMode::TrueColor);   // 24-bit-colour chars
     * ```
     */
    public static function ascii(AsciiColorMode $color = AsciiColorMode::Mono): self
    {
        return new self(
            new AsciiRenderer($color),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /**
     * Force the Sixel renderer with an optional dither algorithm.
     *
     * ```php
     * $mosaic = Mosaic::sixel();                        // Floyd–Steinberg (default)
     * $mosaic = Mosaic::sixel(Dither::Stucki);          // Stucki dithering
     * $mosaic = Mosaic::sixel(Dither::None);            // no dithering
     * $mosaic = Mosaic::sixel(Dither::Ordered, intensity: 0.5); // half-strength ordered bias
     * ```
     *
     * $intensity threads through to the renderer's dither bias
     * (null = chafa config default 1.0 — the byte-frozen legacy shape).
     * The palette budget has no factory dial: tune it through the
     * builder ({@see MosaicBuilder::withSixelMaxColors()} /
     * {@see MosaicBuilder::withSixelIntensity()}), which applies in any
     * call order and honours explicit or auto-detected Sixel backends.
     */
    public static function sixel(Dither $dither = Dither::FloydSteinberg, ?float $intensity = null): self
    {
        return new self(
            new SixelRenderer($dither, intensity: $intensity),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /**
     * Force the Chafa renderer with optional CLI options.
     *
     * ```php
     * $mosaic = Mosaic::chafa();                        // 256 colors (default)
     * $mosaic = Mosaic::chafa('--colors=16', '--work=n'); // custom options
     * ```
     *
     * @param string ...$options  Chafa CLI options
     *
     * The chafa binary itself is located by {@see ChafaRenderer}'s gated
     * discovery ({@see \SugarCraft\Image\Renderer\ChafaBinary}): absolute
     * roster or explicit SUGAR_IMAGE_CHAFA override — never a bare PATH
     * lookup. Unresolved means the tier degrades like a missing install.
     */
    public static function chafa(string ...$options): self
    {
        if ($options === []) {
            $options = ['--colors=256'];
        }

        return new self(
            new ChafaRenderer($options),
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /**
     * Force the coverage-class symbol-map renderer.
     *
     * Unicode braille/sextant/octant/block glyphs plus Hamming-distance
     * candidate search — pure inline SGR text, so the backend is always
     * available. The auto() ladder seats it BELOW the chafa shell
     * rung and ABOVE the HalfBlock fallback; explicit halfBlock() and
     * fromModeString('halfblock') selection is untouched. The canvas rung
     * and work factor ride the palette and candidate-budget dials; $symbols is chafa's
     * `--symbols=` selector expression selecting the
     * glyph corpus — null keeps the byte-frozen default corpus.
     */
    public static function symbols(
        CanvasMode $canvas = CanvasMode::TrueColor,
        float $workFactor = SymbolMapRenderer::DEFAULT_WORK_FACTOR,
        ?string $symbols = null,
    ): self {
        $renderer = (new SymbolMapRenderer())
            ->withCanvasMode($canvas)
            ->withWorkFactor($workFactor);

        if ($symbols !== null) {
            $renderer = $renderer->withSymbolSelectors($symbols);
        }

        return new self(
            $renderer,
            Capability::universal(),
            null,
            null,
            null,
        );
    }

    /**
     * Switch the colour canvas when the active backend is a
     * text-tier renderer that speaks {@see CanvasModeConfigurable}
     * (SymbolMapRenderer, QuarterBlockRenderer — also through a
     * passthrough envelope); returns the same instance otherwise.
     */
    public function withCanvasMode(CanvasMode $canvasMode): self
    {
        $envelope = $this->renderer instanceof PassthroughDecorator ? $this->renderer : null;
        $renderer = $envelope?->inner() ?? $this->renderer;

        if (!$renderer instanceof CanvasModeConfigurable) {
            return $this;
        }

        $configured = $renderer->withCanvasMode($canvasMode);

        return new self(
            $envelope !== null ? $envelope->decorate($configured) : $configured,
            $this->capability,
            $this->forcedWidth,
            $this->forcedHeight,
            $this->scale,
            $this->optimizations,
        );
    }

    /**
     * Select the symbol corpus with chafa's `--symbols=`
     * tag grammar when the active backend is the symbol-map renderer
     * (also through a passthrough envelope); same instance otherwise.
     * An invalid expression throws — never a silently empty corpus.
     */
    public function withSymbolSelectors(string $selectors): self
    {
        $envelope = $this->renderer instanceof PassthroughDecorator ? $this->renderer : null;
        $renderer = $envelope?->inner() ?? $this->renderer;

        if (!$renderer instanceof SymbolMapRenderer) {
            return $this;
        }

        $configured = $renderer->withSymbolSelectors($selectors);

        return new self(
            $envelope !== null ? $envelope->decorate($configured) : $configured,
            $this->capability,
            $this->forcedWidth,
            $this->forcedHeight,
            $this->scale,
            $this->optimizations,
        );
    }

    /**
     * Forward chafa's --work dial when the active backend
     * speaks {@see WorkFactorConfigurable}; same instance otherwise.
     */
    public function withWorkFactor(float $workFactor): self
    {
        $envelope = $this->renderer instanceof PassthroughDecorator ? $this->renderer : null;
        $renderer = $envelope?->inner() ?? $this->renderer;

        if (!$renderer instanceof WorkFactorConfigurable) {
            return $this;
        }

        $configured = $renderer->withWorkFactor($workFactor);

        return new self(
            $envelope !== null ? $envelope->decorate($configured) : $configured,
            $this->capability,
            $this->forcedWidth,
            $this->forcedHeight,
            $this->scale,
            $this->optimizations,
        );
    }

    /**
     * Return a new Mosaic with a different dither algorithm.
     * Only meaningful when the current renderer is a SixelRenderer (also
     * through a passthrough envelope); returns the same instance
     * otherwise.
     */
    public function withDither(Dither $dither): self
    {
        if ($this->renderer instanceof PassthroughDecorator) {
            $inner = $this->renderer->inner();

            return $inner instanceof SixelRenderer
                ? new self($this->renderer->decorate($inner->withDither($dither)), $this->capability, $this->forcedWidth, $this->forcedHeight, $this->scale, $this->optimizations)
                : $this;
        }

        if ($this->renderer instanceof SixelRenderer) {
            return new self($this->renderer->withDither($dither), $this->capability, $this->forcedWidth, $this->forcedHeight, $this->scale, $this->optimizations);
        }

        return $this;
    }

    /**
     * Whether the live backend hears the dither dial at all
     * ({@see withDither()} and the builder's dither/sixel dials take
     * effect). Answered through a passthrough envelope.
     */
    public function acceptsDither(): bool
    {
        return $this->tunableRenderer() instanceof SixelRenderer;
    }

    /**
     * Whether the live backend speaks {@see CanvasModeConfigurable}
     * — i.e. {@see withCanvasMode()} has an ear.
     */
    public function acceptsCanvasMode(): bool
    {
        return $this->tunableRenderer() instanceof CanvasModeConfigurable;
    }

    /**
     * Whether the live backend speaks {@see WorkFactorConfigurable}
     * — i.e. {@see withWorkFactor()} has an ear.
     */
    public function acceptsWorkFactor(): bool
    {
        return $this->tunableRenderer() instanceof WorkFactorConfigurable;
    }

    /**
     * Whether the live backend is the symbol-map renderer whose
     * chafa `--symbols=` corpus {@see withSymbolSelectors()} selects.
     */
    public function acceptsSymbolSelectors(): bool
    {
        return $this->tunableRenderer() instanceof SymbolMapRenderer;
    }

    /**
     * The dial categories the live backend cannot hear, in the fixed
     * order dither, canvasMode, workFactor, symbolSelectors. The tuning
     * doors are silent no-ops on backends without an ear (the
     * silence-law of this facade); this is their consultation surface —
     * a doctor panel or the candy-code route asks which knobs would be
     * ignored BEFORE offering them, instead of letting a user tune a
     * dead dial. An empty list means every dial is live.
     *
     * @return list<string>
     */
    public function ignoredDials(): array
    {
        $ignored = [];

        if (!$this->acceptsDither()) {
            $ignored[] = 'dither';
        }

        if (!$this->acceptsCanvasMode()) {
            $ignored[] = 'canvasMode';
        }

        if (!$this->acceptsWorkFactor()) {
            $ignored[] = 'workFactor';
        }

        if (!$this->acceptsSymbolSelectors()) {
            $ignored[] = 'symbolSelectors';
        }

        return $ignored;
    }

    /**
     * The renderer the tuning dials address: the live one, unwrapped
     * through a passthrough envelope exactly as the with* doors see it.
     */
    private function tunableRenderer(): Renderer
    {
        return $this->renderer instanceof PassthroughDecorator
            ? $this->renderer->inner()
            : $this->renderer;
    }

    /**
     * Return a new Mosaic configured with optimization levels
     * (chafa CHAFA_OPTIMIZATIONS ladder parity).
     *
     * ```php
     * $mosaic = Mosaic::halfBlock()->withOptimization(Optimization::RepeatCells);
     * ```
     *
     * The mask folds via {@see Optimization::bits()}. The call REPLACES the
     * mask with the bits of THIS invocation — chains do not accumulate;
     * the last call wins. Semantics per level:
     *  - ReuseAttributes (1) is DOCUMENTARY on this port: the streaming
     *    pen-delta emitter shipped with the streaming rewrite is unconditional, so the
     *    flag changes no bytes and None cannot turn the delta off — that is
     *    the level-1-vs-level-4 split, stated honestly instead of wiring a
     *    second literal-emitter mode nobody asked for.
     *  - RepeatCells (4) is the byte-changing level: cell-mosaic backends
     *    (half/quarter block, ASCII — the renderers implementing
     *    {@see AcceptsOptimization}) coalesce identical-glyph runs under an
     *    unchanged pen into `ESC[count b`, gated by
     *    {@see \SugarCraft\CellBuffer\Support\RepeatGate::worth()} AND
     *    {@see Detect::supportsRepeat()}. Pixel-protocol backends (sixel/
     *    kitty/iterm2/chafa) carry no cell stream to coalesce: the mask
     *    still rides their poster cache key but emits nothing.
     *
     * Default (Optimization::None, mask 0) is byte-frozen: every existing
     * golden pins it.
     */
    public function withOptimization(Optimization ...$levels): self
    {
        $mask = Optimization::bits(...$levels);

        $renderer = $this->renderer;
        if ($renderer instanceof PassthroughDecorator) {
            $inner = $renderer->inner();
            if ($inner instanceof AcceptsOptimization) {
                $renderer = $renderer->decorate($inner->withOptimizations($mask));
            }
        } elseif ($renderer instanceof AcceptsOptimization) {
            $renderer = $renderer->withOptimizations($mask);
        }

        return new self($renderer, $this->capability, $this->forcedWidth, $this->forcedHeight, $this->scale, $mask);
    }

    /** The currently configured {@see Optimization} mask (0 = None). */
    public function optimizations(): int
    {
        return $this->optimizations;
    }

    /**
     * Expose the detected capability snapshot.
     */
    public function capability(): Capability
    {
        return $this->capability;
    }

    /**
     * Stable backend name: 'sixel' | 'kitty' | 'iterm2' | 'halfblock' | 'quarterblock' | 'ascii' | 'chafa' | 'symbols'.
     * This slot names the PROTOCOL only. The three AsciiRenderer
     * colour arms all report 'ascii' here — pair with {@see modeDetail()}
     * wherever the encoded bytes must be told apart.
     */
    public function protocol(): string
    {
        return $this->renderer->name();
    }

    /**
     * Extra discriminator for when {@see protocol()} alone does not
     * identify the encoded bytes. AsciiRenderer has four colour
     * arms behind one protocol name, so an Ansi16/Ansi256/TrueColor ascii mosaic
     * reports its {@see AsciiColorMode} value ('ansi16'/'ansi256'/'truecolor')
     * here; every other renderer — and the Mono ascii arm, whose protocol
     * name already is its mode value — reports null. A passthrough-decorated
     * mosaic answers for its inner renderer, the same way the decorator's
     * 'tmux(<inner>)'/'screen(<inner>)' name does.
     */
    public function modeDetail(): ?string
    {
        $renderer = $this->renderer instanceof PassthroughDecorator
            ? $this->renderer->inner()
            : $this->renderer;

        if (!$renderer instanceof AsciiRenderer) {
            return null;
        }

        $mode = $renderer->colorMode();

        return $mode === AsciiColorMode::Mono ? null : $mode->value;
    }

    /**
     * The renderer this mosaic encodes through (tmux decorator included
     * when the terminal runs under tmux).
     */
    public function renderer(): Renderer
    {
        return $this->renderer;
    }

    /**
     * All protocols supported by this library, in preferred order.
     *
     * Use {@see Mosaic::auto()} to probe the terminal and pick the best one,
     * or pick explicitly with {@see Mosaic::kitty()}, {@see Mosaic::sixel()}, etc.
     *
     * @return list<string>
     */
    public static function supportedProtocols(): array
    {
        return ['kitty', 'sixel', 'iterm2', 'halfblock', 'quarterblock', 'ascii', 'chafa', 'symbols'];
    }

    /**
     * True if {@see render()} produces inline cell text that can be placed
     * directly in a text frame (half/quarter-block, ASCII); false for a
     * pixel-graphics blob (Sixel/Kitty/iTerm2) that must be painted as an
     * out-of-band overlay. See {@see Renderer::isInline()}.
     */
    public function isInline(): bool
    {
        return $this->renderer->isInline();
    }

    /**
     * Best-effort font-size derived from capability detection.
     * Returns null if font-size probing hasn't been implemented yet.
     *
     * @return array{cellWidth:int,cellHeight:int}|null
     */
    public function fontSize(): ?array
    {
        $cs = $this->capability->cellSize;
        if ($cs === null) {
            return null;
        }
        return ['cellWidth' => $cs->cellWidth, 'cellHeight' => $cs->cellHeight];
    }

    /**
     * The configured scale mode, or null for the default (Fit).
     */
    public function scale(): ?Scale
    {
        return $this->scale;
    }

    /**
     * Render the image to ANSI bytes at the given cell dimensions.
     *
     * When `$width` is omitted the default cell box configured through
     * {@see MosaicBuilder::withResize()} applies as a unit — its width, and its
     * height unless `$height` is given. An explicit `$width` means the caller is
     * sizing the render, so a null `$height` then derives from the aspect ratio
     * exactly as on a Mosaic built without a default box.
     *
     * @param ImageSource $image  Source image
     * @param int|null    $width  Width in terminal cells (the builder's default
     *                            box width when null)
     * @param int|null    $height Height in terminal cells
     *                            (auto-derived from aspect ratio when null)
     * @return string             Raw ANSI escape bytes
     * @throws \InvalidArgumentException when `$width` is null and no default
     *                                   cell box was configured, or when an
     *                                   explicit `$width`/`$height` is <= 0
     */
    public function render(ImageSource $image, ?int $width = null, ?int $height = null): string
    {
        [$image, $w, $h] = $this->resolveRenderBox($image, $width, $height);

        return $this->renderer->render($image, $w, $h);
    }

    /**
     * Row-lazy twin of {@see render()}: the SAME scale pipeline runs up
     * front (including its throws), then the encoded bytes arrive as
     * append-order chunks whose concatenation is exactly what render()
     * would have returned.
     *
     * When the tier underneath speaks {@see IncrementalRenderer} natively
     * (Kitty, Sixel, HalfBlock) its chunks pass straight through, so a
     * {@see PacedAsyncRenderer} pumping this seam yields the loop between
     * real encode units. When it does not (chafa's child stream, the ASCII
     * tiers, a passthrough decorator) the whole encode lands as ONE chunk
     * — the interface contract's "heavy stages happen at the first slice"
     * clause honoured by the degenerate route: no pacing benefit, no
     * behavioural surprise, bytes identical to render().
     *
     * @return \Generator<int, string>
     * @throws \InvalidArgumentException the same width/height refusals as render()
     */
    public function renderRows(ImageSource $image, int $width, ?int $height = null): \Generator
    {
        [$image, $w, $h] = $this->resolveRenderBox($image, $width, $height);

        if ($this->renderer instanceof IncrementalRenderer) {
            yield from $this->renderer->renderRows($image, $w, $h);

            return;
        }

        yield $this->renderer->render($image, $w, $h);
    }

    /**
     * The width-forcing and scale pre-pass shared by render() and
     * renderRows() — ONE pipeline, two doors, zero drift possible.
     *
     * @return array{0: ImageSource, 1: int, 2: ?int} final image, cell width, cell height
     */
    private function resolveRenderBox(ImageSource $image, ?int $width, ?int $height): array
    {
        if ($width === null) {
            if ($this->forcedWidth === null) {
                throw new \InvalidArgumentException(Lang::t('mosaic.no_render_width'));
            }
            $width = $this->forcedWidth;
            $height ??= $this->forcedHeight;
        }

        // An explicit box is never silently truncated. A zero or negative
        // width used to decay to a 1-column sliver at this very line —
        // a caller whose terminal measured zero columns (the candy-code
        // pane route finding 037 names) got a confident single-column
        // rendering instead of a loud refusal, and a bogus height rode
        // down the scale pipeline unchecked. Same refusal grammar as the
        // missing-width throw; null (ask-for-the-default) still falls back.
        if ($width <= 0) {
            throw new \InvalidArgumentException(
                Lang::t('mosaic.invalid_render_width', ['width' => $width])
            );
        }

        if ($height !== null && $height <= 0) {
            throw new \InvalidArgumentException(
                Lang::t('mosaic.invalid_render_height', ['height' => $height])
            );
        }

        $w = $width;
        $h = $height;

        // Apply scale transformation before rendering.
        if ($this->scale !== null) {
            // For Fit mode: derive cell height from aspect ratio first so
            // applyScale computes the right crop/resize target.
            // For None mode with null height: use source native dimensions
            // (no letterboxing/scaling).
            // Other modes: compute cell height the same way.
            if ($h === null) {
                $h = CellGeometry::heightCells($w, $image->aspectRatio());
            }

            // None: use the source's native size when no explicit height was given —
            // but never a cell box WIDER than the caller asked for. The native size is
            // in PIXELS; handing it on as a cell count unclamped let a 5000 px source
            // asked for at 40 cells render 5000 cells wide, and pixel renderers then
            // multiply cells by the font cell size (Sixel: 10×20 px), turning an
            // in-budget image into a multi-GB canvas allocation.
            if ($this->scale === Scale::None && $height === null) {
                $w = min($image->width, $w);
                $h = $w === $image->width ? $image->height : CellGeometry::heightCells($w, $image->aspectRatio());
            }

            [$image, $boxIsFinal] = $this->applyScale($image, $w, $h);
            // Cover modes (Fill/Crop) keep their cropped full-resolution image and
            // render exactly $w×$h cells, so the explicit height is preserved, as
            // does the centred pad canvas of a refused ShrinkToFit upscale (the pad-canvas
            // fix). The other modes resized the image to fit, so
            // re-derive height from its (now-final) aspect ratio.
            if (!$boxIsFinal && $this->scale !== Scale::Fill && $this->scale !== Scale::Crop) {
                $h = null;
            }
        }

        return [$image, $w, $h];
    }

    /**
     * Apply the configured scale mode to the image.
     *
     * @return array{0: ImageSource, 1: bool} The (possibly transformed) image
     *         and whether the cell box is now final — true for the centred
     *         pad canvas of a refused ShrinkToFit upscale, where re-deriving
     *         the height from the image aspect would undo the padding (pad-canvas
     * fix).
     */
    private function applyScale(ImageSource $image, int $cellW, int $cellH): array
    {
        $cover = $this->scale === Scale::Fill || $this->scale === Scale::Crop;

        // A terminal cell is about CELL_ASPECT× taller than it is wide. Cover
        // modes therefore crop to the cell box's *display* aspect (cellW : cellH·
        // CELL_ASPECT), not to cellW:cellH — otherwise a portrait poster is
        // squashed into a near-square crop. The renderer's own sub-pixel grid
        // (half-block cellH·2, quarter-block cellH·2, sixel cellH·fontH) lines up
        // with this, so the result is undistorted.
        $cropCellH = $cover ? (int) round($cellH * self::CELL_ASPECT) : $cellH;

        $dims = $this->scale->computeDimensions($image->width, $image->height, $cellW, $cropCellH);

        // Pad-canvas fix: ShrinkToFit refuses the upscale in the factor math,
        // but without a pad canvas the refusal re-happens one layer down — the
        // render() aspect re-derivation hands the native-size image plus the FULL
        // cell box to the renderer, and PixelGrid/resample fills rescale it to
        // fill anyway (measured pre-fix: 40×40 → 80×80 under ShrinkToFit was
        // byte-identical to Fit). Honour the mode here: paste the image at its
        // native pixels, centred, on a box-sized transparent canvas so every
        // renderer sees a blank remainder instead of an upscale.
        //
        // QuarterBlockRenderer is excluded because it cannot represent a blank:
        // PixelGrid::fromGdQuarter reads RGB only (always-coloured quads), so a
        // transparent pad would paint as black cells — a false image, not a
        // blank. The quarter tier keeps Fit-shaped output until nullable quads
        // land (disclosed follow-up). Half-block/ASCII render fully
        // transparent cells as blanks, and the alpha protocols (Sixel/Kitty/
        // iTerm2) composite the transparent pad on the terminal background.
        if ($this->scale === Scale::ShrinkToFit
            && $image->width <= $cellW && $image->height <= $cellH
            && !$this->renderer instanceof QuarterBlockRenderer
        ) {
            return [$this->paddedToFitCanvas($image, $cellW, $cellH), true];
        }

        // No transformation needed — return original.
        if ($dims['srcX'] === 0 && $dims['srcY'] === 0
            && $dims['srcW'] === $image->width && $dims['srcH'] === $image->height
            && $dims['dstW'] === $image->width && $dims['dstH'] === $image->height
        ) {
            return [$image, false];
        }

        // Apply crop first (if any).
        $img = $image;
        if ($dims['srcW'] < $image->width || $dims['srcH'] < $image->height) {
            $img = $img->crop($dims['srcX'], $dims['srcY'], $dims['srcW'], $dims['srcH']);
        }

        // Cover modes keep FULL resolution: every renderer downsamples the image
        // to its own pixel grid, so pre-resizing to the cell count here would
        // throw away all detail and leave each renderer upscaling a tiny image
        // (the reason posters looked like coarse blocks in every mode). The
        // non-cover modes still resize as the scale dictates.
        if (!$cover && ($dims['dstW'] !== $img->width || $dims['dstH'] !== $img->height)) {
            $img = $img->resize($dims['dstW'], $dims['dstH']);
        }

        return [$img, false];
    }

    /**
     * Build the centred pad canvas for a refused ShrinkToFit upscale: a
     * fully-transparent canvas at the cell box's display-aspect pixel geometry
     * (cellW × round(cellH·CELL_ASPECT) — identical to the half-block sub-pixel
     * grid, proportional for every other renderer), with the image copied 1:1 at
     * its native pixel size — never resampled, never enlarged — floor-centred
     * (extra pad cell goes right/bottom).
     */
    private function paddedToFitCanvas(ImageSource $image, int $cellW, int $cellH): ImageSource
    {
        $canvasH = max(1, (int) round($cellH * self::CELL_ASPECT));
        $padX    = intdiv($cellW - $image->width, 2);
        $padY    = intdiv($canvasH - $image->height, 2);

        $src = @imagecreatefromstring($image->bytes);
        if ($src === false) {
            throw new \RuntimeException(Lang::t('image_source.gd_load_failed_from_string'));
        }
        ForceTrueColor::convert($src);

        $canvas = imagecreatetruecolor($cellW, $canvasH);
        if ($canvas === false) {
            imagedestroy($src);
            throw new \RuntimeException(Lang::t('image_source.gd_create_failed'));
        }

        // Write pixels verbatim (no compositing against the canvas default) and
        // carry alpha through the PNG encode — the pad must survive to the
        // renderer's own decode as fully-transparent.
        imagesavealpha($canvas, true);
        imagealphablending($canvas, false);
        $blank = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($blank === false || imagefill($canvas, 0, 0, $blank) === false) {
            imagedestroy($src);
            imagedestroy($canvas);
            throw new \RuntimeException(Lang::t('image_source.gd_create_failed'));
        }

        imagecopy($canvas, $src, $padX, $padY, 0, 0, $image->width, $image->height);
        imagedestroy($src);

        try {
            // PNG is mandatory regardless of the source container: JPEG cannot
            // carry the transparent pad, and the format field must stay truthful
            // to the bytes (ImageSource::isPng() checks them).
            return ImageSource::fromGd($canvas, 'image/png', $image->maxPixels);
        } finally {
            imagedestroy($canvas);
        }
    }

    /**
     * Builder for fine-grained configuration.
     *
     * ```php
     * $mosaic = Mosaic::builder()
     *     ->withRenderer(new HalfBlockRenderer())
     *     ->withResize(width: 40, height: 20)
     *     ->build();
     * ```
     */
    public static function builder(): MosaicBuilder
    {
        return new MosaicBuilder();
    }

    /**
     * Pick the best available renderer for the given capability snapshot.
     * Precedence: Kitty > iTerm2 > Sixel > Chafa > Symbols > HalfBlock.
     * The Symbols rung is the Unicode coverage tier — plain text,
     * gated on the same text-availability slot HalfBlock rides, but one
     * rung richer; explicit halfBlock()/fromModeString('halfblock')
     * selection is untouched.
     */
    private static function bestBackend(Capability $cap): Renderer
    {
        if ($cap->kitty) {
            return new KittyRenderer();
        }
        if ($cap->iterm2) {
            return new Iterm2Renderer();
        }
        if ($cap->sixel) {
            // The pixel canvas is a whole multiple of the cell size, so a
            // snapshot that carries a probed answer has to hand it over: on a
            // terminal reporting 8×16, the constructor's conventional 10×20
            // paints a 25% oversized frame for that grid. A never-probed
            // snapshot (null) keeps the defaults, and its bytes with them.
            $sixel = $cap->cellSize === null
                ? new SixelRenderer()
                : (new SixelRenderer())->withCellSize(
                    $cap->cellSize->cellWidth,
                    $cap->cellSize->cellHeight,
                );

            // Hand the renderer the quirks verdict whenever the
            // terminal chain was consulted (null = never probed = frozen
            // original behaviour, no parking newline decision taken).
            return $cap->quirks === null ? $sixel : $sixel->withQuirks($cap->quirks);
        }
        if ($cap->chafa) {
            return new ChafaRenderer();
        }
        if ($cap->halfblock) {
            return new SymbolMapRenderer(defaultFg: $cap->defaultFg, defaultBg: $cap->defaultBg);
        }

        return new HalfBlockRenderer();
    }

    /**
     * Whether the snapshot identifies at least one pixel-graphics protocol.
     * HalfBlock alone does not count — it is the universal text fallback.
     */
    private static function hasGraphicsProtocol(Capability $cap): bool
    {
        return $cap->kitty || $cap->iterm2 || $cap->sixel || $cap->chafa;
    }

    /**
     * Mint the mosaic for a capability snapshot: best backend for the
     * detected protocols, plus the passthrough envelope the mux demands —
     * tmux when the env says tmux, GNU Screen when the terminal
     * chain answers screen. Shared by {@see probe()}, {@see auto()} and the
     * palette fallback so every detection path ends in one place.
     */
    private static function fromCapability(Capability $cap, bool $ensureTmux = true): self
    {
        $renderer = self::bestBackend($cap);

        // When running inside tmux, wrap all renderer output in the
        // tmux passthrough envelope so DCS/APC/OSC sequences pass
        // through to the inner terminal.
        if ($cap->inTmux) {
            $renderer = new TmuxPassthroughDecorator($renderer);
        } elseif ($cap->passthroughMode === TermInfo::PASSTHROUGH_SCREEN) {
            // Under GNU Screen the mux is decided by the env chain —
            // the tmux envelope wins when both apply (tmux is the innermost
            // pipe, the chicle term-db posture), and Screen's packetized
            // `ESC P … ESC \` envelope takes the field otherwise.
            $renderer = new ScreenPassthrough($renderer);
        }

        // The envelope only lands if tmux's allow-passthrough toggle
        // is on — flip it transactionally for the process lifetime when a
        // pixel protocol is in play (chicle-options.c:2412-2418 gates the
        // same way; text fallback emits nothing that needs the toggle).
        if ($ensureTmux && $cap->inTmux && self::hasGraphicsProtocol($cap)) {
            TmuxPassthrough::ensure();
        }

        return new self($renderer, $cap, null, null, null);
    }

    /**
     * Set the scale mode for rendering.
     */
    public function withScale(Scale $scale): self
    {
        return new self($this->renderer, $this->capability, $this->forcedWidth, $this->forcedHeight, $scale, $this->optimizations);
    }

    /**
     * Create a memoizing AdaptiveImage for the given source.
     *
     * The returned AdaptiveImage re-encodes on demand using this Mosaic
     * instance (so scale, dither, and tmux wrapping are all applied).
     */
    public function adaptive(ImageSource $image): AdaptiveImage
    {
        return new AdaptiveImage($image, $this);
    }

    /**
     * Render and cache one specific size as a PrecomputedImage.
     */
    public function precompute(ImageSource $image, int $width, ?int $height = null): PrecomputedImage
    {
        return $this->adaptive($image)->precompute(
            $width,
            $height ?? CellGeometry::heightCells($width, $image->aspectRatio()),
        );
    }

    /**
     * Build a Mosaic from a render-mode string.
     *
     * Accepts the vocabulary terminals/apps configure image output with —
     * `auto`, `sixel`, `kitty`, `iterm2`, `halfblock` (aliases `half`,
     * `ansi`), `quarterblock` (alias `quarter`), `ascii`, `ansi16`, `ansi256`,
     * `truecolor`, `chafa`, `symbols` (aliases `symbol`, `sym`) —
     * case-insensitively, whitespace-trimmed.
     * `ansi16`/`ansi256`/`truecolor` select the ASCII ramp renderer tinted with
     * the matching colour mode, mirroring how the client config maps them.
     * Those are INPUT spellings of the 'ascii' protocol's
     * colour arms — {@see modeDetail()} tells them apart; {@see protocol()}
     * answers 'ascii' for all of them.
     *
     * {@see supportedProtocols()} answers the eight backend protocol slots —
     * the count-8 roster pin in MosaicTest polices THAT roster, not this
     * input vocabulary: alias spellings fold into halfblock and
     * quarterblock, and the colour-mode arms fold into 'ascii'.
     *
     * Returns null on an unknown mode so callers can phrase the error in
     * their own words rather than unwinding an exception.
     */
    public static function fromModeString(string $mode, bool $probe = true): ?self
    {
        return match (strtolower(trim($mode))) {
            'auto'         => $probe ? self::auto() : self::fromEnv(),
            'sixel'        => self::sixel(),
            'kitty'        => self::kitty(),
            'iterm2'       => self::iterm2(),
            'halfblock', 'half', 'ansi'  => self::halfBlock(),
            'quarterblock', 'quarter'    => self::quarterBlock(),
            'ascii'        => self::ascii(),
            'ansi16'       => self::ascii(AsciiColorMode::Ansi16),
            'ansi256'      => self::ascii(AsciiColorMode::Ansi256),
            'truecolor'    => self::ascii(AsciiColorMode::TrueColor),
            'chafa'        => self::chafa(),
            'symbols', 'symbol', 'sym' => self::symbols(),
            default        => null,
        };
    }

    /**
     * Fetch a poster image from $url and render it at cell size in one call,
     * consulting and populating an optional on-disk render cache.
     *
     * The synchronous companion of {@see posterAsync()}: fetches through
     * {@see ImageSource::fromUrl()} — so the scheme allow-list, redirect
     * re-validation and private/reserved-IP SSRF deny-list all apply, with
     * $allowedHosts as the opt-in internal-endpoint seam — then renders via
     * {@see render()}. When no explicit scale was configured the poster
     * renders with {@see Scale::Fill}, cropping to the cell box's true
     * display aspect so portrait posters are never squashed (see CELL_ASPECT).
     *
     * $cache, when given, is keyed with
     * {@see DiskCache::key()} over ($url, $cellW, $cellH, identity) where
     * `identity` is the full render identity — protocol plus mode detail, the
     * {@see Scale} NAME, the renderer's own `rendererConfigFingerprint()`
     * and the optimization mask (only the non-empty parts append, so a default
     * configuration keeps the keys it has always had) — two sixel posters with
     * different dithers or palettes therefore never share an entry. A hit
     * returns the stored bytes without touching the network. Pass
     * {@see DiskCache::key()}-compatible explicit dimensions on both sides of
     * a process restart for stable hits; a null $cellH hashes as the sentinel
     * auto-height.
     *
     * @param string           $url          Absolute http(s) URL of the poster.
     * @param int              $cellW        Target width in terminal cells.
     * @param int|null         $cellH        Target height in cells (null = from aspect ratio).
     * @param DiskCache|null   $cache        Optional render cache; consulted first, populated on miss.
     * @param array<string>|null $allowedHosts Hosts allowed to bypass the SSRF deny-list.
     * @throws \InvalidArgumentException  if the fetch or decode fails (SSRF, bad URL, unsupported image).
     * @throws \RuntimeException          if GD cannot decode the fetched bytes (or is absent).
     */
    public function poster(
        string $url,
        int $cellW,
        ?int $cellH = null,
        ?DiskCache $cache = null,
        ?array $allowedHosts = null,
    ): string {
        $key = $this->posterCacheKey($url, $cellW, $cellH);
        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== null) {
                return $cached;
            }
        }

        $rendered = $this->renderPoster(ImageSource::fromUrl($url, allowedHosts: $allowedHosts), $cellW, $cellH);
        $cache?->put($key, $rendered);

        return $rendered;
    }

    /**
     * Async variant of {@see poster()} — resolves with the rendered bytes.
     *
     * Fetches through {@see ImageSource::fromUrlAsync()} so the per-hop SSRF
     * guarding applies on the event loop; a cache hit resolves immediately
     * without touching the network. Cache population happens inside the
     * fulfillment chain, so a rejected fetch stores nothing. Error semantics
     * are inherited from the source call: an unsupported URL scheme throws
     * synchronously, SSRF/host rejections come back as a rejected promise.
     *
     * The encode runs through a {@see PacedAsyncRenderer} over this mosaic's
     * row-lazy seam (AUD §3.9): each slice is budgeted and the loop is
     * yielded between slices, so a large poster no longer occupies the loop for
     * one whole encode. The bytes are the ones {@see poster()} returns.
     *
     * @return PromiseInterface<string>
     */
    public function posterAsync(
        string $url,
        int $cellW,
        ?int $cellH = null,
        ?DiskCache $cache = null,
        ?array $allowedHosts = null,
    ): PromiseInterface {
        $key = $this->posterCacheKey($url, $cellW, $cellH);
        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== null) {
                return resolve($cached);
            }
        }

        $paced = new PacedAsyncRenderer($this->scaledForPoster());

        return ImageSource::fromUrlAsync($url, allowedHosts: $allowedHosts)
            ->then(static function (ImageSource $source) use ($paced, $cellW, $cellH, $cache, $key): PromiseInterface {
                return $paced->renderAsync($source, $cellW, $cellH)
                    ->then(static function (string $rendered) use ($cache, $key): string {
                        $cache?->put($key, $rendered);

                        return $rendered;
                    });
            });
    }

    /**
     * Render a poster that already lives on local disk, with the same
     * Fill-by-default scaling and optional {@see DiskCache} windowing as
     * {@see poster()}. The cache key is derived from $path in place of a
     * URL — and, unlike the URL legs, from the file's CURRENT identity
     * (mtime at nanosecond resolution + size, finding 034): a remote URL
     * is an immutable-enough handle for a TTL-free memo, but a path is a
     * promise that the bytes under it never change, and they do. An
     * edited or replaced poster therefore self-invalidates on the next
     * call instead of serving the old encode forever under a stable key.
     * Entries for since-deleted generations age out through the normal
     * eviction cap; a stat failure (file vanished mid-call) falls back
     * to the bare path — fromFile() is about to throw anyway.
     *
     * @throws \InvalidArgumentException  if the file cannot be read or decoded.
     */
    public function posterFile(
        string $path,
        int $cellW,
        ?int $cellH = null,
        ?DiskCache $cache = null,
    ): string {
        $stat = @stat($path);
        $key = $this->posterCacheKey(self::fileIdentityKeySource($path, $stat), $cellW, $cellH);
        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== null) {
                return $cached;
            }
        }

        $rendered = $this->renderPoster(ImageSource::fromFile($path), $cellW, $cellH);
        $cache?->put($key, $rendered);

        return $rendered;
    }

    /**
     * Stamp a path-keyed poster source with the file's current identity
     * (seconds + nanoseconds + size), or leave it bare when stat failed
     * — the caller's next step (fromFile) throws on a vanished path, so
     * the bare leg only ever defines the key of a render that never
     * happens.
     *
     * @param array<string,mixed>|false $stat  the @stat() answer for $path
     */
    private static function fileIdentityKeySource(string $path, array|false $stat): string
    {
        return $stat === false
            ? $path
            : $path . '|@' . $stat['mtime'] . '.' . ($stat['mtime_ns'] ?? 0) . '#' . $stat['size'];
    }

    /**
     * This mosaic with Fill scaling applied when no scale was chosen —
     * posters crop to the cell box instead of squashing into it.
     */
    private function scaledForPoster(): self
    {
        return $this->scale === null ? $this->withScale(Scale::Fill) : $this;
    }

    private function renderPoster(ImageSource $source, int $cellW, ?int $cellH): string
    {
        return $this->scaledForPoster()->render($source, $cellW, $cellH);
    }

    /**
     * The poster cache key a stock {@see self::ascii()} mosaic reads and
     * writes for this source and cell size — the published door onto the
     * private {@see posterCacheKey()} grammar.
     *
     * {@see DiskCache::key()} is documented as the invalidator's entry
     * point, but a `poster()` entry is keyed wider than
     * (url, width, height, protocol): the mode detail, the {@see Scale}
     * name, the renderer's config fingerprint and the optimization mask all
     * ride the protocol leg. Recomputing that grammar at an invalidation
     * site means copying private spelling that drifts the day a segment is
     * added, and a drifted copy silently invalidates nothing. So this method
     * holds NO grammar of its own: it builds the stock mosaic and asks that
     * instance for the key — the identical call `poster()` makes — which
     * keeps the published recipe and the write path one expression.
     *
     * The stock config is what "the default" means here: the no-argument
     * factory path ({@see self::ascii()} → Mono, the frozen ramp, Fill
     * scaling, mask 0) whose fingerprint segment is empty, so the key equals
     * `DiskCache::key($url, $cellW, $cellH ?? -1, 'ascii|Fill')` and every
     * legacy entry under that shape stays reachable. A configured mosaic
     * keys per instance — its bytes are its own, and only it knows them.
     *
     * @param int|null $cellH  null keys the auto-height sentinel, exactly as poster() does
     */
    public static function cacheKey(string $url, int $cellW, ?int $cellH = null): string
    {
        return self::ascii()->posterCacheKey($url, $cellW, $cellH);
    }

    /**
     * Poster cache key: DiskCache::key() over (url, cellW, cellH-sentinel,
     * protocol[:modeDetail]|scale[|configFingerprint]). The scale rides in the
     * protocol segment because it changes the encoded bytes (Fill crops, Fit
     * scales either direction, ShrinkToFit refuses to enlarge) for an
     * otherwise identical (url, size, protocol) tuple — two mosaics at
     * different scales must never cross-serve each other's cache entries.
     * Since the ascii protocol name no longer carries the colour arm,
     * modeDetail() rides in the same segment (':ansi256'/':truecolor') so
     * the three ascii arms stay cache-distinct. Mono keeps the exact
     * original segment; the two non-Mono arms deliberately move to new keys
     * (old entries simply age out — a changed key is a miss, never a
     * wrong-serve).
     * The same collision exists BELOW the protocol name — a Sixel
     * renderer's dither/maxColors/cell geometry and a Chafa renderer's CLI
     * options change the bytes while name() stays constant — so the
     * renderer's {@see ConfigFingerprintProvider::configFingerprint()} rides
     * as a trailing segment. Renderers without byte-varying config answer
     * '' and their segments (and keys) stay byte-identical; the segment is
     * appended only when non-empty, exactly like modeDetail's.
     */
    private function posterCacheKey(string $urlOrPath, int $cellW, ?int $cellH): string
    {
        $detail = $this->modeDetail();
        $fingerprint = $this->rendererConfigFingerprint();
        $protocol = $this->protocol()
            . ($detail === null ? '' : ':' . $detail)
            . '|' . ($this->scale ?? Scale::Fill)->name
            . ($fingerprint === '' ? '' : '|' . $fingerprint)
            // Only a NON-ZERO mask appends — mask 0 keeps every
            // original poster key byte-identical (cache entries written
            // before this level exist must still hit).
            . ($this->optimizations === 0 ? '' : '|opt=' . $this->optimizations);

        return DiskCache::key($urlOrPath, $cellW, $cellH ?? self::AUTO_HEIGHT, $protocol);
    }

    /**
     * The renderer's byte-varying config fingerprint, '' when the
     * renderer declares none. A tmux-decorated mosaic answers for its inner
     * renderer — the envelope re-wraps bytes identically around whatever the
     * inner encodes, so the inner config is what must discriminate cache
     * entries (same posture as {@see modeDetail()}).
     */
    private function rendererConfigFingerprint(): string
    {
        $renderer = $this->renderer instanceof PassthroughDecorator
            ? $this->renderer->inner()
            : $this->renderer;

        return $renderer instanceof ConfigFingerprintProvider
            ? $renderer->configFingerprint()
            : '';
    }
}
