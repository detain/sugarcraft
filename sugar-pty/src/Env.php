<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

/**
 * Scrub-law environment builder for PTY children.
 *
 * `env: null` hands a child the parent's ENTIRE environment — API keys,
 * tokens and paths included — and the replace-semantics footgun (a non-null
 * `$env` overwrites the whole parent block) pushes callers to spread
 * `getenv()` back in, which re-leaks exactly what they meant to drop. The
 * README's security prose stated the law ("build an explicit allowlist when a
 * child should not see the parent's secrets") but shipped no way to obey it,
 * so every example and consumer re-implemented the same spread by hand.
 *
 * This is that law in one place. {@see inherited()} snapshots the parent
 * environment, strips every secret-shaped key, then layers the caller's
 * overrides — and the scrub applies to the overrides too, so a caller cannot
 * opt back in to a key the deny-default dropped. Over-strip rather than leak:
 * the default {@see SECRET_KEY_REGEX} matches anywhere in a key,
 * case-insensitively, the way candy-vcr's recorder already does. A child that
 * genuinely needs a credential passes it through `env:` directly and owns the
 * consequence; reaching for this helper is the declaration that it should not.
 *
 * Original to sugar-pty — there is no charmbracelet upstream that scrubs a
 * spawn environment.
 */
final class Env
{
    /**
     * Secret-shaped key names a child must never inherit by accident.
     *
     * `PASS` is its own arm so `SSH_PASSPHRASE` cannot dodge the alternation
     * while spelling its secret as a phrase. Deliberately broad: `KEY` strips
     * `*_API_KEY`, `API` strips `ZAF_*_API_URL`, `AUTH` strips `SSH_USER_AUTH`.
     * A benign-looking value under a clean key is a different hazard (a
     * credential embedded in a URL) and is out of scope for a NAME deny list.
     */
    public const SECRET_KEY_REGEX = '/(PASS|SECRET|TOKEN|KEY|PASSWORD|API|CRED|AUTH|PRIV)/i';

    private function __construct()
    {
    }

    /**
     * The parent environment, scrubbed of secret-shaped keys, with overrides.
     *
     * Use this wherever a spawn would otherwise write
     * `[...getenv(), 'TERM' => …]`: it keeps PATH/HOME/LANG the child needs
     * while dropping the secrets it does not. `$overrides` win for any key
     * that survives the scrub, but a secret-shaped key in `$overrides` is
     * stripped just like one inherited from the parent — the opt-out is
     * impossible by construction, which is the whole point of the helper.
     *
     * @param array<string, string>|null $overrides keys to set on the child
     *
     * @return array<string, string> a non-null environment ready to pass to `spawn()`
     */
    public static function inherited(?array $overrides = null): array
    {
        $env = self::scrub((array) \getenv());

        if ($overrides !== null) {
            $env = self::scrub($overrides) + $env;
        }

        return $env;
    }

    /**
     * The parent environment, scrubbed of secret-shaped keys AND the named
     * variables.
     *
     * For the case where the deny-default is right but a specific surviving
     * name still has no business in this child (`without('DISPLAY')`, say).
     * The named removals are additive to the scrub, never a way back in: a
     * secret-shaped key is gone whether or not it is also named here.
     *
     * @return array<string, string> a non-null environment ready to pass to `spawn()`
     */
    public static function without(string ...$names): array
    {
        $env = self::scrub((array) \getenv());

        foreach ($names as $name) {
            unset($env[$name]);
        }

        return $env;
    }

    /**
     * Drop every secret-shaped key from an environment array.
     *
     * The scrub law itself, exposed so it can be pinned against an arbitrary
     * array without mutating the process environment — {@see inherited()} and
     * {@see without()} are this same call over a `getenv()` snapshot.
     *
     * @param array<array-key, mixed> $env
     *
     * @return array<array-key, mixed> $env with every {@see SECRET_KEY_REGEX} key removed
     */
    public static function scrub(array $env): array
    {
        foreach ($env as $key => $value) {
            if (\preg_match(self::SECRET_KEY_REGEX, (string) $key) === 1) {
                unset($env[$key]);
            }
        }

        return $env;
    }
}
