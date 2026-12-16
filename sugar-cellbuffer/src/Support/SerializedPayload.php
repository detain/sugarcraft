<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Support;

/**
 * The one shared home for the deserialization refusal surface of the
 * value-object family (Position, Region, Hyperlink, Style, Cell, Buffer).
 *
 * Before this trait existed, four near-identical private `requireKey`
 * copies guarded the family's `__unserialize` hooks — and each copy only
 * covered its own class, so nested sub-payloads re-derived the shape law
 * inline a fifth and sixth time, and every wrong-typed value rode an
 * `(int)`/`(string)` cast (or crashed into a TypeError on the readonly
 * property) instead of refusing by name. The drift that produced: one
 * door named a missing key while its sibling emitted an undefined-index
 * warning, and `col:'banana'` silently became 0. This trait retires both
 * failure families:
 *
 *  - a missing key is a named refusal (requireKey — one message shape);
 *  - a wrong-typed value is a named refusal (requireInt/requireString/
 *    requireArray — `height:3.9` and `attrs:'bold'` refuse; the cast
 *    tolerance is gone family-wide);
 *  - nested sub-payloads are inflated through the child's OWN hook
 *    (inflate), so a cell's style is parsed by Style, a region's origin
 *    by Position, and each type's shape law has exactly one home.
 *
 * @see \SugarCraft\CellBuffer\Position::__unserialize()
 * @see \SugarCraft\CellBuffer\Region::__unserialize()
 * @see \SugarCraft\CellBuffer\Hyperlink::__unserialize()
 * @see \SugarCraft\CellBuffer\Style::__unserialize()
 * @see \SugarCraft\CellBuffer\Cell::__unserialize()
 * @see \SugarCraft\CellBuffer\Buffer::__unserialize()
 */
trait SerializedPayload
{
    /**
     * Require that one key is PRESENT; the value's type is whatever the
     * caller's next gate decides. A miss names the payload and the key —
     * never an undefined-key warning, a null-into-typed-readonly TypeError,
     * or a silent zero-cast.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \InvalidArgumentException naming the payload and the key
     */
    protected static function requireKey(array $data, string $key, string $payload): mixed
    {
        if (!\array_key_exists($key, $data)) {
            throw new \InvalidArgumentException("{$payload} payload missing key '{$key}'");
        }

        return $data[$key];
    }

    /**
     * Require one key as an int. Floats refuse too — `height:3.9` is a
     * truncation request, not a dimension, and the silent `(int)` cast
     * that used to honour it is exactly the tolerance this door retires.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \InvalidArgumentException on a missing key, or on a value
     *         that is not an int (null passes only under $allowNull, where
     *         it is the field's inherit/default spelling)
     */
    protected static function requireInt(array $data, string $key, string $payload, bool $allowNull = false): ?int
    {
        $value = self::requireKey($data, $key, $payload);

        if ($value === null && $allowNull) {
            return null;
        }
        if (!\is_int($value)) {
            self::refuseType($value, $key, $payload, $allowNull ? 'an int or null' : 'an int');
        }

        return $value;
    }

    /**
     * Require one key as a string (see {@see self::requireInt()} for the
     * no-cast law: `(string)` of an array or object is not a value this
     * door will mint).
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \InvalidArgumentException on a missing key or wrong type
     */
    protected static function requireString(array $data, string $key, string $payload, bool $allowNull = false): ?string
    {
        $value = self::requireKey($data, $key, $payload);

        if ($value === null && $allowNull) {
            return null;
        }
        if (!\is_string($value)) {
            self::refuseType($value, $key, $payload, $allowNull ? 'a string or null' : 'a string');
        }

        return $value;
    }

    /**
     * Require one key as an array — the gate a nested sub-payload must
     * pass before {@see self::inflate()} hands it to the child's hook.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>|null
     *
     * @throws \InvalidArgumentException on a missing key or wrong type
     */
    protected static function requireArray(array $data, string $key, string $payload, bool $allowNull = false): ?array
    {
        $value = self::requireKey($data, $key, $payload);

        if ($value === null && $allowNull) {
            return null;
        }
        if (!\is_array($value)) {
            self::refuseType($value, $key, $payload, $allowNull ? 'an array or null' : 'an array');
        }

        return $value;
    }

    /**
     * Same named refusal as requireArray for a bare value rather than a
     * keyed slot — the Buffer grid walk checks each entry on its own.
     *
     * @return array<array-key, mixed>
     *
     * @throws \InvalidArgumentException naming the value and its type
     */
    protected static function requireArrayValue(mixed $value, string $what): array
    {
        if (!\is_array($value)) {
            throw new \InvalidArgumentException("{$what} must be an array, got " . \get_debug_type($value));
        }

        return $value;
    }

    /**
     * A late-joined key (Style's palette slots, the underline channel) is
     * optional — the legacy payload shape must keep restoring — but
     * optional never means untyped: present values go through the same
     * named refusal as the required ones, null included.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws \InvalidArgumentException on a present-but-wrong-typed value
     */
    protected static function optionalInt(array $data, string $key, string $payload): ?int
    {
        if (!\array_key_exists($key, $data)) {
            return null;
        }

        return self::requireInt($data, $key, $payload, allowNull: true);
    }

    /**
     * Rebuild a nested value object through its OWN `__unserialize` hook
     * on a fresh instance (exactly what PHP's unserialize() does for a
     * top-level object). This is the delegation that keeps each type's
     * shape law in one home: a cell payload is parsed by Cell, not by a
     * copy of Cell's rules in Buffer's grid walk.
     *
     * @template T of object
     *
     * @param class-string<T>         $class
     * @param array<array-key, mixed> $payload
     *
     * @return T
     *
     * @throws \InvalidArgumentException whatever the child's hook names
     */
    protected static function inflate(string $class, array $payload): object
    {
        $nested = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $nested->__unserialize($payload);

        return $nested;
    }

    /**
     * The one wrong-type message shape: names the payload, the key, the
     * expectation and the actual type — never a TypeError leak.
     *
     * @throws \InvalidArgumentException
     */
    private static function refuseType(mixed $value, string $key, string $payload, string $expectation): never
    {
        throw new \InvalidArgumentException(
            "{$payload} key '{$key}' must be {$expectation}, got " . \get_debug_type($value)
        );
    }
}
