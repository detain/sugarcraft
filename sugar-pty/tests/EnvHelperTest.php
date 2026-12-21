<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Env;

/**
 * The README's scrub law, pinned in one place instead of re-implemented in
 * every example.
 *
 * The law has two polarities and both are load-bearing, so both are pinned:
 *
 *  - DENY BY DEFAULT — a secret-shaped key in the parent environment never
 *    reaches `Env::inherited()`'s output. This is why the helper exists: a
 *    caller who spreads the parent env to dodge the replace-semantics footgun
 *    used to spread the parent's tokens with it.
 *  - NO OPT-OUT — a caller cannot put a scrubbed key back through the
 *    `$overrides` argument. The scrub runs over the overrides as well as the
 *    snapshot, so reaching for `Env::inherited()` is a declaration that the
 *    child should not see secrets, and no argument weakens that. A child that
 *    genuinely needs a credential passes `env:` to `spawn()` directly; it does
 *    not get to launder it through the safe helper.
 *
 * The scrub itself is exercised against explicit arrays via the public
 * {@see Env::scrub()} seam, so the deny set is pinned WITHOUT mutating the
 * process environment — `putenv()` of a named variable is exactly the kind of
 * access `EnvRosterTest` would demand a README row for, and a credential
 * fixture has no business in that table. The `inherited()`/`without()` cases
 * then assert the same law holds over the REAL parent env, which is what a
 * spawned child actually receives.
 *
 * @internal
 */
final class EnvHelperTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function secretShapedNames(): array
    {
        return [
            'passphrase spells its secret as a phrase' => ['SSH_PASSPHRASE'],
            'generic secret' => ['APP_SECRET'],
            'oauth token' => ['GITHUB_TOKEN'],
            'api key' => ['STRIPE_API_KEY'],
            'explicit password' => ['DB_PASSWORD'],
            'url under an api-suffixed host' => ['ZAF_ZBXAPI_URL'],
            'credentials blob' => ['AWS_CREDENTIALS'],
            'auth material' => ['SSH_USER_AUTH'],
            'private key' => ['SSH_PRIVATE_KEY'],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function benignNames(): array
    {
        return [
            'search path' => ['PATH'],
            'home' => ['HOME'],
            'locale' => ['LANG'],
            'terminal type' => ['TERM'],
            'shell' => ['SHELL'],
            'user' => ['USER'],
            'display' => ['DISPLAY'],
            'pager' => ['PAGER'],
            'temp dir' => ['TMPDIR'],
            'colour term' => ['COLORTERM'],
        ];
    }

    /**
     * Polarity one: the scrub strips every secret-shaped key from an array.
     *
     * @dataProvider secretShapedNames
     */
    public function testScrubStripsSecretShapedKeys(string $name): void
    {
        $scrubbed = Env::scrub([$name => 'a-value', 'PATH' => '/usr/bin']);

        $this->assertArrayNotHasKey($name, $scrubbed, "Env::scrub() leaked the secret-shaped key {$name}");
        $this->assertArrayHasKey('PATH', $scrubbed, 'the scrub must not take the benign neighbour with it');
    }

    /**
     * The deny set is a NAME deny list: a benign key survives untouched.
     *
     * @dataProvider benignNames
     */
    public function testScrubKeepsBenignKeys(string $name): void
    {
        $scrubbed = Env::scrub([$name => 'a-value']);

        $this->assertSame([$name => 'a-value'], $scrubbed, "Env::scrub() stripped the benign key {$name}");
    }

    /**
     * Polarity one over the real parent env: nothing secret-shaped is inherited.
     */
    public function testInheritedCarriesNoSecretShapedKey(): void
    {
        foreach (array_keys(Env::inherited()) as $key) {
            $this->assertSame(
                0,
                \preg_match(Env::SECRET_KEY_REGEX, (string) $key),
                "Env::inherited() handed the child the secret-shaped key {$key}",
            );
        }
    }

    /**
     * The helper is a REPLACE-mode environment, so it must still carry the
     * parent's PATH — the child needs it to find the shell at all.
     */
    public function testInheritedIsAFullNonEmptyEnvironment(): void
    {
        $env = Env::inherited();

        $this->assertNotSame([], $env);
        $this->assertArrayHasKey('PATH', $env, 'a scrubbed env that drops PATH leaves the child unable to exec anything');
    }

    /**
     * Polarity two: an override cannot opt back into the scrubbed set.
     *
     * @dataProvider secretShapedNames
     */
    public function testOverridesCannotReAddAScrubbedKey(string $name): void
    {
        $env = Env::inherited([$name => 'attempted-laundering']);

        $this->assertArrayNotHasKey(
            $name,
            $env,
            "Env::inherited() let an override re-add the scrubbed key {$name}; the opt-out must be impossible",
        );
    }

    /**
     * A benign override wins over the parent's value — that is the point of
     * the `$overrides` argument (set TERM without hand-spreading the env).
     */
    public function testBenignOverrideTakesPrecedence(): void
    {
        $env = Env::inherited(['TERM' => 'xterm-256color-sugarpty-pin']);

        $this->assertSame('xterm-256color-sugarpty-pin', $env['TERM'] ?? null);
    }

    /**
     * `null` overrides and an empty override list build the same environment.
     */
    public function testNullAndEmptyOverridesAgree(): void
    {
        $this->assertSame(Env::inherited(), Env::inherited([]));
    }

    /**
     * `without()` removes the named keys on top of the scrub, and the scrub
     * still holds: no secret-shaped key survives, named or not.
     */
    public function testWithoutRemovesNamedKeysAndKeepsTheScrub(): void
    {
        $env = Env::without('PATH', 'HOME');

        $this->assertArrayNotHasKey('PATH', $env);
        $this->assertArrayNotHasKey('HOME', $env);

        foreach (array_keys($env) as $key) {
            $this->assertSame(
                0,
                \preg_match(Env::SECRET_KEY_REGEX, (string) $key),
                "Env::without() leaked the secret-shaped key {$key}",
            );
        }
    }

    /**
     * With no names, `without()` is exactly the scrubbed parent env — the two
     * entry points share one implementation.
     */
    public function testWithoutWithNoNamesEqualsInherited(): void
    {
        $this->assertSame(Env::inherited(), Env::without());
    }

    /**
     * The default deny set is the documented one, so a reader of the README
     * and a reader of the code see the same alternation.
     */
    public function testDefaultDenyRegexIsTheDocumentedArms(): void
    {
        $this->assertSame('/(PASS|SECRET|TOKEN|KEY|PASSWORD|API|CRED|AUTH|PRIV)/i', Env::SECRET_KEY_REGEX);
    }
}
