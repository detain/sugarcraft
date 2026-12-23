<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Brings an email address into the one spelling that is compared.
 *
 * Only A to Z are lowered. A Unicode-aware lowering maps other letters onto
 * them (the Kelvin sign becomes a plain k), which would make two different
 * addresses equal. For the same reason an address with characters outside ASCII
 * is not accepted at all.
 */
final class EmailAddress
{
    /** The address in lower case, or null when it is not one plain address. */
    public static function normalize(string $address): ?string
    {
        if (\strlen($address) > 254
            || \preg_match('/^[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@([^@]+)$/D', $address, $m) !== 1
            || !self::isDomain($m[1])) {
            return null;
        }

        return \strtolower($address);
    }

    /** The part after the @ of an address {@see normalize()} returned. */
    public static function domain(string $normalized): string
    {
        return \substr($normalized, (int) \strrpos($normalized, '@') + 1);
    }

    public static function isDomain(string $domain): bool
    {
        return \preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/D', $domain) === 1;
    }
}
