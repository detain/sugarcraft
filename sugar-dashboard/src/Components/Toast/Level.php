<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

use SugarCraft\Toast\ToastType;

/**
 * Log levels for toast notifications.
 *
 * The library-wide severity value object (finding sugar-dashboard-041): the
 * four parallel severity vocabularies this library shipped with — this enum,
 * Feedback\InlineAlert's string consts, the sugar-toast ToastType the engine
 * eats, and Modal\Alert's color-only presets — now all flow through here.
 * Every severity door in the presentation layer accepts a Level (or any
 * spelling it can coerce: the consts' strings, a ToastType), and the shared
 * palette and icon tables live on the enum, not on each component.
 */
enum Level: string
{
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';
    case Success = 'success';

    /**
     * Built-in severity palette: [background, foreground, border] hex per
     * {@see Level}.
     *
     * The one home of the four triples the toast presets, the feedback
     * alert accents and the modal alert factories all paint from — they
     * used to be spelled independently in each component, which is the
     * drift finding 041 predicted for the severity vocabularies generally.
     *
     * Keyed by the enum string value (PHP array offsets take int and
     * string, never an enum case), so a severity added to the enum without
     * a row here surfaces as a missing-key warning rather than a silent
     * default.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const PALETTE = [
        'info'    => ['#1E3A5F', '#E5E7EB', '#3B82F6'],
        'warning' => ['#451A03', '#FEF3C7', '#F59E0B'],
        'error'   => ['#450A0A', '#FEE2E2', '#EF4444'],
        'success' => ['#052E16', '#DCFCE7', '#22C55E'],
    ];

    /**
     * Parse a severity spelling into a Level.
     *
     * The string leg of the shared vocabulary: Feedback\InlineAlert's
     * ::Info/::Success/::Warning/::Error consts carry exactly these
     * values, so a caller holding one of those strings lands on the same
     * case as a caller holding the enum. An unknown spelling throws rather
     * than defaulting to Info — a silent fallback would hide the caller's
     * typo behind a plausible-looking alert.
     */
    public static function fromString(string $value): self
    {
        return self::tryFrom($value) ?? throw new \InvalidArgumentException(
            'Unknown severity level "' . $value . '"; expected one of: '
            . implode(', ', array_map(static fn (self $level): string => $level->value, self::cases()))
        );
    }

    /**
     * Coerce anything a severity door can be handed into a Level.
     *
     * This is the single normalizer every widened door calls, so the
     * accept-Level / accept-string / accept-ToastType table lives once.
     */
    public static function coerce(string|self|ToastType $value): self
    {
        return match (true) {
            $value instanceof self => $value,
            $value instanceof ToastType => self::fromToastType($value),
            default => self::fromString($value),
        };
    }

    /**
     * The sugar-toast engine type for this severity.
     *
     * The two enums are string-backed with identical case values
     * (info/warning/error/success), so the mapping is a value lookup and
     * total in both directions — see {@see self::fromToastType()}.
     */
    public function toToastType(): ToastType
    {
        return ToastType::from($this->value);
    }

    /**
     * The severity behind a sugar-toast engine type.
     */
    public static function fromToastType(ToastType $type): self
    {
        return self::from($type->value);
    }

    /**
     * The built-in [background, foreground, border] hex triple for this
     * severity, as spelled by {@see self::PALETTE}.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function palette(): array
    {
        return self::PALETTE[$this->value];
    }

    /**
     * Get the default icon for this level.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Info => 'ℹ',
            self::Warning => '⚠',
            self::Error => '✖',
            self::Success => '✓',
        };
    }

    /**
     * Check if this level represents an error condition.
     */
    public function isError(): bool
    {
        return $this === self::Error;
    }

    /**
     * Check if this level should be highlighted.
     */
    public function isHighlighted(): bool
    {
        return in_array($this, [self::Error, self::Warning], true);
    }
}
