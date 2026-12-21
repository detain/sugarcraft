<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\DatePicker\DatePicker;

/**
 * Verifies that every Lang::t() key referenced in src/ exists in lang/en.php.
 *
 * This ensures no translation key is silently missing when strings are
 * internationalized via Lang::t().
 */
final class LangCoverageTest extends TestCase
{
    private static array $translationKeys = [];

    public static function setUpBeforeClass(): void
    {
        $langFile = __DIR__ . '/../lang/en.php';
        $translations = require $langFile;
        \assert(\is_array($translations));
        self::$translationKeys = \array_keys($translations);
    }

    public function testLangFileExists(): void
    {
        $this->assertFileExists(__DIR__ . '/../lang/en.php');
    }

    public function testLangFileReturnsArray(): void
    {
        $langFile = __DIR__ . '/../lang/en.php';
        $result = require $langFile;
        $this->assertIsArray($result);
    }

    public function testAllDayKeysPresent(): void
    {
        $langFile = __DIR__ . '/../lang/en.php';
        $translations = require $langFile;
        for ($i = 0; $i <= 6; $i++) {
            $this->assertArrayHasKey("day.{$i}", $translations);
        }
    }

    public function testAllMonthKeysPresent(): void
    {
        $langFile = __DIR__ . '/../lang/en.php';
        $translations = require $langFile;
        for ($i = 1; $i <= 12; $i++) {
            $this->assertArrayHasKey("month.{$i}", $translations);
        }
    }

    /**
     * Extracts translation key patterns from Lang::t() calls.
     *
     * For simple literal strings like Lang::t('foo'), returns ['foo'].
     * For concatenations like Lang::t('prefix' . $suffix), returns ['prefix']
     * and the pattern 'prefix*' is considered valid.
     *
     * @return list<string>
     */
    private static function extractKeyPatternsFromFile(string $path): array
    {
        $content = \file_get_contents($path);
        if ($content === false) {
            return [];
        }

        $patterns = [];

        // Find all Lang::t(...) calls - capture the entire argument section
        if (\preg_match_all('/Lang::t\(([^)]+)\)/', $content, $outerMatches)) {
            foreach ($outerMatches[1] as $arg) {
                $arg = \trim($arg);

                // Case 1: Simple string literal Lang::t('key') or Lang::t("key")
                if (\preg_match('/^[\'"]([^\'"]+)[\'"]$/', $arg, $m)) {
                    $patterns[] = $m[1];
                    continue;
                }

                // Case 2: Concatenation Lang::t('prefix' . $var)
                // Extract the leading string literal portion (e.g. 'day.' from 'day.' . $dow)
                // We only check the static prefix, not runtime-generated suffixes
                if (\preg_match_all("/'([^']+)'\\s*\\.\\s*\\\$/", $arg, $m)) {
                    foreach ($m[1] as $literalPart) {
                        if ($literalPart !== '') {
                            // For 'prefix' . $var, we verify that at least
                            // one key matching 'prefix*' exists in translations
                            $patterns[] = $literalPart . '*';
                        }
                    }
                }
            }
        }

        return $patterns;
    }

    public function testAllLangKeysUsedInSrcExistInEnPhp(): void
    {        $srcDir = __DIR__ . '/../src';
        $patterns = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $foundPatterns = self::extractKeyPatternsFromFile($file->getPathname());
            foreach ($foundPatterns as $pattern) {
                $patterns[$pattern] = true;
            }
        }

        $this->assertNotEmpty($patterns, 'No Lang::t() calls found in src/');

        foreach (\array_keys($patterns) as $pattern) {
            if (\str_ends_with($pattern, '*')) {
                // Wildcard pattern - check that at least one matching key exists
                $prefix = \substr($pattern, 0, -1);
                $matches = \array_filter(
                    self::$translationKeys,
                    fn(string $key): bool => \str_starts_with($key, $prefix)
                );
                $this->assertNotEmpty(
                    $matches,
                    "Lang::t('{$prefix}...' . \$var) is used in src/ but no key starting with '{$prefix}' found in lang/en.php"
                );
            } else {
                $this->assertContains(
                    $pattern,
                    self::$translationKeys,
                    "Lang::t('{$pattern}') is used in src/ but missing from lang/en.php"
                );
            }
        }
    }

    // ------------------------------------------------------------------
    // dp-14: locale contract validator (width budgets + positional order)
    // ------------------------------------------------------------------

    /**
     * Render budgets mirrored from src/DatePicker.php (CELL_CHARS=3, the
     * natural 21-wide header floor minus a 5-column year slot = 16).
     */
    private const DAY_BUDGET = 3;
    private const MONTH_BUDGET = 16;

    /**
     * @return array<string, list<string>> every lang/*.php file shipped
     */
    public static function localeFileProvider(): array
    {
        $cases = [];
        foreach (\glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
            $cases[\basename($file)] = [$file];
        }

        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('localeFileProvider')]
    public function testEveryShippedLocaleSatisfiesTheContract(string $file): void
    {
        $translations = require $file;
        \assert(\is_array($translations));

        $this->assertSame(
            [],
            self::contractViolations($translations),
            $file . ' violates the locale width/order contract',
        );
    }

    /**
     * The validator proper: missing keys, over-budget values and a shuffled
     * Sunday-first positional block are all reported (never thrown), so the
     * provider test prints the whole violation list at once.
     *
     * @param array<string, mixed> $t
     * @return list<string>
     */
    private static function contractViolations(array $t): array
    {
        $errors = [];

        $keys = \array_keys($t);
        for ($i = 0; $i <= 6; $i++) {
            $key = "day.{$i}";
            if (!isset($t[$key]) || !\is_string($t[$key])) {
                $errors[] = "missing string key {$key}";
                continue;
            }
            if (\SugarCraft\Core\Util\Width::of($t[$key]) > self::DAY_BUDGET) {
                $errors[] = "day.{$i} value '{$t[$key]}' exceeds the " . self::DAY_BUDGET . '-column cell budget';
            }
        }
        for ($i = 1; $i <= 12; $i++) {
            $key = "month.{$i}";
            if (!isset($t[$key]) || !\is_string($t[$key])) {
                $errors[] = "missing string key {$key}";
                continue;
            }
            if (\SugarCraft\Core\Util\Width::of($t[$key]) > self::MONTH_BUDGET) {
                $errors[] = "month.{$i} value '{$t[$key]}' exceeds the " . self::MONTH_BUDGET . '-column header budget';
            }
        }

        // dp-15: the header template is part of the key set, and its
        // placeholder tokens are protected — a locale may reorder them,
        // never drop them (a silent template loss would render "{year}").
        if (!isset($t['header']) || !is_string($t['header'])) {
            $errors[] = 'missing string key header';
        } else {
            foreach (['{month}', '{year}'] as $token) {
                if (!str_contains($t['header'], $token)) {
                    $errors[] = "header template '{$t['header']}' must keep the protected token {$token}";
                }
            }
        }

        // Positional Sunday-first shape: day.0..day.6 must be the leading
        // key block in index order (the renderer maps dow index straight to
        // column index — reordering keys would silently mislabel columns).
        $leading = \array_slice($keys, 0, 7);
        $expected = [];
        for ($i = 0; $i <= 6; $i++) {
            $expected[] = "day.{$i}";
        }
        if ($leading !== $expected) {
            $errors[] = 'day.0..day.6 must be the first seven keys, in index order (Sunday-first positional contract)';
        }

        return $errors;
    }

    public function testValidatorRejectsSyntheticFiveColumnDayName(): void
    {
        // Acceptance pin: the validator itself bites — "Montag" (6 columns)
        // in an otherwise-valid en copy reports exactly one budget error.
        $en = require __DIR__ . '/../lang/en.php';
        \assert(\is_array($en));

        $violations = self::contractViolations(\array_replace($en, ['day.1' => 'Montag']));
        $this->assertCount(1, $violations);
        $this->assertStringContainsString('day.1', $violations[0]);
        $this->assertStringContainsString('cell budget', $violations[0]);
    }

    public function testValidatorRejectsOverlongMonthName(): void
    {
        $en = require __DIR__ . '/../lang/en.php';
        \assert(\is_array($en));

        $violations = self::contractViolations(\array_replace($en, ['month.9' => 'Septemberember extremely long']));
        $this->assertCount(1, $violations);
        $this->assertStringContainsString('month.9', $violations[0]);
    }

    public function testOversizedLocaleDayNamesClampPerSlotAtRender(): void
    {
        // The render-side half of dp-14: with the longday fixture locale
        // active, "Montag"/"Freitag" clip to their own 3-column cells — the
        // 7-column header alignment survives exactly, nothing bleeds.
        $prevLocale = \SugarCraft\Core\I18n\T::locale();
        \SugarCraft\Core\I18n\T::overrideNamespace('datepicker', __DIR__ . '/fixtures/lang');
        \SugarCraft\Core\I18n\T::setLocale('longday');

        try {
            $picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'));
            $lines = \explode("\n", $picker->view(21));
            $dayRow = \SugarCraft\Core\Util\Ansi::strip($lines[1]);

            // Clamped cells: Mo->Mon? 'Montag' truncated to 3 cols = 'Mon';
            // 'Freitag' = 'Fre'; all other en names untouched, still Sunday-
            // first on 3-column strides.
            // Slots start at exact 3-column strides: Su@0, 'Montag'->Mon@3
            // (fills its slot), Tu@6, ... 'Freitag'->Fre@15, Sa@18 — so the
            // names butt together with no separator inside full slots. The
            // unclamped bug would have read 'Su MontagTu We ...' bleeding
            // over the Tu/We columns.
            $this->assertSame('Su MonTu We Th FreSa', \rtrim($dayRow));

            foreach (\explode("\n", $picker->view(21)) as $line) {
                $this->assertLessThanOrEqual(
                    21,
                    \SugarCraft\Core\Util\Width::of(\SugarCraft\Core\Util\Ansi::strip($line)),
                    'no rendered line may exceed the requested grid width',
                );
            }
        } finally {
            \SugarCraft\Core\I18n\T::setLocale($prevLocale);
            \SugarCraft\Core\I18n\T::overrideNamespace('datepicker', __DIR__ . '/../lang');
        }
    }

    public function testHeaderBudgetClipsMonthNamesGracefully(): void
    {
        // month.* > budget: at the natural floor the header is truncated to
        // the calendar area instead of spilling (fixture month.9 is 22 cols).
        $prevLocale = \SugarCraft\Core\I18n\T::locale();
        \SugarCraft\Core\I18n\T::overrideNamespace('datepicker', __DIR__ . '/fixtures/lang');
        \SugarCraft\Core\I18n\T::setLocale('longmonth');

        try {
            $picker = DatePicker::new(new \DateTimeImmutable('2026-09-01'));
            $header = \SugarCraft\Core\Util\Ansi::strip(\explode("\n", $picker->view(21))[0]);
            $this->assertLessThanOrEqual(21, \SugarCraft\Core\Util\Width::of($header));
            $this->assertStringStartsWith('Septembe', \rtrim($header));
            $this->assertStringNotContainsString('2026', \rtrim($header),
                'the overlong month name must consume the header width, year clipped away — graceful, bounded, no structural bleed');
        } finally {
            \SugarCraft\Core\I18n\T::setLocale($prevLocale);
            \SugarCraft\Core\I18n\T::overrideNamespace('datepicker', __DIR__ . '/../lang');
        }
    }

    // ------------------------------------------------------------------
    // sugar-datepicker-018: the VALUE side of the locale contract
    // ------------------------------------------------------------------

    /**
     * Expected `day.0`–`day.6` values for every shipped locale, Sunday-first.
     *
     * WHY THE STRUCTURAL GATE IS NOT ENOUGH. `contractViolations()` checks keys,
     * value widths, header tokens and key ORDER — a locale can satisfy all of
     * that and still mislabel every column of the grid, because the renderer
     * maps a weekday index straight to a column and never asks whether the name
     * at that index is the right one. That is exactly how `fr` shipped a
     * Monday-first row and `nl` shipped `Zo` twice with `Di` absent while both
     * stayed green (sugar-datepicker-001/-002). This table is the value-side
     * half of the same contract: each row is that locale's CLDR abbreviated
     * weekday set in the 2–3-column style the cell budget allows (CLDR `dim.` →
     * `Di`, `mercredi` → `Me`, `zondag` → `Zo`), seated POSITIONALLY with index
     * 0 = Sunday, as `lang/en.php`'s own contract docblock demands.
     *
     * Re-translating a catalog means editing its row in the same commit;
     * `testWeekdayRosterCoversEveryShippedLocale` stops a new `lang/<code>.php`
     * from arriving without one.
     *
     * @var array<string, list<string>>
     */
    private const WEEKDAY_ROSTER = [
        'ar' => ['أحد', 'اثن', 'ثلا', 'أرب', 'خمي', 'جمع', 'سبت'],
        'cs' => ['Ne', 'Po', 'Út', 'St', 'Čt', 'Pá', 'So'],
        'de' => ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'],
        'en' => ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
        'es' => ['Do', 'Lu', 'Ma', 'Mi', 'Ju', 'Vi', 'Sá'],
        'fr' => ['Di', 'Lu', 'Ma', 'Me', 'Je', 'Ve', 'Sa'],
        'it' => ['Do', 'Lu', 'Ma', 'Me', 'Gi', 'Ve', 'Sa'],
        'ja' => ['日', '月', '火', '水', '木', '金', '土'],
        'ko' => ['일', '월', '화', '수', '목', '금', '토'],
        'nl' => ['Zo', 'Ma', 'Di', 'Wo', 'Do', 'Vr', 'Za'],
        'pl' => ['Nd', 'Pn', 'Wt', 'Śr', 'Cz', 'Pt', 'So'],
        'pt-br' => ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'],
        'pt' => ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'],
        'ru' => ['Вс', 'Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб'],
        'tr' => ['Paz', 'Pzt', 'Sal', 'Çar', 'Per', 'Cum', 'Cmt'],
        'zh-cn' => ['日', '一', '二', '三', '四', '五', '六'],
        'zh-tw' => ['日', '一', '二', '三', '四', '五', '六'],
    ];

    /**
     * @return array<string, array{string}> one case per rostered locale
     */
    public static function weekdayRosterProvider(): array
    {
        $cases = [];
        foreach (\array_keys(self::WEEKDAY_ROSTER) as $locale) {
            $cases[$locale] = [$locale];
        }

        return $cases;
    }

    /**
     * The `day.0`–`day.6` value row in positional order ('' for a missing key,
     * so a gap shows up in the diff instead of as an unrelated null error).
     *
     * @param array<string, mixed> $t
     *
     * @return list<string>
     */
    private static function dayValues(array $t): array
    {
        $values = [];
        for ($i = 0; $i <= 6; $i++) {
            $values[] = (string) ($t["day.{$i}"] ?? '');
        }

        return $values;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('weekdayRosterProvider')]
    public function testShippedWeekdayValuesMatchTheSundayFirstRoster(string $locale): void
    {
        $translations = require __DIR__ . "/../lang/{$locale}.php";
        \assert(\is_array($translations));

        $this->assertSame(
            self::WEEKDAY_ROSTER[$locale],
            self::dayValues($translations),
            "lang/{$locale}.php: day.0..day.6 must be the Sunday-first value row — index 0 is that locale's Sunday name. A rotated, duplicated or stale name fits every width and key budget, so only this arm sees it.",
        );
    }

    public function testWeekdayRosterCoversEveryShippedLocale(): void
    {
        $shipped = [];
        foreach (\glob(__DIR__ . '/../lang/*.php') ?: [] as $file) {
            $shipped[] = \basename($file, '.php');
        }
        $roster = \array_keys(self::WEEKDAY_ROSTER);
        \sort($shipped);
        \sort($roster);

        $this->assertSame(
            $shipped,
            $roster,
            'every lang/*.php needs a WEEKDAY_ROSTER row, and the roster must not name a locale that no longer ships',
        );
    }

    public function testRosterRowsAreSevenDistinctNames(): void
    {
        // The table cannot be the pin if it repeats a name — a duplicated value
        // inside one row is the nl -002 shape, and it has to fail here first.
        foreach (self::WEEKDAY_ROSTER as $locale => $row) {
            $this->assertCount(7, $row, "WEEKDAY_ROSTER['{$locale}'] must hold seven values");
            $this->assertCount(
                7,
                \array_unique($row),
                "WEEKDAY_ROSTER['{$locale}'] repeats a day name: no locale's week labels one column twice",
            );
        }
    }

    public function testSundayFirstSpotAnchorsPinFrAndNl(): void
    {
        // Named anchors for the two repaired blocks, spelled out independently
        // of the table. fr day.0 is dimanche (Sunday) — the Monday-first row
        // that shipped under -001 had lundi there — and nl day.2 is dinsdag,
        // the name -002 dropped from a block that repeated zondag.
        $fr = require __DIR__ . '/../lang/fr.php';
        $nl = require __DIR__ . '/../lang/nl.php';
        \assert(\is_array($fr) && \is_array($nl));

        $this->assertSame('Di', $fr['day.0'], 'fr day.0 must be dimanche, the Sunday name, not lundi');
        $this->assertSame('Sa', $fr['day.6'], 'fr day.6 must be samedi, the Saturday name');
        $this->assertSame('Di', $nl['day.2'], "nl day.2 must be dinsdag: Sunday-first makes index 2 Tuesday");
        $this->assertSame('Zo', $nl['day.0'], 'nl day.0 must be zondag, the Sunday name');
    }

    public function testKnownGoodLocaleCanaries(): void
    {
        // Two locales pinned inline, outside the table: if WEEKDAY_ROSTER is
        // ever rewritten wholesale to match corrupted catalogs, these still
        // bite. en is the lookup ladder's source of truth; de is the Monday-
        // first culture whose Sunday-first seating is easiest to get wrong.
        $en = require __DIR__ . '/../lang/en.php';
        $de = require __DIR__ . '/../lang/de.php';
        \assert(\is_array($en) && \is_array($de));

        $this->assertSame(['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'], self::dayValues($en));
        $this->assertSame(['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'], self::dayValues($de));
    }
}