<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use SugarCraft\TreeList\Lang;
use PHPUnit\Framework\TestCase;

final class LangTest extends TestCase
{
    public function testTranslateNoItemsKey(): void
    {
        // 2026-11-03 RE-PIN (named disclosure): the 'NoItems:' Go-sentinel prefix
        // was retired from the English copy — users receive a sentence.
        $result = Lang::t('list.no_items');
        $this->assertSame('The list has no items to display.', $result);
    }

    public function testTranslateZeroViewportKey(): void
    {
        // 2026-11-03 RE-PIN (named disclosure): grammar truth-flip alongside the
        // NoItems sentence; still carries the 'viewport' word render pins rely on.
        $result = Lang::t('list.zero_viewport');
        $this->assertSame('The viewport has zero width or height, so the list cannot be displayed.', $result);
    }

    /**
     * sugar-treelist-025: this leg used to assert `is_string()` on a key with
     * no placeholder — the raw-key fallback is a string too, so a dead bundle,
     * a broken locale chain or params silently dropped all stayed green, and
     * the name promised param coverage the en catalogue could not deliver.
     * sugar-treelist-018 shipped a real placeholder key (list.no_matches_query),
     * so the params door is now pinned on it: the exact resolved sentence,
     * typographic quotes and all. A lookup break reddens it.
     */
    public function testTranslateWithParams(): void
    {
        $this->assertSame(
            'No items match “apic”.',
            Lang::t('list.no_matches_query', ['query' => 'apic']),
        );

        // Params are substitution, not formatting: a key with no placeholder
        // comes back as its own copy even when a value is offered for one.
        $this->assertSame(
            'The list has no items to display.',
            Lang::t('list.no_items', ['query' => 'ignored']),
        );
    }

    public function testTranslateKeyWithNonexistentFallback(): void
    {
        // A key that doesn't exist should return the raw key
        $result = Lang::t('nonexistent.key');
        $this->assertSame('treelist.nonexistent.key', $result);
    }

    /**
     * sugar-treelist-026: the leg this replaces called t() twice with the SAME
     * args and asserted the two results were equal — a static catalogue read
     * that exercises no transition, so it could not go red. The hazard its
     * name pointed at is real and lives in the lazy path: Lang::t() re-registers
     * the namespace on every call, and sugar-core's T caches each
     * (namespace, locale) file on FIRST lookup — a cache write that overwrote
     * the namespace instead of merging its locale slot would drop the keys an
     * earlier lookup had already resolved. Pin it across two DISTINCT keys and
     * re-read the first after the second resolved.
     */
    public function testADistinctKeyStillResolvesAfterTheFirstLookup(): void
    {
        $first = Lang::t('list.no_items');
        $this->assertSame('The list has no items to display.', $first);

        $second = Lang::t('list.zero_viewport');
        $this->assertSame(
            'The viewport has zero width or height, so the list cannot be displayed.',
            $second,
            'a second key resolves against the lazily registered namespace',
        );

        $this->assertSame(
            'The list has no items to display.',
            Lang::t('list.no_items'),
            'the first key still resolves after the second lookup — lazy init merges, it never overwrites',
        );
    }

    /**
     * sugar-treelist-001: the neutral sentence a failed frame paints in place
     * of a host exception's text. It is the ONLY error prose the sink may show
     * for a foreign failure, so it is library copy, not swept developer text.
     */
    public function testTranslateRenderFailedKeyIsNeutralFrameCopy(): void
    {
        $this->assertSame('The list could not be rendered.', Lang::t('list.render_failed'));
    }

    /**
     * The key every failed frame resolves on must answer in all 17 shipped
     * locales: a missing key falls through Lang's chain to the RAW key string
     * and would paint 'treelist.list.render_failed' into the pane.
     */
    public function testRenderFailedKeyIsCarriedByEveryLocale(): void
    {
        $dir   = \dirname(__DIR__) . '/lang';
        $files = \glob($dir . '/*.php');
        $this->assertIsArray($files);
        $this->assertCount(17, $files, 'the locale roster moved — re-check this pin');

        foreach ($files as $file) {
            $catalog = require $file;
            $this->assertIsArray($catalog);
            $this->assertArrayHasKey(
                'list.render_failed',
                $catalog,
                \basename($file) . ' is missing the neutral frame copy',
            );
            $this->assertNotSame('', $catalog['list.render_failed']);
        }
    }

    /**
     * sugar-treelist-047: Lang's fallback chain ends in the RAW key, so a
     * dropped or renamed key in any locale ships untranslated text to users
     * with zero red. Every shipped locale must carry exactly en's key set.
     */
    public function testEveryLocaleCarriesExactlyTheEnglishKeys(): void
    {
        $dir = \dirname(__DIR__) . '/lang';
        $en = require $dir . '/en.php';
        $files = \glob($dir . '/*.php');
        $this->assertNotEmpty($files, 'no locale files found next to en.php');

        foreach ($files as $file) {
            if (\basename($file) === 'en.php') {
                continue;
            }
            $this->assertEqualsCanonicalizing(
                \array_keys($en),
                \array_keys(require $file),
                \basename($file) . ' key set diverges from en.php'
            );
        }
    }
}
