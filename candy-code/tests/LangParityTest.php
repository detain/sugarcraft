<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Code\Config\Settings\SettingCategory;
use SugarCraft\Code\Lang;

/**
 * Locale parity guard for the `crush` namespace (audit 15b-14, step
 * 15b-14-1): every shipped locale carries every English key with the same
 * {placeholders}, every key src asks Lang::t() for exists in English, and the
 * facade resolves through sugar-core's registry.
 *
 * The locale set is the `lang/` directory itself rather than a typed list, so
 * a translation added later is checked the moment its file lands.
 */
final class LangParityTest extends TestCase
{
    private const LANG_DIR = __DIR__ . '/../lang';

    private string $locale;

    protected function setUp(): void
    {
        // English is what these assertions read; a developer's LANG must not
        // decide them, and the registry is process-global, so restore it.
        $this->locale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::setLocale($this->locale);
    }

    /** @return array<string, array{string}> */
    public static function localeProvider(): array
    {
        $cases = [];
        foreach (glob(self::LANG_DIR . '/*.php') ?: [] as $file) {
            $locale = basename($file, '.php');
            $cases[$locale] = [$locale];
        }

        return $cases;
    }

    public function testEnglishIsShipped(): void
    {
        $this->assertArrayHasKey('en', self::localeProvider(), 'lang/en.php is the source of truth and must exist');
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

        $this->assertSame($expected, $actual, "lang/{$locale}.php key set must mirror lang/en.php exactly");
    }

    #[DataProvider('localeProvider')]
    public function testPlaceholdersSurviveTranslation(string $locale): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $translations = require self::LANG_DIR . "/{$locale}.php";

        foreach ($en as $key => $english) {
            preg_match_all('/\{(\w+)\}/', $english, $expected);
            preg_match_all('/\{(\w+)\}/', (string) ($translations[$key] ?? ''), $actual);
            $this->assertSame($expected[1], $actual[1], "placeholder set for '{$key}' differs in lang/{$locale}.php");
        }
    }

    /**
     * The census is empty until the W11 steps route strings through Lang::t(),
     * so it asserts the MISSING set rather than walking an empty loop: a
     * literal key with no English entry is named, and none passes.
     */
    public function testEveryKeyAskedBySrcExistsInEnglish(): void
    {
        $en = require self::LANG_DIR . '/en.php';
        $missing = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__ . '/../src', \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
        );
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("/Lang::t\\(\\s*'([^']+)'/", (string) file_get_contents($file->getPathname()), $hits);
            foreach ($hits[1] as $key) {
                if (!array_key_exists($key, $en)) {
                    $missing[$key] = true;
                }
            }
        }

        $this->assertSame([], array_keys($missing), 'Lang::t() keys in src with no lang/en.php entry');
    }

    /**
     * SettingCategory names each tab's key twice: literally in label() (the
     * only form the census above can see) and by convention in labelKey(),
     * which the TUI reads. The two must resolve to the same text.
     */
    public function testSettingCategoryLabelKeysResolveToTheirEnglishLabels(): void
    {
        foreach (SettingCategory::cases() as $category) {
            $this->assertSame($category->label(), Lang::t($category->labelKey()), "{$category->labelKey()} drifted from its label");
        }
    }

    /**
     * The channel bundles own their catalogs (plugin-owned under O4,
     * plan_plugin.md 4.11), so no `channels.discord.*` or `channels.msteams.*`
     * key belongs in the host keyspace. The census above reads src/; this pins
     * the catalogs themselves, in every locale.
     */
    public function testChannelBundleKeysLiveInTheBundleCatalogsNotTheHostCatalog(): void
    {
        foreach (glob(self::LANG_DIR . '/*.php') ?: [] as $file) {
            $table = require $file;
            $leaked = array_values(array_filter(
                array_keys($table),
                static fn (string $key): bool => str_starts_with($key, 'channels.discord.') || str_starts_with($key, 'channels.msteams.'),
            ));
            $this->assertSame([], $leaked, basename($file) . ' still carries channel bundle keys');
        }
    }

    public function testAnUnknownKeyFallsBackToTheNamespacedRawKey(): void
    {
        $this->assertSame('code.no.such.key', Lang::t('no.such.key'));
    }

    public function testParamsInterpolateEvenIntoTheFallback(): void
    {
        $this->assertSame('code.hello Ada', Lang::t('hello {name}', ['name' => 'Ada']));
    }
}
