<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every locale has the keys and placeholders of `en`, in its own words. */
final class LangParityTest extends TestCase
{
    private const DIR = __DIR__ . '/../../lang/';

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        foreach (['de', 'es', 'fr', 'it', 'ja', 'ko', 'pt', 'pt-br', 'ru', 'zh-cn', 'zh-tw'] as $locale) {
            yield $locale => [$locale];
        }
    }

    #[DataProvider('locales')]
    public function testMirrorsEnglish(string $locale): void
    {
        $english = require self::DIR . 'en.php';
        $texts = require self::DIR . $locale . '.php';

        self::assertSame(\array_keys($english), \array_keys($texts));
        foreach ($english as $key => $text) {
            self::assertSame(self::placeholders($text), self::placeholders($texts[$key]), $key);
            self::assertNotSame($text, $texts[$key], "{$key} is not translated");
        }
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        \preg_match_all('/\{\w+\}/', $text, $m);
        \sort($m[0]);

        return $m[0];
    }
}
