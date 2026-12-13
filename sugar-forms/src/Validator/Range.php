<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use InvalidArgumentException;

use function is_numeric;
use function mb_strlen;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts numbers inside a closed interval, or digit strings of an exact length.
 *
 * One of {@see $min}/{@see $max} alone bounds the interval from that side;
 * giving neither requires {@see $length} — a digit-string mode is the only
 * bound-free shape. Length mode: an input must be a digit string of exactly
 * {@see $length} characters. Length mode is the upstream spellings precedent:
 * a field such as an ID number or a card number is a digit string, not a
 * number, and interval bounds would corrupt it — the empty-string pass keeps
 * it composable with an explicit Required exactly like MaxLength.
 *
 * Numeric mode accepts anything is_numeric() answers: digit strings (which
 * is_numeric guarantees ASCII-only), whitespace-padded forms (PHP 8.0+
 * accepts either side), and the classic exponential spellings; the decimal
 * separator is assumed to be '.'. A whitespace-only input passes through to
 * the Required leg like the empty input does.
 *
 * Non-finite bounds (+INF / -INF) relax the interval on that side — they fail
 * the finite test in the door guard but are admitted explicitly, mirroring the
 * numeric-semantics convention the rest of the fleet uses for unbounded legs.
 */
final class Range implements Validator
{
    /**
     * @param int|float|null $min Lower bound, inclusive; null leaves the interval unbounded below (numeric mode only)
     * @param int|float|null $max Upper bound, inclusive; null leaves the interval unbounded above (numeric mode only)
     * @param int|null $length Exact digit-string length; length mode — mixing it with bounds is refused at the door
     *
     * @throws InvalidArgumentException if no bound is given while length is null, the bounds are reversed, a bound is NaN, or length mode is mixed with bounds or carries a length below 1
     */
    public function __construct(
        public readonly int|float|null $min = null,
        public readonly int|float|null $max = null,
        public readonly ?int $length = null,
    ) {
        if ($min !== null && !self::isFiniteOrInfinite($min)) {
            throw new InvalidArgumentException('Range minimum must be a finite or infinite number.');
        }
        if ($max !== null && !self::isFiniteOrInfinite($max)) {
            throw new InvalidArgumentException('Range maximum must be a finite or infinite number.');
        }
        if ($min === null && $max === null && $length === null) {
            throw new InvalidArgumentException('Range needs a bound, or a length for digit-string mode.');
        }
        if ($length !== null && $length < 1) {
            throw new InvalidArgumentException('Range length must be at least 1.');
        }
        if ($length !== null && ($min !== null || $max !== null)) {
            throw new InvalidArgumentException('Range length mode cannot carry numeric bounds.');
        }
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException('Range minimum must not exceed its maximum.');
        }
    }

    public function validate(string $input): true|string
    {
        // Empty input is the Required leg's job, same convention as MaxLength.
        if (trim($input) === '') {
            return true;
        }

        if ($this->isLengthMode()) {
            // preg gives the digit check; mb_strlen the width. Non-ASCII digits
            // fail the pattern and route to the message leg as everything else.
            if (\preg_match('/^[0-9]+$/', $input) !== 1) {
                return Lang::t('validator.range_digits');
            }
            if ($this->length !== null && mb_strlen($input, 'UTF-8') !== $this->length) {
                return Lang::t('validator.range_length', ['length' => (string) $this->length]);
            }

            return true;
        }

        // PHP 8.0+ accepts whitespace on EITHER side inside is_numeric
        // (measured on 8.3.37); the decimal separator is assumed to be '.'.
        if (!is_numeric($input)) {
            return Lang::t('validator.range_number');
        }
        // Leading '+' is an is_numeric spelling but (float) '+5' === 5.0,
        // and hex spellings (0x…) are NOT numeric in PHP — both ride the
        // is_numeric gate as-is.
        $value = (float) $input;
        if ($this->min !== null && $value < (float) $this->min) {
            return Lang::t('validator.range_min', ['min' => self::boundLabel($this->min)]);
        }
        if ($this->max !== null && $value > (float) $this->max) {
            return Lang::t('validator.range_max', ['max' => self::boundLabel($this->max)]);
        }

        return true;
    }

    /** Length mode is the no-bound shape; a bad input there means digits, not size. */
    public function isLengthMode(): bool
    {
        return $this->min === null && $this->max === null;
    }

    /**
     * The door guard admits finite bounds; infinite bounds extend the interval
     * to that side. NaN is refused in both.
     */
    private static function isFiniteOrInfinite(int|float $value): bool
    {
        return \is_float($value) ? !\is_nan($value) : true;
    }

    /**
     * Formats a bound for a message: finite bounds print their integer/floating
     * value; infinite ones read as the unbounded direction to match the
     * validator's documented semantics.
     */
    private static function boundLabel(int|float $bound): string
    {
        if (\is_infinite($bound)) {
            return $bound > 0 ? '∞' : '-∞';
        }

        return (string) (is_float($bound) && $bound === floor($bound) ? (int) $bound : $bound);
    }
}
