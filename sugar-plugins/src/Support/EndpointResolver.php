<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * Shared endpoint-resolution law for channel bundles.
 *
 * Both channel bundles resolve transport endpoints the same way: an operator
 * override is accepted only when it is an absolute https/wss URL, or a plain
 * http/ws URL pointing at a loopback proxy the operator explicitly opted into
 * (the settings key is always spelled out in the refusal). Empty overrides
 * fall back to the platform default verbatim. Only the copy differs per
 * bundle — hosts translate transport failures for their own locale, so the
 * message text is injected rather than baked in: the caller supplies a
 * $failure provider that receives (reason, override, scheme) and returns the
 * localized string, and this resolver throws RuntimeException with it.
 *
 * Reasons are exactly 'not_absolute' (no parseable scheme+host),
 * 'loopback_opt_in' (plain loopback URL without the opt-in), and
 * 'must_be_secure' (anything else rejected; the scheme tells the provider
 * whether a platform distinguishes plain-URL wording from generic wording).
 */
final class EndpointResolver
{
    /**
     * @param \Closure(string,string,string):string $failure reason, override, scheme -> message
     */
    public static function resolve(string $override, bool $insecureLoopbackProxy, string $default, \Closure $failure): string
    {
        $override = \trim($override);
        if ($override === '') {
            return $default;
        }

        $parts = \parse_url($override);
        $scheme = isset($parts['scheme']) ? \strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? (string) $parts['host'] : '';
        if ($scheme === '' || $host === '') {
            throw new \RuntimeException($failure('not_absolute', $override, ''));
        }

        if ($scheme === 'https' || $scheme === 'wss') {
            return $override;
        }

        if ($scheme === 'http' || $scheme === 'ws') {
            if (self::isLoopback($host)) {
                if ($insecureLoopbackProxy) {
                    return $override;
                }

                throw new \RuntimeException($failure('loopback_opt_in', $override, $scheme));
            }

            throw new \RuntimeException($failure('must_be_secure', $override, $scheme));
        }

        throw new \RuntimeException($failure('must_be_secure', $override, $scheme));
    }

    /** Loopback hosts only — the entire surface the insecure opt-in may open. */
    public static function isLoopback(string $host): bool
    {
        $host = \strtolower(\trim($host, " \t\n\r\0\x0B[]"));

        return $host === 'localhost'
            || $host === '::1'
            || \preg_match('/^127\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$/', $host) === 1;
    }
}
