<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\QuickPick\Lang;

/**
 * Locale parity guard for the S-15 catalogue expansion (chrome i18n).
 *
 * Mirrors the house precedent (sugar-colorprofile/tests/LangParityTest.php)
 * with the quickpick-specific laws added: the two glyph keys are FROZEN
 * byte-identical (the frame arithmetic measures them with Width::of(), so a
 * wider locale glyph must be a deliberate, reviewed change — never a stray
 * translation), and every chrome row keeps its leading two-space indent
 * because rows pad from column 0.
 *
 * The locale set is derived from the lang/ directory itself (candy-code
 * precedent) so a later locale is policed the moment its file lands; a
 * separate leg pins the shipped family set so the 17-locale decision is a
 * tested contract, not folklore.
 */
final class LangParityTest extends TestCase
{
    /**
     * The set this lib ships: the sixteen-locale family of
     * sugar-core/style/charts/animation/spring plus zh-tw — the same
     * seventeen sugar-toast, sugar-datepicker, sugar-readline and
     * sugar-treelist carry (sugar-quickpick-036: zh-tw resolves its
     * chrome directly instead of falling through an absent base zh to en).
     */
    private const SHIPPED_LOCALES = [
        'ar', 'cs', 'de', 'en', 'es', 'fr', 'it', 'ja', 'ko',
        'nl', 'pl', 'pt-br', 'pt', 'ru', 'tr', 'zh-cn', 'zh-tw',
    ];

    private const LANG_DIR = __DIR__ . '/../lang';

    /** Keys whose translated value must stay byte-identical to English. */
    private const GLYPH_KEYS = ['filter_caret', 'filter_overflow'];

    /** Prose keys: they carry the two-space chrome indent. */
    private const INDENT_KEYS = ['showing_range', 'no_matches', 'no_items', 'anchor_hidden', 'window_too_short'];

    public static function localeProvider(): array
    {
        $cases = [];
        foreach (self::derivedLocales() as $locale) {
            $cases[$locale] = [$locale];
        }
        return $cases;
    }

    /** @return list<string> */
    private static function derivedLocales(): array
    {
        $locales = [];
        foreach ((array) scandir(self::LANG_DIR) as $file) {
            if (is_string($file) && str_ends_with($file, '.php')) {
                $locales[] = substr($file, 0, -4);
            }
        }
        sort($locales);
        return $locales;
    }

    public function testTheShippedLocaleSetIsTheFamilySixteenPlusZhTw(): void
    {
        $expected = self::SHIPPED_LOCALES;
        sort($expected);
        $this->assertSame(
            $expected,
            self::derivedLocales(),
            'lang/ must carry exactly the family locale set (adding a locale is fine — '
            . 'then update SHIPPED_LOCALES in the same commit and the per-key legs cover it)',
        );
    }

    #[DataProvider('localeProvider')]
    public function testEveryLocaleCarriesEveryEnglishKey(string $locale): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $translations = require self::LANG_DIR . "/{$locale}.php";

        // Lookup is by key, so declaration order is irrelevant — compare as sets.
        $expected = array_keys($en);
        $actual = array_keys($translations);
        sort($expected);
        sort($actual);

        $this->assertSame(
            $expected,
            $actual,
            "lang/{$locale}.php key set must mirror lang/en.php exactly",
        );
    }

    #[DataProvider('localeProvider')]
    public function testPlaceholdersSurviveInOccurrenceOrder(string $locale): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $translations = require self::LANG_DIR . "/{$locale}.php";

        foreach ($en as $key => $english) {
            preg_match_all('/\{(\w+)\}/', $english, $expected);
            preg_match_all('/\{(\w+)\}/', $translations[$key], $actual);
            $this->assertSame(
                $expected[1],
                $actual[1],
                "placeholder set for '{$key}' differs in lang/{$locale}.php",
            );
        }
    }

    #[DataProvider('localeProvider')]
    public function testTheGlyphKeysNeverMove(string $locale): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $translations = require self::LANG_DIR . "/{$locale}.php";

        foreach (self::GLYPH_KEYS as $key) {
            $this->assertSame(
                $en[$key],
                $translations[$key],
                "lang/{$locale}.php '{$key}' must stay byte-identical to en "
                . '(the header clip measures these with Width::of())',
            );
        }
    }

    #[DataProvider('localeProvider')]
    public function testProseRowsKeepTheirTwoSpaceIndent(string $locale): void
    {
        $translations = require self::LANG_DIR . "/{$locale}.php";

        foreach (self::INDENT_KEYS as $key) {
            $this->assertStringStartsWith(
                '  ',
                $translations[$key],
                "lang/{$locale}.php '{$key}' lost the chrome indent — rows pad from column 0",
            );
        }
    }

    public function testEveryKeyAskedBySrcExistsInEnglish(): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $asked = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__ . '/../src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/Lang::t\(\s*'([^']+)'/", (string) file_get_contents($file->getPathname()), $hits);
            foreach ($hits[1] as $key) {
                $asked[$key] = true;
            }
        }

        $this->assertNotEmpty($asked, 'census would be vacuous if src asked for no keys');
        foreach (array_keys($asked) as $key) {
            $this->assertArrayHasKey($key, $en, "Lang::t('{$key}') in src has no en.php entry");
        }
    }

    public function testGermanChromeResolvesThroughTheFacade(): void
    {
        // Per-locale spot pin (the ansi-inspect m3 setLocale-wiring precedent):
        // the facade must hand back the GERMAN bytes once the locale flips,
        // interpolating numerically exactly like the English seat does.
        T::setLocale('de');
        try {
            $this->assertSame('  keine Treffer', Lang::t('no_matches'));
            $this->assertSame(
                '  ↕ Zeige 10-12 von 12',
                Lang::t('showing_range', ['from' => 10, 'to' => 12, 'total' => 12]),
            );
            $this->assertSame(
                '  7 durch Anker-Bias ausgeblendet',
                Lang::t('anchor_hidden', ['count' => 7]),
            );
            // The frozen-glyph law holds under a live locale swap too.
            $this->assertSame('▏', Lang::t('filter_caret'));
        } finally {
            T::setLocale('en');
        }
        $this->assertSame('  no matches', Lang::t('no_matches'), 'the locale flip must be reversible');
    }

    public function testUnknownKeyFallsBackToTheRawKeyUnderALiveLocale(): void
    {
        // House lookup law (exact → base → en → raw) must hold in every
        // locale: a missing key surfaces as its fully-qualified name, never
        // as an empty chrome row.
        T::setLocale('de');
        try {
            $this->assertSame('quickpick.no_such_chrome_key', Lang::t('no_such_chrome_key'));
        } finally {
            T::setLocale('en');
        }
    }

    public function testRegionalFallbackFindsTheBaseLanguageFile(): void
    {
        // T's step-2 law: 'pt-br' style locales resolve the exact regional
        // file, and an unknown regional (pt-pt) falls back to its base (pt).
        T::setLocale('pt-pt');
        try {
            $pt = require self::LANG_DIR . '/pt.php';
            $this->assertSame($pt['no_items'], Lang::t('no_items'));
        } finally {
            T::setLocale('en');
        }
    }
}
