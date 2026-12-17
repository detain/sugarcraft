<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Support;

/**
 * Hash-pinned roster of the golden GIFs under `tests/golden/`.
 *
 * The goldens are committed bytes (CI-rendered artifacts that no test run
 * may rewrite), so their content hashes are host-invariant: pinning them
 * here turns "a golden changed" into a loud per-file failure instead of a
 * silent pixel-tolerance drift. This is the audit's golden-gif manifest
 * (candy-vcr-005): one entry per golden, one fresh expectation per case
 * (the consumer iterates it as a PHPUnit data provider, which mints a new
 * TestCase instance per case — the old shared-assertion-object-in-a-loop
 * shape cannot recur), and an OPT-IN regeneration guard so a re-bless is a
 * deliberate, env-gated act.
 *
 * Regeneration follows the house create-only idiom of
 * `SugarCraft\Testing\Snapshot\Assertions::assertGoldenAnsi()`
 * (sugar-testing): setting `CANDY_VCR_UPDATE_GOLDEN_GIF_HASHES=1` arms
 * CREATION of missing pins only. An EXISTING pin that disagrees with the
 * live bytes still fails and is never rewritten behind the developer's
 * back — to re-baseline deliberately, delete the entry and rerun with the
 * env var set. A CI run that starts from a tree with an emptied manifest
 * therefore cannot silently re-pin every golden.
 *
 * Used by exactly one test file (tests/Encode/CassetteToGifTest.php); the
 * cross-file-test-types law is satisfied because the seat named a
 * dedicated file and it is one — if a second test file ever consumes it,
 * nothing further changes.
 */
final class GoldenGifManifest
{
    /** Env var that arms opt-in creation of missing pins. Default OFF. */
    public const REGEN_ENV = 'CANDY_VCR_UPDATE_GOLDEN_GIF_HASHES';

    private const HASH_ALGO = 'sha256';

    /**
     * Golden filename => sha256 of the committed bytes, captured from this
     * tree at manifest-build time (the "derived at build time" roster). Do
     * not hand-edit values: re-pin by deleting the entry and rerunning the
     * golden test with `CANDY_VCR_UPDATE_GOLDEN_GIF_HASHES=1` on the
     * blessed host.
     *
     * @var array<string, string>
     */
    // BEGIN GENERATED PINS — rewrite target of self::repin()
    private const PINS = [
        '01-tokyo-night.ffmpeg.gif' => '890a48479f736920d78c17b115b0233b94d9685a8938dcf96f34165482515a42',
        '01-tokyo-night.php.gif' => '08afb62d90aa24575805f6d63c31f94443f6714ad53cf8d3ab9a4c88e50ae148',
        '02-dracula.ffmpeg.gif' => '18d9e8d28dce6943eabfa43144c92bba1a3f41fc063d057957c417f7543bb3a2',
        '02-dracula.php.gif' => '2824bbe67b2b12c7b55039f1845a39934ce3554b3c3f0fd673f1157c9e8f5fa7',
        '03-plain-typing.ffmpeg.gif' => '3c34a93250608c67134125d40ac5d9418eb8598d764a60ca6e39c66847d357e8',
        '03-plain-typing.php.gif' => '35778bb122d785d474b84164cbcf79958c17b104ac53b26f46ebddc733e00671',
        '04-sleep-heavy.ffmpeg.gif' => 'fa3f85f3678aae0d5c4cfa9c62a2d872afd2196ecc1e6c7d289daf84caa1285e',
        '04-sleep-heavy.php.gif' => 'ff04c0a6dc0e5e407600349008942d29794ed593f5f439370b9f35b2234a7c83',
        '05-ctrl-sequence.ffmpeg.gif' => 'a7f9e9504fa35e65f080913cdfa7e6b4392a3a146627e884df96acb65ae42e41',
        '05-ctrl-sequence.php.gif' => '5771c32cc943ef7600e76513deb2fd6c6c610504e7fce3d392771b7886c6fa97',
        '06-arrow-keys.ffmpeg.gif' => '1fbf18bb6b02d95adc484f593e9fd887ccb7d90ff6ac2a81b31647ccd7ddd355',
        '06-arrow-keys.php.gif' => '1de68fbacf16b1f7a307a4ef5b7af7b7b8a14c157d25578651d6fe7e16bf40fe',
        '07-cjk-wide.ffmpeg.gif' => '75d7bf94ac2664c3ae2d9e7264b97555fa3318b2f3a780b05ecd936e7ec9dd1a',
        '07-cjk-wide.php.gif' => '3a697dd9f265897d2ce5c64e02af2fb03ca9f3fd63d5a19eb4d3fcc9cc8e65c0',
        '08-custom-dims.ffmpeg.gif' => 'ada5edf98f3365989b5367204653e902b0cda94d9d904559897a8e266511064a',
        '08-custom-dims.php.gif' => 'e828799f0729687b71209c4455a70c737ffe10b8005b698d402ab3f715f10344',
        '09-animation.ffmpeg.gif' => 'c9831c0c26acd230b64d5a44a2f1f6113fdb3d58fb75da21147966693e19cbe2',
        '09-animation.php.gif' => 'bc340247ce0bfb9655f862da419b374a925b6c8a7fae30a82b47f75df5b95e49',
        '10-idle-rich.ffmpeg.gif' => '5ac5101eebac3cd0174bcae84f5959af571538d54e308f9fd53cb38d1d9b62a0',
        '10-idle-rich.php.gif' => 'bdfe52b81ba5fd90ec755324f6d5f55bf88916c3b0111ddf2f7d8e0f3ed4f006',
    ];
    // END GENERATED PINS

    /** Absolute path of the golden directory the manifest pins. */
    public static function goldenDir(): string
    {
        return dirname(__DIR__) . '/golden';
    }

    /**
     * The committed roster: golden filename => pinned sha256.
     *
     * @return array<string, string>
     */
    public static function pins(): array
    {
        return self::PINS;
    }

    /**
     * Golden GIF filenames currently on disk, sorted.
     *
     * @return list<string>
     */
    public static function liveGoldens(): array
    {
        $files = glob(self::goldenDir() . '/*.gif') ?: [];
        $names = array_map(static fn (string $path): string => basename($path), $files);
        sort($names);

        return $names;
    }

    /**
     * sha256 of a golden's live bytes, or null when it cannot be read or
     * hashed. A read failure must never masquerade as a match: hash_file()
     * returns false on failure, and `false === false` would pass a naive
     * comparison with nothing compared — so the failure collapses to null
     * here and the caller asserts it away before comparing.
     */
    public static function liveHash(string $name): ?string
    {
        $path = self::goldenDir() . '/' . $name;
        if (!is_file($path)) {
            return null;
        }

        $hash = hash_file(self::HASH_ALGO, $path);

        return is_string($hash) ? $hash : null;
    }

    /**
     * Whether this process was started with the opt-in regeneration guard
     * armed. Anything other than the literal "1" (including unset) is OFF.
     */
    public static function regenerationRequested(): bool
    {
        return getenv(self::REGEN_ENV) === '1';
    }

    /**
     * CREATE-ONLY re-pin: add a missing entry for $name from its live bytes
     * and rewrite the generated block of this file. An existing entry is
     * never touched (delete it first to re-baseline), mirroring sugar-testing's
     * one-way golden creation.
     *
     * @return string|null the new pin, or null when the entry already exists
     *                     or the file could not be rewritten
     */
    public static function repin(string $name): ?string
    {
        if (isset(self::PINS[$name])) {
            return null;
        }
        $hash = self::liveHash($name);
        if ($hash === null) {
            return null;
        }

        $pins = self::PINS;
        $pins[$name] = $hash;
        ksort($pins);

        $lines = [];
        foreach ($pins as $pinnedName => $pinnedHash) {
            $lines[] = sprintf("        '%s' => '%s',", $pinnedName, $pinnedHash);
        }
        $block = implode("\n", $lines);

        $source = @file_get_contents(__FILE__);
        if (!is_string($source)) {
            return null;
        }
        $replaced = preg_replace(
            '/(\/\/ BEGIN GENERATED PINS[^\n]*\n    private const PINS = \[\n).*?(\n    \];\n    \/\/ END GENERATED PINS)/s',
            '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $block) . '$2',
            $source,
            1,
        );
        if ($replaced === null || $replaced === $source) {
            return null;
        }
        if (@file_put_contents(__FILE__, $replaced) === false) {
            return null;
        }

        return $hash;
    }
}
