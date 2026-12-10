<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use RuntimeException;
use SugarCraft\Plugins\Support\EndpointResolver;

/**
 * Resolves the Teams OAuth token root and the Bot Framework JWKS URL
 * (docs/SPEC.md §8.1).
 *
 * The override settings exist so a self-hosted mirror or a local test
 * proxy can front the Microsoft endpoints. That same knob is a
 * secret-leak shape: the app password rides the token exchange and the
 * signing roster rides the JWKS fetch, so a plain-HTTP override must
 * never silently point at a remote host. https/wss always pass; http/ws
 * pass ONLY for a loopback host AND only when the operator explicitly
 * opted in via channels.msteams.transport.insecureLoopbackProxy (the
 * proxy-on-localhost case, where the operator controls the last hop).
 *
 * Outbound conversation posts are NOT resolved here: their base is the
 * activity's serviceUrl (docs/SPEC.md §8.6), which Rest validates as
 * https on its own.
 *
 * Fail loud at start, not quiet at first send: a refused override throws
 * with the exact setting name that would authorize it.
 *
 * The resolution law itself is shared machinery and lives in the bridge
 * lib (sugar-plugins EndpointResolver, P4-10C): Discord carried a
 * near-identical copy and the only per-platform content is the rejection
 * wording below — the lib asks for it through a callback instead of
 * owning it, so this bundle keeps quoting its own raw English here (no
 * lang keys on these messages, same as before the move).
 */
final class Endpoint
{
    public const DEFAULT_AUTH = 'https://login.microsoftonline.com';
    public const DEFAULT_JWKS = 'https://login.botframework.com/v1/.well-known/keys';

    /**
     * The OAuth token root (docs/SPEC.md §8.1): override wins, empty means default.
     *
     * @throws RuntimeException when the override is not an allowed endpoint
     */
    public static function authBase(string $override, bool $insecureLoopbackProxy = false): string
    {
        return EndpointResolver::resolve(
            $override,
            $insecureLoopbackProxy,
            self::DEFAULT_AUTH,
            self::failure(...),
        );
    }

    /**
     * The signing-key roster URL (docs/SPEC.md §8.1): same transport law
     * as authBase(), plus ONE extra door: an absolute `file:///` path is
     * accepted verbatim and never resolved or dialed. An air-gapped
     * mirror publishes the Bot Framework JWKS to a local file; the
     * operator points this USER-tier setting at it and the validator
     * reads the local roster. The door is for the roster ONLY — the auth
     * base exchanges the app password and accepts no such scheme, and
     * "never dial it" is exactly what a settings-reachable SSRF needs to
     * stay unexploitable: whoever writes that file signs what the
     * webhook accepts.
     *
     * @throws RuntimeException when the override is neither file:/// nor an allowed endpoint
     */
    public static function jwksUrl(string $override, bool $insecureLoopbackProxy = false): string
    {
        $trimmed = trim($override);
        if (str_starts_with($trimmed, 'file:///')) {
            return $trimmed;
        }

        return EndpointResolver::resolve(
            $override,
            $insecureLoopbackProxy,
            self::DEFAULT_JWKS,
            self::failure(...),
        );
    }

    /**
     * True for localhost, ::1 and any 127.x.y.z address (IPv6 brackets stripped).
     */
    public static function isLoopback(string $host): bool
    {
        return EndpointResolver::isLoopback($host);
    }

    /**
     * Teams' rejection copy, keyed by the resolver's failure reason. Raw
     * English verbatim from before the engine moved lib-side — this
     * bundle never routed these four messages through lang keys.
     */
    private static function failure(string $reason, string $override, string $scheme): string
    {
        return match ($reason) {
            'not_absolute' => 'msteams-bundle: endpoint override "' . $override . '" is not an absolute https URL.',
            'loopback_opt_in' => 'msteams-bundle: plain-' . $scheme . ' loopback override "' . $override
                . '" needs channels.msteams.transport.insecureLoopbackProxy = true (a local proxy you control).',
            default => 'msteams-bundle: endpoint override "' . $override . '" must be https'
                . ($scheme === 'http' || $scheme === 'ws'
                    ? '; plain ' . $scheme . ' is only ever accepted for a loopback proxy'
                    : '')
                . '.',
        };
    }
}
