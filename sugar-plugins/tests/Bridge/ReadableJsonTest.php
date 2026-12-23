<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\ReadableJson;

final class ReadableJsonTest extends TestCase
{
    private static function shown(string $text): string
    {
        $json = \json_encode($text, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);

        return \substr(ReadableJson::of($json), 1, -1);
    }

    /** @return iterable<string, array{string}> */
    public static function textsThatAreReadable(): iterable
    {
        yield 'ASCII' => ['git commit -m "it\'s <done> & {ok}"'];
        yield 'German' => ['Überprüfung der Größe'];
        yield 'French' => ['déjà vu, cœur où ça'];
        yield 'Polish and Czech' => ['zażółć gęślą jaźń, příliš žluťoučký kůň'];
        yield 'Spanish' => ['¿Qué? ¡Año!'];
        yield 'Vietnamese' => ['Tiếng Việt được'];
        yield 'Russian' => ['Проверка размера файла, «новый» файл_2'];
        yield 'Greek' => ['Έλεγχος μεγέθους'];
        yield 'Japanese' => ['「サーバー」の設定を変更する。（済み）'];
        yield 'Chinese' => ['修复《配置》，更新日志；完成！'];
        yield 'Chinese with a Latin word in it' => ['用git提交代码'];
        yield 'Korean' => ['서버 설정을 변경합니다'];
        yield 'Hindi' => ['फ़ाइल का आकार।'];
        yield 'Thai' => ['ตรวจสอบขนาดไฟล์นี้'];
        yield 'after an escape' => ["a\nПроверка\t\"Größe\"\\файл"];
    }

    #[DataProvider('textsThatAreReadable')]
    public function testTheLettersOfALanguageStay(string $text): void
    {
        self::assertSame(\substr((string) \json_encode($text, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), 1, -1), self::shown($text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsThatMislead(): iterable
    {
        yield 'a direction mark' => ["\u{202E}ls", '\u202els'];
        yield 'zero width in a readable word' => ["фай\u{200B}л", 'фай\u200bл'];
        yield 'tag characters' => ["ls\u{E0041}", 'ls\udb40\udc41'];
        yield 'a variation selector' => ["файл\u{FE0F}", 'файл\ufe0f'];
        yield 'letters nobody sees' => ["a\u{3164}b \u{115F} \u{FFA0} \u{17B4}", 'a\u3164b \u115f \uffa0 \u17b4'];
        yield 'an empty Braille pattern' => ["\u{2800}", '\u2800'];
        yield 'spaces of other kinds' => ["rm\u{A0}-rf\u{3000}x\u{2028}", 'rm\u00a0-rf\u3000x\u2028'];
        yield 'a mark without a letter' => ["\u{0301}x 1\u{0336} \u{0E49}", '\u0301x 1\u0336 \u0e49'];
        yield 'a mark on an ASCII letter' => ["rm\u{0332}", 'rm\u0332'];
        yield 'a line through a letter' => ["ф\u{0336}айл", 'ф\u0336айл'];
        yield 'a tower of marks' => ['ก' . \str_repeat("\u{0E49}", 6), 'ก' . \str_repeat("\u{0E49}", 4) . '\u0e49\u0e49'];
        yield 'a frame around a letter' => ["ф\u{0488}", 'ф\u0488'];
        yield 'one Cyrillic letter in a Latin word' => ["\u{0441}url x", '\u0441url x'];
        yield 'a Cyrillic word with one Latin letter' => ['файлr', '\u0444\u0430\u0439\u043br'];
        yield 'Cyrillic and Greek in one word' => ['фλ', '\u0444\u03bb'];
        yield 'a word of look-alikes alone' => ['сору x', '\u0441\u043e\u0440\u0443 x'];
        yield 'Greek capitals that are Latin ones to the eye' => ['ΤΕΧ', '\u03a4\u0395\u03a7'];
        yield 'Latin letters drawn like others' => ["\u{0131}\u{0261}\u{017F}", '\u0131\u0261\u017f'];
        yield 'full width and mathematical letters' => ["\u{FF52}\u{FF4D} \u{1D42B}", '\uff52\uff4d \ud835\udc2b'];
        yield 'scripts drawn like Latin' => ["\u{13A1}\u{13B7}", '\u13a1\u13b7'];
        yield 'a script written from right to left, which turns the order around' => ['cp א ב', 'cp \u05d0 \u05d1'];
        yield 'digits of other scripts' => ["файл\u{0663} \u{FF11}", 'файл\u0663 \uff11'];
        yield 'dashes, quotes and signs taken for others' => ["rm –rf ls\u{FF1B} x ” ’ ∕ ‚ «EOF", 'rm \u2013rf ls\uff1b x \u201d \u2019 \u2215 \u201a \u00abEOF'];
        yield 'strokes that are no word' => ['rm 一rf ノtmp ー 丨', 'rm \u4e00rf \u30cetmp \u30fc \u4e28'];
        yield 'Hangul and Kana in one word' => ['가な', '\uac00\u306a'];
        yield 'a picture' => ['🚀', '\ud83d\ude80'];
        yield 'delete' => ["a\x7f", 'a\u007f'];
    }

    #[DataProvider('textsThatMislead')]
    public function testWhatMisleadsIsWrittenOut(string $text, string $shown): void
    {
        self::assertSame($shown, self::shown($text));
    }

    public function testTheTextIsTheSameToTheLetter(): void
    {
        $texts = \array_merge(\array_column(\iterator_to_array(self::textsThatAreReadable()), 0), \array_column(\iterator_to_array(self::textsThatMislead()), 0));
        $texts[] = \implode(' \\u0441 ', $texts);
        $texts[] = \str_repeat('Größeфайл設定', 40000);
        foreach ($texts as $text) {
            self::assertTrue(\json_decode('"' . self::shown($text) . '"') === $text, \mb_substr($text, 0, 60));
        }
    }
}
