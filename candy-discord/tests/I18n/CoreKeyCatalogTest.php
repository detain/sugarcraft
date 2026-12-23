<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\I18n;

use CandyCode\Bundles\Discord\Bridge\ConversationRouter;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;
use SugarCraft\Plugins\Bridge\ConversationRouterCore;

/**
 * Every catalog key the shared ConversationRouterCore, or the approval prompt it
 * builds, asks for must resolve in
 * the bundle's own lang/ catalog, English and every shipped locale. The core
 * names its keys as core-relative literals ($this->t('approval.not_yours')) and
 * the router maps each one through catalogKey(); a key missing from that map
 * or from the catalog reaches the user as the raw key. LangParityTest only
 * sees Lang::t() literals in src/, so this guard covers the core's keys.
 */
final class CoreKeyCatalogTest extends TestCase
{
    private const LANG_DIR = __DIR__ . '/../../lang';

    /** @return list<string> catalog keys the core can ask this router for */
    private static function coreCatalogKeys(): array
    {
        $catalogKey = new \ReflectionMethod(ConversationRouter::class, 'catalogKey');
        $keys = [];
        foreach ([ConversationRouterCore::class, ApprovalPrompt::class] as $class) {
            $source = (string) \file_get_contents((string) (new \ReflectionClass($class))->getFileName());
            \preg_match_all('/(?:\$this->t|\(\$this->t\)|\$t)\(\s*\'([a-z][a-z0-9_.]*)\'/', $source, $coreKeys);
            self::assertNotEmpty($coreKeys[1], $class . ' must name its catalog keys as literals');
            foreach (\array_unique($coreKeys[1]) as $coreKey) {
                $keys[] = (string) $catalogKey->invoke(null, $coreKey);
            }
        }

        return \array_values(\array_unique($keys));
    }

    public function testEveryCoreKeyIsInEnglishAndEveryLocale(): void
    {
        $keys = self::coreCatalogKeys();
        self::assertContains('channels.discord.approval.not_yours', $keys);
        self::assertContains('channels.discord.prompt.failed', $keys);
        self::assertContains('channels.discord.approval.cut', $keys);

        $missing = [];
        foreach (\glob(self::LANG_DIR . '/*.php') ?: [] as $catalog) {
            $table = require $catalog;
            foreach ($keys as $key) {
                if (!\array_key_exists($key, $table)) {
                    $missing[] = \basename($catalog) . ' ' . $key;
                }
            }
        }

        self::assertSame([], $missing, 'every key the shared core asks for must have an entry in every lang/ catalog');
    }
}
