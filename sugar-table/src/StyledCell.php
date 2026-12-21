<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Util\Ansi;

/**
 * A cell with explicit ANSI style, overriding column/row styles.
 */
final class StyledCell
{
    public readonly mixed $value;
    public readonly string $style;

    private function __construct(mixed $value, string $ansiStyle = '')
    {
        self::assertStyleBytes($ansiStyle);
        $this->value = $value;
        $this->style = $ansiStyle;
    }

    /**
     * The style-injection door (audit ST-27, finding 064): __toString()
     * splices the style verbatim into an SGR sequence, so a host routing
     * user/model/network text into the style argument would otherwise get
     * raw terminal injection through it. The accepted vocabulary is bare
     * SGR parameter bytes — digits, ";" and ":" (the T.416 sub-parameter
     * spelling); a raw ESC or any other byte throws naming the offending
     * byte. Same character-class refusal the ST-05 grammar door applies to
     * callback-returned strings, at the construction side; both doors live
     * behind the private ctor, so ::new() and withStyle() cannot be
     * bypassed.
     */
    private static function assertStyleBytes(string $style): void
    {
        if ($style === '' || \preg_match('/^[0-9;:]+\z/', $style)) {
            return;
        }

        \preg_match('/[^0-9;:]/', $style, $m, \PREG_OFFSET_CAPTURE);
        $byte = \ord($m[0][0]);

        throw new \InvalidArgumentException(\sprintf(
            'StyledCell style may contain only SGR parameter bytes [0-9;:], got %s at offset %d of "%s"',
            $byte === 0x1B ? 'ESC (0x1B)' : \sprintf('byte 0x%02X', $byte),
            $m[0][1],
            \addcslashes($style, "\x00..\x1f\x7f")
        ));
    }

    /** Sole construction door: value objects are built via ::new(). */
    public static function new(mixed $value, string $ansiStyle = ''): self
    {
        return new self(value: $value, ansiStyle: $ansiStyle);
    }

    public function withStyle(string $ansiStyle): self
    {
        return new self(value: $this->value, ansiStyle: $ansiStyle);
    }

    public function __toString(): string
    {
        $str = \is_object($this->value) && method_exists($this->value, '__toString')
            ? (string) $this->value
            : (\is_scalar($this->value) ? (string) $this->value : '');

        if ($this->style !== '') {
            return Ansi::CSI . $this->style . 'm' . $str . Ansi::reset();
        }
        return $str;
    }
}
