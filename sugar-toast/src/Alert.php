<?php

declare(strict_types=1);

namespace SugarCraft\Toast;

use SugarCraft\Core\Util\Color;

/**
 * A single alert entry in the queue.
 *
 * @see https://github.com/DaltonSW/bubbleup — upstream antecedent: its
 *      per-alert `alert` struct (message, deathTime, prefix, foreColor,
 *      style, … — docs/old/repo_map/daltonsw_bubbleup.md:36) maps onto
 *      Alert + ToastType here (severity, message, lifetime, style
 *      overrides, actions). The type-registration AlertDefinition struct
 *      is mirrored beside it by {@see AlertTypeDefinition}, not by this
 *      class.
 */
final class Alert
{
    /**
     * @param ToastType $type  Alert severity
     * @param string|null $message  User-visible message text (null renders as empty)
     * @param float|null $expiresAt  Absolute seconds-since-epoch instant the
     *        alert stops rendering. Must be finite and at or above the epoch
     *        floor (1e9): NAN/INF never expire and a duration-shaped value is
     *        born expired — all three silently, so they throw here, the type
     *        that carries the invariant (see also Toast::alert()'s friendlier
     *        front-door wording). null means INHERIT — Toast::alert(),
     *        progressToast() and push() arm the configured withDuration()
     *        timer when one is set; a truly never-expiring alert is expressed
     *        by $persistent (via withCancelledExpiry()/its deprecated alias
     *        withoutExpiry() or
     *        Toast::cancelAlert()), not by null alone.
     * @param float|null $progress  Progress 0.0–1.0 (non-finite throws; the constructor stores the value as given — withProgress() clamps on attach and render clamps again); null = no progress bar
     * @param list<Action> $actions  Clickable action buttons (validated below:
     *        a non-list or a non-Action member throws at construction — the
     *        documented shape was once enforced by nothing, and a garbage
     *        member rode through to the renderer's `$action->label` where it
     *        fatalled far from the caller who passed it)
     * @param Color|null $backgroundColor  Optional box background fill (null = no fill, plain render)
     * @param Color|null $foregroundColor  Optional message-text colour (null = terminal default)
     * @param Color|null $borderColor  Optional box-glyph (border) colour (null = terminal default)
     * @param bool $persistent  Explicit never-expire sentinel. When true, the
     *        queueing doors skip duration inheritance entirely. An explicit
     *        withExpiry()/withExtendedExpiry() clears it (a timer was asked
     *        for); withCancelledExpiry() sets it. The constructor accepts it
     *        alongside an explicit $expiresAt, but isExpired() short-circuits
     *        on the sentinel — the companion timestamp is stored and unread
     *        while persistence stands.
     * @param string|null $id  Stable identity for update-in-place. Re-queuing
     *        an alert with the same id through alert()/progressToast()/push()
     *        REPLACES the live alert at its queue position instead of
     *        appending a second box — progress toasts once had no
     *        lifecycle at all. null = anonymous, always
     *        appends.
     * @param AlertTypeDefinition|null $definition  Custom type (registry-resolved by
     *        Toast::alert()/progressToast()); $type then holds its base severity. null = a plain built-in
     * @param float|null $ttl  Relative lifetime in seconds, armed when the
     *        alert is QUEUED (Toast::push() turns it into $expiresAt =
     *        now + $ttl), so an alert built ahead of time does not spend its
     *        lifetime before it is shown. Must be finite and > 0. null = no
     *        relative lifetime. An explicit $expiresAt wins over it.
     * @param string|null $title  Dedicated bold row painted inside the box
     *        header when set; the message then rides plain body lines below,
     *        each text truncating independently (hosts no longer fold the
     *        title into the message blob). null = NO title row — the meaning
     *        lives in the null itself, so no sentinel pairs it (the cited
     *        $expiresAt/$persistent law) — and the box renders byte-identically
     *        to the untitled path.
     * @param string|null $icon  Per-alert glyph override painted in place of
     *        the type/definition prefix at header time. null = INHERIT the
     *        type's icon (or the custom definition's prefix) — again the null
     *        is the meaning, no sentinel. Interim width law: fit-content
     *        sizing still budgets the symbol set's default icon cells, so a
     *        WIDE override can be dropped by the narrow-box degrade path
     *        until per-alert icon width threads through resolveWidth
     *        (finding 035's follow-on).
     * @throws \InvalidArgumentException when $progress is non-finite, when
     *         $expiresAt is non-finite or below the epoch floor, when $ttl
     *         is not finite and > 0, or when $actions is not a list of
     *         Action instances
     */
    public function __construct(
        public readonly ToastType $type,
        public readonly ?string $message = null,
        public readonly ?float $expiresAt = null,
        public readonly ?float $progress = null,
        public readonly array $actions = [],
        public readonly ?Color $backgroundColor = null,
        public readonly ?Color $foregroundColor = null,
        public readonly ?Color $borderColor = null,
        public readonly bool $persistent = false,
        public readonly ?string $id = null,
        public readonly ?AlertTypeDefinition $definition = null,
        public readonly ?float $ttl = null,
        public readonly ?string $title = null,
        public readonly ?string $icon = null,
    ) {
        if ($ttl !== null && (!\is_finite($ttl) || $ttl <= 0.0)) {
            throw new \InvalidArgumentException('Alert $ttl ' . self::TTL_RULE . $ttl);
        }
        if ($expiresAt !== null && (!\is_finite($expiresAt) || $expiresAt < self::EPOCH_FLOOR)) {
            throw new \InvalidArgumentException('Alert $expiresAt ' . self::EXPIRY_RULE . $expiresAt);
        }
        if ($progress !== null && !\is_finite($progress)) {
            throw new \InvalidArgumentException(
                'Alert progress must be a finite 0.0-1.0 float (out-of-range values '
                . 'clamp); NAN/INF have no honest bar to render'
            );
        }
        if (!\array_is_list($actions)) {
            throw new \InvalidArgumentException('Alert actions must be a list (sequential, zero-based keys)');
        }
        foreach ($actions as $position => $action) {
            if (!$action instanceof Action) {
                throw new \InvalidArgumentException(
                    "Alert action {$position} must be an Action; got " . \get_debug_type($action)
                );
            }
        }
    }

    /** Smallest value accepted as an absolute epoch timestamp (Sep 2001); below it a value is duration-shaped. */
    public const EPOCH_FLOOR = 1_000_000_000;

    /**
     * Message tail shared by the constructor guard and Toast's alert()/
     * progressToast() front doors, which prefix their own subject. One rule,
     * one wording: the doors' friendlier prefix and the ctor's can never
     * diverge on what is refused.
     */
    public const EXPIRY_RULE = 'must be a finite absolute epoch timestamp (microtime(true)); '
        . 'NAN/INF never expire and a sub-epoch (duration-shaped) value is born expired — '
        . 'both silently; relative lifetimes belong in withDuration()/$ttlSeconds/withExpiry() — got ';

    /** Message tail for the $ttl guard (constructor and withTtl()). */
    public const TTL_RULE = 'must be a finite number of seconds above 0 (a relative lifetime); got ';

    /**
     * Factory mirroring Action::new() / Toast::new() — Alert once had only
     * the bare ctor while its siblings led with ::new().
     * Arguments and defaults mirror the constructor exactly; the remaining
     * fields ride through mutate() so the full positional transcription
     * lives in exactly one place (the mutate() call itself).
     */
    public static function new(
        ToastType $type,
        ?string $message = null,
        ?float $expiresAt = null,
        ?float $progress = null,
        array $actions = [],
        ?Color $backgroundColor = null,
        ?Color $foregroundColor = null,
        ?Color $borderColor = null,
        bool $persistent = false,
        ?string $id = null,
        ?AlertTypeDefinition $definition = null,
        ?float $ttl = null,
        ?string $title = null,
        ?string $icon = null,
    ): self {
        return (new self($type, $message))->mutate([
            'expiresAt' => $expiresAt,
            'progress' => $progress,
            'actions' => $actions,
            'backgroundColor' => $backgroundColor,
            'foregroundColor' => $foregroundColor,
            'borderColor' => $borderColor,
            'persistent' => $persistent,
            'id' => $id,
            'definition' => $definition,
            'ttl' => $ttl,
            'title' => $title,
            'icon' => $icon,
        ]);
    }

    /**
     * Re-build the value object with the named fields overridden; every
     * other field rides through unchanged.
     *
     * One transcription site for the constructor signature (root AGENTS.md
     * "Immutable + fluent: every with*() returns a new instance via private
     * mutate()"): a 15th ctor param becomes a one-line edit instead of a
     * hunt through the hand-transcribed positional constructor chains (the
     * class carries fourteen fields today) where a transposed ?float/?Color
     * pair would compile silently. Explicit
     * nulls are SETTINGS, not absences, so keys are tested with
     * array_key_exists — 'expiresAt' => null must reach the field instead of
     * falling back to the current value.
     *
     * Ruling note (2026-11-13 closure-carrier ruling, clause 1 of the
     * candy-code MutateDriftGuardTest header): Alert is a >=7-positional-
     * field carrier — fourteen constructor inputs — so every with*() rides
     * through this single mutate() and names only what it changes. The
     * class-local form is kept over the shared
     * {@see \SugarCraft\Core\Concerns\Mutable} get_object_vars splat
     * because the explicit named-argument transcription below fails loudly
     * when the property set and the constructor signature diverge, while
     * the generic splat would silently drop a field added without a
     * constructor input — exactly the hazard clause 4 of the same ruling
     * guards. Documentation-only; zero behavior change, zero BC break.
     *
     * @param array<string, mixed> $overrides field name => new value
     */
    private function mutate(array $overrides): self
    {
        $pick = static fn (string $field, mixed $current): mixed
            => \array_key_exists($field, $overrides) ? $overrides[$field] : $current;

        return new self(
            type: $pick('type', $this->type),
            message: $pick('message', $this->message),
            expiresAt: $pick('expiresAt', $this->expiresAt),
            progress: $pick('progress', $this->progress),
            actions: $pick('actions', $this->actions),
            backgroundColor: $pick('backgroundColor', $this->backgroundColor),
            foregroundColor: $pick('foregroundColor', $this->foregroundColor),
            borderColor: $pick('borderColor', $this->borderColor),
            persistent: $pick('persistent', $this->persistent),
            id: $pick('id', $this->id),
            definition: $pick('definition', $this->definition),
            ttl: $pick('ttl', $this->ttl),
            title: $pick('title', $this->title),
            icon: $pick('icon', $this->icon),
        );
    }

    /**
     * Expiry reads CLOCK_REALTIME (microtime) — an NTP step can shorten or
     * lengthen how long a live alert stays on screen. A monotonic-clock
     * injection seam is a recorded future API candidate; no rate assumption here is load-bearing beyond display timing.
     */
    public function isExpired(): bool
    {
        if ($this->persistent || $this->expiresAt === null) return false;
        return \microtime(true) >= $this->expiresAt;
    }

    /**
     * DEPRECATED forwarder to {@see withCancelledExpiry()} — the two spellings
     * were one door all along, and the twin doubled API surface, census rows,
     * and greppability in a lib whose naming culture renamed getHistory →
     * history outright. `withCancelledExpiry()` is the canonical spelling (the
     * sentinel's own vocabulary); this alias stays callable until 2.x so
     * existing hosts keep compiling. The sentinel once did not exist at all,
     * and push() re-inherited an expiry precisely because no state
     * distinguished "never" from "not stated" — the history the alias name
     * froze.
     *
     * @deprecated use {@see withCancelledExpiry()}; this forwarder is kept
     *             working (pinned) until 2.x removes it.
     */
    public function withoutExpiry(): self
    {
        return $this->withCancelledExpiry();
    }

    /**
     * Canonical persistence door: set the persistent sentinel + clear the
     * expiry (used by `Toast::cancelAlert()`).
     */
    public function withCancelledExpiry(): self
    {
        return $this->mutate(['expiresAt' => null, 'persistent' => true, 'ttl' => null]);
    }

    /**
     * Re-arm the expiry: the alert now expires $additionalSeconds from NOW.
     * This is a reset, not a push-back — extending an alert that still has
     * 30 s left by 5 s leaves it with 5 s, the behaviour a pointer-hover
     * re-show wants. Clears persistence alongside (a timer was asked for).
     *
     * @throws \InvalidArgumentException when $additionalSeconds is not a
     *         finite number of seconds above 0 — the shared {@see TTL_RULE}
     *         (a zero/negative reset is born expired and NAN/INF never
     *         expire; both silently)
     */
    public function withExtendedExpiry(float $additionalSeconds): self
    {
        if (!\is_finite($additionalSeconds) || $additionalSeconds <= 0.0) {
            throw new \InvalidArgumentException(
                'withExtendedExpiry() $additionalSeconds ' . self::TTL_RULE . $additionalSeconds
                . ' — NAN/INF never expire and a zero/negative reset is born expired, both silently'
            );
        }

        return $this->mutate([
            'expiresAt' => \microtime(true) + $additionalSeconds,
            'persistent' => false,
            'ttl' => null,
        ]);
    }

    /**
     * Expire $duration seconds from NOW (the clock starts at this call).
     * Clears persistence and any pending {@see withTtl()} lifetime.
     *
     * @throws \InvalidArgumentException when $duration is not a finite number
     *         of seconds above 0 — the shared {@see TTL_RULE}: a
     *         zero/negative timer births the alert already expired and
     *         NAN/INF never expire, all silently.
     */
    public function withExpiry(float $duration): self
    {
        if (!\is_finite($duration) || $duration <= 0.0) {
            throw new \InvalidArgumentException(
                'withExpiry() $duration ' . self::TTL_RULE . $duration
                . ' — NAN/INF never expire and a zero/negative timer is born expired, both silently'
            );
        }

        return $this->mutate(['expiresAt' => \microtime(true) + $duration, 'persistent' => false, 'ttl' => null]);
    }

    /**
     * Give the alert a relative lifetime that starts when it is QUEUED:
     * `Alert::new(ToastType::Error, $msg)->withTtl(3.0)` shows for three
     * seconds from the moment {@see Toast::push()} takes it, however long the
     * alert waited before. Unlike {@see withExpiry()} (which starts the clock
     * now), nothing is armed yet, so the alert is not expired until pushed.
     * Clears any absolute expiry and the persistent sentinel, and overrides
     * the toast's withDuration() default.
     *
     * @throws \InvalidArgumentException when $seconds is not finite and > 0
     */
    public function withTtl(float $seconds): self
    {
        if (!\is_finite($seconds) || $seconds <= 0.0) {
            throw new \InvalidArgumentException('withTtl() $seconds ' . self::TTL_RULE . $seconds);
        }

        return $this->mutate(['ttl' => $seconds, 'expiresAt' => null, 'persistent' => false]);
    }

    /**
     * Attach a progress value (0.0–1.0). Finite out-of-range values are
     * clamped; non-finite values are refused (see the constructor law).
     *
     * @throws \InvalidArgumentException when $progress is NAN or INF
     */
    public function withProgress(float $progress): self
    {
        if (!\is_finite($progress)) {
            throw new \InvalidArgumentException(
                'withProgress() requires a finite 0.0-1.0 float (clamped); NAN/INF are refused'
            );
        }
        $clamped = \max(0.0, \min(1.0, $progress));
        return $this->mutate(['progress' => $clamped]);
    }

    /**
     * Attach action buttons.
     *
     * @param list<Action> $actions
     * @throws \InvalidArgumentException on a non-list or non-Action member
     *         (the constructor validates; this door cannot smuggle garbage)
     */
    public function withActions(array $actions): self
    {
        return $this->mutate(['actions' => $actions]);
    }

    /**
     * Set the box background-fill colour (null clears it → plain render).
     *
     * Additive styling consumed by the Toast renderer; when null the alert
     * renders byte-identically to the un-styled path.
     */
    public function withBackgroundColor(?Color $color): self
    {
        return $this->mutate(['backgroundColor' => $color]);
    }

    /**
     * Set the message-text (foreground) colour (null = terminal default).
     */
    public function withForegroundColor(?Color $color): self
    {
        return $this->mutate(['foregroundColor' => $color]);
    }

    /**
     * Set the box-glyph (border) colour (null = terminal default).
     */
    public function withBorderColor(?Color $color): self
    {
        return $this->mutate(['borderColor' => $color]);
    }

    /**
     * Set the dedicated title row (null clears it → the box renders
     * byte-identically to the untitled path). When set, the renderer paints a
     * bold title line inside the box header and the message rides plain body
     * lines below it, so title and message truncate independently — the
     * host-side string surgery (icon + title folded into the message blob,
     * as sugar-dashboard's adapter documented) is what this door retires.
     */
    public function withTitle(?string $title): self
    {
        return $this->mutate(['title' => $title]);
    }

    /**
     * Override the type glyph for THIS alert (null = inherit the type's icon
     * or the custom definition's prefix). The override rides the same SGR
     * colour run and the same accessible-word/width-degrade laws as the
     * inherited glyph. Interim width law: fit-content sizing budgets the
     * symbol set's DEFAULT icon cells, so a wide override can still be
     * dropped by the narrow-box degrade path until per-alert icon width
     * threads through resolveWidth (finding 035's follow-on).
     */
    public function withIcon(?string $icon): self
    {
        return $this->mutate(['icon' => $icon]);
    }
}
