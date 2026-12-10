<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

use RuntimeException;

/**
 * The shared override-or-default URL law for channel bundles (docs/SPEC.md §7.1, §8.1).
 *
 * Both channel bundles front their platform with an operator-settable
 * override so a local test proxy can stand in. That same knob is a
 * secret-leak shape: credentials ride the resolved URL, so a plain-HTTP
 * override must never silently point at a remote host. The law is
 * identical everywhere — https/wss always pass; http/ws pass ONLY for a
 * loopback host AND only when the operator explicitly opted in via the
 * transport's insecureLoopbackProxy setting (the proxy-on-localhost case,
 * where the operator controls the last hop); anything else refuses loudly
 * at start, naming the exact setting that would authorize it.
 *
 * The rejection WORDING is deliberately not here. Each bundle owns its own
 * copy — one translates through its lang channel, the other quotes the
 * raw protocol name — so the caller injects a failure provider and this
 * engine only decides the reason. Copy is a product surface; the decision
 * table is machinery.
 */
final class EndpointResolver
{
    /**
     * Resolve an override against a default under the loopback law.
     *
     * @param callable(string,string,string):string $failure builds the
     *        rejection message from (reason, override, scheme); reasons are
     *        'not_absolute', 'loopback_opt_in' and 'must_be_secure'; the
     *        scheme is reported as '' for 'not_absolute' because a value
     *        with no scheme (or no host) never reaches a scheme verdict.
     *
     * @throws RuntimeException when the override is not an allowed endpoint
     */
    public static function resolve(string $override, bool $insecureLoopbackProxy, string $default, callable $failure): string
    {
        $override = trim($override);
        if ($override === '') {
            return $default;
        }

        $parts = parse_url($override);
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if ($scheme === '' || $host === '') {
            throw new RuntimeException($failure('not_absolute', $override, ''));
        }

        $scheme = strtolower($scheme);
        if ($scheme === 'https' || $scheme === 'wss') {
            return $override;
        }

        if (($scheme === 'http' || $scheme === 'ws') && self::isLoopback($host) && $insecureLoopbackProxy) {
            return $override;
        }

        if (($scheme === 'http' || $scheme === 'ws') && self::isLoopback($host)) {
            throw new RuntimeException($failure('loopback_opt_in', $override, $scheme));
        }

        throw new RuntimeException($failure('must_be_secure', $override, $scheme));
    }

    /**
     * True for localhost, ::1 and any 127.x.y.z address (IPv6 brackets stripped).
     */
    public static function isLoopback(string $host): bool
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($host === 'localhost' || $host === '::1') {
            return true;
        }

        return preg_match('/^127\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$/', $host) === 1;
    }
}
