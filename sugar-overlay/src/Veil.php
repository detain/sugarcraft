<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style as BufferStyle;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scanner;
use SugarCraft\Mouse\Zone;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Overlay\Animation\AnimationKind;
use SugarCraft\Overlay\Animation\Fade;
use SugarCraft\Overlay\Animation\Scale;
use SugarCraft\Overlay\Animation\Slide;

/**
 * Terminal overlay compositor.
 *
 * Composites a foreground string over a background string at a given
 * position with optional cell offsets (column/row). Supports backdrop dimming
 * and animated transitions via sugar-spring CubicBezier easing.
 *
 * Mirrors the compositor semantics of rmhubbert/bubbletea-overlay.
 *
 * @see https://github.com/rmhubbert/bubbletea-overlay
 */
final class Veil
{
    /** @var int Backdrop opacity 0–100 (0 = no dimming, 100 = fully dimmed) */
    private readonly int $backdropOpacity;

    /** @var DimMode how the armed scrim writes the backdrop (SO-27, sugar-overlay-021/022) */
    private readonly DimMode $backdropMode;

    /** @var ColorProfile what the terminal can show; the scrim's pen is spelled within it */
    private readonly ColorProfile $colorProfile;

    /** @var bool Whether the overlay hides the backdrop across its whole block, not just under its own cells */
    private readonly bool $opaqueForeground;

    /** @var AnimationKind|Fade|Scale|Slide|null Animation driver: a preset kind or a carried instance (with custom easing) */
    private readonly AnimationKind|Fade|Scale|Slide|null $animation;

    /** @var int Stacking order — higher renders on top of lower */
    private readonly int $zIndex;

    /** @var bool Dismiss veil when mouse click lands outside its zone */
    private readonly bool $clickOutsideDismiss;

    /** @var bool Deprecated no-op — dimensions are ALWAYS measured from content */
    private readonly bool $autoSize;

    /** @var Border|null Border chrome to wrap content with */
    private readonly ?Border $border;

    /** @var Scanner Self-contained mouse hit-testing scanner (always present) */
    private readonly Scanner $scanner;

    /** @var string|null Last rendered output — feed to scanner via scan() before hit-testing */
    private readonly ?string $lastRendered;

    /** @var Mark Zone marker helper */
    private readonly Mark $marker;

    /** @var bool Reduced-motion: animate() treats every progress as 1.0 (no intermediate frames) */
    private readonly bool $reducedMotion;

    /** @var RenderSession Mutable diff/session state shared across with*() clones */
    private readonly RenderSession $session;

    /**
     * Lazily-built frame→buffer factory for the diff session. Allocated
     * once per instance instead of once per emitted frame; it reads no
     * instance state beyond the private method reference, so sharing it
     * across with*() clones is byte-equivalent.
     */
    private ?\Closure $bufferFactory = null;

    /**
     * Lazily-built row tokenizer for the diff session's unchanged-row reuse
     * (SO-28, sugar-overlay-006): hands RenderSession the per-row door so a
     * frame can be assembled from the previous Buffer's cells plus one
     * paintRow() per CHANGED row instead of a full re-tokenize. Same
     * allocation rationale as {@see self::$bufferFactory} — one closure per
     * instance, and it reads no instance state beyond the private method
     * reference, so sharing it across with*() clones is byte-equivalent.
     */
    private ?\Closure $rowFactory = null;

    /**
     * Shared default drivers for the enum spellings (sugar-overlay-077):
     * animate() resolved the kind every frame and each resolution news a
     * driver that itself news a fresh cubic bezier. The enum path carries
     * no per-instance state, so one shared instance per kind is
     * byte-equivalent; configured Fade/Scale/Slide objects still ride
     * their own instances untouched.
     *
     * @var array<string, Fade|Scale|Slide>
     */
    private static array $defaultDrivers = [];

    /**
     * One-shot latches for the empty-scrim tripwire (sugar-overlay-049),
     * keyed by the veil's RenderSession object — the identity of a lineage
     * that every with*() clone shares. Weakly keyed, so a retired lineage's
     * entry dies with its session; no roster of live veils is kept.
     */
    private static ?\WeakMap $emptyScrimLatches = null;

    /**
     * Single-slot memo for {@see dimPen()} (sugar-overlay-032): during a
     * composite the pen is a pure function of this instance's
     * backdropOpacity and backdropMode, but dimLine() used to rebuild the
     * same array once per background row. Both are readonly here and every
     * with*() clone mints a fresh memo, so the opacity alone keys it.
     */
    private ?array $dimPenMemo = null;

    /** @var int|null the backdropOpacity the dimPenMemo was built for */
    private ?int $dimPenMemoOpacity = null;

    /**
     * Single-slot memo for {@see applyBorderChrome()} (sugar-overlay-075):
     * an animation tick re-composites the SAME framed bytes against the
     * SAME border, and re-rendering the chrome through sugar-style each
     * tick is pure waste. The slot holds the Border reference itself, so
     * a replaced border can never alias a stale render.
     */
    private ?Border $borderMemoBorder = null;

    /** @var string|null the content the borderMemoValue was rendered for */
    private ?string $borderMemoContent = null;

    /** @var string|null rendered chrome for the held (border, content) pair */
    private ?string $borderMemoValue = null;

    /** @var Position|null Vertical position anchor for per-veil positioning */
    private readonly ?Position $vPosition;

    /** @var Position|null Horizontal position anchor for per-veil positioning */
    private readonly ?Position $hPosition;

    /** @var int X offset in columns */
    private readonly int $posX;

    /** @var int Y offset in rows */
    private readonly int $posY;

    /** @var string Overlay content this veil paints when driven by a VeilStack (empty = backdrop-only layer) */
    private readonly string $content;

    /**
     * Background/foreground tokenize memo (rank 35): a composite over the
     * same backdrop reuses its row segments instead of re-scanning every row.
     * Pure, so it is shared with every clone (see {@see SegmentMemo}).
     */
    private readonly SegmentMemo $segments;

    /**
     * @param int             $backdropOpacity 0–100 backdrop dimming
     * @param DimMode         $backdropMode    how the armed scrim writes the backdrop
     * @param AnimationKind|Fade|Scale|Slide|null $animation Animation driver for transitions
     * @param int $zIndex Stacking order
     * @param bool $clickOutsideDismiss Dismiss on outside click
     * @param bool $autoSize Deprecated no-op (dimensions always come from content)
     * @param Border|null $border Border chrome
     * @param Scanner|null $scanner Self-contained mouse hit-testing scanner
     * @param string|null $lastRendered Last rendered output for scanner
     * @param Mark|null $marker Zone marker helper (null = enabled Mark)
     * @param bool $reducedMotion Snap animate() progress to 1.0
     * @param RenderSession|null $session Mutable diff/session state
     * @param Position|null $vPosition Vertical position anchor
     * @param Position|null $hPosition Horizontal position anchor
     * @param int $posX X offset in columns
     * @param int $posY Y offset in rows
     * @param string $content Overlay content for stack-driven compositing
     * @param SegmentMemo|null $segments Shared tokenize memo (null = a fresh one)
     * @param ColorProfile $colorProfile Colors the scrim may use
     * @param bool $opaqueForeground Fill short overlay rows to the block's width
     */
    private function __construct(
        int $backdropOpacity = 0,
        DimMode $backdropMode = DimMode::Foreground,
        AnimationKind|Fade|Scale|Slide|null $animation = null,
        int $zIndex = 0,
        bool $clickOutsideDismiss = false,
        bool $autoSize = false,
        ?Border $border = null,
        ?Scanner $scanner = null,
        ?string $lastRendered = null,
        ?Mark $marker = null,
        ?RenderSession $session = null,
        ?Position $vPosition = null,
        ?Position $hPosition = null,
        int $posX = 0,
        int $posY = 0,
        string $content = '',
        bool $reducedMotion = false,
        ?SegmentMemo $segments = null,
        ColorProfile $colorProfile = ColorProfile::TrueColor,
        bool $opaqueForeground = false,
    ) {
        $this->backdropOpacity = \max(0, \min(100, $backdropOpacity));
        $this->backdropMode = $backdropMode;
        $this->animation = $animation;
        $this->zIndex = $zIndex;
        $this->clickOutsideDismiss = $clickOutsideDismiss;
        $this->autoSize = $autoSize;
        $this->border = $border;
        $this->scanner = $scanner ?? Scanner::new();
        $this->lastRendered = $lastRendered;
        $this->marker = $marker ?? new Mark();
        $this->reducedMotion = $reducedMotion;
        $this->session = $session ?? new RenderSession();
        $this->vPosition = $vPosition;
        $this->hPosition = $hPosition;
        $this->posX = $posX;
        $this->posY = $posY;
        $this->content = $content;
        $this->segments = $segments ?? new SegmentMemo();
        $this->colorProfile = $colorProfile;
        $this->opaqueForeground = $opaqueForeground;
    }

    /**
     * Create a new Veil instance.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * The modal preset: dim the backdrop, then centre the content over it.
     *
     * Every production modal spells the same thing — a 50% backdrop and the
     * CENTER/CENTER anchor pair (upstream's Bubble Tea modal recipe). This
     * delegates to {@see place()} with {@see Placement::centered()}, byte for
     * byte; it is shorthand, never a second code path.
     */
    public static function centered(
        string $content,
        string $backdrop,
        int $dimmingPercent = 50,
        int $xOffset = 0,
        int $yOffset = 0,
    ): string {
        $veil = self::new()->withBackdrop($dimmingPercent);
        $veil->announceEmptyScrim($content, $backdrop);

        return $veil->place($content, $backdrop, Placement::centered($xOffset, $yOffset));
    }

    /**
     * Set the backdrop opacity for dimming the background.
     *
     * ADD ORDER IS WHAT YOU SEE (sugar-overlay-044): dims never COMPOUND and
     * there is no effective-opacity door to read back. The pen closest to the
     * text wins, so the FIRST dim to touch a cell governs — two veils at 50%
     * do not read as 75%, and a later scrim can only reach cells no earlier
     * scrim has wrapped. In a `VeilStack` that lands on the usual recipe: the
     * content-less backdrop layer is added FIRST, so its lighter scrim is
     * what the region actually shows, not the modal's heavier opacity. Treat a
     * stacked opacity as neither additive nor verifiable — dim once, at the
     * strength you need. {@see DimMode} says nothing about this: every mode
     * but {@see DimMode::None} wraps, and none of them compounds.
     *
     * @param int $opacity 0–100 (0 = no dimming, 100 = fully dimmed)
     */
    public function withBackdrop(int $opacity): self
    {
        return $this->mutate(backdropOpacity: $opacity);
    }

    /**
     * Choose HOW the armed scrim writes the backdrop (sugar-overlay-021,
     * sugar-overlay-022) — orthogonal to {@see withBackdrop()}.
     *
     * The opacity arms the scrim and sets its strength; the mode decides which
     * pen the scrim is. {@see DimMode::Foreground} (the default) is the
     * historical truecolor gray wrap, byte for byte, so an untouched veil
     * changes nothing. {@see DimMode::Blend} adds a rewrite of the backdrop's
     * own explicit `48;…` pens, {@see DimMode::Reverse} swaps fg/bg with the
     * terminal's palette instead of computing a color (one fixed strength),
     * and {@see DimMode::None} passes the backdrop through — at which point
     * the opacity is armed but writes nothing, and the empty-scrim tripwire of
     * {@see composite()} stays silent because no scrim ever ships.
     */
    public function withBackdropMode(DimMode $mode): self
    {
        return $this->mutate(backdropMode: $mode);
    }

    /**
     * The scrim's dim mode (default {@see DimMode::Foreground}).
     */
    public function backdropMode(): DimMode
    {
        return $this->backdropMode;
    }

    /**
     * Tell the scrim which colors the terminal can show, so its pen is spelled
     * in them: `38;2;…` under TrueColor (the default, byte for byte the
     * historical pen), the nearest `38;5;n` under Ansi256, the nearest of the
     * sixteen palette slots under Ansi. A profile without color (Ascii, which
     * is what `NO_COLOR` negotiates to, and NoTty) writes no scrim in any
     * mode, exactly like {@see DimMode::None}.
     *
     * The compositor still never reads the environment itself: the host has
     * already negotiated a profile for its own styles, and passes that one.
     */
    public function withColorProfile(ColorProfile $profile): self
    {
        return $this->mutate(colorProfile: $profile);
    }

    /** The color profile the scrim is written in (default TrueColor). */
    public function colorProfile(): ColorProfile
    {
        return $this->colorProfile;
    }

    /**
     * Make the overlay one solid block. By default each overlay row covers
     * only its own cells, so beside a row shorter than the widest one the
     * backdrop shows through, which is what a free-form shape wants and what
     * makes a dialog unreadable. With this on, every short row is filled with
     * unstyled blanks to the block's width.
     *
     * The fill counts as part of the overlay everywhere: placement,
     * {@see coveredCells()}, {@see lastCompositeRect()} and
     * {@see overflowFor()} all describe the filled block.
     */
    public function withOpaqueForeground(bool $enabled = true): self
    {
        return $this->mutate(opaqueForeground: $enabled);
    }

    /** Whether short overlay rows are filled to the block's width. */
    public function opaqueForeground(): bool
    {
        return $this->opaqueForeground;
    }

    /**
     * Set the animation for overlay transitions.
     *
     * Pass an {@see AnimationKind} preset (the default curve per kind) or
     * a configured instance — `Fade::new(CubicBezier::easeIn())`,
     * `Slide::new($curve)`, `Scale::new($curve)` — to carry custom easing
     * through animate(): the SAME instance drives the content and the
     * scrim ramp (one eased progress, no contrast oscillation, and no
     * second manual apply()+composite() path). Passing null clears the
     * animation (composite runs un-animated).
     */
    public function withAnimation(AnimationKind|Fade|Scale|Slide|null $animation): self
    {
        return $this->mutate(animation: $animation, animationSet: true);
    }

    /** Read-only accessor for the animation driver (preset kind or instance). */
    public function animation(): AnimationKind|Fade|Scale|Slide|null
    {
        return $this->animation;
    }

    /** Read-only accessor for z-index. */
    public function zIndex(): int
    {
        return $this->zIndex;
    }

    /** Read-only accessor for click-outside-dismiss flag. */
    public function clickOutsideDismiss(): bool
    {
        return $this->clickOutsideDismiss;
    }

    /**
     * Read-only accessor for the auto-size flag.
     *
     * @deprecated The flag is a no-op: composite() always measures the
     *             foreground (border chrome included) to decide its own
     *             dimensions — there is no fixed width/height mode to opt
     *             out of. Kept for source compatibility only; every call
     *             now emits an E_USER_DEPRECATED notice.
     */
    public function autoSize(): bool
    {
        \trigger_error(
            'Veil::autoSize() is deprecated and reads a no-op flag; sugar-overlay has no fixed-size'
            . ' mode — dimensions always come from the content (removal in 2.0).',
            \E_USER_DEPRECATED,
        );

        return $this->autoSize;
    }

    /** Read-only accessor for border chrome. */
    public function border(): ?Border
    {
        return $this->border;
    }

    /**
     * Set the z-index for stacking order.
     *
     * Veils with higher z-index render on top of those with lower z-index.
     * When rendering a stack, sort by z-index ascending and composite in order.
     */
    public function withZIndex(int $zIndex): self
    {
        return $this->mutate(zIndex: $zIndex);
    }

    /**
     * Set the click-outside-dismiss flag.
     *
     * When true, clicking outside the veil's zone will dismiss it.
     * Uses the self-contained sugar-mouse Scanner for hit testing.
     */
    public function withClickOutsideDismiss(bool $enabled = true): self
    {
        return $this->mutate(clickOutsideDismiss: $enabled);
    }

    /**
     * Set the auto-size flag.
     *
     * @deprecated The flag is a no-op. Border chrome is applied by
     *             composite() unconditionally (see withBorder()) and the
     *             overlay is always sized from its content — sugar-overlay
     *             has no fixed-width/height mode. Retained so pre-existing
     *             call sites keep compiling; every call now emits an
     *             E_USER_DEPRECATED notice.
     */
    public function withAutoSize(bool $enabled = true): self
    {
        \trigger_error(
            'Veil::withAutoSize() is deprecated and is a no-op; border chrome applies'
            . ' unconditionally via withBorder() and the overlay always sizes from its'
            . ' content — call withBorder() alone (removal in 2.0).',
            \E_USER_DEPRECATED,
        );

        return $this->mutate(autoSize: $enabled);
    }

    /**
     * Set the border chrome for wrapping veil content, or clear it with null.
     *
     * Uses sugar-style Border + Style to wrap the content with a terminal
     * border. The chrome is applied by composite() whenever a border is
     * set — unconditionally, independent of the (deprecated, no-op)
     * autoSize flag — and the overlay is then positioned and diffed as the
     * bordered block, so anchoring accounts for the border's own cells.
     */
    public function withBorder(?Border $border): self
    {
        return $this->mutate(border: $border, borderSet: true);
    }

    /**
     * Set the vertical and horizontal position anchors for this veil.
     *
     * When set on a Veil in a VeilStack, compositeAll() will use these
     * positions instead of defaulting to CENTER/CENTER.
     *
     * Passing null for an axis CLEARS that anchor (the veil falls back to
     * the stack default on that axis); offsets always reset to the given
     * values, so withPosition(null, null) restores full defaults.
     *
     * @param Position|null $vertical Vertical anchor; TOP-family pins to the first row, BOTTOM-family to the last, others center (any of the 9 cases accepted — only its row component is read on this axis); null clears
     * @param Position|null $horizontal Horizontal anchor; LEFT-family pins to column 0, RIGHT-family to the last column, others center (column component read, row component ignored); null clears
     * @param int $x Additional columns rightward (+) / leftward (-)
     * @param int $y Additional lines downward (+) / upward (-)
     */
    public function withPosition(?Position $vertical, ?Position $horizontal, int $x = 0, int $y = 0): self
    {
        // The positional spelling of withPlacement() that can also CLEAR an
        // axis; placement() reads the stored pair back as one Placement.
        return $this->mutate(
            vPosition: $vertical,
            vPositionSet: true,
            hPosition: $horizontal,
            hPositionSet: true,
            posX: $x,
            posY: $y,
        );
    }

    /**
     * Store a placement on this veil: the anchor pair and offset a
     * {@see VeilStack::compositeAll()} or {@see ModalStack} pass places it
     * with. Same storage as {@see withPosition()} (which can also clear an
     * axis); read it back with {@see placement()}.
     */
    public function withPlacement(Placement $placement): self
    {
        return $this->withPosition($placement->vertical, $placement->horizontal, $placement->x, $placement->y);
    }

    /**
     * The stored placement, an unset axis reading as CENTER (the default
     * every stack pass applies).
     */
    public function placement(): Placement
    {
        return Placement::new(
            $this->vPosition ?? Position::CENTER,
            $this->hPosition ?? Position::CENTER,
            $this->posX,
            $this->posY,
        );
    }

    /**
     * Attach the overlay content this veil paints when a VeilStack drives
     * it. A veil WITHOUT content acts as a backdrop-only layer: the stack
     * pass dims (or passes through) the canvas beneath it and writes no
     * foreground of its own.
     *
     * TRUST BOUNDARY: content is passed through VERBATIM, and the
     * compositor is marker-sensitive — U+E000/U+E001 zone sentinels become
     * real hit-test zones and OSC 8 hyperlinks become live links in the
     * rendered frame. Content from anything you do not control (network,
     * transcripts, other processes) must arrive swept: pass it through
     * Sanitize::untrustedForMarkedFrames() (or use
     * withUntrustedContent()) rather than handing it to this method raw.
     * Sweeping is caller-side, not automatic, because on this raw channel
     * a sentinel inside your string is indistinguishable from your own
     * intended mark() zone. The sweep is also total: it strips the ENTIRE
     * U+E000/U+E001 arena, legitimate zones included — so it must run on
     * the raw payload BEFORE mark() wraps it, never after (see
     * withUntrustedContent(), which sweeps on arrival and lets zones be
     * composed afterwards).
     *
     * The verbatim path carries C0 controls as well: a raw TAB ships into
     * the frame painted at the terminal's next 8-column stop while Width
     * charges it 4 cells, and a raw CR measures 0 yet repaints column 0 —
     * either one desyncs delta frames. Only withUntrustedContent() folds
     * them (CR to LF, TAB to four spaces). Physical tab-stop accounting is
     * deliberately NOT modelled on this channel: Width's fixed-4 is the
     * fleet measure, and the 8-stop truth is sugar-core Width's problem,
     * not one consumer's.
     *
     * Replayed TERMINAL output is in scope on the SGR side: the pen parser
     * is a full ECMA-48 fold — colon sub-parameter colors (`38:2:1:2:3`
     * and the color-space form `38:2::1:2:3`) arm a pen exactly like the
     * semicolon spelling — so attacker-SGR reaches the grid on purpose (a
     * painted cell must match what the emitting emulator showed). The
     * defense for a line left mid-style is the splice isolation and the dim
     * wrap at the compositor seam, not a stripped pen.
     *
     * @see withUntrustedContent()
     * @see mark()
     */
    public function withContent(string $content): self
    {
        return $this->mutate(content: $content);
    }

    /**
     * withContent() for text you do NOT trust: before attaching, the sweep
     * applies Sanitize::untrustedForDisplay() (SGR/OSC/C1 controls marked
     * invisible, CRLF and lone CR folded to LF) plus stripZoneSentinels()
     * (forged U+E000/U+E001 zone sentinels removed), then folds TAB to
     * four spaces — the fixed cost Width itself charges a tab, NOT the
     * cell the terminal moves to (a surviving TAB advances to the next
     * 8-column stop). The fold keeps the compositor's width accounting
     * from being poisoned by a byte whose painted width differs from
     * the one Width charges. Image markers (U+E002 and up)
     * are preserved by design.
     *
     * This is the sugar-core house law: untrusted text enters render
     * pipelines only through the sanitizer, never through the raw channel.
     * Content attached here can no longer mint phantom hit-zones, hidden
     * hyperlinks, or width-desyncing carriage returns; the veil's own
     * mark() calls remain effective because they wrap AFTER this point
     * (mark the sanitized text, then compose).
     *
     * Why not untrustedForMarkedFrames(): that contract PRESERVES CR and
     * TAB for frame transports whose writers re-frame every row. A veil
     * row is emitted verbatim into a terminal — a surviving CR makes the
     * line after it overwrite a previous one while the diff model still
     * believed the cell was blank, and a TAB measures 4 cells to Width
     * but terminals advance to the next 8-column stop. Neither is a
     * marked-FRAME concern; both are marked-DISPLAY ones, so the stricter
     * display sweep is the right floor here.
     */
    public function withUntrustedContent(string $content): self
    {
        $swept = Sanitize::stripZoneSentinels(Sanitize::untrustedForDisplay($content));

        return $this->withContent(\str_replace("\t", '    ', $swept));
    }

    /** Read-only accessor for the stack-driven overlay content ('' = none). */
    public function content(): string
    {
        return $this->content;
    }

    /**
     * Does $content paint nothing? True when every line the compositor
     * would split out measures zero cells: the empty string (no lines at
     * all), newline-only frames, and ANSI/marker-only bytes (zero-width
     * to the same accounting the compositor uses —
     * {@see MarkedFrame::measure()}) all answer true; a single space does
     * not, because it still blanks a cell.
     *
     * The foreground/content door for hosts (sugar-overlay-049): an empty
     * foreground over an armed backdrop is a full-screen scrim with
     * nothing to interact with — the state {@see composite()} announces
     * once per veil lineage, and this is how an exit-animation host
     * detects it before the scrim ships.
     */
    public static function isEmpty(string $content): bool
    {
        foreach (Lines::split($content) as $line) {
            if (MarkedFrame::measure($line) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return a copy whose mark() emits no zone envelopes at all.
     *
     * With markers disabled, mark($id, $content) returns $content
     * byte-for-byte — the zone is not registered and the scanner sees
     * nothing — while id/content VALIDATION still runs (a bad id throws
     * exactly as before, so disabling is never a validation bypass).
     *
     * This is the opt-out for hosts that cannot strip the U+E000 id
     * U+E001 envelopes before display: withoutZoneMarkers() means the
     * frame carries no sentinel bytes at all, so no consumer-side sweep
     * duty exists (see README "Zone markers and presentation"). The
     * hit-testing methods stay CALLABLE on such a veil but answer
     * vacuously: scan() finds no zones, hit() always returns null, and a
     * dismiss-enabled markerless veil's isClickOutside() therefore
     * returns TRUE for EVERY click — a silent always-dismiss hazard, not
     * an error. The state is invisible to this lib from that end —
     * nothing throws at click time — so the pairing of
     * {@see withClickOutsideDismiss()} with this call is a review
     * contract, not a type contract.
     *
     * @see isClickOutside()
     */
    public function withoutZoneMarkers(): self
    {
        return $this->mutate(marker: Mark::disabled());
    }

    /**
     * Honour the user's reduced-motion preference.
     *
     * When enabled, animate() treats every progress value as 1.0: no
     * intermediate slide/fade/scale frames, no scrim ramp — the overlay
     * simply appears fully settled in one frame (with the backdrop at its
     * configured opacity).
     *
     * This lib does not probe the terminal itself (sugar-colorprofile is
     * not a dependency); the host app decides, typically from
     * Probe::reducedMotion() and/or a user setting, and passes the verdict
     * in — mirroring the sugar-animation house convention that motion
     * preferences are a wiring concern, not a rendering one.
     */
    public function withReducedMotion(bool $reduced = true): self
    {
        return $this->mutate(reducedMotion: $reduced);
    }

    /**
     * The FULL (non-delta) frame the last composite()/animate() emitted,
     * or null if none has been painted through this veil's session yet.
     *
     * When diffing is enabled, the RETURNED string of most frames is a
     * cursor-addressed delta that carries no zone markers — zones live only
     * in full frames. Feed THIS string to scan() (or sugar-mouse's
     * Scanner) to hit-test a modal across animated/diffed frames; scanning
     * the delta itself silently registers zero zones.
     *
     * A veil that only ever renders through a {@see VeilStack} keeps this
     * NULL forever: the stack composites throwaway withoutSession() clones,
     * so no frame is ever remembered on the member's own session — hosts
     * scan/hit-test the canvas the stack RETURNED instead.
     *
     * @see RenderSession::lastFullFrame()
     */
    public function lastFullFrame(): ?string
    {
        return $this->session->lastFullFrame();
    }

    /**
     * Where the most recent composite()/place()/animate() actually painted,
     * or null when it painted no cell on the canvas (or nothing has been
     * painted through this veil's session yet).
     *
     * THE PLACEMENT-INTROSPECTION DOOR (sugar-overlay-004). Because the
     * canvas is the backdrop's bounding box and the overlay overwrites the
     * zone markers beneath it, a host that needs to know which hot zones an
     * overlay hides had to re-derive the lib's own arithmetic — the
     * {@see Position::CENTER} offset over a splitLines() count, the trailing
     * empty-line rule, the widest-visible-line centring — to find the painted
     * rect. candy-code's flagship renderer carries three private helpers
     * (padForOverlay / liftZonesUnderOverlay / restoreLiftedZones) that do
     * exactly that, and any drift in this library's splitLines/centering
     * rules silently breaks its hit-testing. This door answers the question
     * the host should never have had to re-ask: it is the rect the compositor
     * folded from the same resolvePlacement() it painted with.
     *
     * COORDINATE BASIS: 0-based paint cells, the same space as
     * {@see coveredCells()} — NOT the 1-based space of the zone family
     * ({@see hit()}, {@see lastZoneRect()}, {@see zoneRects()}). Add one to
     * each axis to bridge; {@see zoneRects()}'s afterMasking arm does that
     * clip for you.
     *
     * Like {@see lastFullFrame()}, a veil that only ever renders through a
     * {@see VeilStack} keeps this NULL: the stack composites throwaway
     * withoutSession() clones, so no rect is remembered on the member's own
     * session.
     *
     * @return null|array{x: int, y: int, w: int, h: int} x/y 0-based, w/h counts
     *
     * @see coveredCells() for the same rect asked BEFORE the paint
     * @see RenderSession::lastCompositeRect()
     */
    public function lastCompositeRect(): ?array
    {
        return $this->session->lastCompositeRect();
    }

    /** Read-only accessor for vertical position anchor. */
    public function vPosition(): ?Position
    {
        return $this->vPosition;
    }

    /** Read-only accessor for horizontal position anchor. */
    public function hPosition(): ?Position
    {
        return $this->hPosition;
    }

    /** Read-only accessor for X position offset in columns. */
    public function positionX(): int
    {
        return $this->posX;
    }

    /** Read-only accessor for Y position offset in rows. */
    public function positionY(): int
    {
        return $this->posY;
    }

    /**
     * Wrap content with border chrome using sugar-style Style.
     *
     * @param string $content The content to wrap
     * @return string Content wrapped in border (or unchanged if no border set)
     */
    public function applyBorderChrome(string $content): string
    {
        if ($this->border === null) {
            return $content;
        }

        if ($this->borderMemoBorder === $this->border && $this->borderMemoContent === $content) {
            return (string) $this->borderMemoValue;
        }

        $rendered = Style::new()
            ->border($this->border)
            ->render($content);

        $this->borderMemoBorder = $this->border;
        $this->borderMemoContent = $content;
        $this->borderMemoValue = $rendered;

        return $rendered;
    }

    /**
     * Check if a mouse message is outside the veil zone.
     *
     * Requires scan($renderedOutput) to be called first with the
     * rendered veil output so the scanner knows the zone bounds
     * (with diffing active, scan {@see lastFullFrame()}, not the delta).
     *
     * The mouse coordinates are passed straight to {@see hit()}, which is
     * 1-based like every sugar-mouse zone — a host whose MouseMsg carries
     * 0-based cells must add 1 to each axis before calling.
     *
     * On a {@see withoutZoneMarkers()} veil every lookup misses, so with
     * the dismiss flag enabled this answers TRUE for every click —
     * including one inside the overlay's own footprint. Declared hazard,
     * pinned by test; not an error.
     *
     * @param \SugarCraft\Core\Msg\MouseMsg $mouse Click carrying 1-based
     *        x/y cells — the same space as {@see hit()}.
     *
     * @throws \RuntimeException if click-outside dismissal is ENABLED and
     *         no scan() has run yet (with the flag off this answers false
     *         unconditionally — the guard never fires)
     *
     * @see scan()
     * @see hit()
     */
    public function isClickOutside(\SugarCraft\Core\Msg\MouseMsg $mouse): bool
    {
        if (!$this->clickOutsideDismiss) {
            return false;
        }
        if ($this->lastRendered === null) {
            throw new \RuntimeException(
                'isClickOutside() requires scan() to be called first with the rendered veil output.'
            );
        }
        return $this->hit($mouse->x, $mouse->y) === null;
    }

    /**
     * Feed a rendered output string to the internal scanner so that
     * subsequent hit-testing can determine which zone contains
     * a given coordinate pair.
     *
     * Call this after animate() or composite() return, before calling
     * hit() or isClickOutside().
     *
     * DIFFING LAW: when the session has emitted more than one frame, the
     * string composite()/animate() RETURNED is usually a cursor-addressed
     * delta with no zone envelopes in it — scanning it registers ZERO
     * zones and every click then reads as outside. Scan
     * {@see lastFullFrame()} instead; it is the complete frame the delta
     * was derived from, markers and all.
     *
     * Uses sugar-mouse Scanner internally — no external Manager needed.
     *
     * The clone carries a FRESH scanner holding only this render's zones:
     * Scanner::scan() replaces zones wholesale, so scanning the shared
     * instance in place would retro-change the hit-testing of every other
     * clone. Later with*() calls carry this scanned instance forward
     * together with lastRendered, so hit-testing survives model updates
     * (e.g. withContent()) made between the render and the click; only a
     * subsequent scan() replaces it.
     *
     * @throws \InvalidArgumentException if the frame contains two zones
     *         with the same id (Scanner::scan() rejects duplicate ids —
     *         reuse of a marker id across rows of one frame is a bug in
     *         the caller's mark() layout, not something to catch)
     */
    public function scan(string $rendered): self
    {
        $scanner = Scanner::new();
        $scanner->scan($rendered);
        return $this->mutate(scanner: $scanner, lastRendered: $rendered, lastRenderedSet: true);
    }

    /**
     * Return the zone at the given terminal cell, or null if no zone
     * contains it. Columns and rows are 1-based (sugar-mouse zone space).
     *
     * Requires scan() to have been called after the last render — of
     * {@see lastFullFrame()} when the session is diffing.
     *
     * @param int $col Terminal column (1-based).
     * @param int $row Terminal row (1-based).
     *
     * @see lastZoneRect() for the same zone as a paint rect (focus rings).
     */
    public function hit(int $col, int $row): ?Zone
    {
        return $this->scanner->hit($col, $row);
    }

    /**
     * The rect the current scan registered for $id — the focus-ring door
     * (sugar-overlay-030): a host that carries a focused zone id can paint
     * its ring from published geometry without owning the Scanner.
     *
     * Converted from the Zone's 1-based inclusive corners to a paint rect:
     * x/y stay 1-based (same space as {@see hit()}), w/h are cell counts.
     * Null when no scan has registered that id.
     *
     * @return null|array{x: int, y: int, w: int, h: int} x/y 1-based, w/h counts
     *
     * @see zoneRects()
     * @see scan()
     */
    public function lastZoneRect(string $id): ?array
    {
        $zone = $this->scanner->get($id);
        if ($zone === null) {
            return null;
        }

        return [
            'x' => $zone->startCol,
            'y' => $zone->startRow,
            'w' => $zone->width(),
            'h' => $zone->height(),
        ];
    }

    /**
     * Every zone the current scan registered, in the Scanner's scan order,
     * as {id, x, y, w, h} paint rects (the same 1-based space as
     * {@see lastZoneRect()}). Tab/arrow cycling walks this list; the ring
     * of the selected entry is drawn from lastZoneRect(). Empty on a
     * markerless scan.
     *
     * PASS THRESHOLD (sugar-overlay-004): with `$afterMasking: true` the
     * list answers the SPANS THAT SURVIVE the last composite's overlay —
     * each zone clipped against {@see lastCompositeRect()} the way the
     * compositor hides it. A zone whose every row the overlay covers loses
     * its covered columns and keeps the surviving side (a zone clipped on
     * BOTH sides keeps its LEFT span, since a zone id may register only
     * once); a zone the overlay swallows whole drops out of the list, and a
     * zone with any row the overlay never reaches rides those un-masked
     * columns unchanged. This is the surviving-span door candy-code's
     * restoreLiftedZones() hand-computes — the host asks the lib instead of
     * re-deriving the anchor arithmetic. `$afterMasking: false` (the
     * default, byte-for-byte the pre-004 list) reports the raw scanned
     * geometry; before any composite has painted, the masked list answers
     * the raw geometry too (there is nothing to clip against).
     *
     * @param bool $afterMasking clip the spans against the last composite's
     *        painted overlay (see {@see lastCompositeRect()})
     * @return list<array{id: string, x: int, y: int, w: int, h: int}> x/y 1-based, w/h counts
     *
     * @see lastZoneRect()
     * @see lastCompositeRect()
     */
    public function zoneRects(bool $afterMasking = false): array
    {
        $mask = $afterMasking ? $this->session->lastCompositeRect() : null;

        $rects = [];
        foreach ($this->scanner->all() as $zone) {
            $rect = [
                'id' => $zone->id,
                'x'  => $zone->startCol,
                'y'  => $zone->startRow,
                'w'  => $zone->width(),
                'h'  => $zone->height(),
            ];

            if ($mask !== null) {
                $surviving = self::clipZoneByMask($rect, $mask);
                if ($surviving === null) {
                    continue;
                }
                $rect = $surviving;
            }

            $rects[] = $rect;
        }

        return $rects;
    }

    /**
     * Clip one 1-based zone rect against the overlay's 0-based painted rect,
     * returning the surviving span or null when the overlay swallows it.
     *
     * The bridge the coordinate-basis contract demands (coveredCells /
     * lastCompositeRect are 0-based paint cells; the zone family is 1-based):
     * the overlay covers 1-based half-open columns [x+1, x+1+w) and rows
     * [y+1, y+1+h). The clip mirrors candy-code's restoreLiftedZones(): a
     * zone wholly under the overlay is dropped; a zone clipped on both
     * sides keeps its left span (one id, one zone); otherwise the part to
     * the left or right of the overlay survives. The vertical leg is the
     * bounding-box reading of the same rule — the overlay only masks a zone
     * when it covers EVERY row of the zone's box; a zone with any un-covered
     * row keeps its columns, because its envelope still rides that row.
     *
     * @param array{id: string, x: int, y: int, w: int, h: int} $zone  1-based
     * @param array{x: int, y: int, w: int, h: int}             $mask  0-based
     * @return ?array{id: string, x: int, y: int, w: int, h: int} 1-based
     */
    private static function clipZoneByMask(array $zone, array $mask): ?array
    {
        $zx0 = $zone['x'];
        $zx1 = $zone['x'] + $zone['w'];
        $zy0 = $zone['y'];
        $zy1 = $zone['y'] + $zone['h'];

        // 0-based overlay rect bridged to the zone's 1-based half-open space.
        $ox0 = $mask['x'] + 1;
        $ox1 = $ox0 + $mask['w'];

        // 0-based overlay rows bridged the same way.
        $oy0 = $mask['y'] + 1;
        $oy1 = $oy0 + $mask['h'];

        // The overlay must cover every row of the zone to mask its columns;
        // a zone with any row the overlay never reaches rides those columns.
        if ($zy0 < $oy0 || $zy1 > $oy1) {
            return $zone;
        }

        if ($zx0 < $ox0) {
            $zx1 = \min($zx1, $ox0);
        } elseif ($zx1 > $ox1) {
            $zx0 = \max($zx0, $ox1);
        } else {
            return null; // wholly under the overlay
        }

        if ($zx1 <= $zx0) {
            return null;
        }

        return [
            'id' => $zone['id'],
            'x'  => $zx0,
            'y'  => $zone['y'],
            'w'  => $zx1 - $zx0,
            'h'  => $zone['h'],
        ];
    }

    /**
     * Wrap $content with a zone marker so the scanner can later extract
     * its bounding box.
     *
     * The envelope is NOT invisible: it costs zero CELLS in this lib's
     * width accounting (MarkedFrame/compositor/paintRow all skip it) but
     * its U+E000 id U+E001 bytes ship verbatim inside the frame, and the
     * id between them is ordinary printable text — a terminal that does
     * not strip the private-use sentinels paints the id as garbage.
     * Hosts that emit raw frames to such terminals must strip envelopes
     * for display (Sanitize::stripZoneSentinels) or opt out entirely with
     * withoutZoneMarkers(). See README "Zone markers and presentation".
     *
     * Uses sugar-mouse Mark internally — no external Manager needed.
     *
     * TRUST BOUNDARY: the marker IS the U+E000/U+E001 sentinel pair —
     * the same bytes a forged payload would use to mint a phantom zone.
     * Only ever mark() text you assembled yourself (or text already swept
     * via withUntrustedContent()); never wrap untrusted text in a
     * mark()ed zone and assume the zone is all the attacker got — bytes
     * OUTSIDE the markers flow into the frame unvalidated too.
     */
    public function mark(string $id, string $content): string
    {
        return $this->marker->wrap($id, $content);
    }

    /**
     * Apply animation and composite the overlay onto the background.
     *
     * @param string    $foreground  The overlay content (e.g. a modal). TRUST BOUNDARY: passed through verbatim — forged zone sentinels / OSC 8 links inside it become REAL zones and links (see withContent()).
     * @param string    $background    The base content. TRUST BOUNDARY: equally attacker-reachable — forged sentinels or OSC 8 links in the BACKDROP mint real zones and links too, so sweep background text the same way you sweep foreground text.
     * @param Position  $vertical     Vertical position anchor
     * @param Position  $horizontal   Horizontal position anchor
     * @param float     $progress    Animation progress — clamped to 0.0–1.0 (0=start, 1=end); values outside the interval saturate instead of overshooting. Non-finite inputs take documented ends: NAN paints the settled end (1.0), +INF saturates high, -INF saturates low.
     * @param int       $xOffset      Additional columns rightward (+) / leftward (-)
     * @param int       $yOffset     Additional lines downward (+) / upward (-)
     * @return string                 The composited output
     */
    public function animate(
        string $foreground,
        string $background,
        Position $vertical,
        Position $horizontal,
        float $progress,
        int $xOffset = 0,
        int $yOffset = 0,
    ): string {
        // NAN is not absorbed by the clamp: comparisons with NAN are
        // libc-dependent, so max/min alone could silently freeze, skip, or
        // propagate the poison depending on the host. The interval law
        // spells the end out: NAN takes the settled end (the box-probed
        // value, so no host regresses), ±INF saturate through the clamp.
        $progress = \is_nan($progress) ? 1.0 : \max(0.0, \min(1.0, $progress));
        if ($this->reducedMotion) {
            $progress = 1.0;
        }

        $animFg = $foreground;
        $animXOffset = $xOffset;
        $animYOffset = $yOffset;

        if ($this->animation !== null && $progress < 1.0) {
            $result = $this->applyAnimation($foreground, $progress, $vertical, $horizontal);
            $animFg = $result->foreground;
            $animXOffset = $xOffset + $result->horizontalOffset;
            $animYOffset = $yOffset + $result->verticalOffset;
        }

        // Mid-animation the scrim fades IN with the content: at progress 0
        // the backdrop is untouched, at 1.0 it carries the configured
        // opacity. Without this ramp, a fade-open overlay paints its
        // dimming at full strength on the very first frame — the scrim
        // snaps while the modal glides. The ramp rides the SAME eased
        // progress the content glides on (sugar-overlay-066: a linear
        // scrim against eased content made mid-animation contrast
        // oscillate — two different p-curves fighting over one frame).
        $veil = $this;
        if ($this->animation !== null && $progress < 1.0 && $this->backdropOpacity > 0) {
            $eased = $this->animationDriver()?->easedProgress($progress) ?? $progress;
            $veil = $this->mutate(backdropOpacity: (int) \round($this->backdropOpacity * $eased));
        }

        return $veil->composite($animFg, $background, $vertical, $horizontal, $animXOffset, $animYOffset);
    }

    /**
     * The concrete driver behind the carried animation: a configured
     * instance passes through (custom easing rides animate()); a preset
     * kind resolves to that kind's default curve (per-class docblocks
     * state which curve is whose — the defaults differ, sugar-overlay-058).
     */
    private function animationDriver(): Fade|Scale|Slide|null
    {
        $animation = $this->animation;
        if ($animation instanceof Fade || $animation instanceof Scale || $animation instanceof Slide) {
            return $animation;
        }

        if ($animation === null) {
            return null;
        }

        return self::$defaultDrivers[$animation->name] ??= match ($animation) {
            AnimationKind::SLIDE => Slide::new(),
            AnimationKind::FADE => Fade::new(),
            AnimationKind::SCALE => Scale::new(),
        };
    }

    /**
     * Apply the configured animation to the foreground at the given progress.
     */
    private function applyAnimation(
        string $foreground,
        float $progress,
        Position $vertical,
        Position $horizontal,
    ): AnimationFrame {
        $driver = $this->animationDriver();
        if ($driver instanceof Slide) {
            return $driver->applyFrame($foreground, $progress, $vertical, $horizontal);
        }

        if ($driver === null) {
            throw new \LogicException('Veil::applyAnimation() called with no animation set.');
        }

        return new AnimationFrame(foreground: $driver->apply($foreground, $progress));
    }

    /**
     * The single placement computation every public spell shares: split,
     * border chrome, one tokenize per row, anchor resolution, offsets.
     *
     * composite() consumes the bundle; coveredCells() folds the painted
     * rect from it. Two arithmetics that could drift is how zone-lift
     * hosts get lied to — so there is exactly one (sugar-overlay-012).
     * The canvas anchors project against is the backdrop's measured
     * bounding box — widest line × line count — not the terminal
     * (sugar-overlay-011); a modal that must center the SCREEN pads or
     * squares its canvas to true dimensions first.
     *
     * @return array{canvasEmpty: bool, bgLines: list<string>, bgSegs: array<int, list<array{string,int}>>, bgWidths: list<int>, bgWidth: int, bgHeight: int, fgLines: list<string>, fgSegs: array<int, list<array{string,int}>>, fgWidths: list<int>, fgWidth: int, fgHeight: int, x: int, y: int}
     */
    private function resolvePlacement(string $foreground, string $background, Placement $at): array
    {
        // One tokenize per row (sugar-overlay-003): widths, the covered-row
        // clips and both prefix/suffix splits all fold from these segment
        // lists — the same numbers the old repeated MarkedFrame::measure()/
        // take()/drop() string walks produced, at one walk per row instead
        // of 7-10 per frame. The rows come from the segment memo (rank 35):
        // re-compositing over an unchanged backdrop re-scans nothing.
        $bg       = $this->segments->segment('background', $background);
        $bgLines  = $bg['lines'];
        $bgHeight = \count($bgLines);
        $bgSegs   = $bg['segs'];
        $bgWidths = $bg['widths'];
        $bgWidth  = $bg['width'];

        // Border chrome is unconditional: a set border wraps the foreground
        // before any measurement, so anchoring and diffing see the bordered
        // block (there is no fixed-size mode; the legacy autoSize flag
        // never re-gated this — sugar-overlay has always sized from
        // content).
        if ($this->border !== null) {
            $foreground = $this->applyBorderChrome($foreground);
        }

        $fg       = $this->segments->segment('foreground', $foreground);
        $fgLines  = $fg['lines'];
        $fgHeight = \count($fgLines);
        $fgSegs   = $fg['segs'];
        $fgWidths = $fg['widths'];
        $fgWidth  = $fg['width'];

        if ($this->opaqueForeground) {
            foreach ($fgWidths as $r => $rowWidth) {
                if ($rowWidth === $fgWidth) {
                    continue;
                }

                // The fill must not show anything the row left open. Unlike
                // the splice, which lets attributes ride across a seam, it
                // resets those too: underlined or reversed blanks are visible.
                // One segment per blank: the clip walks cut between segments.
                $open = ['fg' => null, 'bg' => null, 'attrs' => 0];
                foreach ($fgSegs[$r] as $seg) {
                    if ($seg['kind'] === 'sgr') {
                        $open = SgrWalker::fold($seg['id'], $open);
                    }
                }
                $reset = $open['fg'] === null && $open['bg'] === null && $open['attrs'] === 0 ? '' : "\e[0m";
                $blanks = $fgWidth - $rowWidth;
                foreach (MarkedFrame::segments($reset . \str_repeat(' ', $blanks)) as $seg) {
                    $fgSegs[$r][] = $seg;
                }
                $fgLines[$r] .= $reset . \str_repeat(' ', $blanks);
                $fgWidths[$r] = $fgWidth;
            }
        }

        if ($bgHeight === 0 || $bgWidth === 0) {
            // No canvas to clip against; composite() returns the overlay
            // itself as the frame and coveredCells() reads the same flag.
            return [
                'canvasEmpty' => true,
                'bgLines' => $bgLines, 'bgSegs' => $bgSegs, 'bgWidths' => $bgWidths,
                'bgWidth' => $bgWidth, 'bgHeight' => $bgHeight,
                'fgLines' => $fgLines, 'fgSegs' => $fgSegs, 'fgWidths' => $fgWidths,
                'fgWidth' => $fgWidth, 'fgHeight' => $fgHeight,
                'x' => 0, 'y' => 0,
            ];
        }

        // Resolve base position. The background is the canvas, so an anchor
        // never pushes the overlay's TOP off it: a centre/bottom anchor on an
        // overlay taller than the backdrop would yield a negative baseY and
        // silently drop the overlay's first rows (they sit above row 0).
        // Clamping the anchor to >= 0 paints from the overlay's top instead
        // and the overflow is clipped at the bottom — the least-surprising
        // reading of "clip to canvas". Explicit $yOffset below is NOT
        // clamped: negative offsets stay legal for slide-in animations.
        //
        // baseX is deliberately the ASYMMETRIC axis: it is not clamped, so
        // a RIGHT/LEFT anchor with a too-wide overlay (or a slide offset)
        // can push the block off the columns and whole rows drop. This is
        // sugar-overlay's OWN divergence, dated 2026-11 (sugar-overlay-028
        // — an earlier revision of this comment wrongly called it "upstream
        // slide semantics": upstream has no slide/animation at all, and
        // clamps both axes). We keep x unclamped because the Animation/Slide
        // arms rely on partial-width paints at negative x; a fit-to-canvas
        // mode that shrinks the backdrop's canvas instead is a product
        // design seam, not silently added here.
        $baseX = $at->horizontal->xOffset($fgWidth, $bgWidth);
        $baseY = \max(0, $at->vertical->yOffset($fgHeight, $bgHeight));

        // Apply additional offsets
        return [
            'canvasEmpty' => false,
            'bgLines' => $bgLines, 'bgSegs' => $bgSegs, 'bgWidths' => $bgWidths,
            'bgWidth' => $bgWidth, 'bgHeight' => $bgHeight,
            'fgLines' => $fgLines, 'fgSegs' => $fgSegs, 'fgWidths' => $fgWidths,
            'fgWidth' => $fgWidth, 'fgHeight' => $fgHeight,
            'x' => $baseX + $at->x,
            'y' => $baseY + $at->y,
        ];
    }

    /**
     * Which canvas cells the composite actually covers — the rect zone-lift
     * hosts need to know which hot zones an overlay hides (sugar-overlay-012).
     *
     * COORDINATE BASIS: x/y are 0-based canvas cells — the paint space the
     * composite loop indexes in, whose guards this method mirrors verbatim —
     * and w/h are cell counts. The zone family ({@see hit()},
     * {@see lastZoneRect()}, {@see zoneRects()}) speaks the 1-based
     * sugar-mouse space instead, so bridge the two only after adding 1 to
     * the rect's x and y: comparing them as-returned is off by one cell on
     * both axes and silently misjudges the boundary zone (contract pinned
     * by tests/CoordinateBasisContractTest.php).
     *
     * Same inputs, same resolvePlacement() arithmetic as composite(); the
     * per-row visibility guards mirror the paint loop verbatim. Returns null
     * when no cell of the overlay lands on-canvas (fully off-canvas offsets,
     * or a zero-cell overlay over a real backdrop).
     *
     * @return ?array{x: int, y: int, w: int, h: int} x/y 0-based, w/h counts
     */
    public function coveredCells(
        string $foreground,
        string $background,
        Position $vertical,
        Position $horizontal,
        int $xOffset = 0,
        int $yOffset = 0,
    ): ?array {
        return self::paintedRect(
            $this->resolvePlacement($foreground, $background, Placement::new($vertical, $horizontal, $xOffset, $yOffset)),
        );
    }

    /**
     * The rect the composite loop paints for an already-resolved placement —
     * the single fold behind both {@see coveredCells()} (the host's
     * before-the-fact probe) and the {@see lastCompositeRect()} door
     * (after-the-fact, captured during place()). One source for the painted
     * extent so the two can never disagree (sugar-overlay-004).
     *
     * @param array $p a resolvePlacement() result
     * @return ?array{x: int, y: int, w: int, h: int} x/y 0-based, w/h counts
     */
    private static function paintedRect(array $p): ?array
    {
        $fgWidths = $p['fgWidths'];

        if ($p['canvasEmpty']) {
            // The overlay itself is the frame — every fg cell is painted.
            if ($p['fgHeight'] === 0 || $p['fgWidth'] === 0) {
                return null;
            }

            return ['x' => 0, 'y' => 0, 'w' => $p['fgWidth'], 'h' => $p['fgHeight']];
        }

        // Fold the painted extent row by row, mirroring the composite loop's
        // guards: the row must land on-canvas, x must not start past the
        // canvas, and the line's own width must not end at or left of
        // column 0 (the mirror guard — a zero-width or fully off-left line
        // paints nothing).
        $x       = $p['x'];
        $y       = $p['y'];
        $bgWidth = $p['bgWidth'];
        $lo      = PHP_INT_MAX;
        $hi      = PHP_INT_MIN;
        $top     = PHP_INT_MAX;
        $bottom  = PHP_INT_MIN;
        foreach ($fgWidths as $fy => $rowWidth) {
            $row = $y + $fy;
            if ($row < 0 || $row >= $p['bgHeight']) {
                continue;
            }

            if ($x >= $bgWidth || $x + $rowWidth <= 0) {
                continue;
            }

            $lo     = \min($lo, \max(0, $x));
            $hi     = \max($hi, \min($bgWidth, $x + $rowWidth));
            $top    = \min($top, $row);
            $bottom = \max($bottom, $row);
        }

        if ($hi <= $lo) {
            return null;
        }

        return ['x' => $lo, 'y' => $top, 'w' => $hi - $lo, 'h' => $bottom - $top + 1];
    }

    /**
     * How far the block overhangs the canvas — the predicate that lets a
     * host warn BEFORE rendering a clipped modal (sugar-overlay-007).
     *
     * Same resolvePlacement() arithmetic as composite(); bounding-edge
     * overhang per side, in cells (a block shoved entirely off-left reports
     * how far its left edge sticks, not how many of its cells were hidden —
     * coveredCells() answers that question). Returns null when nothing
     * overhangs: every cell the block paints lands on-canvas. A fit-to-canvas
     * SHRINK mode stays a product seam this library does not choose; the
     * predicate hands the host the numbers to choose it itself.
     *
     * @return ?array{clippedLeft: int, clippedRight: int, clippedTop: int, clippedBottom: int}
     */
    public function overflowFor(
        string $foreground,
        string $background,
        Position $vertical,
        Position $horizontal,
        int $xOffset = 0,
        int $yOffset = 0,
    ): ?array {
        $p = $this->resolvePlacement($foreground, $background, Placement::new($vertical, $horizontal, $xOffset, $yOffset));

        if ($p['canvasEmpty']) {
            // No canvas, no clipping: the overlay itself is the frame.
            return null;
        }

        $clip = [
            'clippedLeft'   => \max(0, -$p['x']),
            'clippedRight'  => \max(0, $p['x'] + $p['fgWidth'] - $p['bgWidth']),
            'clippedTop'    => \max(0, -$p['y']),
            'clippedBottom' => \max(0, $p['y'] + $p['fgHeight'] - $p['bgHeight']),
        ];

        foreach ($clip as $cells) {
            if ($cells > 0) {
                return $clip;
            }
        }

        return null;
    }

    /**
     * Composite a foreground string over a background string.
     *
     * On the first composite (or after a resize), emits the full output.
     * On subsequent composites with the same dimensions, emits only the
     * delta via Buffer::diff() + DiffEncoder for reduced SSH bandwidth.
     *
     * The background is the canvas and the overlay is clipped to it. A
     * background with no cells (the empty string, or rows of zero width)
     * offers no canvas, so the overlay itself is returned as the frame
     * (mirroring upstream's `bg == ""` early return). That frame still goes
     * through the diff session like any other, so the next composite diffs
     * against what was actually emitted; a frame with no cells at all resets
     * the session, forcing the next one out in full.
     *
     * Two branches beside that mirror are DELIBERATELY unmirrored (see the
     * README's Divergences from Upstream section, sugar-overlay-079/080):
     * a single-line fg/bg pair is composited normally instead of returning
     * the fg raw (upstream ignores width there; this lib never does), and an
     * empty fg over a real canvas dims per backdropOpacity instead of
     * passing the bg verbatim (pure pass-through holds only at opacity 0).
     *
     * The second unmirrored branch is the state a host most often reaches by
     * accident (an exit animation whose last step blanks the content), so
     * this door ANNOUNCES it: one E_USER_NOTICE per veil lineage when the
     * foreground paints nothing over a real canvas with the scrim armed
     * (sugar-overlay-049). {@see isEmpty()} is the door to test before the
     * frame ships; {@see place()} — the stack's internal door, where a
     * contentless dim layer is the documented idiom, not a mistake — stays
     * silent.
 *
     * THE RETENTION CONTRACT (sugar-overlay-005): composite() only emits a
     * diff because THIS veil remembers the last frame — the RenderSession and
     * the SegmentMemo ride the instance. A new instance re-tokenizes the world:
     * it has no remembered frame, so its first paint is always full
     * and its backdrop is re-segmented from scratch. Hold one veil (or one
     * OverlayDriver) across paints; minting a fresh Veil per frame is correct
     * but pays the whole undimmed frame every tick.
     *
     * @param string    $foreground  The overlay content (e.g. a modal). TRUST BOUNDARY: passed through verbatim — forged zone sentinels / OSC 8 links inside it become REAL zones and links (see withContent()).
     * @param string    $background   The base content. TRUST BOUNDARY: equally attacker-reachable — forged sentinels or links in the BACKDROP mint real zones and links too (the same zero-assumption walk paints it); sweep untrusted backdrop text before compositing.
     * @param Position $vertical     Vertical position anchor
     * @param Position $horizontal    Horizontal position anchor
     * @param int       $xOffset      Additional columns rightward (+) / leftward (-)
     * @param int       $yOffset      Additional lines downward (+) / upward (-)
     * @return string                 The composited output
     */
    public function composite(
        string $foreground,
        string $background,
        Position $vertical,
        Position $horizontal,
        int $xOffset = 0,
        int $yOffset = 0,
    ): string {
        $this->announceEmptyScrim($foreground, $background);

        return $this->place($foreground, $background, Placement::new($vertical, $horizontal, $xOffset, $yOffset));
    }

    /**
     * One E_USER_NOTICE per veil lineage when an empty foreground would ship
     * a fully dimmed canvas (sugar-overlay-049): the scrim with no modal and
     * no dismiss affordance reads as broken to the user, and the exit
     * animation that paints it is the state most hosts reach by accident.
     *
     * The test is the compositor's OWN emptiness rule, not a byte compare:
     * border chrome lands before measurement, so a bordered empty content
     * still paints a box and says nothing. The latch is keyed on the veil's
     * RenderSession — the object identity of a lineage, which every with*()
     * clone shares (mutate() carries it, rebuild() swaps it deliberately) —
     * so a 60-frame exit animation announces once, not 60 times, and
     * resetPreviousFrame() re-arms it for a fresh lineage start.
     */
    private function announceEmptyScrim(string $foreground, string $background): void
    {
        // Cheapest gate first: a scrim that writes nothing — unarmed, or
        // disarmed by DimMode::None — has no shadow state to announce, and
        // nothing here pays for the walk.
        if (! $this->scrimArmed()) {
            return;
        }

        // A real canvas is the other half: over an empty background the
        // frame IS the foreground (the canvasEmpty early return), dimmed or
        // not — no scrim ships.
        if (self::isEmpty($background)) {
            return;
        }

        $painted = $this->border !== null ? $this->applyBorderChrome($foreground) : $foreground;
        if (!self::isEmpty($painted)) {
            return;
        }

        self::$emptyScrimLatches ??= new \WeakMap();
        if (self::$emptyScrimLatches->offsetExists($this->session)) {
            return;
        }
        self::$emptyScrimLatches->offsetSet($this->session, true);

        \trigger_error(
            'Veil::composite(): empty foreground over an armed backdrop ('
            . $this->backdropOpacity . '%) ships a full-screen scrim with nothing to interact'
            . ' with — check Veil::isEmpty($foreground) before compositing the frame'
            . ' (sugar-overlay-049). This notice fires once per veil lineage.',
            \E_USER_NOTICE
        );
    }

    /**
     * Composite $foreground over $background at a {@see Placement}: the one
     * placement door every other spelling routes through
     * ({@see composite()}, {@see centered()}, {@see animate()}, the stack
     * passes). Omitting $at uses this veil's own {@see placement()}.
     *
     * Same frame protocol, trust boundary and diff session as
     * {@see composite()}.
     */
    public function place(string $foreground, string $background, ?Placement $at = null): string
    {
        $p = $this->resolvePlacement($foreground, $background, $at ?? $this->placement());

        // The placement-introspection door (sugar-overlay-004): the rect this
        // composite paints, folded from the SAME resolvePlacement() result the
        // loop below paints with, remembered on the session so a host can ask
        // where the overlay landed (lastCompositeRect()) and clip its zones
        // against it (zoneRects(afterMasking: true)) without re-deriving the
        // anchor arithmetic. Null when the overlay paints no cell on canvas.
        $rect = self::paintedRect($p);

        $bgLines  = $p['bgLines'];
        $bgSegs   = $p['bgSegs'];
        $bgWidths = $p['bgWidths'];
        $bgWidth  = $p['bgWidth'];
        $bgHeight = $p['bgHeight'];
        $fgSegs   = $p['fgSegs'];
        $fgWidths = $p['fgWidths'];
        $fgHeight = $p['fgHeight'];
        $x        = $p['x'];
        $y        = $p['y'];

        if ($p['canvasEmpty']) {
            // A background with no cells is no canvas to clip against, so the
            // overlay itself is the frame — mirrors upstream Composite()'s
            // `if bg == "" { return fg }` early return. It still goes through
            // the session bookkeeping: a skipped rememberFull() would let the
            // next composite diff against a frame from before this one.
            // The reverse branch is NOT mirrored (sugar-overlay-080): with a
            // real canvas and an empty fg the rows fall through to dimLine(),
            // so a backdrop>0 dims the whole frame instead of shipping bg.
            if ($fgHeight === 0 || $p['fgWidth'] === 0) {
                return $this->emitFrame($background, 0, 0, $rect);
            }

            return $this->emitFrame(\implode("\n", $p['fgLines']), $p['fgWidth'], $fgHeight, $rect);
        }

        // Build the output a row at a time. Each foreground line is overlaid as a
        // single styled SEGMENT at [x, x + visibleWidth) — cell-aware (via Width)
        // so its ANSI escape sequences are never split — and the backdrop is dimmed
        // only OUTSIDE the foreground footprint, so the overlay stays bright over a
        // dimmed background instead of inheriting the dim.
        //
        // Unlike the old clamp, we allow $x/$y to fall entirely outside the
        // background bounds so that animations (e.g. SLIDE at progress 0) can
        // position the overlay fully off-screen without showing a sliver.
        $output = [];
        $pen    = $this->dimPen();
        for ($row = 0; $row < $bgHeight; $row++) {
            $bgLine = $bgLines[$row];
            $fy = $row - $y;

            if ($fy < 0 || $fy >= $fgHeight) {
                // Not covered by the foreground — dim the whole background line.
                $output[$row] = $this->dimLine($bgLine);
                continue;
            }

            // If the overlay starts to the right of the background, skip this row.
            if ($x >= $bgWidth) {
                $output[$row] = $this->dimLine($bgLine);
                continue;
            }

            // Mirror guard for the left edge: an overlay whose whole footprint
            // ends at or left of column 0 (negative xOffset, or an anchor
            // centre where fg is wider than bg) shows nothing — including a
            // zero-width line, whose drop below lands at x=0.
            if ($x + $fgWidths[$fy] <= 0) {
                $output[$row] = $this->dimLine($bgLine);
                continue;
            }

            // Clip the foreground line to the row, keeping its escapes cell-
            // aware — and its zone envelopes BALANCED (MarkedFrame: Width's
            // ANSI walkers charge the marker bytes, so a marked line would
            // anchor, clip and splice as though those cells were visible).
            // Drop the head when x < 0 so off-screen-left columns never leak
            // onto col 0, then truncate to the room left. All three ops fold
            // from the row's cached segment list; $fgCarried is exactly the
            // segments that re-tokenize the clipped bytes for isolation.
            if ($x < 0) {
                [, , $shifted] = MarkedFrame::dropSegments($fgSegs[$fy], -$x);
                [$fgLine, $fgVis, $fgCarried] = MarkedFrame::takeSegments($shifted, $bgWidth);
            } else {
                [$fgLine, $fgVis, $fgCarried] = MarkedFrame::takeSegments($fgSegs[$fy], $bgWidth - $x);
            }

            // Compute prefix/suffix from the background; with the head clipped
            // the overlay always starts at column max(0, x).
            $prefixWidth = \max(0, $x);
            [$prefix, $prefVis, $prefCarried] = MarkedFrame::takeSegments($bgSegs[$row], $prefixWidth);
            $prefix .= \str_repeat(' ', $prefixWidth - $prefVis);
            $cut = $prefixWidth + $fgVis;
            [$suffix, $suffixVis] = MarkedFrame::dropSegments($bgSegs[$row], $cut);
            // MarkedFrame::dropSegments() drops a wide backdrop grapheme straddling
            // the cut WHOLE — it consumes its right-half cell one column BEYOND
            // the overlay footprint. Without a replacement the rest of the
            // row slides left and the composite is a cell narrower than the
            // backdrop (e.g. 'abcde語fgh' + 'ZZZ' at x=3 yielded 9 cells).
            // The shortfall is the row's cached width minus the cut minus the
            // surviving tail width; blank it so every composited row keeps the
            // backdrop's exact width (the left edge needs no twin because the
            // pad above already re-blanks).
            $straddled = $bgWidths[$row] - $cut - $suffixVis;
            if ($straddled > 0) {
                $suffix = \str_repeat(' ', $straddled) . $suffix;
            }

            // Splice with pen isolation: a segment that ends on a non-default
            // color pen (crop mid-style, no trailing reset) must not bleed
            // that pen into the next segment — the dim wrap and the reset
            // order below make each of the three segments COLOUR-self-contained
            // (SGR 39/49 at the boundaries). Attributes are the documented
            // exception: bold/underline/reverse intentionally RIDE ACROSS the
            // segment seams (sugar-overlay-063 — the old claim of full
            // self-containment overclaimed; the byte truth is pinned in
            // SgrWalkerTest::testAttributesDeliberatelyBleedAcrossSeams).
            // The neutralizers fold from the carried segment lists: the pad
            // spaces appended after the take contribute no SGR, so they are
            // invisible to the fold exactly as re-walking the bytes would see.
            if ($pen === null || $prefix === '') {
                $dp        = $prefix;
                $dpCarried = $prefCarried;
            } else {
                // Blend rewrites the prefix's own background legs in place;
                // the carried segment list still describes the ORIGINAL bytes,
                // which is sound because the isolation fold below only asks
                // whether a pen is armed, never what color it holds — and a
                // blend never clears one.
                $dp        = $pen['open'] . $this->blendBackdrop($prefix) . $pen['close'];
                $dpCarried = \array_merge([$pen['openSeg']], $prefCarried, [$pen['closeSeg']]);
            }
            $output[$row] = $dp . MarkedFrame::isolationSegments($dpCarried) . $fgLine
                . MarkedFrame::isolationSegments($fgCarried) . $this->dimLine($suffix);
        }

        return $this->emitFrame(\implode("\n", $output), $bgWidth, $bgHeight, $rect);
    }

    /**
     * Route one composited frame through the diff session: a full frame on
     * the first call or after a resize, otherwise the delta against the
     * previous frame.
     *
     * A zero-area frame has no cells to diff, so it is emitted as-is and the
     * session is reset — the next non-empty frame must be emitted full, since
     * whatever the terminal shows no longer matches the remembered frame.
     *
     * The beginFullFrame() gate above takes every ColdPrime and grant-armed
     * answer first, so the diff() below only ever reports the Delta case;
     * its bytes are what composite() returns (sugar-overlay-018).
     *
     * $compositeRect is the painted extent for this frame (the
     * {@see lastCompositeRect()} door, sugar-overlay-004): place() folds it
     * from the same resolvePlacement() the paint loop runs, and it is
     * remembered on the session here — the one point every frame routes
     * through. It is null exactly when the frame is zero-area, so the reset
     * below never clears a rect a real composite just armed.
     */
    private function emitFrame(string $fullOutput, int $width, int $height, ?array $compositeRect = null): string
    {
        $this->session->rememberCompositeRect($compositeRect);

        if ($width === 0 || $height === 0) {
            $this->session->reset();

            return $fullOutput;
        }

        if ($this->session->beginFullFrame($width, $height)) {
            $this->session->rememberFull($fullOutput, $width, $height);
            return $fullOutput;
        }

        return $this->session->diff(
            $fullOutput,
            $width,
            $height,
            $this->bufferFactory ??= fn (string $out, int $w, int $h): Buffer => $this->bufferFromOutput($out, $w, $h),
            // paintRow is pure in the row string (fresh pens per row) and
            // Cell is immutable, so the session may rebuild unchanged rows
            // from the previous Buffer instead of re-walking their clusters.
            $this->rowFactory ??= fn (string $line, int $w): array => $this->paintRow($line, $w),
        )->bytes;
    }

    /**
     * Dim a single background line using truecolor opacity blend toward black.
     *
     * Uses a truecolor foreground color that is the default terminal foreground
     * (white-ish) blended toward black proportional to the backdrop opacity.
     * This replaces the old nested FAINT approach which only produced ~2 visual
     * states; the truecolor blend gives a smooth gradient across 0–100%.
     *
     * Every non-empty line is wrapped when a dim is active — including lines
     * that START with an escape sequence. The wrap only PREPENDS and APPENDS
     * SGR sequences; embedded OSC/CSI payloads are never rewritten, so a
     * hyperlink-led line keeps its target. A styled line whose own SGR sets a
     * color after the dim pen keeps that color (the pen inside wins): the
     * dim reaches exactly the cells that were on the default foreground.
     *
     * Two honest limits: dims do not COMPOUND — the pen closest to the
     * text wins, so a second wrap leaves the first pen bytes intact and
     * the outer scrim simply never reaches already-dimmed cells: stacking
     * two veils at 50% does not read as 75%, the first dim to touch a
     * cell governs. And the FOREGROUND mode's blend assumes a light default
     * foreground — on a light terminal the gray pen can brighten dark text
     * instead of dimming it, which is why {@see DimMode} exists: Reverse
     * names no color at all, Blend reaches the background pens too, and
     * None writes nothing.
     */
    private function dimLine(string $line): string
    {
        $pen = $this->dimPen();
        if ($pen === null || $line === '') {
            return $line;
        }

        return $pen['open'] . $this->blendBackdrop($line) . $pen['close'];
    }

    /**
     * Whether the scrim writes anything outside the overlay footprint: an
     * armed opacity AND a mode that emits a pen (sugar-overlay-021/022 —
     * {@see DimMode::None} passes the backdrop through, so nothing dims) AND
     * a terminal that shows color, which every pen here is.
     */
    private function scrimArmed(): bool
    {
        return $this->backdropOpacity > 0
            && $this->backdropMode !== DimMode::None
            && $this->colorProfile->supportsAnsi();
    }

    /**
     * Composite every explicit background pen in one backdrop line toward the
     * terminal default with the scrim's own arithmetic — {@see DimMode::Blend}
     * (sugar-overlay-022). Every other mode returns the line untouched, and
     * the default path never pays for the walk.
     *
     * The line is rebuilt through {@see MarkedFrame::segments()} — the lib's
     * ONE row walk — and only a `sgr` segment's bytes are ever replaced, so an
     * OSC 8 hyperlink target, a zone envelope or a cursor-address CSI passes
     * through exactly as {@see dimLine()} promises. No leg is added or dropped
     * and no width changes, so the row still clips, measures and diffs as it
     * did un-blended.
     *
     * What is rewritable is exactly what this library can read without
     * guessing the host's palette: `48;2;r;g;b` truecolor (the colon spelling
     * and its color-space-id form included, both normalized to the semicolon
     * form) and `48;5;n` inside the xterm 6x6x6 cube or the grayscale ramp,
     * re-encoded as the NEAREST index of the SAME family — the emitted form
     * never climbs to truecolor, so a 256-color host is not handed a pen it
     * cannot show (sugar-overlay-052's tier). The base-16 slots (`40`-`47`,
     * `100`-`107`, `48;5;0`-`48;5;15`) are terminal-defined: blending them
     * would mean assuming what the palette holds, so they ride on and a
     * base-16-striped backdrop still degrades unevenly under this mode.
     */
    private function blendBackdrop(string $line): string
    {
        if ($this->backdropMode !== DimMode::Blend) {
            return $line;
        }

        $factor = 1.0 - ($this->backdropOpacity / 100.0);
        $out    = '';

        foreach (MarkedFrame::segments($line) as $seg) {
            $blended = $seg['kind'] === 'sgr'
                ? self::blendSgrParams($seg['id'], $factor)
                : null;

            $out .= $blended === null ? $seg['bytes'] : "\e[{$blended}m";
        }

        return $out;
    }

    /**
     * Rescale every `48` background leg in one SGR parameter run by the
     * scrim's factor, or return null to leave the run's bytes alone.
     *
     * The leg walk mirrors {@see SgrWalker::fold()} on purpose — the same
     * colon-vs-semicolon split, the same arity for the semicolon form (mode
     * `2` names three operands, `5` names one), the same no-op-and-keep-
     * scanning rule for a leg the pen would not have applied. A rewrite that
     * counted operands differently than the pen model would move a color the
     * diff model never saw; VeilTest pins the two walks to agree. (Sharing one
     * public arity/step door with SgrWalker is that file's own promotion note,
     * and it sits outside this step's locks.)
     *
     * @return string|null the rewritten parameter run, or null for unchanged bytes
     */
    private static function blendSgrParams(string $params, float $factor): ?string
    {
        // Only a plain numeric run is a pen this lib recognises: a private
        // marker (`\e[?25m`, `\e[>4m`) would read its first byte as a reset
        // through legs(), and a reset is not a background.
        if ($params === '' || \preg_match('/^[0-9;:]+$/', $params) !== 1) {
            return null;
        }

        $legs    = \explode(';', $params);
        $count   = \count($legs);
        $out     = [];
        $changed = false;

        for ($i = 0; $i < $count; $i++) {
            $parts = \explode(':', $legs[$i]);

            if (\intval($parts[0]) !== 48) {
                $out[] = $legs[$i];
                continue;
            }

            $subs  = \array_slice($parts, 1);
            $colon = $subs !== [];

            if ($colon) {
                $operands = $subs;
                $gathered = 0;
            } else {
                $mode  = $legs[$i + 1] ?? '';
                $arity = match ($mode) {
                    '2'    => 4,
                    '5'    => 2,
                    default => 0,
                };
                if ($arity === 0 || $i + $arity >= $count) {
                    // Unknown mode or a truncated tail: the leg means nothing
                    // to the pen, so nothing to the rewrite either. Its
                    // operands ride on below as ordinary (non-48) legs.
                    $out[] = $legs[$i];
                    continue;
                }
                $operands = \array_slice($legs, $i + 1, $arity);
                $gathered = $arity;
            }

            $hex = SgrWalker::extendedColor($operands, $colon);
            if ($hex === null) {
                $out[] = $legs[$i];
                continue;
            }

            $r = (int) \round((($hex >> 16) & 0xFF) * $factor);
            $g = (int) \round((($hex >> 8) & 0xFF) * $factor);
            $b = (int) \round(($hex & 0xFF) * $factor);

            if ($operands[0] === '2') {
                $out[]   = "48;2;{$r};{$g};{$b}";
                $changed = true;
            } else {
                $index = self::blendIndex(\intval($operands[1]), $r, $g, $b);
                if ($index === null) {
                    // Base-16 slot: leave the leg AND its operands verbatim.
                    $out[] = $legs[$i];
                    continue;
                }
                $out[]   = '48;5;' . $index;
                $changed = true;
            }

            $i += $gathered;
        }

        return $changed ? \implode(';', $out) : null;
    }

    /**
     * Re-encode a blended xterm color as the nearest index of the family the
     * original belonged to, or null for a base-16 index — whose value the
     * terminal defines, not this library (see {@see blendBackdrop()}).
     *
     * The cube step (`v === 0 ? 0 : 55 + v * 40`, so 0/95/135/175/215/255)
     * and the ramp step (8+10k) are the same two formulas
     * {@see SgrWalker::xterm256ToHex()} decodes with; VeilTest pins
     * encode/decode to agree in both directions.
     */
    private static function blendIndex(int $original, int $r, int $g, int $b): ?int
    {
        $n = SgrWalker::channel($original);

        if ($n < 16) {
            return null;
        }

        if ($n >= 232) {
            // The ramp is gray, so the three blended channels agree; $r answers it.
            $step = (int) \round(($r - 8) / 10.0);

            return 232 + \max(0, \min(23, $step));
        }

        $level = static function (int $channel): int {
            $best = 0;
            $gap  = \PHP_INT_MAX;
            for ($k = 0; $k < 6; $k++) {
                // SgrWalker::xterm256ToHex()'s cube step, verbatim.
                $distance = \abs($channel - ($k === 0 ? 0 : 55 + $k * 40));
                if ($distance < $gap) {
                    $gap  = $distance;
                    $best = $k;
                }
            }

            return $best;
        };

        return 16 + 36 * $level($r) + 6 * $level($g) + $level($b);
    }

    /**
     * The dim pen when a backdrop opacity is armed, or null.
     *
     * One source of truth for both the wrap bytes ({@see dimLine()}) and
     * the SGR segments the compositor's pen-isolation folds over — the
     * segs re-tokenize exactly as the emitted bytes would (sugar-overlay-003:
     * the isolation walk of a just-dimmed prefix was a pure re-scan).
     *
     * Default terminal foreground (approx white) blended toward black
     * by the opacity percentage. Formula: new = original * (1 - opacity/100)
     *
     * Which pen that is depends on the mode (sugar-overlay-021):
     * {@see DimMode::Foreground} and {@see DimMode::Blend} share this gray
     * foreground pen (Blend additionally rewrites the line's own background
     * legs — {@see blendBackdrop()}), {@see DimMode::Reverse} swaps fg/bg with
     * the terminal's palette and names no channel at all, and
     * {@see DimMode::None} arms nothing.
     *
     * @return null|array{open:string, close:string, openSeg:array{kind:string,bytes:string,width:int,id:string}, closeSeg:array{kind:string,bytes:string,width:int,id:string}}
     */
    private function dimPen(): ?array
    {
        if (! $this->scrimArmed()) {
            return null;
        }

        $opacity = $this->backdropOpacity;

        if ($this->dimPenMemo !== null && $this->dimPenMemoOpacity === $opacity) {
            return $this->dimPenMemo;
        }

        if ($this->backdropMode === DimMode::Reverse) {
            // No channel is computed, so there is no ramp: the scrim either
            // swaps the terminal's own pens or it is not armed. Keying the
            // memo on the opacity still stands — the mode is readonly on this
            // instance and every with*() clone mints a fresh memo.
            $pen = self::sgrPen("\e[47;7m", "\e[27;49m");

            $this->dimPenMemo        = $pen;
            $this->dimPenMemoOpacity = $opacity;

            return $pen;
        }

        $factor = 1.0 - ($opacity / 100.0);
        $gray = (int) \round(255 * $factor);

        $pen = self::sgrPen(Color::rgb($gray, $gray, $gray)->toFg($this->colorProfile), "\e[39m");

        $this->dimPenMemo        = $pen;
        $this->dimPenMemoOpacity = $opacity;

        return $pen;
    }

    /**
     * The pen shape {@see dimPen()} returns, for one open/close pair. The SGR
     * ids the isolation fold walks are the parameter runs of those same bytes,
     * so the memo and the emitted frame cannot drift in spelling.
     *
     * @return array{open:string, close:string, openSeg:array{kind:string,bytes:string,width:int,id:string}, closeSeg:array{kind:string,bytes:string,width:int,id:string}}
     */
    private static function sgrPen(string $open, string $close): array
    {
        return [
            'open'     => $open,
            'close'    => $close,
            'openSeg'  => ['kind' => 'sgr', 'bytes' => $open, 'width' => 0, 'id' => \substr($open, 2, -1)],
            'closeSeg' => ['kind' => 'sgr', 'bytes' => $close, 'width' => 0, 'id' => \substr($close, 2, -1)],
        ];
    }

    /**
     * Split a multi-line string into an array of lines.
     *
     * Same rule as {@see Lines::split()}: a trailing "\n" closes the last
     * line rather than opening an empty one; the Slide and Scale
     * animations measure with this exact rule.
     *
     * @return list<string>
     */
    public function splitLines(string $text): array
    {
        return Lines::split($text);
    }

    /**
     * Get the maximum line width (in characters) of an array of lines.
     *
     * Cells, not bytes: every line is weighed by {@see lineWidth()}
     * (which is {@see MarkedFrame::measure()}).
     *
     * @param list<string> $lines
     */
    public function maxLineWidth(array $lines): int
    {
        $max = 0;
        foreach ($lines as $line) {
            $w = $this->lineWidth($line);
            if ($w > $max) {
                $max = $w;
            }
        }
        return $max;
    }

    /**
     * Get the display width of a single line, in terminal cells.
     *
     * ANSI escapes and sugar-mouse zone markers (the U+E000 id U+E001
     * envelopes {@see mark()} adds) cost zero cells and are excluded —
     * the same accounting the compositor and the Scanner use. Delegates
     * to {@see MarkedFrame::measure()}; this is the pointer, not a
     * second implementation.
     */
    public function lineWidth(string $line): int
    {
        return MarkedFrame::measure($line);
    }

    /**
     * Create a new instance with updated properties.
     *
     * Nullable fields use paired `…Set` sentinels so an explicit null
     * CLEARS the value (house immutable-fluent law): without a sentinel,
     * `?? $this->x` cannot distinguish "set to null" from "leave alone".
     */
    private function mutate(
        ?int $backdropOpacity = null,
        ?DimMode $backdropMode = null,
        AnimationKind|Fade|Scale|Slide|null $animation = null,
        bool $animationSet = false,
        ?int $zIndex = null,
        ?bool $clickOutsideDismiss = null,
        ?bool $autoSize = null,
        ?Border $border = null,
        bool $borderSet = false,
        ?Scanner $scanner = null,
        ?string $lastRendered = null,
        bool $lastRenderedSet = false,
        ?Mark $marker = null,
        ?Position $vPosition = null,
        bool $vPositionSet = false,
        ?Position $hPosition = null,
        bool $hPositionSet = false,
        ?int $posX = null,
        ?int $posY = null,
        ?string $content = null,
        ?bool $reducedMotion = null,
        ?SegmentMemo $segments = null,
        ?ColorProfile $colorProfile = null,
        ?bool $opaqueForeground = null,
    ): self {
        return new self(
            backdropOpacity: $backdropOpacity ?? $this->backdropOpacity,
            backdropMode: $backdropMode ?? $this->backdropMode,
            animation: $animationSet ? $animation : $this->animation,
            zIndex: $zIndex ?? $this->zIndex,
            clickOutsideDismiss: $clickOutsideDismiss ?? $this->clickOutsideDismiss,
            autoSize: $autoSize ?? $this->autoSize,
            border: $borderSet ? $border : $this->border,
            // Carry the scanned zones forward: lastRendered rides every clone,
            // so dropping the scanner here would leave isClickOutside()'s
            // "forgot to scan" guard muted while hit() answered from an
            // empty zone set — every click would read as outside.
            scanner: $scanner ?? $this->scanner,
            lastRendered: $lastRenderedSet ? $lastRendered : $this->lastRendered,
            marker: $marker ?? $this->marker,
            session: $this->session,
            vPosition: $vPositionSet ? $vPosition : $this->vPosition,
            hPosition: $hPositionSet ? $hPosition : $this->hPosition,
            posX: $posX ?? $this->posX,
            posY: $posY ?? $this->posY,
            content: $content ?? $this->content,
            reducedMotion: $reducedMotion ?? $this->reducedMotion,
            segments: $segments ?? $this->segments,
            colorProfile: $colorProfile ?? $this->colorProfile,
            opaqueForeground: $opaqueForeground ?? $this->opaqueForeground,
        );
    }

    /**
     * Build a Buffer from a multi-line string output.
     *
     * Walks each row with a terminal-faithful tokenizer (mirroring the
     * sugar-vterm emulator's cell representation, ESC-2/ESC-3 in commit
     * 9a8c8879c) so the diff compares what a terminal would actually
     * SHOW, not raw bytes:
     *
     *  - grapheme clusters get their DISPLAY width from Width::of();
     *    a width-2 head is followed by a Cell::continuation() tail, so
     *    CJK text lands on the columns the terminal paints it on.
     *  - CSI SGR sequences mutate a running pen; every cell stamped
     *    after them carries that Style, so a style-only frame change
     *    (e.g. backdrop opacity) is visible to Cell::equals() and
     *    produces a delta instead of being diffed away.
     *  - OSC 8 hyperlinks open/close a running link pen (an empty URI
     *    closes; SGR reset does NOT, per xterm) and other OSC sequences
     *    are consumed through BEL/ST — never emitted as visible cells.
     *  - sugar-mouse zone sentinels (U+E000 id U+E001 triples) are the
     *    scanner's addressing, not content: they consume ZERO columns
     *    here, exactly as MarkedFrame/composite() charge them (they still
     *    occupy bytes in the frame — see mark() and the README strip duty).
     *
     * Rows are split with a raw explode("\n"), NOT {@see Lines::split()}:
     * the buffer addresses fixed-height rows, so a trailing empty line
     * must STAY (it is a real blank row at the frame's bottom edge);
     * Lines::split() drops it, which would desync row indexing from the
     * height the caller passed in.
     *
     * @param string $output Multi-line string from composite()
     * @param int    $width  Buffer width in cells
     * @param int    $height Buffer height in rows
     */
    private function bufferFromOutput(string $output, int $width, int $height): Buffer
    {
        $lines = \explode("\n", $output);
        /** @var list<Cell> $grid */
        $grid = [];
        for ($row = 0; $row < $height; $row++) {
            foreach ($this->paintRow($lines[$row] ?? '', $width) as $cell) {
                $grid[] = $cell;
            }
        }

        return Buffer::fromGrid($width, $height, $grid);
    }

    /**
     * Tokenize one rendered row into exactly $width grid cells.
     *
     * @return list<Cell>
     */
    private function paintRow(string $line, int $width): array
    {
        // Sparse placement first; untouched columns materialize as blanks
        // only at the return leg. This keeps fromGrid()'s exact width*height
        // contract regardless of where the walk stops (row overrun,
        // unplaceable wide glyph) without allocating — and then overwriting —
        // a blank for every painted column (sugar-overlay-078).
        /** @var array<int, Cell> $cells */
        $cells = [];

        $pen  = null;   // running SGR style
        $link = null;   // running OSC 8 link (survives SGR reset, per xterm)

        $len = \strlen($line);
        $pos = 0;
        $col = 0;

        while ($pos < $len) {
            $byte = $line[$pos];

            // ESC-introducers: CSI and OSC only — both consume zero columns.
            if ($byte === "\e" && $pos + 1 < $len) {
                $intro = $line[$pos + 1];

                if ($intro === '[') {
                    // CSI: parameters run until the first final byte (0x40–0x7E).
                    // Only SGR ('m') feeds the pen; cursor moves and the rest are
                    // skipped whole (the old ctype_alpha scan mis-terminated on
                    // parameter bytes like 'p' or '>').
                    $p = $pos + 2;
                    while ($p < $len && \ord($line[$p]) < 0x40) {
                        $p++;
                    }
                    if ($p < $len && $line[$p] === 'm') {
                        $pen = self::penFromSgr(\substr($line, $pos + 2, $p - $pos - 2), $pen);
                    }
                    $pos = $p < $len ? $p + 1 : $len;
                    continue;
                }

                if ($intro === ']') {
                    // OSC: terminated by BEL or ST (ESC \). An ESC NOT
                    // followed by the ST backslash terminates the OSC at
                    // the ESC itself, and that ESC is re-parsed as the next
                    // sequence's introducer — swallowing it blind (plus one
                    // more byte, the old `$tail + 2`) used to paint the
                    // opener's parameters (e.g. "0m") as literal cells.
                    $tail = $pos + 2 + \strcspn($line, "\x07\x1b", $pos + 2);
                    $body = \substr($line, $pos + 2, $tail - $pos - 2);
                    if ($tail >= $len) {
                        // Unterminated OSC swallows the rest of the row,
                        // matching the emulator.
                        $pos = $len;
                    } elseif ($line[$tail] === "\x07") {
                        $pos = $tail + 1; // BEL consumed
                    } elseif (($line[$tail + 1] ?? '') === '\\') {
                        $pos = $tail + 2; // real ST (ESC \)
                    } else {
                        $pos = $tail;     // bare ESC: re-read it as an introducer
                    }
                    $link = self::linkFromOsc($body, $link);
                    continue;
                }

                // Any other two-byte ESC sequence (ESC ( B charset selects, a
                // stray ST, …): consume both bytes without touching the pens.
                $pos += 2;
                continue;
            }

            // sugar-mouse zone sentinels: U+E000 … U+E001 triples (the id
            // rides BETWEEN them in plain ASCII) plus stray closes are
            // zero-column to a terminal. An unmatched open swallows the tail.
            if ($byte === "\xEE" && $pos + 2 < $len && $line[$pos + 1] === "\x80") {
                if ($line[$pos + 2] === "\x80") { // U+E000 OPEN — skip id to CLOSE
                    $close = \strpos($line, Sanitize::ZONE_SENTINEL_CLOSE, $pos + 3);
                    $pos = $close === false ? $len : $close + 3;
                    continue;
                }
                if ($line[$pos + 2] === "\x81") { // U+E001 CLOSE without an OPEN
                    $pos += 3;
                    continue;
                }
            }

            $cluster = Cluster::next($line, $pos);
            $gw      = Width::of($cluster);

            if ($gw === 0) {
                // Combining marks / ZWJ joiners render inside the preceding
                // cell; giving them their own column would shift the row
                // against the terminal's own layout. Drop them (the base
                // grapheme already placed at this column carries the glyph).
                $pos += \strlen($cluster);
                continue;
            }

            if ($col + $gw > $width) {
                break; // no room left on this row (wide glyph at last column)
            }

            $cells[$col] = Cell::new($cluster, $pen, $link, $gw);
            if ($gw === 2) {
                $cells[$col + 1] = Cell::continuation();
            }
            $col += $gw;
            $pos += \strlen($cluster);
        }

        // Untouched trailing columns materialize as blanks here. The walk
        // advances strictly leftward, so the keys below are contiguous and
        // this stays a list (sugar-overlay-078 lazy-allocation leg).
        for ($i = 0; $i < $width; $i++) {
            $cells[$i] ??= Cell::new(' ', null, null, 1);
        }

        /** @var list<Cell> $cells */
        return $cells;
    }

    /**
     * Merge one CSI SGR parameter string into the live pen.
     *
     * A thin shell over {@see SgrWalker::fold()} — the ONE parser this lib
     * shares with the splice neutralizer (sugar-overlay-004: two hand-rolled
     * `explode(';')` walks drifted on exactly the rules the walker now holds
     * once: colon sub-parameters, and the no-op shape of a malformed or
     * last-parameter 38/48). The fold mirrors sugar-cellbuffer's private
     * `Buffer::styleFromSgr()` — reset, 16-color + bright ranges, 38;5/38;2
     * and 48;5/48;2 color keys (colon and semicolon forms), 39/49 default
     * colors, and the attribute on-codes — so veil's diff pen and
     * sugar-cellbuffer's own parse agree on what a style means. Promoting
     * THAT copy into the shared API is the owner-gated leg of SO-06: a
     * report row, not minted here.
     * SGR reset deliberately does NOT clear the link pen (xterm scopes
     * links to the OSC 8 protocol).
     *
     * Out-of-range color operands are CLAMPED into 0–255 (see
     * SgrWalker::channel()), never bit-masked — truecolor components and
     * 38;5/48;5 palette indices alike, the same rule sugar-cellbuffer's
     * styleFromSgr() applies. The pen is re-encoded into every delta, so a
     * wrapped component or an index past the palette would repaint a cell
     * in a color the full frame never showed.
     */
    private static function penFromSgr(string $params, ?BufferStyle $carry): ?BufferStyle
    {
        $pen = SgrWalker::fold($params, [
            'fg'    => $carry?->fg(),
            'bg'    => $carry?->bg(),
            'attrs' => $carry?->attrs() ?? 0,
        ]);

        return $pen['fg'] !== null || $pen['bg'] !== null || $pen['attrs'] !== 0
            ? new BufferStyle($pen['fg'], $pen['bg'], $pen['attrs'])
            : null;
    }

    /**
     * Apply one OSC body to the link pen: OSC 8 opens (or, with an empty
     * URI, closes) a hyperlink; every other OSC code is consumed without
     * touching the pen.
     */
    private static function linkFromOsc(string $body, ?Hyperlink $carry): ?Hyperlink
    {
        if (!\str_starts_with($body, '8;')) {
            return $carry;
        }
        $rest = \substr($body, 2);
        $sep  = \strpos($rest, ';');
        if ($sep === false) {
            return $carry; // malformed OSC 8 (no URI field) — leave pen unchanged
        }
        $params = \substr($rest, 0, $sep);
        $url    = \substr($rest, $sep + 1);

        if ($url === '') {
            return null; // empty URI closes the link (OSC 8 spec)
        }

        // The body is cut at BEL/ST, but nothing stops OTHER C0 bytes
        // (CR, LF, NUL) from riding inside the URL — Hyperlink's ctor
        // guard (which throws on /[\x00-\x1f\x7f]/) is load-bearing here,
        // not belt-and-braces. A hostile frame reaching this point (a
        // raw-with-content URL with an embedded newline) must degrade to
        // "no link" rather than abort the whole diff pass.
        \preg_match('/(?:\A|:)id=([^:]*)/', $params, $m);
        try {
            return new Hyperlink($url, $m[1] ?? '');
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Reset the diff state, forcing the next composite to emit a full frame.
     *
     * Dimension changes already force a full frame on their own, so this is
     * for OUT-OF-BAND invalidation: something other than this veil painted
     * over the terminal, or the cursor position is no longer trusted, and
     * the remembered frame no longer describes the screen.
     *
     * NOTE: This does NOT reset the scanner state. Hit-testing reads the
     * zones from the most recent scan() output — Scanner::scan() replaces
     * zones wholesale, so a re-scan after the next render refreshes them;
     * zones are not accumulated across frames. If you need an unscanned
     * instance, create a new Veil instead.
     *
     * @see scan()
     * @see withoutSession()
     */
    public function resetPreviousFrame(): void
    {
        $this->session->reset();
        // Re-arm the empty-scrim tripwire for the lineage (sugar-overlay-049):
        // reset means fresh start, and the latch is keyed on this very
        // session object, so forgetting the frame forgets the announcement too.
        if (self::$emptyScrimLatches !== null) {
            unset(self::$emptyScrimLatches[$this->session]);
        }
    }

    /**
     * Copy-construct this veil, swapping the diff session (SO-22,
     * sugar-overlay-033): the ONE enumeration point for "carry every
     * field unchanged". mutate() changes selected fields; rebuild()
     * changes none but the session.
     *
     * ImmutabilityFieldParityTest pins that this body names every
     * constructor parameter — the "do not forget a new field" warning is
     * executable, not tribal: add a ctor field without carrying it here
     * and that suite goes red.
     */
    private function rebuild(?RenderSession $session = null): self
    {
        return new self(
            backdropOpacity: $this->backdropOpacity,
            backdropMode: $this->backdropMode,
            animation: $this->animation,
            zIndex: $this->zIndex,
            clickOutsideDismiss: $this->clickOutsideDismiss,
            autoSize: $this->autoSize,
            border: $this->border,
            scanner: $this->scanner,
            lastRendered: $this->lastRendered,
            marker: $this->marker,
            session: $session ?? new RenderSession(),
            vPosition: $this->vPosition,
            hPosition: $this->hPosition,
            posX: $this->posX,
            posY: $this->posY,
            content: $this->content,
            reducedMotion: $this->reducedMotion,
            segments: $this->segments,
            colorProfile: $this->colorProfile,
            opaqueForeground: $this->opaqueForeground,
        );
    }

    /**
     * Return a copy of this veil with a fresh RenderSession.
     *
     * This ensures that when a veil is reused in a stacking context,
     * inner compositing operations always emit FULL frames rather than
     * deltas that would otherwise corrupt the chaining computation.
     */
    public function withoutSession(): self
    {
        return $this->rebuild();
    }
}
