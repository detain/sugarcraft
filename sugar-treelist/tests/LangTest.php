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

    public function testTranslateWithParams(): void
    {
        // The en.php doesn't have params, but we test the method still works
        $result = Lang::t('list.no_items', []);
        $this->assertIsString($result);
    }

    public function testTranslateKeyWithNonexistentFallback(): void
    {
        // A key that doesn't exist should return the raw key
        $result = Lang::t('nonexistent.key');
        $this->assertSame('treelist.nonexistent.key', $result);
    }

    public function testTranslationNamespaceIsIdempotent(): void
    {
        // Calling t() multiple times should work (registration is idempotent)
        $result1 = Lang::t('list.no_items');
        $result2 = Lang::t('list.no_items');
        $this->assertSame($result1, $result2);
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
