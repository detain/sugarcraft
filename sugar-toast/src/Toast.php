<?php

declare(strict_types=1);

namespace SugarCraft\Toast;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Style;
use SugarCraft\CellBuffer\Region;
use SugarCraft\CellBuffer\Position as BufferPosition;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * Floating alert notification renderer.
 *
 * Renders one or more toast alerts (error/warning/info/success) at a fixed
 * screen position, composited over a background view. Stacked/queued alerts
 * are bounded by maxConcurrent + the Overflow strategy; runnable demos live
 * in examples/ (basic.php, types.php, accessibility.php, actions.php).
 *
 * Design antecedent: DaltonSW/bubbleup. Its RegisterNewAlertType seam is
 * the immutable {@see AlertTypeRegistry} handed to withTypeRegistry():
 * string types resolve registry-first, then the four built-ins (README
 * 'Alert Types').
 *
 * @see https://github.com/DaltonSW/bubbleup
 */
final class Toast
{
    /**
     * sugar-mouse zone sentinels (U+E000 OPEN / U+E001 CLOSE). This lib does
     * NOT emit them and depends on nothing that does — the constants exist
     * solely so a marked-frame host's OWN markers survive the composite
     * (see carryHostZoneMarkers()).
     */
    private const ZONE_OPEN = "\u{e000}";
    private const ZONE_CLOSE = "\u{e001}";

    /**
     * Hard per-dimension ceiling for view()/actionRects()/actionAt() viewport
     * dimensions. The frame Buffer allocates width*height cells
     * eagerly, and a mis-parsed winsize used to reach Buffer::new unbounded —
     * an OOM Error a host cannot even catch. Out-of-range dimensions now fail
     * loud with a descriptive InvalidArgumentException instead of allocating.
     * 4 096 sits two orders of magnitude above any shipped emulator; the
     * per-dimension arms alone still admitted 4095x4095 (~1.6e7 cells) before
     * MAX_VIEWPORT_CELLS below bounded the product. The frame this lib
     * ALLOCATES is derived (background line count, stack height), so
     * {@see guardFrame()} re-passes both ceilings on the derived
     * (frameWidth, contentHeight) pair before Buffer::new — a tall
     * background string fails loud through the same door (sugar-toast-007).
     */
    public const MAX_VIEWPORT_DIMENSION = 4096;

    /**
     * Product cap on viewport cells (width x height) — the allocation the
     * frame Buffer actually pays for. A ~1000x1000 grid is already far past
     * any terminal, yet a huge-but-thin winsize stays legitimate (4096x244
     * passes). Breaching the cap fails loud with the same throw-before-allocate
     * InvalidArgumentException as the per-dimension ceilings — on the
     * derived frame pair too (see {@see guardFrame()}, sugar-toast-007).
     */
    public const MAX_VIEWPORT_CELLS = 1_000_000;

    /**
     * Display-cell ceiling for a single alert message.
     * The README used to sell "arbitrary length, word-wrapped" and the queue
     * caveat only bounded alert COUNT — a remote string 100x longer than any
     * viewport was an amplifier for the (now-linear) renderer and for the
     * stack geometry. Over the cap the message truncates with a visible
     * ' …[truncated]' marker (leading space, ellipsis); the full text still
     * rides the Alert into history(). 8 192 cells ≈ 170 wrapped rows at the
     * default width — past any readable notification, far below any hostile
     * budget.
     */
    public const MAX_MESSAGE_CELLS = 8192;

    /**
     * Action buttons rendered per alert. Extra
     * buttons fold into a '[+N more]' row (expandable by the host, see
     * withActionsExpanded()) instead of growing the box without bound;
     * hidden actions stay reachable via the Alert in history()/activeAlerts().
     */
    public const MAX_ACTIONS_PER_ALERT = 64;

    /**
     * Action buttons rendered once the host EXPANDED an alert's fold
     * ({@see withActionsExpanded()}). Still a hard ceiling — the render
     * budget the 64 cap protects does not vanish on a click; past this the
     * fold is dim prose again and the rest stays reachable via the Alert.
     */
    public const MAX_EXPANDED_ACTIONS = 512;

    // Configuration
    private int $maxWidth   = 50;
    private int $minWidth   = 0;
    private Position $position = Position::TopLeft;
    private SymbolSet $symbols = SymbolSet::Unicode;
    private ?float $duration = null;  // seconds, null = no auto-dismiss

    /**
     * Vertical ceiling for a SINGLE rendered box, in rows — opt-in, see
     * withMaxBoxHeight(). null = no ceiling: the published growth rule, one
     * over-tall box GROWS the frame (fold-to-fit only arms for stacks).
     */
    private ?int $maxBoxHeight = null;

    /** Internal queue of active alerts. */
    private array $queue = [];

    /**
     * Dismissed flag — if true, Toast won't render any alerts ("stop
     * rendering until cleared"): {@see clear()} is the documented revival and
     * also resets this flag, while {@see alert()} / {@see progressToast()} /
     * {@see push()} refuse to queue into a dead instance.
     */
    private bool $dismissed = false;

    /**
     * Host-consumed flag: whether the host should dismiss on Escape key
     * press. The renderer stores this preference; it does not handle input
     * itself. Polarity note: upstream bubbleup treats ESC-close as an explicit
     * opt-in; flipped to default-on here because the flag is inert unless the
     * host wires it — the renderer never consumes keypresses either way.
     */
    private bool $allowEscToClose = true;

    /** Opt-in accessible chrome: severity word in the header + numeric percentage on progress rows. Default OFF keeps every existing frame byte-identical. */
    private bool $accessibleText = false;

    /**
     * Carry the host's U+E000..U+E001 zone markers through the composite.
     *
     * ON (default) preserves every published frame byte-for-byte: covered
     * sentinel cells are restored from the background so open/close pairing
     * survives the blit, at the documented cosmetic cost of holes in the box
     * chrome. OFF restores full chrome at the mirror-image cost: a marker
     * span running under the toast loses its covered half — hosts that read
     * zone spans back out of the composited output but prefer visual
     * integrity opt out. See sugar-toast finding 061.
     */
    private bool $hostZoneCarry = true;

    /**
     * Per-instance layout memo keyed by (background, width, height):
     * ['key'=>[bg,w,h],'layout'=>?array,'output'=>string,'frame'=>?ToastFrame].
     * mutate() drops it on every state change, so the frame the hit-test
     * doors read can never lag the queue they describe (finding 001).
     */
    private ?array $frameMemo = null;

    /**
     * Maximum number of concurrent alerts (null = unlimited).
     *
     * Growth caveat, stated honestly: with the default null cap the queue only
     * shrinks through `dismiss()`, `clear()`, or the opportunistic prune that
     * now runs on every write, so persistent (non-expiring) alerts accumulate
     * without bound until the host clears them.
     */
    private ?int $maxConcurrent = null;

    /** Overflow strategy when queue exceeds maxConcurrent. */
    private Overflow $overflow = Overflow::DropOldest;

    /** Maximum number of entries kept in the history log (null = unbounded). */
    private ?int $historyLimit = 100;

    /** History log of departed alerts: dismissals, evictions, refusals, prunes. */
    private HistoryLog $historyLog;

    /** Custom alert types; null = built-ins only. */
    private ?AlertTypeRegistry $typeRegistry = null;

    /**
     * Alerts whose action fold the host expanded. Holds the Alert instances
     * themselves (identity, not spl_object_id): a retained reference keeps an
     * id from being recycled onto a different alert and expanding it by
     * accident. Pruned to the live queue on every expansion write.
     *
     * @var list<Alert>
     */
    private array $expanded = [];

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    public function __construct(int $maxWidth = 50)
    {
        // st-S04 (sugar-toast-010): the construction door used to take the
        // garbage the setter door refuses — new Toast(0) silently floored to
        // a permanently unreadable 1-cell box. One width, one refusal family.
        if ($maxWidth <= 0) {
            self::refuseNonPositiveCap('new Toast() $maxWidth');
        }
        $this->maxWidth = $maxWidth;
        $this->historyLog = HistoryLog::new();
    }

    public static function new(int $maxWidth = 50): self
    {
        return new self($maxWidth);
    }

    // -------------------------------------------------------------------------
    // Configuration (fluent with*)
    // -------------------------------------------------------------------------

    public function withMaxWidth(int $w): self
    {
        if ($w <= 0) {
            self::refuseNonPositiveCap('withMaxWidth()');
        }
        return $this->mutate(['maxWidth' => $w]);
    }

    /**
     * The ONE non-positive-cap refusal shared by every width door —
     * `new Toast()`/`Toast::new()` and `withMaxWidth()` — so the ctor cannot
     * silently accept what the setter refuses (st-S04 / sugar-toast-010).
     */
    private static function refuseNonPositiveCap(string $door): never
    {
        throw new \InvalidArgumentException(
            $door . ': positive cells = the box cap; there is no non-positive width — '
            . 'a zero/negative value would floor silently to a permanently unreadable 1-cell box, '
            . 'refused like withMaxConcurrent() refuses its below-1 cap'
        );
    }

    /**
     * Fit-content floor in cells — a MASTER SWITCH, not just a floor:
     * 0 (default) keeps the box FIXED at full width (maxWidth, capped by the
     * frame); ANY positive value engages fit-content sizing, where the box
     * shrinks toward its message between this floor and maxWidth. A caller
     * setting withMinWidth(20) "to allow narrow alerts" flips the whole width
     * model — that is the switch engaging, not a side effect.
     *
     * The explicit spellings of the two modes are withFitContent(int) and
     * withFixedWidth(); this is their BC alias and stays byte-identical to
     * them (a positive floor is the same mutate, 0 is the same sentinel).
     *
     * Clamp law (st-S04 / sugar-toast-012, doc-truth): the floor can never
     * outgrow the cap — a floor above maxWidth is meaningless and THE CAP
     * WINS (resolveWidth clamps the floor under the cap, no throw). The two
     * doors cannot see each other, so no ordering-dependent validation is
     * possible; the law is documented, not enforced.
     */
    public function withMinWidth(int $w): self
    {
        if ($w < 0) {
            throw new \InvalidArgumentException(
                'withMinWidth(): 0 is the FIXED-WIDTH sentinel (box holds its full width cap, no fit-content), '
                . 'positive cells enable fit-content between this floor and maxWidth — only NEGATIVE is meaningless here'
            );
        }
        return $this->mutate(['minWidth' => $w]);
    }

    /**
     * Engage the fit-content master switch by name: the box shrinks toward
     * its message, never below $floorCells and never above the maxWidth cap.
     * Equivalent to the BC alias withMinWidth($floorCells); a fit mode with
     * no positive floor to hold is a contradiction, so 0 and negatives throw
     * (call withFixedWidth() to disengage the switch instead).
     *
     * Clamp law (sugar-toast-012): a floor above the cap is meaningless —
     * the cap wins, no throw (the doors cannot see each other; see
     * withMinWidth()).
     */
    public function withFitContent(int $floorCells): self
    {
        if ($floorCells <= 0) {
            throw new \InvalidArgumentException(
                'withFitContent(): fit-content needs a POSITIVE floor in cells — '
                . '0 is the FIXED-WIDTH sentinel (call withFixedWidth()), negatives are meaningless; '
                . 'a non-positive floor would engage nothing'
            );
        }
        return $this->withMinWidth($floorCells);
    }

    /**
     * Disengage the fit-content master switch by name: boxes hold FIXED full
     * width at the maxWidth cap (capped by the render frame). Equivalent to
     * the BC alias withMinWidth(0), the default mode.
     */
    public function withFixedWidth(): self
    {
        return $this->withMinWidth(0);
    }

    public function withPosition(Position $pos): self
    {
        return $this->mutate(['position' => $pos]);
    }

    public function withSymbolSet(SymbolSet $set): self
    {
        return $this->mutate(['symbols' => $set]);
    }

    /**
     * Auto-dismiss alerts after $duration seconds.
     * Pass null to disable auto-dismiss. This instance default is one leg of
     * the expiry map — see the README table ("Expiry at a glance", under
     * Persistent Alerts).
     *
     * The fail-fast counterpart of withMaxConcurrent()'s cap-below-1 and
     * withHistoryLimit()'s negative-argument refusals: a zero or negative
     * timer silently births every queued alert already expired — nothing
     * renders, nothing errors, and secondsUntilNextExpiry() pins at 0.0
     * for a host ticking on it. NAN/INF never expire anything honestly.
     *
     * @throws \InvalidArgumentException when $seconds is set but not a finite
     *         positive duration (null = never expires; positive seconds = TTL)
     */
    public function withDuration(?float $seconds): self
    {
        if ($seconds !== null && (!\is_finite($seconds) || $seconds <= 0)) {
            throw new \InvalidArgumentException(
                'withDuration(): null = never expires; positive seconds = TTL — '
                . "NAN/INF and values <= 0 are refused (a zero/negative timer silently "
                . "suppresses every alert), got {$seconds}"
            );
        }
        return $this->mutate(['duration' => $seconds]);
    }

    /**
     * Ceiling for a SINGLE rendered box, in rows (opt-in; null = no
     * ceiling, which keeps every existing frame byte-identical).
     *
     * The published growth rule (README, Stacking & The Frame): fold-to-fit
     * arms for MULTI-box stacks only, so one alert taller than the canvas
     * GROWS the frame — the box, not the viewport, sets the height. This
     * door budgets that single box instead: an over-tall box is clipped to
     * the ceiling, keeping its top (header) rows, and its tail is replaced
     * by one dim '+N hidden' fold row in the stack-fold grammar
     * ({@see foldToFit()}), so the box ends exactly at the ceiling. The
     * clipped rows leave the PAINTED surface only — the full message and
     * any action buttons the clip buried still ride the Alert in
     * activeAlerts()/history(); a button the clip buried is dropped from
     * actionRects() as well, so the hit-test never claims a control the
     * pixels do not paint (the layout() invariant). Hosts with clickable
     * actions must therefore keep the ceiling above the button band to
     * leave those buttons dispatchable.
     *
     * @throws \InvalidArgumentException when $rows is set below 2 — a
     *         clipped box keeps at least one row plus the fold row, and a
     *         0/negative ceiling would silence the alert it exists to size
     */
    public function withMaxBoxHeight(?int $rows = null): self
    {
        if ($rows !== null && $rows < 2) {
            throw new \InvalidArgumentException(
                'withMaxBoxHeight(): null = no ceiling (the published growth rule); a clipped box '
                . "keeps at least one row plus the '+N hidden' fold row, so the minimum ceiling is 2 — got {$rows}"
            );
        }
        return $this->mutate(['maxBoxHeight' => $rows]);
    }

    /** Returns the single-box row ceiling (see {@see withMaxBoxHeight()}). */
    public function maxBoxHeight(): ?int
    {
        return $this->maxBoxHeight;
    }

    /**
     * Register custom alert types (bubbleup's `RegisterNewAlertType`, as a
     * value). String types passed to alert()/progressToast() then resolve
     * registry-first and fall back to the four built-ins, so a registered
     * `deploy` type paints its own prefix/color while an unregistered
     * unknown string still throws.
     */
    public function withTypeRegistry(?AlertTypeRegistry $registry): self
    {
        return $this->mutate(['typeRegistry' => $registry]);
    }

    /**
     * Set the allowEscToClose preference flag.
     *
     * This is a host-consumed flag — the renderer stores the preference and
     * exposes it via allowEscToClose() so a host's key handler can decide
     * whether Escape dismisses. The library itself does not handle input.
     */
    public function withAllowEscToClose(bool $allow): self
    {
        return $this->mutate(['allowEscToClose' => $allow]);
    }

    /**
     * Opt into a text channel for information the frame otherwise carries
     * ONLY as color, glyph, or block-run length:
     * the severity word (`Warning`, `Error`, … via `ToastType::label()`, so
     * it follows the active locale) joins the header, and progress rows
     * print the numeric percentage beside the bar. Default OFF — the plain
     * renderer's byte output is unchanged for every existing host.
     */
    public function withAccessibleText(bool $on = true): self
    {
        return $this->mutate(['accessibleText' => $on]);
    }

    /**
     * Opt in/out of carrying host zone markers through the composite.
     *
     * Default ON is today's published byte shape (see the $hostZoneCarry
     * property); OFF trades zone-span fidelity for unbroken box chrome.
     */
    public function withHostZoneCarry(bool $on = true): self
    {
        return $this->mutate(['hostZoneCarry' => $on]);
    }

    /** Returns the accessible-text preference flag (see {@see withAccessibleText()}). */
    public function accessibleText(): bool
    {
        return $this->accessibleText;
    }

    /**
     * Returns the allowEscToClose preference flag.
     *
     * Host code can read this to determine whether the user has requested
     * Escape-to-dismiss behavior. The renderer itself does not act on it.
     */
    public function allowEscToClose(): bool
    {
        return $this->allowEscToClose;
    }

    /**
     * Set the maximum number of concurrent alerts.
     * Pass null for unlimited.
     *
     * A cap below 1 is refused: it would silence the entire notification
     * system with no error — the fail-fast counterpart
     * of withHistoryLimit()'s negative-argument throw.
     *
     * @throws \InvalidArgumentException when $max is set but smaller than 1
     */
    public function withMaxConcurrent(?int $max): self
    {
        if ($max !== null && $max < 1) {
            throw new \InvalidArgumentException(
                "withMaxConcurrent() expects a cap >= 1 or null for unlimited; got {$max} — "
                . 'a zero/negative cap silently suppresses every alert'
            );
        }
        return $this->mutate(['maxConcurrent' => $max]);
    }

    /**
     * Set the overflow strategy when maxConcurrent is exceeded.
     */
    public function withOverflow(Overflow $overflow): self
    {
        return $this->mutate(['overflow' => $overflow]);
    }

    /**
     * Cap the history log at $limit entries, evicting the oldest first
     * (the Overflow::DropOldest policy applied to history). The default is
     * 100; pass null to keep every dismissed alert unbounded.
     *
     * @throws \InvalidArgumentException when $limit is negative
     */
    public function withHistoryLimit(?int $limit): self
    {
        if ($limit !== null && $limit < 0) {
            throw new \InvalidArgumentException(
                "History limit must be >= 0 or null (unbounded), got {$limit}"
            );
        }
        return $this->mutate(['historyLimit' => $limit]);
    }

    /**
     * Create a new instance with the given changes merged in.
     *
     * Mirrors the Mutable trait pattern from sugar-core but avoids requiring
     * readonly fields or constructor-param-only initialization.
     */
    private function mutate(array $changes): self
    {
        $clone = clone $this;
        foreach ($changes as $k => $v) {
            $clone->{$k} = $v;
        }
        return $clone;
    }

    /**
     * Fresh state is a fresh frame: every door that clones (mutate() or the
     * raw queue-arrival clones) sheds the render memo in this one choke, so
     * no clone can ever serve bytes computed from its parent's queue.
     */
    private function __clone()
    {
        $this->frameMemo = null;
    }

    // -------------------------------------------------------------------------
    // Alert operations
    // -------------------------------------------------------------------------

    /**
     * Add an alert to the queue. Returns a new Toast instance.
     *
     * Param order: the two expiry knobs are NOT adjacent — $expiresAt is the
     * 3rd positional parameter and $ttlSeconds the 6th, with $actions and $id
     * between them; call with named arguments when either knob is set. What
     * each knob (and a null) means at every door is the README's consolidated
     * expiry table ("Expiry at a glance", under Persistent Alerts).
     *
     * If $expiresAt is provided, it overrides the configured duration; when it
     * is left null the alert INHERITS withDuration() — a null $expiresAt is
     * "use the default", not "never expire". For a persistent alert keep the
     * toast's duration unset (the default, or withDuration(null)), queue a
     * ->withCancelledExpiry() Alert via push() (that sets the explicit persistent
     * sentinel, which the inheritance door honors),
     * or call cancelAlert() on a queued alert. Accepts a ToastType or a
     * string type name (case-insensitive).
     *
     * The message text is app-supplied: inline SGR sequences in it are honored
     * as styling (re-encoded through the cell grid), but raw control bytes can
     * never reach the output — action labels obey the same law, normalized at
     * Action construction (only inline SGR survives there) — see the README
     * "Security & Trust Boundary" section for the host-side Sanitize contract.
     *
     * When maxConcurrent is set and the queue would exceed it, applies
     * the configured overflow strategy (DropOldest, DropNewest, or Enqueue).
     * Expired alerts sitting in the queue are pruned first, on this write.
     *
     * @param string|null $id  Stable identity: re-queuing with the same id
     *        REPLACES the live alert in place instead of appending a second
     *        box (progress/feedback toasts; see progressToast()).
     * @param list<Action>|null $actions  Clickable action buttons to render beneath the message
     * @param float|null $ttlSeconds  Relative lifetime resolved AT THIS DOOR
     *        into an absolute epoch ($expiresAt = microtime(true) + $ttlSeconds)
     *        — mutually exclusive with $expiresAt (supplying both throws); the
     *        door refuses $ttlSeconds that are not a finite number above 0
     *        ({@see Alert::TTL_RULE}) rather than minting an immortal or
     *        born-expired alert, so the resolved instant always rides the
     *        epoch guards as a hand-passed one would.
     * @throws \InvalidArgumentException when $expiresAt is not a finite
     *         absolute epoch — NAN/INF never expire, and a duration-shaped
     *         value below the epoch floor is a silently invisible alert
     *         otherwise — or when $expiresAt and $ttlSeconds are both supplied.
     * @throws \LogicException when the toast has been dismissed — call clear() to resume
     */
    public function alert(ToastType|string $type, string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        if ($expiresAt !== null && $ttlSeconds !== null) {
            throw new \InvalidArgumentException(
                'alert() $expiresAt and $ttlSeconds are mutually exclusive — an absolute epoch and a '
                . 'relative lifetime name the same instant; supply exactly one'
            );
        }
        if ($expiresAt !== null && (!\is_finite($expiresAt) || $expiresAt < Alert::EPOCH_FLOOR)) {
            throw new \InvalidArgumentException('alert() $expiresAt ' . Alert::EXPIRY_RULE . $expiresAt);
        }
        if ($ttlSeconds !== null) {
            // Same relative-lifetime law as Alert::withTtl()/withDuration(): a
            // zero/negative ttl resolves to a born-expired instant that sails
            // past the epoch-floor guard above (now-5 > floor), so it must die
            // here, at the door, not silently in the queue.
            if (!\is_finite($ttlSeconds) || $ttlSeconds <= 0.0) {
                throw new \InvalidArgumentException(
                    'alert() $ttlSeconds ' . Alert::TTL_RULE . $ttlSeconds
                    . ' — NAN/INF never expire and a zero/negative lifetime is born expired, '
                    . 'both silently; the resolved expiry must be a finite absolute epoch timestamp above the floor'
                );
            }
            $expiresAt = \microtime(true) + $ttlSeconds;
        }
        [$resolvedType, $definition] = $this->resolveType($type);

        $clone = clone $this;
        $alert = new Alert($resolvedType, $message, $expiresAt, null, $actions ?? [], id: $id, definition: $definition);
        if ($expiresAt === null && $clone->duration !== null) {
            $alert = $alert->withExpiry($clone->duration);
        }

        $clone->queue = $clone->appendBounded($clone->queue, $alert);
        return $clone;
    }

    /**
     * Add a progress toast — renders a progress bar beneath the message.
     *
     * The expiry knobs carry alert()'s param order and laws verbatim — see
     * the README expiry table ("Expiry at a glance", under Persistent
     * Alerts).
     *
     * @param float $progress  Value between 0.0 and 1.0 (clamped)
     * @param list<Action>|null $actions  Clickable action buttons to render beneath the progress bar
     * @param float|null $ttlSeconds  Relative lifetime resolved at this door;
     *        mutually exclusive with $expiresAt (see alert())
     * @throws \InvalidArgumentException when $expiresAt is not a finite absolute
     *         epoch (NAN/INF, or a duration-shaped value below the floor),
     *         when $expiresAt and $ttlSeconds are both supplied,
     *         or $progress is non-finite (it reaches the Alert constructor)
     * @throws \LogicException when the toast has been dismissed — call clear() to resume
     */
    public function progressToast(ToastType|string $type, string $message, float $progress, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        if ($expiresAt !== null && $ttlSeconds !== null) {
            throw new \InvalidArgumentException(
                'progressToast() $expiresAt and $ttlSeconds are mutually exclusive — an absolute epoch and a '
                . 'relative lifetime name the same instant; supply exactly one'
            );
        }
        if ($expiresAt !== null && (!\is_finite($expiresAt) || $expiresAt < Alert::EPOCH_FLOOR)) {
            throw new \InvalidArgumentException('progressToast() $expiresAt ' . Alert::EXPIRY_RULE . $expiresAt);
        }
        if ($ttlSeconds !== null) {
            // The alert() twin: a zero/negative ttl resolves past the epoch
            // floor and would queue a born-expired progress box in silence.
            if (!\is_finite($ttlSeconds) || $ttlSeconds <= 0.0) {
                throw new \InvalidArgumentException(
                    'progressToast() $ttlSeconds ' . Alert::TTL_RULE . $ttlSeconds
                    . ' — NAN/INF never expire and a zero/negative lifetime is born expired, '
                    . 'both silently; the resolved expiry must be a finite absolute epoch timestamp above the floor'
                );
            }
            $expiresAt = \microtime(true) + $ttlSeconds;
        }
        [$resolvedType, $definition] = $this->resolveType($type);

        $clone = clone $this;
        $alert = (new Alert($resolvedType, $message, $expiresAt, null, $actions ?? [], id: $id, definition: $definition))->withProgress($progress);
        if ($expiresAt === null && $clone->duration !== null) {
            $alert = $alert->withExpiry($clone->duration);
        }

        $clone->queue = $clone->appendBounded($clone->queue, $alert);
        return $clone;
    }

    /**
     * Enqueue a pre-built (optionally styled) Alert.
     *
     * Companion to {@see alert()} for callers that construct an Alert
     * directly — e.g. to attach background/foreground/border colors via
     * {@see Alert::withBackgroundColor()} / {@see Alert::withForegroundColor()}
     * / {@see Alert::withBorderColor()}. Honors the configured duration
     * (when the alert carries no expiry of its own), the expired-on-write
     * prune, and the maxConcurrent/overflow policy, exactly like {@see alert()}.
     *
     * An alert carrying a relative lifetime ({@see Alert::withTtl()}) is armed
     * here: its clock starts now, and it takes precedence over withDuration().
     * The full door × clock-anchor × space map is the README expiry table
     * ("Expiry at a glance", under Persistent Alerts).
     *
     * @throws \LogicException when the toast has been dismissed — call clear() to resume
     */
    public function push(Alert $alert): self
    {
        $clone = clone $this;

        if ($alert->ttl !== null && $alert->expiresAt === null && !$alert->persistent) {
            $alert = $alert->withExpiry($alert->ttl);
        } elseif ($alert->expiresAt === null && !$alert->persistent && $clone->duration !== null) {
            $alert = $alert->withExpiry($clone->duration);
        }

        $clone->queue = $clone->appendBounded($clone->queue, $alert);
        return $clone;
    }

    /**
     * Append an alert to a queue copy honoring the maxConcurrent/overflow
     * policy — the shared engine behind {@see alert()}, {@see progressToast()}
     * and {@see push()}.
     *
     * Expired alerts are pruned from the queue first, on this write, so a
     * long-lived instance cannot accumulate dead cruft between view() calls.
     * Each pruned departure is FILED in history, exactly like the
     * DropNewest refusal below: it rode the queue, never rendered
     * (activeAlerts() filters it), and the history row is its only trace —
     * a born-expired arrival must not vanish silently. pruneExpired() and
     * clear() stay UNFILED: they are the explicit bulk-discard doors.
     * A dismissed instance refuses new writes outright rather than queueing
     * into a renderer that will not paint them — clear() revives first.
     *
     * DropNewest discards the INCOMING alert AND files it in history — it
     * was never displayed, so the history row is its only trace and the
     * message never vanishes silently; DropOldest evicts
     * the oldest queued alert AND records the evictee in history, since it
     * lived in the queue and may have been on screen. At a zero cap there is
     * nothing to evict, so a DropOldest arrival is discarded unrecorded
     * rather than letting the queue exceed the cap (withMaxConcurrent() now refuses
     * caps below 1 — the leg is defensive depth for the shared engine).
     * An alert carrying an id that matches a live alert bypasses all policy:
     * it is an update, not an append (see the replace-by-id leg).
     * Enqueue lets the queue grow past the cap (DropOldest is the default).
     *
     * @param list<Alert> $queue
     * @return list<Alert>
     * @throws \LogicException when the toast has been dismissed
     */
    private function appendBounded(array $queue, Alert $alert): array
    {
        if ($this->dismissed) {
            throw new \LogicException(
                'Toast has been dismissed; call clear() before queueing new alerts.'
            );
        }

        // Bounded-queue law: expiry leaves on the next write, not only on
        // view() — otherwise maxConcurrent=null instances grow forever.
        // The departure is lossy in exactly the DropNewest-refusal sense:
        // the alert rode the queue, never rendered (activeAlerts() filters
        // it), and history is its only trace — so every pruned entry is
        // filed here. pruneExpired()/clear() stay UNFILED: they are the
        // explicit bulk-discard doors whose intent is discarding.
        $live = [];
        foreach ($queue as $queued) {
            if ($queued->isExpired()) {
                $this->historyLog = $this->historyLog->push($queued, $this->historyLimit);
                continue;
            }
            $live[] = $queued;
        }
        $queue = $live;

        // Update-in-place door: an alert carrying an
        // id REPLACES the live alert with the same id, at that position —
        // progress ticks must not leak a new box per frame, and a replacement
        // must not consume (or evict) a maxConcurrent slot. It rides no
        // overflow policy: the queue length is unchanged by definition.
        if ($alert->id !== null) {
            foreach ($queue as $position => $existing) {
                if ($existing->id === $alert->id) {
                    $queue[$position] = $alert;
                    return $queue;
                }
            }
        }

        if ($this->maxConcurrent !== null && \count($queue) >= $this->maxConcurrent) {
            if ($this->overflow === Overflow::DropNewest) {
                // The refused arrival was never displayed — history is its ONLY
                // trace. Filing it keeps the guarantee "no message vanishes
                // silently" symmetric with the DropOldest eviction below; a
                // host can announce over-cap arrivals without re-implementing
                // the cap check.
                $this->historyLog = $this->historyLog->push($alert, $this->historyLimit);
                return $queue;
            }
            if ($this->overflow === Overflow::DropOldest) {
                if ($queue === []) {
                    return $queue;
                }
                $victim = \array_shift($queue);
                // The evicted alert was live (queued, possibly rendered) and
                // dies silently at the cap — file it in history like any
                // dismissal so a host can still recover its text — before
                // this, only dismiss() recorded and a cap eviction
                // vanished unfiled.
                $this->historyLog = $this->historyLog->push($victim, $this->historyLimit);
            }
            // Enqueue: fall through, allow exceeding max
        }
        $queue[] = $alert;
        return $queue;
    }

    /**
     * Convenience: show an error alert. Carries the full alert() tail
     * ($expiresAt/$actions/$id/$ttlSeconds, delegated verbatim) — a shortcut
     * once took only the message, so extra positional arguments were silently
     * dropped by PHP: the buttons and id a caller believed attached existed
     * nowhere.
     *
     * @param list<Action>|null $actions
     */
    public function error(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        return $this->alert(ToastType::Error, $message, $expiresAt, $actions, $id, $ttlSeconds);
    }

    /**
     * Convenience: show a warning alert (full alert() tail, see error()).
     *
     * @param list<Action>|null $actions
     */
    public function warning(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        return $this->alert(ToastType::Warning, $message, $expiresAt, $actions, $id, $ttlSeconds);
    }

    /**
     * Convenience: show an info alert (full alert() tail, see error()).
     *
     * @param list<Action>|null $actions
     */
    public function info(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        return $this->alert(ToastType::Info, $message, $expiresAt, $actions, $id, $ttlSeconds);
    }

    /**
     * Convenience: show a success alert (full alert() tail, see error()).
     *
     * @param list<Action>|null $actions
     */
    public function success(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null): self
    {
        return $this->alert(ToastType::Success, $message, $expiresAt, $actions, $id, $ttlSeconds);
    }

    /**
     * Stop rendering and file EVERY queued alert into the history log.
     *
     * Dismiss is a MOVE, not a copy: queued alerts leave the queue —
     * including ones that expired but had not been pruned yet (they were
     * live from the host's point of view, and dismiss() is the recovery
     * door) — so a second dismiss() can neither
     * double-count history nor find leftovers. Rendering stays stopped until
     * the host calls {@see clear()} — alert() refuses meanwhile — and clear()
     * resets the flag.
     */
    public function dismiss(): self
    {
        if ($this->dismissed) {
            return $this;  // idempotent: already stopped, nothing left to move
        }

        $clone = clone $this;

        // Move EVERY queued alert to history, then empty the queue —
        // including alerts that expired but had not been pruned yet: they
        // were live from the host's point of view (queued, possibly rendered)
        // and dismiss() is the recovery door — the old expired filter gave
        // transient info ZERO recovery on the default path, a WCAG 2.2.1
        // by-default failure.
        // One merge, one slice: pushAll() is result-equivalent to the old
        // per-alert push() loop (same retained entries, same eviction under
        // any withHistoryLimit() shape) without the loop's quadratic
        // whole-list churn on this hot teardown path.
        $clone->historyLog = $clone->historyLog->pushAll($clone->queue, $clone->historyLimit);
        $clone->queue = [];

        $clone->dismissed = true;
        return $clone;
    }

    /**
     * Remove expired alerts and return a new Toast.
     */
    public function pruneExpired(): self
    {
        $clone = clone $this;
        $clone->queue = \array_values(
            \array_filter($clone->queue, fn(Alert $a): bool => !$a->isExpired())
        );
        return $clone;
    }

    /**
     * Clear the entire queue and reset the dismissed flag, resuming
     * rendering — the documented revival path after {@see dismiss()}.
     *
     * Survivors are DISCARDED, not dismissed: nothing is filed under
     * {@see history()}. A host that wants the audit trail (or the recovery
     * path) uses dismiss(); clear() is the reset door.
     */
    public function clear(): self
    {
        $clone = clone $this;
        $clone->queue = [];
        $clone->dismissed = false;
        return $clone;
    }

    /**
     * Remove the queued alert carrying $id (first match), WITHOUT recording
     * it in history — this is the lifecycle door for updates and cancellations
     * the host performs deliberately (a finished download's progress box
     * disappearing is not a dismissal). The companion of the replace-by-id
     * leg in {@see appendBounded()}: before it existed, the
     * only way to retire an alert before expiry was dismiss(), which nukes
     * the whole queue and files every survivor under history).
     *
     * Returns an identical instance when no queued alert carries $id.
     */
    public function removeAlert(string $id): self
    {
        $queue = [];
        $removed = false;
        foreach ($this->queue as $alert) {
            if (!$removed && $alert->id === $id) {
                $removed = true;
                continue;
            }
            $queue[] = $alert;
        }
        if (!$removed) {
            return $this;
        }
        return $this->mutate(['queue' => $queue]);
    }

    /**
     * Map a host-visible {@see activeAlerts()} index onto the raw queue
     * offset: an expired entry in the raw queue is invisible to the host,
     * so counting live alerts is the only mapping that can cancel the alert
     * the host believes it addressed (cancelAlert()/extendAlert() once
     * indexed the raw array, so an expired entry at slot 0 silently shifted
     * every later index and cancelled the WRONG alert).
     * Null when the index names no live alert.
     */
    private function queuedIndexAt(int $index): ?int
    {
        if ($index < 0) {
            return null;
        }
        $seen = 0;
        foreach ($this->queue as $offset => $alert) {
            if ($alert->isExpired()) {
                continue;
            }
            if ($seen === $index) {
                return (int) $offset;
            }
            $seen++;
        }
        return null;
    }

    /**
     * Cancel the expiry on the alert at $index, making it persistent —
     * $index addresses {@see activeAlerts()} (the live queue, not the raw
     * array), and the change goes through the explicit sentinel {@see
     * Alert::withCancelledExpiry()}. Has no effect if $index is out of bounds or
     * the alert is already persistent.
     */
    public function cancelAlert(int $index): self
    {
        $target = $this->queuedIndexAt($index);
        if ($target === null) {
            return $this;
        }
        $queue = $this->queue;
        $queue[$target] = $queue[$target]->withCancelledExpiry();
        return $this->mutate(['queue' => $queue]);
    }

    /**
     * Re-arm the auto-dismiss timer on the alert at $index (a
     * {@see activeAlerts()} index — the live queue) to $additionalSeconds
     * from now. This is a reset, not a push-back: extending an alert that
     * still has 30 s left by 5 s leaves it with 5 s. Has no effect if $index
     * is out of bounds or the alert never expires — a persistent alert has
     * no timer to extend (mirrors {@see extendAll()}).
     */
    public function extendAlert(int $index, float $additionalSeconds): self
    {
        $target = $this->queuedIndexAt($index);
        if ($target === null) {
            return $this;
        }
        $alert = $this->queue[$target];
        if ($alert->expiresAt === null) {
            return $this;
        }
        $queue = $this->queue;
        $queue[$target] = $alert->withExtendedExpiry($additionalSeconds);
        return $this->mutate(['queue' => $queue]);
    }

    /**
     * Re-arm the auto-dismiss timer on every expiring alert to
     * $additionalSeconds from now (a reset — see {@see extendAlert()}).
     * Only affects alerts that have an expiry; non-expiring alerts are unchanged.
     */
    public function extendAll(float $additionalSeconds): self
    {
        $queue = \array_map(
            fn(Alert $a): Alert => $a->expiresAt !== null ? $a->withExtendedExpiry($additionalSeconds) : $a,
            $this->queue,
        );
        return $this->mutate(['queue' => $queue]);
    }

    /**
     * Returns true if there are active (non-expired) alerts in the queue.
     */
    public function hasActiveAlert(): bool
    {
        foreach ($this->queue as $alert) {
            if (!$alert->isExpired()) {
                return true;
            }
        }
        return false;
    }

    /**
     * The soonest expiry instant (seconds since epoch) among the queued alerts
     * that auto-dismiss, or null when no queued alert has an expiry.
     *
     * This is the loop-integration primitive: instead of polling
     * {@see pruneExpired()} on a fixed interval, a TEA / event-loop host can
     * schedule ONE timer to fire at this instant, prune, then reschedule. The
     * value may be in the past if an alert is already due for pruning (the host
     * should prune immediately in that case) — see {@see secondsUntilNextExpiry()}
     * for a clamped, ready-to-schedule delay.
     */
    public function nextExpiry(): ?float
    {
        $soonest = null;
        foreach ($this->queue as $alert) {
            if ($alert->expiresAt === null) {
                continue;
            }
            if ($soonest === null || $alert->expiresAt < $soonest) {
                $soonest = $alert->expiresAt;
            }
        }
        return $soonest;
    }

    /**
     * Seconds from now until the next alert expires, clamped to >= 0.0 (an
     * already-due alert yields 0.0 → prune now), or null when no queued alert
     * auto-dismisses. Convenience for scheduling a single prune tick, e.g.
     * `Cmd::tick($toast->secondsUntilNextExpiry() ?? $idle, …)`.
     */
    public function secondsUntilNextExpiry(): ?float
    {
        $at = $this->nextExpiry();
        if ($at === null) {
            return null;
        }
        return \max(0.0, $at - \microtime(true));
    }

    /**
     * The command that wakes the host at the soonest queued expiry, or null
     * when nothing is waiting to expire (no timed alert is queued, or the
     * toast is dismissed).
     *
     * The TEA form of {@see secondsUntilNextExpiry()}, and it agrees with
     * {@see nextExpiry()} / {@see secondsUntilNextExpiry()} on the stale
     * case: an expired-but-unpruned entry is the soonest expiry, so the tick
     * fires at 0.0 — prune now. A host driving ONLY this door therefore
     * self-heals stale queue entries (they keep occupying maxConcurrent
     * slots until the next write prunes them) instead of idling until one
     * happens to arrive.
     *
     * Return it from init() and from update() after any toast change, and on
     * the {@see ToastTickMsg} it delivers call {@see pruneExpired()} and ask
     * again. A host that does so redraws exactly when an alert leaves the
     * screen instead of polling on a fixed interval.
     *
     * @return \Closure|null a sugar-core Cmd::tick() delivering ToastTickMsg
     */
    public function tickCmd(): ?\Closure
    {
        if ($this->dismissed) {
            return null;
        }
        $soonest = null;
        foreach ($this->queue as $alert) {
            if ($alert->persistent || $alert->expiresAt === null) {
                continue;
            }
            if ($soonest === null || $alert->expiresAt < $soonest) {
                $soonest = $alert->expiresAt;
            }
        }
        if ($soonest === null) {
            return null;
        }
        $at = $soonest;

        return Cmd::tick(\max(0.0, $at - \microtime(true)), static fn (): ToastTickMsg => new ToastTickMsg($at));
    }

    /**
     * Return the history of departed alerts: dismissals, evictions, refusals, prunes.
     *
     * Bare accessor per project convention (no `get` prefix).
     *
     * @return list<Alert>
     */
    public function history(): array
    {
        return $this->historyLog->all();
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render the toast layer composited over a background view using
     * Buffer-based composition.
     *
     * Lowercase `view()` per the project renderer convention; PHP method
     * dispatch is case-insensitive, so the legacy `View()` call sites in
     * sugar-dashboard/candy-sql keep resolving here without an alias.
     *
     * Trailing-SGR rule (stated honestly, sugar-toast-016): the compositor
     * flushes a closing reset only when the box's bottom row IS the
     * viewport's last row. A box ending mid-viewport leaves its style open
     * on its last painted row and the output ends in plain padding, so a
     * host echoing these bytes can leave the terminal styled. Hosts that
     * need self-contained rows take {@see ToastFrame::boxLines()} and
     * splice with {@see ToastFrame::pasteInto()}.
     *
     * @param string $background  The underlying viewport content
     * @param int $viewportWidth  Viewport width in cells
     * @param int $viewportHeight Viewport height in lines
     * @return string  The composited output
     *
     * @throws \InvalidArgumentException when either viewport dimension is
     *         outside 1..self::MAX_VIEWPORT_DIMENSION, or the product exceeds
     *         self::MAX_VIEWPORT_CELLS (fail-fast: the
     *         frame allocates width*height cells eagerly). The same ceilings
     *         are re-checked on the DERIVED frame pair (background lines,
     *         stack height) before allocation — a background taller than the
     *         caps throws too (sugar-toast-007).
     */
    public function view(string $background, int $viewportWidth = 80, int $viewportHeight = 24): string
    {
        return $this->renderLayout($background, $viewportWidth, $viewportHeight)['output'];
    }

    /**
     * The single layout path: one layout() pass per (background, width,
     * height) triple, memoized on the instance until any state mutates.
     * view(), frame() and the hit-test doors all read through here, so the
     * bytes on screen and the rects describing them can never come from two
     * different layout passes.
     *
     * @return array{key:array{string,int,int},layout:?array,output:string,frame:?ToastFrame}
     */
    private function renderLayout(string $background, int $viewportWidth, int $viewportHeight): array
    {
        $memo = $this->frameMemo;
        if ($memo !== null
            && $memo['key'][0] === $background
            && $memo['key'][1] === $viewportWidth
            && $memo['key'][2] === $viewportHeight) {
            return $memo;
        }

        $layout = $this->layout($background, $viewportWidth, $viewportHeight);
        $output = $layout === null ? $background : $this->composite($layout);

        return $this->frameMemo = [
            'key' => [$background, $viewportWidth, $viewportHeight],
            'layout' => $layout,
            'output' => $output,
            'frame' => null,
        ];
    }

    /**
     * Blit the placed boxes over the filled background grid from layout().
     *
     * @param array $layout
     */
    private function composite(array $layout): string
    {
        return $this->blitBoxes($layout['viewport'], $layout['boxes'])->toAnsi();
    }

    /**
     * Paint the toast layer into a host's cell buffer and return the result.
     *
     * The cell-level twin of {@see view()}: a host that already holds its
     * frame as a sugar-cellbuffer Buffer composites the boxes straight into
     * it, with no background string to re-parse each frame. The buffer is
     * the canvas: its width caps the boxes as the viewport width does, the
     * stack folds to its height, and a box taller than it is clipped (the
     * returned buffer always keeps the given size). Placement, fold-to-fit
     * and host zone carry are view()'s own, so the boxes land on the same
     * cells view() paints for the same canvas. With nothing to show the
     * buffer comes back unchanged.
     *
     * @throws \InvalidArgumentException under the same viewport bounds as view()
     */
    public function compositeInto(Buffer $buffer): Buffer
    {
        $this->guardViewport($buffer->width(), $buffer->height());
        if ($this->dismissed || $this->queue === []) {
            return $buffer;
        }
        $active = $this->activeAlerts();
        if ($active === []) {
            return $buffer;
        }
        $envCtx = [$this->coloursSuppressed(), $this->reducedMotionPreferred()];

        return $this->blitBoxes($buffer, $this->placeBoxes($buffer->width(), $buffer->height(), $envCtx, $active)['boxes']);
    }

    /**
     * Blit placed boxes onto a canvas.
     *
     * @param list<array{buffer:Buffer,x:int,y:int}> $boxes
     */
    private function blitBoxes(Buffer $viewport, array $boxes): Buffer
    {
        $bgGrid = $viewport;

        // Region spans exactly the box, so nothing right of a narrow box is
        // overwritten with blanks; geometry comes from the shared layout()
        // pass — the same numbers actionRects() reports.
        foreach ($boxes as $placed) {
            $box = $placed['buffer'];
            $region = new Region(BufferPosition::new($placed['x'], $placed['y']), $box->width(), $box->height());
            $viewport = $viewport->withRegion($region, $box);
            if ($this->hostZoneCarry) {
                $viewport = $this->carryHostZoneMarkers($viewport, $bgGrid, $placed['x'], $placed['y'], $box->width(), $box->height());
            }
        }

        return $viewport;
    }

    /**
     * Resolve optional frame arguments for the hit-test doors against the
     * last-rendered frame (finding 001). Omitted parts read the memo; with
     * nothing rendered yet the legacy ('', 80, 24) defaults apply. Supplied
     * parts that DIFFER from the memo throw \LogicException — a hit-test
     * describing a screen nobody rendered is worse than a loud crash.
     *
     * @return array{string,int,int}
     */
    private function resolveFrameArgs(string $door, ?string $background, ?int $viewportWidth, ?int $viewportHeight): array
    {
        $memo = $this->frameMemo;
        $bg = $background ?? ($memo === null ? '' : $memo['key'][0]);
        $w = $viewportWidth ?? ($memo === null ? 80 : $memo['key'][1]);
        $h = $viewportHeight ?? ($memo === null ? 24 : $memo['key'][2]);
        if ($memo !== null
            && ($background !== null || $viewportWidth !== null || $viewportHeight !== null)
            && ($bg !== $memo['key'][0] || $w !== $memo['key'][1] || $h !== $memo['key'][2])) {
            throw new \LogicException(\sprintf(
                '%s(): asked about %dx%d over %s, but the last view() rendered %dx%d over %s — hit-test the frame you drew, or omit the arguments to read the memo',
                $door,
                $w,
                $h,
                $bg === '' ? 'an empty background' : 'a marked background',
                $memo['key'][1],
                $memo['key'][2],
                $memo['key'][0] === '' ? 'an empty background' : 'a marked background'
            ));
        }
        return [$bg, $w, $h];
    }

    /**
     * Carry the host's sugar-mouse zone sentinels THROUGH the opaque blit.
     *
     * The composite replaced a rectangle without knowing what lived there.
     * A marked-frame host (zones marked U+E000 OPEN .. payload .. U+E001
     * CLOSE) previously lost every marker the box covered — and, worse, lost
     * ONE half of a pair, tearing the frame: an open-without-close row makes
     * every later zone on that row mis-route — tearing a marked host frame
     * was the common path, not an edge case.
     *
     * The rule is row-local and pairing-first: on each box row, ORIGINAL
     * background cells inside every OPEN..CLOSE span (payload included) are
     * restored over the box chrome; a dangling span extends to the row edge,
     * which is where the partner half already lived. The visible cost is
     * deliberate: where a host zone ran under the toast, the box shows a hole
     * instead of chrome. A click map that silently mis-pairs is a worse UI
     * than a chipped border — and the review's alternative (declare
     * marked-frame hosts unsupported) stayed the documented fallback only if
     * this carry-through ever regresses.
     *
     * Sentinels inside the TOAST's own message text are untouched: they pass
     * through as ordinary printable PUA glyphs exactly as the trust boundary
     * documents, and this method only ever restores ORIGINAL background
     * cells, never the box's.
     */
    private function carryHostZoneMarkers(Buffer $viewport, Buffer $bg, int $x, int $y, int $w, int $h): Buffer
    {
        $painter = $viewport->toBuilder();
        $frameWidth = $bg->width();
        for ($row = $y; $row < $y + $h && $row < $bg->height(); $row++) {
            $protect = [];
            $openCol = null;
            for ($col = 0; $col < $frameWidth; $col++) {
                $rune = $bg->cellAt($col, $row)->rune();
                if ($rune === self::ZONE_OPEN) {
                    if ($openCol === null) {
                        $openCol = $col;
                    }
                    $protect[$col] = true;
                } elseif ($rune === self::ZONE_CLOSE) {
                    if ($openCol !== null) {
                        for ($c = $openCol; $c <= $col; $c++) {
                            $protect[$c] = true;
                        }
                        $openCol = null;
                    } else {
                        for ($c = 0; $c <= $col; $c++) {
                            $protect[$c] = true;
                        }
                    }
                } elseif ($openCol !== null) {
                    $protect[$col] = true;
                }
            }
            if ($openCol !== null) {
                for ($c = $openCol; $c < $frameWidth; $c++) {
                    $protect[$c] = true;
                }
            }
            if ($protect === []) {
                continue;
            }
            for ($col = $x; $col < $x + $w && $col < $frameWidth; $col++) {
                if (isset($protect[$col])) {
                    $painter->setCellAt($col, $row, $bg->cellAt($col, $row));
                }
            }
        }
        return $painter->toBuffer();
    }

    /**
     * Env truthiness in the fleet idiom (sugar-crush palette short-circuit,
     * aa8955d75 lineage): a variable suppresses only when SET to something
     * other than the empty string or "0". The pure NO_COLOR spec treats any
     * non-empty value — including "0" — as suppression; the divergence is
     * deliberate and fleet-consistent.
     */
    private static function envTruthy(string $name): bool
    {
        $value = \getenv($name);
        return $value !== false && $value !== '' && $value !== '0';
    }

    /**
     * WCAG 2.2.2 reduced-motion preference. Read per
     * render, not cached: like sugar-spring's Spring.php the environment is
     * the living contract and a host may flip it between frames.
     */
    private function reducedMotionPreferred(): bool
    {
        return self::envTruthy('REDUCE_MOTION') || self::envTruthy('PREFERS_REDUCED_MOTION');
    }

    /**
     * Color-suppression request (the fleet-wide NO_COLOR /
     * CLICOLOR family). Checked ENV-ONLY, never against a TTY: sugar-toast
     * is a compositing library — it does not print, its HOST does, so probing
     * this process's own stdout would query the wrong terminal entirely.
     * CLICOLOR_FORCE wins over NO_COLOR; NO_COLOR suppresses; CLICOLOR=0
     * suppresses.
     */
    private function coloursSuppressed(): bool
    {
        if (self::envTruthy('CLICOLOR_FORCE')) {
            return false;
        }
        if (self::envTruthy('NO_COLOR')) {
            return true;
        }
        return \getenv('CLICOLOR') === '0';
    }

    /**
     * Shared geometry pass behind {@see view()}, {@see actionRects()} and
     * {@see actionAt()} — the ONE place the box stack is computed, so the
     * pixels and the hit-test can never disagree — actions are dispatchable
     * at all only because this exports their geometry; they once shipped as
     * label+closure with nothing for a host to hit-test against.
     *
     * Layout ONCE: each box is rendered straight to its Buffer and its
     * height feeds both the fold-to-fit pass and the placement pass, so the two
     * passes can no longer disagree about the coordinate system.
     *
     * The frame is the VIEWPORT canvas, not the box width: every background
     * column survives; only the alert box is capped at maxWidth (via
     * renderAlert's $capWidth), and a stack that cannot fit the canvas folds
     * its surplus into a '+N hidden' row ({@see foldToFit()}) instead of
     * growing the frame.
     *
     * xOffset()/yOffset() contract: the extra argument is the cumulative
     * height of the boxes placed BEFORE this one (top families stack
     * downward from it, bottom/middle stack upward against it), and the
     * box's REAL width is passed to xOffset so center/right offsets become
     * non-zero.
     *
     * @return null|array{viewport:Buffer, boxes:list<array{alert:?Alert,buffer:Buffer,x:int,y:int,index:int,fold:int,clipFrom:?int}>,frameWidth:int,contentHeight:int}
     *         null when nothing renders (dismissed / empty / all-expired)
     */
    private function layout(string $background, int $viewportWidth, int $viewportHeight): ?array
    {
        $this->guardViewport($viewportWidth, $viewportHeight);

        if ($this->dismissed || $this->queue === []) {
            return null;
        }
        // TST-LAYOUTPERF (sugar-toast-031, the $envCtx idiom below): ONE
        // array_filter per render pass — the active list is computed here
        // and threaded into placeBoxes(); each recomputation re-evaluated
        // isExpired() (fresh clock reads) over the whole queue.
        $active = $this->activeAlerts();
        if ($active === []) {
            return null;
        }

        $bgLines = $this->splitLines($background);
        // TST-ENVPERF: the env predicates are evaluated ONCE for this render
        // and threaded through the scan/apply helpers ([c0]=color-suppression,
        // [c1]=reduced-motion). The docblock's "read per render, not cached"
        // cadence holds — every call below happens inside this single pass;
        // the NEXT view() re-reads, so a host flipping NO_COLOR between frames
        // heals on the next frame exactly as before.
        $envCtx = [$this->coloursSuppressed(), $this->reducedMotionPreferred()];
        $placed = $this->placeBoxes($viewportWidth, max(\count($bgLines), $viewportHeight), $envCtx, $active);

        // TST-ALLOC (sugar-toast-007): guardViewport() above checked the
        // INCOMING args, but the Buffer allocated here is sized by the
        // DERIVED pair — contentHeight grows with the background's line
        // count and with an over-tall single box. The pair re-passes both
        // ceilings before anything is allocated: a 20k-line background
        // fails loud (catchable) instead of outrunning the caps the class
        // exists to enforce.
        $this->guardFrame($placed['frameWidth'], $placed['contentHeight']);

        $viewport = Buffer::new($placed['frameWidth'], $placed['contentHeight']);
        $viewport = $this->fillViewportFromString($viewport, $bgLines, $envCtx);

        return [
            'viewport' => $viewport,
            'boxes' => $placed['boxes'],
            'frameWidth' => $placed['frameWidth'],
            'contentHeight' => $placed['contentHeight'],
        ];
    }

    /**
     * The viewport bounds every render door enforces (fail-fast: a frame
     * allocates width*height cells eagerly).
     *
     * @throws \InvalidArgumentException
     */
    private function guardViewport(int $viewportWidth, int $viewportHeight): void
    {
        if ($viewportWidth < 1 || $viewportWidth > self::MAX_VIEWPORT_DIMENSION) {
            throw new \InvalidArgumentException(\sprintf(
                'viewportWidth %d is outside the supported range 1..%d (sugar-toast::MAX_VIEWPORT_DIMENSION)',
                $viewportWidth,
                self::MAX_VIEWPORT_DIMENSION
            ));
        }
        if ($viewportHeight < 1 || $viewportHeight > self::MAX_VIEWPORT_DIMENSION) {
            throw new \InvalidArgumentException(\sprintf(
                'viewportHeight %d is outside the supported range 1..%d (sugar-toast::MAX_VIEWPORT_DIMENSION)',
                $viewportHeight,
                self::MAX_VIEWPORT_DIMENSION
            ));
        }
        if ($viewportWidth * $viewportHeight > self::MAX_VIEWPORT_CELLS) {
            throw new \InvalidArgumentException(\sprintf(
                'viewport %dx%d (%d cells) exceeds the %d-cell product cap (sugar-toast::MAX_VIEWPORT_CELLS)',
                $viewportWidth,
                $viewportHeight,
                $viewportWidth * $viewportHeight,
                self::MAX_VIEWPORT_CELLS
            ));
        }
    }

    /**
     * The guardViewport() ceilings re-applied to the DERIVED frame pair.
     *
     * layout() allocates Buffer::new(frameWidth, contentHeight), and
     * contentHeight is derived from the background's line count and the
     * stack — dimensions no caller ever passed. A tall background string
     * (a scrollback or file dump through view()) used to reach the
     * allocation past both documented ceilings, the same amplification
     * class MAX_VIEWPORT_* was written for (sugar-toast-007). Fails loud
     * with the catchable InvalidArgumentException the ceilings promise,
     * before any allocation. frameWidth is max(1, viewportWidth) and
     * viewportWidth is already guarded, so only the height and product
     * arms can bind here.
     *
     * @throws \InvalidArgumentException
     */
    private function guardFrame(int $frameWidth, int $contentHeight): void
    {
        if ($contentHeight > self::MAX_VIEWPORT_DIMENSION) {
            throw new \InvalidArgumentException(\sprintf(
                'derived frame height %d is outside the supported range 1..%d (sugar-toast::MAX_VIEWPORT_DIMENSION) — the frame grows with the background line count and with an over-tall single box; see withMaxBoxHeight() for the box leg',
                $contentHeight,
                self::MAX_VIEWPORT_DIMENSION
            ));
        }
        if ($frameWidth * $contentHeight > self::MAX_VIEWPORT_CELLS) {
            throw new \InvalidArgumentException(\sprintf(
                'derived frame %dx%d (%d cells) exceeds the %d-cell product cap (sugar-toast::MAX_VIEWPORT_CELLS) — the frame is sized by the tallest of background lines, viewport height and stack',
                $frameWidth,
                $contentHeight,
                $frameWidth * $contentHeight,
                self::MAX_VIEWPORT_CELLS
            ));
        }
    }

    /**
     * Clip an over-tall box to $rows: keep its top rows (the header band)
     * and replace the buried tail with ONE dim '+N hidden' fold row in the
     * stack-fold grammar ({@see foldToFit()}), so the result is exactly
     * $rows tall. Reached only through withMaxBoxHeight(); the default
     * (null) never calls this and every frame stays byte-identical.
     *
     * @param array{0:bool,1:bool} $envCtx
     */
    private function clipBoxToHeight(Buffer $box, int $rows, array $envCtx): Buffer
    {
        $width = $box->width();
        $keep = max(1, $rows - 1);
        $hidden = $box->height() - $keep;
        $text = Width::truncateMiddle(Lang::t('hidden', ['count' => $hidden]), $width);
        $line = "\x1b[2m" . Width::padRight($text, $width) . "\x1b[0m";
        $foldCells = $this->scanLine($line, $width, false, $envCtx);
        $blank = Cell::new();
        $grid = [];
        for ($row = 0; $row < $keep; $row++) {
            for ($col = 0; $col < $width; $col++) {
                $grid[] = $box->cellAt($col, $row);
            }
        }
        for ($col = 0; $col < $width; $col++) {
            $grid[] = $foldCells[$col] ?? $blank;
        }
        return Buffer::fromGrid($width, $keep + 1, $grid);
    }

    /**
     * Render each active alert to its box (clipped to withMaxBoxHeight()
     * when that ceiling is armed), fold the stack to the canvas budget, and
     * place every box: the geometry {@see layout()} and
     * {@see compositeInto()} share. Callers have already checked that at
     * least one alert is active.
     *
     * @param array{0:bool,1:bool} $envCtx
     * @param list<Alert> $active the live alerts, computed ONCE per pass by
     *        the caller (sugar-toast-031 — required, so no second
     *        array_filter can re-enter the render path)
     * @return array{boxes:list<array{alert:?Alert,buffer:Buffer,x:int,y:int,index:int,fold:int,clipFrom:?int}>,frameWidth:int,contentHeight:int}
     */
    private function placeBoxes(int $viewportWidth, int $budget, array $envCtx, array $active): array
    {
        $boxes = [];
        $stackHeight = 0;
        foreach ($active as $index => $alert) {
            $box = $this->renderAlertToBuffer($alert, $viewportWidth, $envCtx);
            $clipFrom = null;
            if ($this->maxBoxHeight !== null && $box->height() > $this->maxBoxHeight) {
                $clipFrom = $box->height();
                $box = $this->clipBoxToHeight($box, $this->maxBoxHeight, $envCtx);
            }
            $boxes[] = ['alert' => $alert, 'buffer' => $box, 'x' => 0, 'y' => 0, 'index' => $index, 'fold' => 0, 'clipFrom' => $clipFrom];
            $stackHeight += $box->height();
        }

        $frameWidth = max(1, $viewportWidth);
        // TST-LAYOUT (fold-to-fit): the frame is the host's canvas — a stack
        // taller than it used to GROW the frame (an 18-line frame for a 5-row
        // viewport, bottom-anchor semantics inverted, hosts' "frame <=
        // terminal" invariant broken). Now the painted stack is capped to the
        // canvas budget and the surplus folds into one '+N hidden' row;
        // hidden alerts stay live in activeAlerts()/history(). A stack that
        // fits is byte-identical to before.
        if (\count($boxes) > 1 && !$this->stackFits(\array_map(static fn (array $b): int => $b['buffer']->height(), $boxes), $budget)) {
            $boxes = $this->foldToFit($boxes, $budget, $envCtx);
            $stackHeight = 0;
            foreach ($boxes as $placed) {
                $stackHeight += $placed['buffer']->height();
            }
        }
        $contentHeight = max($budget, $stackHeight);

        $stackedBefore = 0;
        foreach ($boxes as $index => $placed) {
            $box = $placed['buffer'];
            $boxes[$index]['x'] = $this->position->xOffsetClamped($box->width(), $frameWidth);
            $boxes[$index]['y'] = max(0, $this->position->yOffset($box->height(), $contentHeight, $stackedBefore));
            $stackedBefore += $box->height();
        }

        return ['boxes' => $boxes, 'frameWidth' => $frameWidth, 'contentHeight' => $contentHeight];
    }

    /**
     * Would a stack of these box heights (queue order, first nearest the
     * anchor) paint inside $canvasHeight rows WITHOUT overlapping? Asked of
     * the position's own yOffset() so the answer can never disagree with the
     * placement: Top/Bottom stacks fit when their heights sum to the canvas,
     * but the middle families pile UPWARD from the center and clamp to row 0,
     * so a middle stack stops fitting well before its height reaches the
     * canvas (boxes painting 1:1 over each other was the old middle-pile-up
     * occlusion).
     *
     * @param list<int> $heights
     */
    private function stackFits(array $heights, int $canvasHeight): bool
    {
        $before = 0;
        $spans = [];
        foreach ($heights as $h) {
            $y = $this->position->yOffset($h, $canvasHeight, $before);
            if ($y + $h > $canvasHeight) {
                return false;
            }
            $spans[] = [$y, $y + $h];
            $before += $h;
        }
        \usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        for ($i = 1, $n = \count($spans); $i < $n; $i++) {
            if ($spans[$i][0] < $spans[$i - 1][1]) {
                return false;
            }
        }
        return true;
    }

    /**
     * Cap the painted stack to $budget rows: keep whole boxes while the stack
     * still fits ({@see stackFits()}, fold row included), fold the rest into a `+N hidden` row
     * placed at the far end of the stack. Which alerts survive follows the
     * overflow policy — DropNewest keeps the OLDEST (the queue the host
     * committed to), every other policy keeps the NEWEST. The keep-rule is
     * queue order and nothing else: no severity or priority term enters the
     * choice, so under the default DropOldest policy an Error pushed first
     * CAN be the alert behind the fold row while two later Infos paint
     * (queue order is the parity law; the hazard is published in the
     * README's Stacking & The Frame, which steers severity-critical hosts
     * to withMaxConcurrent() or dismiss-and-resurface). Hidden alerts stay
     * live in activeAlerts()/history — pinned by
     * ToastStackingRecoveryTest. At least one box
     * always paints: a single alert taller than the canvas is the host's
     * problem to size, not a reason to show nothing.
     *
     * @param list<array{alert:Alert,buffer:Buffer,x:int,y:int,index:int,fold:int,clipFrom:?int}> $boxes
     * @param array{0:bool,1:bool} $envCtx
     * @return list<array{alert:Alert,buffer:Buffer,x:int,y:int,index:int,fold:int,clipFrom:?int}>
     */
    private function foldToFit(array $boxes, int $budget, array $envCtx): array
    {
        $count = \count($boxes);
        $order = $this->overflow === Overflow::DropNewest
            ? \range(0, $count - 1)
            : \range($count - 1, 0);
        $keep = [];
        foreach ($order as $i) {
            $candidate = $keep + [$i => true];
            \ksort($candidate);
            $heights = [];
            foreach (\array_keys($candidate) as $k) {
                $heights[] = $boxes[$k]['buffer']->height();
            }
            $heights[] = 1; // the fold row always rides the stack's far end
            if ($keep !== [] && !$this->stackFits($heights, $budget)) {
                break;
            }
            $keep = $candidate;
        }
        $kept = [];
        $widest = 1;
        foreach ($boxes as $i => $placed) {
            if (isset($keep[$i])) {
                $kept[] = $placed;
                $widest = \max($widest, $placed['buffer']->width());
            }
        }
        $hidden = $count - \count($kept);
        if ($hidden === 0) {
            return $boxes;
        }
        $text = Width::truncateMiddle(Lang::t('hidden', ['count' => $hidden]), $widest);
        $line = "\x1b[2m" . Width::padRight($text, $widest) . "\x1b[0m";
        $cells = $this->scanLine($line, $widest, false, $envCtx);
        $grid = [];
        $blank = Cell::new();
        for ($col = 0; $col < $widest; $col++) {
            $grid[] = $cells[$col] ?? $blank;
        }
        $foldRow = ['alert' => null, 'buffer' => Buffer::fromGrid($widest, 1, $grid), 'x' => 0, 'y' => 0, 'index' => -1, 'fold' => $hidden, 'clipFrom' => null];
        // Stack order is queue order; the fold closes the stack at the end
        // away from the anchor, whichever alerts survived.
        $kept[] = $foldRow;
        return $kept;
    }

    /**
     * @return array{0:ToastType,1:?AlertTypeDefinition}
     */
    private function resolveType(ToastType|string $type): array
    {
        if ($type instanceof ToastType) {
            return [$type, null];
        }
        $definition = $this->typeRegistry?->resolve($type);
        if ($definition !== null) {
            return [$definition->base, $definition];
        }
        $builtin = ToastType::tryFrom(\strtolower($type));
        if ($builtin === null) {
            $known = \array_merge(
                \array_map(static fn (ToastType $t): string => $t->value, ToastType::cases()),
                $this->typeRegistry?->keys() ?? []
            );
            throw new \InvalidArgumentException("Unknown toast type: {$type} (known: " . \implode(', ', $known) . '; register custom types via withTypeRegistry())');
        }
        return [$builtin, null];
    }

    /**
     * Expand (or collapse) one alert's `[+N more]` action fold: the alert
     * then shows up to {@see MAX_EXPANDED_ACTIONS} buttons and every one is a
     * hit rect. $alertIndex addresses {@see activeAlerts()} like
     * cancelAlert(); out of range is a no-op returning the same instance.
     * The keyboard-driven twin of {@see expandAt()}.
     */
    public function withActionsExpanded(int $alertIndex, bool $on = true): self
    {
        $active = $this->activeAlerts();
        if (!isset($active[$alertIndex])) {
            return $this;
        }
        $target = $active[$alertIndex];
        $expanded = \array_values(\array_filter(
            $this->expanded,
            static fn (Alert $a): bool => $a !== $target && \in_array($a, $active, true)
        ));
        if ($on) {
            $expanded[] = $target;
        }
        return $this->mutate(['expanded' => $expanded]);
    }

    /**
     * The mouse door for the fold: when ($col, $row) lies on a painted
     * `[+N more]` row, the Toast with that alert expanded; null anywhere
     * else. Hosts do `$next = $toast->expandAt($c, $r); if ($next !== null)
     * { $toast = $next; }` beside their actionAt() dispatch. Same frame-args
     * contract as {@see actionAt()}.
     */
    public function expandAt(int $col, int $row, ?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?self
    {
        [$bg, $w, $h] = $this->resolveFrameArgs(__FUNCTION__, $background, $viewportWidth, $viewportHeight);
        $index = $this->frame($bg, $w, $h)?->foldAt($col, $row);
        return $index === null ? null : $this->withActionsExpanded($index);
    }

    /**
     * The live queue exactly as {@see view()} sees it: queue order, expired
     * alerts filtered: before this accessor existed, cancelAlert() and
     * extendAlert() indexed a RAW queue the host could not observe, so a
     * stale expired entry silently shifted every later index.
     *
     * @return list<Alert>
     */
    public function activeAlerts(): array
    {
        return \array_values(
            \array_filter($this->queue, fn(Alert $a): bool => !$a->isExpired())
        );
    }

    /**
     * Hit-test rectangles for every rendered action button, in the same
     * coordinate system {@see view()} composites in (absolute frame rows /
     * columns, 0-based). The layout is RECOMPUTED from the arguments given —
     * there is no saved last-frame — over a frame of max(background lines,
     * viewportHeight, total stack height): a host that painted with a
     * non-empty $background must pass the same three arguments here, or the
     * default ''/80/24 assumes a shorter frame and every bottom/middle row
     * shifts out of register with the screen. Zone-neutral by design:
     * sugar-toast carries no
     * sugar-mouse dependency and forges no zone sentinels — hosts map their
     * own mouse events through actionAt() (or drive keyboards from this same
     * surface) and invoke the returned Action's callback themselves.
     *
     * @return list<array{action:Action, alert:Alert, alertIndex:int, actionIndex:int, row:int, col:int, width:int, fold:int}>
     */
    public function actionRects(?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): array
    {
        [$bg, $w, $h] = $this->resolveFrameArgs(__FUNCTION__, $background, $viewportWidth, $viewportHeight);
        return $this->frame($bg, $w, $h)?->actionRects() ?? [];
    }

    /**
     * The frame currently on screen (or the one the arguments describe) as a
     * {@see ToastFrame}: composed bytes, top-box origin, and hit rects as
     * data. null when nothing renders. Optional arguments resolve against
     * the last render's memo exactly like {@see actionRects()}.
     */
    public function frame(?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?ToastFrame
    {
        [$bg, $w, $h] = $this->resolveFrameArgs(__FUNCTION__, $background, $viewportWidth, $viewportHeight);
        $memo = $this->renderLayout($bg, $w, $h);
        if ($memo['layout'] === null) {
            return null;
        }
        if ($memo['frame'] === null) {
            $boxes = $memo['layout']['boxes'];
            $top = $boxes[\count($boxes) - 1];
            $x0 = PHP_INT_MAX;
            $y0 = PHP_INT_MAX;
            $x1 = 0;
            $y1 = 0;
            foreach ($boxes as $placed) {
                $x0 = \min($x0, $placed['x']);
                $y0 = \min($y0, $placed['y']);
                $x1 = \max($x1, $placed['x'] + $placed['buffer']->width());
                $y1 = \max($y1, $placed['y'] + $placed['buffer']->height());
            }
            $memo['frame'] = new ToastFrame(
                $top['x'],
                $top['y'],
                $memo['output'],
                $this->computeRects($memo['layout']),
                ['x' => $x0, 'y' => $y0, 'width' => $x1 - $x0, 'height' => $y1 - $y0],
            );
            $this->frameMemo = $memo;
        }
        return $memo['frame'];
    }

    /**
     * @param array $layout
     *
     * @return list<array{action:Action,alert:Alert,alertIndex:int,actionIndex:int,row:int,col:int,width:int,fold:int}>
     */
    private function computeRects(array $layout): array
    {
        $rects = [];
        foreach ($layout['boxes'] as $placed) {
            $alert = $placed['alert'];
            if ($alert === null) {
                continue; // the '+N hidden' fold row carries no buttons
            }
            $alertIndex = $placed['index'];
            $count = \count($alert->actions);
            if ($count === 0) {
                continue;
            }
            $boxWidth = $placed['buffer']->width();
            // A box clipped by withMaxBoxHeight() paints only its top rows:
            // the action band lives at the tail the clip buried. Derive the
            // button rows from the box's ORIGINAL height ($clipFrom) and drop
            // any rect the clip removed, so the hit-test never claims a button
            // the pixels do not paint (the layout() invariant).
            $boxHeight = $placed['clipFrom'] ?? $placed['buffer']->height();
            $painted = $placed['clipFrom'] === null ? $boxHeight : $placed['buffer']->height() - 1;
            $inner = \max(1, $boxWidth - 2);
            $visible = $this->visibleActions($alert);
            $count = \count($visible); // folded buttons are not rects
            foreach ($visible as $actionIndex => $action) {
                // renderAlert() lays actions on the final rows before the
                // closing border (plus a '+N more' fold row when buttons
                // overflow MAX_ACTIONS_PER_ALERT), one action per row, in
                // list order. The clickable span is the LABEL's own cells —
                // the padding after it is background, not button.
                $foldRow = \count($alert->actions) > $count ? 1 : 0;
                $rowInBox = $boxHeight - 1 - $foldRow - $count + $actionIndex;
                if ($rowInBox >= $painted) {
                    continue; // the clip buried this button — no phantom target
                }
                $row = $placed['y'] + $rowInBox;
                $shown = Ansi::strip(Width::truncateAnsi('[' . $action->label . ']', $inner));
                $rects[] = [
                    'action' => $action,
                    'alert' => $alert,
                    'alertIndex' => $alertIndex,
                    'actionIndex' => $actionIndex,
                    'row' => $row,
                    'col' => $placed['x'] + 1,
                    'width' => \max(1, Width::string($shown)),
                    'fold' => 0,
                ];
            }
            $hiddenCount = \count($alert->actions) - $count;
            if ($hiddenCount > 0 && !$this->isExpanded($alert) && $boxHeight - 2 < $painted) {
                // The expandable '[+N more]' row sits on the last row before
                // the closing border. 'fold' = hidden-button count (0 on a
                // real button); the Action is a no-op stand-in so dispatch
                // loops that invoke it stay harmless — the real door is
                // expandAt().
                $label = '[' . Lang::t('more', ['count' => $hiddenCount]) . ']';
                $shown = Ansi::strip(Width::string($label) > $inner ? Width::truncateMiddle($label, $inner) : $label);
                $rects[] = [
                    'action' => Action::new($label, static function (): void {
                    }),
                    'alert' => $alert,
                    'alertIndex' => $alertIndex,
                    'actionIndex' => $count,
                    'row' => $placed['y'] + $boxHeight - 2,
                    'col' => $placed['x'] + 1,
                    'width' => \max(1, Width::string($shown)),
                    'fold' => $hiddenCount,
                ];
            }
        }
        return $rects;
    }

    /**
     * Which Action (if any) covers frame position ($col, $row) of the frame
     * the host is looking at? Omitted arguments read the last-rendered frame;
     * supplied ones that differ from it throw (see {@see actionRects()}).
     * Where two boxes share rows, the top-most (newest) one wins — the
     * visible button is the hittable one. This is the dispatch door the
     * README's host-side mouse/keyboard recipe calls.
     */
    public function actionAt(int $col, int $row, ?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?Action
    {
        [$bg, $w, $h] = $this->resolveFrameArgs(__FUNCTION__, $background, $viewportWidth, $viewportHeight);
        return $this->frame($bg, $w, $h)?->actionAt($col, $row);
    }

    /**
     * Consume an OSC/DCS-class string sequence starting at an ESC byte:
     * payload runs to BEL, ST (ESC \), or end-of-input. Unterminated
     * sequences swallow the remainder — fail-closed: framing never survives
     * as printable garbage, at the cost of trailing text on a truncated
     * malformed row (documented, matches the Action label ingress law).
     *
     * @return array{0:string,1:int} payload bytes (without introducer or
     *         terminator) and the new walker offset
     */
    private function consumeStringSequence(string $s, int $start, int $len): array
    {
        $j = $start + 2;
        while ($j < $len) {
            if ($s[$j] === "\x07") {
                return [\substr($s, $start + 2, $j - $start - 2), $j + 1];
            }
            if ($s[$j] === "\x1b" && ($s[$j + 1] ?? '') === '\\') {
                return [\substr($s, $start + 2, $j - $start - 2), $j + 2];
            }
            $j++;
        }
        return [\substr($s, $start + 2), $len];
    }

    /**
     * Map an OSC payload to the running hyperlink state (host-frame
     * ingestion only). '8;<params>;<url>' opens a link (empty url closes
     * the current one, per spec) and the hand-authored params-less form
     * '8;<url>' opens too; every other OSC leaves the state unchanged.
     * URLs carrying control bytes cannot build a Hyperlink (cellbuffer
     * refuses them) — the link is discarded, the text stays.
     */
    private function hyperlinkFromOscPayload(string $payload, ?Hyperlink $current): ?Hyperlink
    {
        if (!\str_starts_with($payload, '8;')) {
            return $current;
        }
        $params = '';
        $url = \substr($payload, 2);
        $sep = \strpos($url, ';');
        if ($sep !== false) {
            $head = \substr($url, 0, $sep);
            // sugar-cellbuffer's Hyperlink::toAnsi() emits the SPEC form
            // `\e]8;;<url>\e\` (Hyperlink.php: `"\x1b]8;{$params};{$url}\x1b\\"`
            // with an empty params field), so a cellbuffer frame arrives
            // as '8;;<url>' and the empty-head split below is what
            // round-trips it — a host feeding its previous composed frame
            // back in keeps its links, not silently closing them. The
            // tolerance here is for hand-authored frames whose first field
            // is NOT key=value-shaped: a URL's ':' or '/' precedes any
            // '=', so the ';' belongs to the URL itself and the whole
            // remainder passes through — '8;https://x?a=1;b=2' must open
            // the full URL, never mis-slice to 'b=2'.
            if ($head === '' || \preg_match('/^[A-Za-z0-9_-]+=/', $head) === 1) {
                $params = $head;
                $url = \substr($url, $sep + 1);
            }
        }
        if ($url === '') {
            return null;
        }
        $id = '';
        if ($params !== '' && \preg_match('/^id=([\x20-\x7e]*)$/', $params, $m) === 1) {
            $id = $m[1];
        }
        try {
            return Hyperlink::new($url, $id);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Fill a viewport Buffer with content from an array of strings.
     * Each line is placed with ANSI parsing for styles.
     */
    private function fillViewportFromString(Buffer $buf, array $lines, ?array $envCtx = null): Buffer
    {
        // The host frame arrives as one flat grid built from single
        // scanLine passes — the old row-by-row place chain was the same
        // cell-clone amplifier as the alert box.
        $width = $buf->width();
        $height = $buf->height();
        $grid = [];
        $blank = Cell::new();
        for ($row = 0; $row < $height; $row++) {
            $cells = $row < \count($lines) ? $this->scanLine($lines[$row], $width, true, $envCtx) : [];
            for ($col = 0; $col < $width; $col++) {
                $grid[] = $cells[$col] ?? $blank;
            }
        }
        return Buffer::fromGrid($width, $height, $grid);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Lay out one alert as its bordered box string.
     *
     * @param int $capWidth Hard ceiling from the render canvas (the viewport
     *                      width) — the box can never outgrow what it is
     *                      drawn on, even when maxWidth is larger.
     */
    private function renderAlert(Alert $alert, int $capWidth, ?array $envCtx = null): string
    {
        // Null message renders as empty string — the width probe coalesces it
        // too, because under strict_types Width::string(null) would fatal
        // before any `?? ''` in the same statement could rescue it.
        $message = $this->boundMessage($alert->message);
        $title   = $this->boundMessage($alert->title);
        $actions = $this->visibleActions($alert);
        $hiddenActions = \count($alert->actions) - \count($actions);

        $def   = $alert->definition;
        // Per-alert icon override wins over the type/definition glyph; null
        // inherits (the null IS the meaning — no sentinel, per the cited
        // $expiresAt/$persistent law).
        $icon  = $alert->icon ?? ($def === null
            ? $alert->type->icon($this->symbols)
            : ($this->symbols === SymbolSet::Ascii ? ($def->asciiPrefix ?? $alert->type->asciiPrefix()) : $def->prefix));

        // The title takes part in the fit-content budget next to the message
        // (each truncates independently); max(x, 0) keeps the untitled path
        // byte-identical. Finding 035's thread: a custom definition or
        // per-alert override passes its real icon cells so the box grows
        // around a wide prefix instead of dropping it; built-in glyphs keep
        // the symbol-set math.
        $width = $this->resolveWidth(
            \max(Width::string($message ?? ''), $title === null ? 0 : Width::string($title)),
            $capWidth,
            ($def === null && $alert->icon === null) ? null : Width::string($icon)
        );
        $color = $def?->color !== null
            ? \sprintf('38;2;%d;%d;%d', $def->color->r, $def->color->g, $def->color->b)
            : $alert->type->color();

        // Inner content width (between the two vertical borders).
        $inner = \max(1, $width - 2);

        // SGR prefix routed through sugar-core Ansi so the icon's color
        // is emitted byte-identically to a hand-built CSI sequence. Under
        // NO_COLOR/CLICOLOR=0 the icon rides plain — Width::string
        // of the prefix therefore also collapses, giving the message one
        // extra cell of budget instead of dead SGR padding.
        $prefix = ($envCtx[0] ?? $this->coloursSuppressed())
            ? $icon . ' '
            : Ansi::CSI . $color . 'm' . $icon . Ansi::reset() . ' ';

        if ($this->accessibleText) {
            // Meaning must survive color-blindness, a palette-less
            // terminal, and text-only extraction. The word rides AFTER the
            // icon's reset — plain cells, never styled chrome — and the
            // icon-drop degrade below can remove it along with the icon at
            // hopeless widths (ellipsize, never delete: the message keeps
            // priority over the word).
            $prefix .= ($def?->label ?? $alert->type->label()) . ' ';
        }

        // Top / bottom borders: '─' is a 3-byte UTF-8 grapheme but one
        // display cell, so repeat it $inner times for $inner cells.
        $chrome = $this->chrome();
        $v      = $chrome['v'];
        $top    = $chrome['tl'] . \str_repeat($chrome['h'], $inner) . $chrome['tr'];
        $bottom = $chrome['bl'] . \str_repeat($chrome['h'], $inner) . $chrome['br'];

        $middleLines = [];

        // Header line: colored icon + first slice of the title (when set,
        // bold) or of the message, padded to the inner cell width (Width::*
        // are ANSI- and multibyte-aware). Null message renders as empty
        // string — never "null". With a title set the message rides plain
        // body lines below; with null the wrap is the pre-title path
        // verbatim, so untitled frames stay byte-identical.
        $iconCells = Width::string($prefix);
        if ($inner < $iconCells + 1) {
            // A box narrower than icon + one content cell must ELLIPSIZE,
            // never DELETE: at cols<=4 the styled prefix consumed the whole
            // inner width and the message's leading characters vanished
            // silently. Dropping the icon is the honest degrade — the
            // icon is the only channel the type's color reaches (the
            // border carries no type color, README 'Styled Alerts'), so
            // the narrow box loses that color with it; under NO_COLOR
            // (or a CLICOLOR-disabled host) the icon was the only
            // severity channel left at all.
            $prefix = '';
            $iconCells = 0;
            if (($envCtx[0] ?? $this->coloursSuppressed())) {
                // finding 056: zero-channel guard. With color suppressed
                // AND the icon dropped, a critical alert in a monochrome
                // narrow terminal carried NO severity signal at all.
                // Retreat to the symbol set's ASCII letter, space-free so
                // it costs one cell — severity then survives on >=1 channel
                // by construction at any width where a message cell also
                // fits. At inner <= 1 the message keeps priority: nothing
                // survives, and that floor is the documented law.
                $letter = \trim($def?->asciiPrefix ?? $alert->type->asciiPrefix(), '[]');
                if ($inner >= Width::string($letter) + 1) {
                    $prefix = $letter;
                    $iconCells = Width::string($prefix);
                }
            }
        }
        if ($title === null) {
            $headerWrap = $this->wordWrap($message ?? '', \max(1, $inner - $iconCells));
            $firstWord  = \array_shift($headerWrap) ?? '';
            $headerBody = $prefix . $firstWord;
            $middleLines[] = $v . Width::padRight(Width::truncateAnsi($headerBody, $inner), $inner) . $v;
            $bodyWrap   = $headerWrap;
        } else {
            // Dedicated bold title row: the icon (plus the accessible
            // severity word when that channel is on) rides the TITLE, and
            // the message wraps as plain body lines below it — each text
            // truncates independently, which is the semantics hosts lost to
            // the fold-title-into-the-message-blob workaround. The trailing
            // reset closes the bold even when truncateAnsi cut inside it.
            $headerBody = $prefix . Ansi::CSI . Ansi::BOLD . 'm' . $title . Ansi::reset();
            $middleLines[] = $v . Width::padRight(
                Width::truncateAnsi($headerBody, $inner) . Ansi::reset(),
                $inner
            ) . $v;
            // A titled alert with no message is a title-only box: wordWrap
            // would emit a blank spacer row, and a host that set a title and
            // left the message null asked for the title, not for whitespace.
            $bodyWrap = ($message === null || $message === '')
                ? []
                : $this->wordWrap($message, \max(1, $inner));
        }

        // Remaining wrapped message lines, indented one cell.
        foreach ($bodyWrap as $wl) {
            // One-cell indent — dropped on the same degrade path as the
            // icon: at inner<=2 the indent would itself truncate a chunk's
            // last character (delete, not ellipsize).
            $body = ($inner <= 2 ? '' : ' ') . $wl;
            $middleLines[] = $v . Width::padRight(Width::truncateAnsi($body, $inner), $inner) . $v;
        }

        // Render progress bar if set
        if ($alert->progress !== null) {
            $middleLines[] = $this->renderProgressBar(
                $alert->progress,
                $inner,
                $this->accessibleText
                    ? \sprintf('%d%%', (int) \round(\max(0.0, \min(1.0, $alert->progress)) * 100))
                    : ''
            );
        }

        // Render action buttons if any
        foreach ($actions as $action) {
            $label = '[' . $action->label . ']';
            if (Width::string(Ansi::strip($label)) > $inner) {
                // Same ellipsize-never-delete law as the header: a
                // button that cannot fit shows '…', not silence. Styling is
                // dropped on this edge path — a truncated button is already
                // degraded, and cell-exact width beats color there.
                $middleLines[] = $v . Width::padRight(Width::truncateMiddle(Ansi::strip($label), $inner), $inner) . $v;
            } else {
                $middleLines[] = $v . Width::padRight(Width::truncateAnsi($label, $inner), $inner) . $v;
            }
        }
        if ($hiddenActions > 0) {
            // Folded buttons stay on the Alert (history()/activeAlerts());
            // the frame says so instead of growing a row per button. While
            // the fold is EXPANDABLE it paints as a '[+N more]' button
            // and actionRects() lists it with its 'fold' count; the host
            // fires expandAt()/withActionsExpanded(). Past the expanded
            // ceiling there is nothing left to expand, so it falls back to
            // dim bracketless prose and no rect. Wording rides the 'more'
            // lang key (README i18n section).
            $more = Lang::t('more', ['count' => $hiddenActions]);
            if (!$this->isExpanded($alert)) {
                $label = '[' . $more . ']';
                $middleLines[] = $v . Width::padRight(
                    Width::string($label) > $inner ? Width::truncateMiddle($label, $inner) : $label,
                    $inner
                ) . $v;
            } else {
                $middleLines[] = $v . "\x1b[2m" . Width::padRight(
                    Width::truncateMiddle($more, $inner),
                    $inner
                ) . "\x1b[0m" . $v;
            }
        }

        $lines = [$top, ...$middleLines, $bottom];
        return \implode("\n", $lines);
    }

    /**
     * Truncate an over-long message to {@see MAX_MESSAGE_CELLS} display cells
     * with a visible marker. The Alert itself keeps the full text —
     * history()/activeAlerts() hosts never lose data to a render-time budget.
     */
    private function boundMessage(?string $message): ?string
    {
        if ($message === null || Width::string($message) <= self::MAX_MESSAGE_CELLS) {
            return $message;
        }
        $marker = ' ' . Lang::t('truncated');
        $cut = Width::truncateAnsi($message, self::MAX_MESSAGE_CELLS - Width::string($marker));
        // truncateAnsi may leave inline styling open; close it before the
        // marker so the truncation marker never inherits hostile color.
        return $cut . Ansi::reset() . $marker;
    }

    /**
     * The actions {@see renderAlert()} and {@see actionRects()} render — the
     * FIRST {@see MAX_ACTIONS_PER_ALERT} (or {@see MAX_EXPANDED_ACTIONS} once
     * expanded) of the alert's list, so the painted
     * buttons and the hit-map agree by construction (one source of truth).
     *
     * @return list<Action>
     */
    private function visibleActions(Alert $alert): array
    {
        $cap = $this->isExpanded($alert) ? self::MAX_EXPANDED_ACTIONS : self::MAX_ACTIONS_PER_ALERT;
        return \array_slice($alert->actions, 0, $cap);
    }

    private function isExpanded(Alert $alert): bool
    {
        return \in_array($alert, $this->expanded, true);
    }

    /**
     * Render an alert into a Buffer sized to exactly its box.
     *
     * Parses the ANSI-encoded string from renderAlert() to extract SGR
     * sequences and builds cells with proper Buffer Style objects, so
     * toAnsi() produces correct styled output. Mirrors DaltonSW/bubbleup's
     * alert rendering pipeline.
     *
     * @param int $capWidth Ceiling from the render canvas (min of maxWidth is
     *                      applied inside resolveWidth); the returned buffer's
     *                      width equals the box's own cell width — never the
     *                      canvas — so view() blits precisely the box.
     */
    private function renderAlertToBuffer(Alert $alert, int $capWidth, ?array $envCtx = null): Buffer
    {
        $alertStr = $this->renderAlert($alert, $capWidth, $envCtx);
        $lines = $this->splitLines($alertStr);

        $height = \count($lines);
        $boxWidth = max(1, Width::string($lines[0] ?? ''));

        // One scanLine pass per row into a flat grid, ONE immutable
        // build — no per-cell clone anywhere on the production path.
        $grid = [];
        $blank = Cell::new();
        foreach ($lines as $line) {
            $cells = $this->scanLine($line, $boxWidth, false, $envCtx);
            for ($col = 0; $col < $boxWidth; $col++) {
                $grid[] = $cells[$col] ?? $blank;
            }
        }

        // Additive: overlay optional per-alert bg/fg/border colors. When
        // all three are null (the default) this pass is skipped and the
        // buffer stays byte-identical to the plain render path.
        if ($alert->backgroundColor !== null
            || $alert->foregroundColor !== null
            || $alert->borderColor !== null) {
            $grid = $this->colorAlertGrid($grid, $boxWidth, $alert, $lines, $envCtx);
        }

        return Buffer::fromGrid($boxWidth, $height, $grid);
    }

    /**
     * Box chrome glyphs for the active symbol set. Ascii means ASCII all the
     * way down — borders `+ - |` and bar `# .` — so LANG=C / TERM=dumb hosts
     * that opted out of non-ASCII glyphs do not get box-drawing back through
     * the frame (bubbleup's approach). NerdFont/Unicode keep the rounded
     * box-drawing frame and block bar, byte-stable.
     *
     * @return array{tl:string,h:string,tr:string,v:string,bl:string,br:string,fill:string,empty:string}
     */
    private function chrome(): array
    {
        return $this->symbols === SymbolSet::Ascii
            ? ['tl' => '+', 'h' => '-', 'tr' => '+', 'v' => '|', 'bl' => '+', 'br' => '+', 'fill' => '#', 'empty' => '.']
            : ['tl' => '╭', 'h' => '─', 'tr' => '╮', 'v' => '│', 'bl' => '╰', 'br' => '╯', 'fill' => '█', 'empty' => '░'];
    }

    /**
     * Overlay a queued Alert's optional bg/fg/border colors onto its grid:
     * every box cell gains the background fill; the frame — grid row 0/last
     * and column 0/last — takes the border color BY POSITION (the grid is
     * exactly the box); remaining interior text takes the foreground
     * color. Cells that already carry a color — the
     * severity-colored icon and any inline-SGR message spans — keep it.
     * sugar-dashboard's Toast adapter DELEGATES to this renderer — the
     * styled box originates here (PR #1289 folded dashboard's rendering
     * into this lib; an earlier 'mirrors sugar-dashboard' cite had the
     * direction inverted). The grid-native pass is the single truth the
     * production build calls directly; its former Buffer-shaped wrapper
     * went unreferenced and was deleted rather than left holding a
     * reflection-pinned claim no test honored — the honest seam pins are
     * placeAnsiStringAt/sgrToBufferStyle in ToastRenderingTest.
     *
     * @param list<Cell> $grid
     * @return list<Cell>
     */
    private function colorAlertGrid(array $grid, int $bufWidth, Alert $alert, array $lines, ?array $envCtx = null): array
    {
        if (($envCtx[0] ?? $this->coloursSuppressed())) {
            // Custom background/foreground/border colors are color
            // output too — under NO_COLOR the alert keeps its glyphs, layout
            // and (non-color) attributes, the palette stays off the wire.
            return $grid;
        }

        $bg     = $alert->backgroundColor !== null ? $this->colorToRgb($alert->backgroundColor) : null;
        $fg     = $alert->foregroundColor !== null ? $this->colorToRgb($alert->foregroundColor) : null;
        $border = $alert->borderColor !== null ? $this->colorToRgb($alert->borderColor) : null;

        $height   = (int) (\count($grid) / max(1, $bufWidth));
        $lineCount = \count($lines);
        // Border color matches the frame BY POSITION (sugar-toast-028). The
        // former rune-membership test matched the chrome glyphs themselves —
        // under SymbolSet::Ascii those runes are '-' and '|', two of the most
        // common characters in real messages, so every hyphen/pipe inside the
        // message text was painted with the border color. The grid is
        // exactly boxWidth × this box's height, so row 0/last and col 0/last
        // ARE the chrome, whatever glyphs the active symbol set draws.
        $lastRow = \min($height, $lineCount) - 1;
        $lastCol = $bufWidth - 1;

        for ($row = 0; $row < $height && $row < $lineCount; $row++) {
            $cols = \min($bufWidth, Width::string($lines[$row]));
            for ($col = 0; $col < $cols; $col++) {
                $cell = $grid[$row * $bufWidth + $col];
                if ($cell->width() === 0) {
                    continue;  // wide-char continuation — toAnsi() skips it
                }

                $existing = $cell->style();
                $newFg = $existing?->fg();
                $attrs = $existing?->attrs() ?? 0;

                if ($row === 0 || $row === $lastRow || $col === 0 || $col === $lastCol) {
                    if ($border !== null) {
                        $newFg = $border;
                    }
                } elseif ($newFg === null && $fg !== null) {
                    // Plain interior text/padding — icon and inline-styled
                    // cells (non-null fg) keep their own color.
                    $newFg = $fg;
                }

                $newBg = $bg ?? $existing?->bg();

                $grid[$row * $bufWidth + $col] =
                    new Cell($cell->rune(), new Style($newFg, $newBg, $attrs), $cell->link(), $cell->width());
            }
        }

        return $grid;
    }

    /**
     * Pack a sugar-core {@see Color} into a 24-bit 0xRRGGBB int, the shape
     * sugar-cellbuffer's {@see Style} stores fg/bg colors in.
     */
    private function colorToRgb(Color $color): int
    {
        return ($color->r << 16) | ($color->g << 8) | $color->b;
    }

    /**
     * Scan one string into its sequence of display cells (the linear
     * build path: rows are scanned once into a flat grid and committed with
     * a single Buffer::fromGrid, instead of the old one immutable
     * withCellAt clone PER CELL — O(cells²) on the whole frame, which made a
     * 32KB hostile message kill the process past 120s (security MAJOR-2)).
     *
     * The walker itself is unchanged in semantics: OSC/DCS/2-char escapes
     * consumed (links honored only on the host-frame path), CSI-SGR folded
     * cumulatively, wide runes paired with a continuation cell, and the row
     * stops at $maxCols cells. A wide rune straddling the LAST column takes
     * the blank substitute (sugar-cellbuffer's own boundary law, mirrored
     * from Buffer::fromString): the grid would hold $maxCols cells but
     * toAnsi() paints the full 2-cell glyph, so planting it here emitted a
     * $maxCols + 1 cell line — one column past the viewport (finding
     * sugar-toast-005).
     *
     * @return list<Cell>
     */
    private function scanLine(string $s, int $maxCols, bool $hostFrame = false, ?array $envCtx = null): array
    {
        $cells = [];
        $len = \strlen($s);
        $i = 0;
        $currentStyle = null;
        $currentLink = null;

        while ($i < $len) {
            $b = $s[$i];

            // OSC / DCS / other string sequences and 2-char escapes are
            // consumed HERE, never printed: an earlier walker recognized
            // recognized only CSI, so a host frame carrying an OSC-8 link
            // came back as printable "]8;;url \\ CLICKY" garbage — the ESCs
            // dropped by the width guard while the framing survived). On the
            // background path an OSC-8 also re-attaches a real Hyperlink to
            // the covered cells so toAnsi() re-emits the frame (the host's
            // link survives the toast); on the alert-box path (content) the
            // framing is dropped without honoring it — hostile text can
            // neither forge a clickable link nor spray escape bytes.
            if ($b === "\x1b" && ($s[$i + 1] ?? '') === ']') {
                [$payload, $i] = $this->consumeStringSequence($s, $i, $len);
                $currentLink = $hostFrame ? $this->hyperlinkFromOscPayload($payload, $currentLink) : null;
                continue;
            }

            if ($b === "\x1b" && \str_contains('PX^_', $s[$i + 1] ?? '')) {
                // DCS / SOS / PM / APC — terminated payloads, discarded.
                [, $i] = $this->consumeStringSequence($s, $i, $len);
                continue;
            }

            if ($b === "\x1b" && ($s[$i + 1] ?? '') !== '[') {
                // Fe/Fp two-character escapes (ESC M, ESC 7, ESC c, …) and
                // stray ESC ESC: consume both bytes, act on none — the grid
                // is a compositing surface, not a terminal emulator. A bare
                // trailing ESC is consumed on its own.
                $i += isset($s[$i + 1]) && $s[$i + 1] !== "\x1b" ? 2 : 1;
                continue;
            }

            if ($b === "\x1b" && ($s[$i + 1] ?? '') === '[') {
                $j = $i + 2;
                $final = null;
                while ($j < $len) {
                    $c = \ord($s[$j]);
                    $j++;
                    if ($c >= 0x40 && $c <= 0x7e) {
                        $final = $s[$j - 1];
                        break;
                    }
                }
                if ($final !== null && $final === 'm') {
                    // Cumulative fold: a sequence mutates only the facets it
                    // names — styles survive across sequences on the same run
                    // of cells, and a sugar-cellbuffer-emitted `\e[0;…m`
                    // preamble resets then rebuilds instead of erasing
                    // everything.
                    $currentStyle = $this->applySgr($currentStyle, \substr($s, $i + 2, $j - $i - 3), $envCtx);
                }
                // Any other final byte (cursor-move H, erase K/J, DEC modes…)
                // CONSUMES the sequence and leaves the style run untouched —
                // the rule the walker already applies to DCS/APC/PM/SOS. The
                // old unconditional applySgr decoded `\e[10;5H` as SGR params:
                // blink bled across the host row. An unterminated CSI
                // (end-of-row) is likewise consumed: folding its bytes into
                // applySgr('') fabricated a RESET the host never sent.
                $i = $j;
                continue;
            }

            $cluster = $this->nextCluster($s, $i);
            $gw = $this->graphemeWidth($cluster);

            if ($gw === 0) {
                $i += \strlen($cluster);
                continue;
            }

            if (\count($cells) >= $maxCols) {
                break;
            }

            if ($gw === 2 && \count($cells) === $maxCols - 1) {
                // Straddle at the last column: planting the gw=2 cell here
                // filled the grid to $maxCols cells while toAnsi() paints the
                // full 2-cell glyph — a $maxCols + 1 physical line, one
                // column past the viewport (finding sugar-toast-005). The
                // blank substitute is sugar-cellbuffer's own boundary law
                // (Buffer::fromString: "reserve one column and drop the
                // glyph"), so the walker stops disagreeing with the engine
                // it feeds.
                $cells[] = Cell::blank();
                break;
            }

            $cells[] = new Cell($cluster, $currentStyle, $currentLink, $gw);
            if ($gw === 2 && \count($cells) < $maxCols) {
                $cells[] = Cell::continuation();
            }
            $i += \strlen($cluster);
        }

        return $cells;
    }

    /**
     * Single-row placement kept as the reflection-pinned seam the renderer
     * tests drive directly (malformed-walk pins). Production paths compose
     * through scanLine() + one Buffer::fromGrid per surface; this wrapper
     * paints through one BufferBuilder (O(row) writes, no whole-grid splice)
     * instead of the historical cell-by-cell clone chain, and a plain run
     * goes through BufferBuilder::writeString() so the pair law is not
     * re-derived here (HH06).
     */
    private function placeAnsiStringAt(Buffer $buf, int $col, int $row, string $s, bool $hostFrame = false): Buffer
    {
        $width = $buf->width();
        $height = $buf->height();
        if ($row < 0 || $row >= $height || $col >= $width) {
            return $buf;
        }

        $painter = $buf->toBuilder();
        // A negative origin shifts the run left off the frame (the historic
        // splice mapped cell index -> column, so the first -$col cells fell
        // outside); $start is where the surviving run begins.
        $start = max(0, $col);
        $shift = $start - $col;

        // A line carrying no escape frames and no control byte, placed at a
        // non-negative origin, is a plain run — exactly what cellbuffer's
        // place-at-coordinates door paints (HH06). The cluster walk, the wide
        // lead plus its continuation and the straddle degrade stop being
        // re-derived here; scanLine() stays the ANSI door, the leg that folds
        // SGR/OSC frames into a style run.
        if ($shift === 0 && \preg_match('/[\x00-\x1F\x7F]/', $s) !== 1) {
            $painter->writeString($start, $row, $s);

            return $painter->toBuffer();
        }

        foreach (\array_slice($this->scanLine($s, $width - $start, $hostFrame), $shift) as $offset => $cell) {
            $painter->setCellAt($start + $offset, $row, $cell);
        }

        return $painter->toBuffer();
    }

    /**
     * Extract the next UTF-8 grapheme cluster from string at $i. Delegates
     * to sugar-core's canonical {@see Width::nextCluster()}. This
     * used to be a sanctioned verbatim fork (kept because the core splitter
     * was private); the duplicated body is deleted now that core promotes it
     * to a public entry point, so both invalid-UTF-8 guards (ICU position
     * rejection + continuation-byte validation) live in exactly one place.
     * The malformed-walk pins reach the guards through this seam: the
     * call-site contract is unchanged (same return shape, byte-for-byte
     * reproduction of malformed input, always advances by >= 1 byte).
     */
    private function nextCluster(string $s, int $i): string
    {
        return Width::nextCluster($s, $i);
    }

    /**
     * Convert an ANSI SGR parameter list (e.g. "31" or "1;32") into a Buffer
     * Style from a clean slate. SGR "0" resets everything, returning null.
     *
     * Thin single-sequence wrapper over {@see applySgr()} — kept as the
     * historical entry point the renderer tests cite.
     */
    private function sgrToBufferStyle(string $sgr): ?Style
    {
        return $this->applySgr(null, $sgr);
    }

    /**
     * Fold one SGR parameter list onto an existing style with terminal-facet
     * semantics: every code mutates only the facet it names.
     *
     * The old decoder REPLACED the whole style per sequence and understood
     * only fg-16/bold/reset, so 256-color (`38;5;n`), truecolor
     * (`38;2;r;g;b`), backgrounds and the underline/reverse/dim/overline
     * family were silently dropped — and `38;2;10;20;30` even mis-parsed its
     * payload as a palette index, painting text black. Supported now:
     * 1-9/53 on, 22-29/55 off, 30-37/90-97/39 foreground, 40-47/100-107/49
     * background, 38/48 extended colors (index 5 → sugar-core's canonical
     * xterm-256 table, index 2 → packed truecolor). An empty parameter list
     * means SGR 0 (reset) per spec; a STRUCTURALLY malformed extended-color
     * payload (missing components) stops the walk fail-soft like a real
     * terminal; an out-of-range component SATURATES to 0-255 in parity with
     * sugar-cellbuffer's decoder. Unknown codes are skipped without
     * disturbing the state.
     *
     * NOTE (seam row): this decoder is one of three
     * fleet forks (here, sugar-cellbuffer styleFromSgr, sugar-overlay
     * penFromSgr); color-value parity is pinned against cellbuffer, but the
     * fleet still owes ONE public decoder boundary (candy-ansi-parser or a
     * widened cellbuffer ingestion). This surface additionally honors attrs
     * 22-29 (individual off) and 53/55 (overline) that cellbuffer lacks — a
     * documented superset, not a silent drift.
     */
    private function applySgr(?Style $base, string $sgr, ?array $envCtx = null): ?Style
    {
        // explode(';', '') yields [''] → intval 0 → the spec's implicit reset.
        $params = \array_map('intval', \explode(';', $sgr));
        $count = \count($params);

        $fg = $base?->fg();
        $bg = $base?->bg();
        $attrs = $base?->attrs() ?? 0;
        // TST-ENVPERF: the env booleans ride the per-render $envCtx
        // ([suppressColour, reducedMotion]) computed once in layout(). The
        // null fallback (direct seam calls) still reads env live — the
        // docblock cadence "per render, not cached" is exactly what this
        // threading restored: folded per escape, ~5 getenv ran for EVERY SGR
        // in a dense host frame instead of once per frame.
        $suppressColour = $envCtx !== null ? $envCtx[0] : $this->coloursSuppressed();
        $reducedMotion = $envCtx !== null ? $envCtx[1] : $this->reducedMotionPreferred();

        for ($k = 0; $k < $count; $k++) {
            $code = $params[$k];

            // NO_COLOR legs: extended-color payloads must still be
            // CONSUMED so later codes stay aligned; the 16/256 color sets
            // are skipped outright; 39/49 resets no-op on already-null
            // facets and fall through untouched.
            if ($suppressColour && ($code === 38 || $code === 48)) {
                if ($this->readExtendedColor($params, $k) === null) {
                    break; // malformed payload — stop the walk, like a terminal
                }
                continue;
            }
            if ($suppressColour && (($code >= 30 && $code <= 37) || ($code >= 40 && $code <= 47)
                || ($code >= 90 && $code <= 97) || ($code >= 100 && $code <= 107))) {
                continue;
            }

            if ($code === 38 || $code === 48) {
                $rgb = $this->readExtendedColor($params, $k);
                if ($rgb === null) {
                    break; // malformed payload — stop consuming, like a terminal
                }
                if ($code === 38) {
                    $fg = $rgb;
                } else {
                    $bg = $rgb;
                }
                continue;
            }

            if ($code === 0) {
                $fg = null;
                $bg = null;
                $attrs = 0;
            } elseif ($code === 1) {
                $attrs |= Style::ATTR_BOLD;
            } elseif ($code === 2) {
                $attrs |= Style::ATTR_FAINT;
            } elseif ($code === 3) {
                $attrs |= Style::ATTR_ITALIC;
            } elseif ($code === 4) {
                $attrs |= Style::ATTR_UNDERLINE;
            } elseif ($code === 5) {
                // Reduced motion: blink is the only CARRIED animation
                // this renderer emits, and it can arrive via UNTRUSTED
                // message text — WCAG 2.2.2 says honor the user's flag.
                // 25 (blink off) stays unconditional; nothing else is motion.
                if (!$reducedMotion) {
                    $attrs |= Style::ATTR_BLINK;
                }
            } elseif ($code === 7) {
                $attrs |= Style::ATTR_REVERSE;
            } elseif ($code === 8) {
                $attrs |= Style::ATTR_INVISIBLE;
            } elseif ($code === 9) {
                $attrs |= Style::ATTR_STRIKE;
            } elseif ($code === 53) {
                $attrs |= Style::ATTR_OVERLINE;
            } elseif ($code === 22) {
                $attrs &= ~(Style::ATTR_BOLD | Style::ATTR_FAINT);
            } elseif ($code === 23) {
                $attrs &= ~Style::ATTR_ITALIC;
            } elseif ($code === 24) {
                $attrs &= ~Style::ATTR_UNDERLINE;
            } elseif ($code === 25) {
                $attrs &= ~Style::ATTR_BLINK;
            } elseif ($code === 27) {
                $attrs &= ~Style::ATTR_REVERSE;
            } elseif ($code === 28) {
                $attrs &= ~Style::ATTR_INVISIBLE;
            } elseif ($code === 29) {
                $attrs &= ~Style::ATTR_STRIKE;
            } elseif ($code === 55) {
                $attrs &= ~Style::ATTR_OVERLINE;
            } elseif ($code >= 30 && $code <= 37) {
                $fg = $this->ansiColorToRgb($code - 30, false);
            } elseif ($code === 39) {
                $fg = null;
            } elseif ($code >= 40 && $code <= 47) {
                $bg = $this->ansiColorToRgb($code - 40, false);
            } elseif ($code === 49) {
                $bg = null;
            } elseif ($code >= 90 && $code <= 97) {
                $fg = $this->ansiColorToRgb($code - 90, true);
            } elseif ($code >= 100 && $code <= 107) {
                $bg = $this->ansiColorToRgb($code - 100, true);
            }
            // unknown code: skipped without disturbing the state
        }

        if ($fg === null && $bg === null && $attrs === 0) {
            return null;
        }
        return new Style($fg, $bg, $attrs);
    }

    /**
     * Decode the `5;n` / `2;r;g;b` payload trailing a 38/48 code at
     * {@see $k}, advancing $k past every consumed parameter. Returns the
     * packed 0xRRGGBB int, or null when the payload is missing, has an
     * unsupported selector, or carries an out-of-range component.
     *
     * @param list<int> $params
     */
    private function readExtendedColor(array $params, int &$k): ?int
    {
        $selector = $params[$k + 1] ?? null;
        if ($selector === 5) {
            $idx = $params[$k + 2] ?? null;
            if ($idx === null) {
                return null; // structurally malformed — fail-soft stop
            }
            $k += 2;
            // Out-of-range saturates into 0-255 exactly like sugar-cellbuffer's
            // channel(): the old NULL return BROKE the decode walk, so the
            // same bytes styled differently depending on which layer parsed
            // them.
            return $this->ansi256ToRgb(max(0, min(255, $idx)));
        }
        if ($selector === 2) {
            $r = $params[$k + 2] ?? null;
            $g = $params[$k + 3] ?? null;
            $b = $params[$k + 4] ?? null;
            if ($r === null || $g === null || $b === null) {
                return null; // structurally malformed — fail-soft stop
            }
            $k += 4;
            $clamp = static fn(int $c): int => max(0, min(255, $c));
            return ($clamp($r) << 16) | ($clamp($g) << 8) | $clamp($b);
        }
        return null;
    }

    /**
     * xterm-256 index → packed RGB via sugar-core's canonical table, so the
     * 16-color slots can never fork away from {@see ansiColorToRgb()}.
     */
    private function ansi256ToRgb(int $idx): int
    {
        $color = Color::ansi256($idx);
        return ($color->r << 16) | ($color->g << 8) | $color->b;
    }

    /**
     * Map an SGR color index (0-7, bright variant when {@see $bright}) to a
     * packed 24-bit RGB int. The triples come from sugar-core's canonical
     * xterm table — slot 4 = `#0000EE` (`main.h DEF_COLOR4 "blue2"`), slot 12
     * = `#5C5CFF` (`DEF_COLOR12 "rgb:5c/5c/ff"`) — indexed from
     * {@see Color::ANSI16_RGB} so this decode can never fork its own blues
     * again. Indices that resolve outside the 16-slot table fall back to its
     * white slot (7, or 15 for the bright half), preserving the old
     * default-to-white.
     */
    private function ansiColorToRgb(int $idx, bool $bright): int
    {
        $offset = $bright ? 8 : 0;
        [$r, $g, $b] = Color::ANSI16_RGB[$offset + $idx] ?? Color::ANSI16_RGB[$offset + 7];
        return ($r << 16) | ($g << 8) | $b;
    }

    /**
     * Display width of one grapheme cluster in cells: 0, 1, or 2.
     *
     * Delegates to sugar-core's canonical {@see Width} oracle — the old local
     * fork measured emoji (U+1F300+) and other EAW-wide ranges as 1 cell,
     * desynchronising box padding from every other SugarCraft renderer (a
     * padded row then overflowed its own border by one cell). Two
     * grid-specific divergences stay deliberate and documented: control bytes
     * never occupy a cell — a TAB included, which Width charges
     * TAB_WIDTH = 4 but a fixed cell grid cannot represent, so it scores 0
     * here and is skipped at placement (the old one-cell TAB special-case put
     * raw 0x09 on the wire and desynced the terminal's own tab stops) — and
     * the result is clamped into the Cell contract's 0–2 so a multi-cell
     * cluster can never blow the grid.
     */
    private function graphemeWidth(string $g): int
    {
        if ($g === '') return 0;
        // C0 controls (TAB included), DEL, and C1 never occupy a cell —
        // they are skipped at placement instead of being charged a cell and
        // emitted: the old one-cell TAB special-case put raw 0x09 on
        // the wire, desyncing the terminal's own tab stops.
        // Action labels are normalized at construction, so this guard is
        // the second door shared with the message channel.
        if (\strlen($g) === 1 && (\ord($g) < 0x20 || \ord($g) === 0x7f)) return 0;
        if (\preg_match('/^[\x{80}-\x{9f}]$/u', $g) === 1) return 0;
        return (int) \min(2, \max(0, Width::string($g)));
    }

    /**
     * Render a progress bar using Unicode block characters.
     *
     * @param float $progress  0.0 to 1.0
     * @param int $width  Available width in cells
     * @param string $percent  '' (bar only) or a ready-printed numeric label
     *                         like '80%' (accessible mode)
     */
    private function renderProgressBar(float $progress, int $width, string $percent = ''): string
    {
        // $width is the inner cell width (between the vertical borders) —
        // the bar fills EXACTLY that budget. It used to floor at 4 cells,
        // so a narrow box got a row longer than its own interior and the
        // right border fell off mid-box.
        $width = \max(1, $width);
        $progress = \max(0.0, \min(1.0, $progress));
        $chrome = $this->chrome();
        $v = $chrome['v'];

        if ($percent !== '' && Width::string($percent) + 2 <= $width) {
            // Accessible numeric read-out: the percentage label plus one space is
            // carved out of the bar's budget. Below that floor the number
            // would only survive mangled ('10' for '100%'), so the honest
            // degrade is the plain bar — every cell the box has is content.
            $barWidth = $width - Width::string($percent) - 1;
            $barFilled = \max(0, \min($barWidth, (int) \round($progress * $barWidth)));
            return $v . $percent . ' '
                . \str_repeat($chrome['fill'], $barFilled) . \str_repeat($chrome['empty'], $barWidth - $barFilled) . $v;
        }
        $filled = (int) \round($progress * $width);
        $filled = \max(0, \min($width, $filled));
        $empty = $width - $filled;

        // Each bar glyph is one display cell; build exactly
        // $width cells so the bar aligns flush with the borders.
        $bar = \str_repeat($chrome['fill'], $filled) . \str_repeat($chrome['empty'], $empty);
        return $v . $bar . $v;
    }

    /**
     * Box width for a message of $messageLen display cells, capped by BOTH
     * maxWidth and the render canvas ($capWidth) — a box may never exceed the
     * frame it is blitted onto.
     *
     * NOTE (master-switch law, see withMinWidth()/withFitContent()/
     * withFixedWidth()): minWidth <= 0 short-circuits to the cap — FIXED
     * full-width mode. Fit-content sizing engages ONLY at minWidth > 0.
     *
     * NOTE (floor-vs-cap clamp law, sugar-toast-012): a floor above the cap
     * is meaningless — the min($cap, ...) below clamps it and THE CAP WINS.
     * No throw: the two doors cannot see each other, so ordering-dependent
     * validation is impossible; the law is documented, not enforced.
     */
    private function resolveWidth(int $messageLen, int $capWidth, ?int $iconWidth = null): int
    {
        $cap = max(1, min($this->maxWidth, $capWidth));
        if ($this->minWidth <= 0) {
            return $cap;
        }
        // WHY: NerdFont/Unicode icons are 1 display cell; ASCII "[E]" is 3 cells.
        // The +1 accounts for the trailing space after the icon in renderAlert().
        // A custom definition or per-alert override threads its REAL prefix
        // cells instead (finding 035): the definition door admits prefixes up
        // to AlertTypeDefinition::MAX_PREFIX_CELLS, and the icon-drop law in
        // renderAlert measures Width::string($prefix) — under-budgeting here
        // made the fit-content box too narrow for its own glyph and dropped it
        // "gracefully" on a viewport that had room. Built-in sets keep the
        // 3/1+1 math, so goldens are unmoved.
        $iconSpace = ($iconWidth ?? match ($this->symbols) {
            SymbolSet::Ascii => 3,
            default => 1,
        }) + 1;
        $needed = $messageLen + $iconSpace + 4;  // + borders + padding
        return max(1, min($cap, max($this->minWidth, min($needed, $this->maxWidth))));
    }

    /**
     * Wrap text into display-cell lines, one row per paragraph (or
     * overflow chunk).
     *
     * An empty paragraph emits ONE spacer row: "First\n\nSecond" is three
     * rows, not two. Collapsing deliberate blank lines would silently
     * delete layout the host authored. A single trailing newline is
     * dropped instead, mirroring splitLines().
     *
     * Carve-out: an OVERSIZED word is chunked with its ANSI stripped. The
     * walker advances $remaining by strlen(), which requires every chunk
     * to be a byte prefix of $remaining; truncateAnsi() appends reset
     * sequences that are not prefix bytes, and miscounted advancement
     * then shifts each following chunk into the word itself (measured:
     * cells vanished at every boundary). Style on that one word
     * therefore degrades to plain cells — every CELL survives, which is
     * the stronger half of the contract.
     */
    private function wordWrap(string $text, int $width): array
    {
        if ($width <= 0) return [''];
        $paragraphs = \explode("\n", $text);
        if (\count($paragraphs) > 1 && \end($paragraphs) === '') {
            \array_pop($paragraphs);
        }
        $result = [];
        foreach ($paragraphs as $para) {
            if ($para === '') {
                $result[] = '';
                continue;
            }
            $words = \preg_split('/\s+/', $para) ?: [];
            $current = '';
            foreach ($words as $word) {
                $test = $current === '' ? $word : $current . ' ' . $word;
                // Measure by display cells, not bytes, so multibyte words
                // wrap at the visible column rather than a byte boundary.
                if (Width::string($test) <= $width) {
                    $current = $test;
                } else {
                    if ($current !== '') $result[] = $current;
                    if (Width::string($word) > $width) {
                        // Split oversized word at cell boundaries (never
                        // mid-grapheme), on ANSI-stripped bytes so the
                        // strlen() walk stays exact (see docblock).
                        $remaining = Ansi::strip($word);
                        while (Width::string($remaining) > $width) {
                            $chunk = Width::truncate($remaining, $width);
                            if ($chunk === '') {
                                break;
                            }
                            $result[] = $chunk;
                            $remaining = \substr($remaining, \strlen($chunk));
                        }
                        $current = $remaining;
                    } else {
                        $current = $word;
                    }
                }
            }
            if ($current !== '') $result[] = $current;
        }
        return $result ?: [''];
    }

    private function splitLines(string $text): array
    {
        $lines = \explode("\n", $text);
        if (\end($lines) === '') \array_pop($lines);
        return $lines;
    }
}
