<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/**
 * JSON whose reader has to judge it by eye: letters stay where they are plainly letters of one
 * language, and everything else outside ASCII is written as `\uXXXX`.
 *
 * It names what may stay, so a character nobody thought of is written out: what is invisible or
 * turns the order around, marks without a letter below them, words that mix scripts, and words
 * and signs that are ASCII to the eye. Three limits follow from that. Scripts written from right
 * to left are written out, because a line that mixes them with a command is not shown in the order
 * it runs. So are the few whose letters are nearly all drawn like Latin ones, such as Cherokee.
 * And a short word of look-alikes alone (Russian `как`) is, because `сору` may be a program.
 */
final class ReadableJson
{
    /** Latin letters with an accent, or plainly of their own. Not ı, ĸ, ſ or ligatures, which pass for others. */
    private const LATIN = 'À-ÖØ-öø-İĴ-ķĹ-ľŁ-ňŊ-žƠơƯưǍ-ǜȘ-ț\x{1E00}-\x{1E99}\x{1E9E}\x{1EA0}-\x{1EF9}';

    /** Scripts a word may be in, besides Latin and those of East Asia. */
    private const SCRIPTS = [
        'Cyrillic', 'Greek', 'Armenian', 'Georgian', 'Ethiopic', 'Devanagari', 'Bengali', 'Gurmukhi', 'Gujarati',
        'Oriya', 'Tamil', 'Telugu', 'Kannada', 'Malayalam', 'Sinhala', 'Thai', 'Lao', 'Khmer', 'Myanmar',
    ];

    /** Letters of these scripts that common fonts draw like ASCII ones. */
    private const LIKE_LATIN = 'аеорсухѕіјԁԛԝһӏѵкАВЕКМНОРСТУХЅІЈԌԚԜҮ'
        . 'οναρικυχγωηΑΒΕΖΗΙΚΜΝΟΡΤΥΧϲϳϹϺ'
        . 'օոսցհզԼՕՍՏ'
        . 'ഠଠဝ';

    private const HAN = '\x{3005}\x{3400}-\x{4DBF}\x{4E00}-\x{9FFF}\x{20000}-\x{2EE5D}\x{30000}-\x{323AF}';

    private const KANA = '\x{3041}-\x{3096}\x{309D}\x{309E}\x{30A1}-\x{30FA}\x{30FC}-\x{30FE}';

    private const HANGUL = '\x{AC00}-\x{D7A3}';

    private const BOPOMOFO = '\x{3105}-\x{312F}';

    private const EAST_ASIAN = self::HAN . self::KANA . self::HANGUL . self::BOPOMOFO;

    /** East Asian letters that are a stroke, a frame or a cross. They stay beside a letter that is not. */
    private const STROKES = '一丨丶丿乀乁二八十口工ーノヘへニハトロエ';

    /** Signs that stay beside a letter outside ASCII, where they are what they look like. */
    private const SIGNS = '、。「」『』【】《》，！？：；（）・～«»।';

    /** Signs like nothing in ASCII. */
    private const OWN_SIGNS = '¿¡€£§';

    /** More marks than this on one letter reach into other lines. */
    private const MARKS = 4;

    private function __construct()
    {
    }

    /** $json, which has its characters unescaped, with everything that may mislead written out. */
    public static function of(string $json): string
    {
        if (\preg_match('/[^\x00-\x7e]/', $json) !== 1) {
            return $json;
        }
        $letter = '[^\P{L}A-Za-z]';
        $readable = \preg_replace_callback(
            '/\\\\(?:u[0-9a-f]{4}|.)'
            . '|(?<eastAsian>(?:(?=\p{L})[' . self::EAST_ASIAN . '])++)'
            . '|(?<word>(?:(?![' . self::EAST_ASIAN . '])[\p{L}\p{M}\p{N}_])++)'
            . '|(?<sign>(?<=' . $letter . ')[' . self::SIGNS . ']++|[' . self::SIGNS . ']++(?=' . $letter . ')|[' . self::OWN_SIGNS . '])'
            . '|(?<other>[^\x00-\x7e])/u',
            static fn (array $match): string => match (true) {
                $match['eastAsian'] !== null => self::eastAsian($match[0]),
                $match['word'] !== null => self::word($match[0]),
                $match['other'] !== null => self::escaped($match[0]),
                default => $match[0],
            },
            $json,
            -1,
            $count,
            \PREG_UNMATCHED_AS_NULL,
        );

        // Never null for text; if it were, exact is worth more than readable.
        return $readable ?? self::escaped($json);
    }

    private static function eastAsian(string $word): string
    {
        $isOneLanguage = \preg_match('/^(?:[' . self::HAN . self::KANA . ']+|[' . self::HAN . self::HANGUL . ']+|[' . self::HAN . self::BOPOMOFO . ']+)$/Du', $word) === 1;
        if (!$isOneLanguage) {
            return self::escaped($word);
        }
        $other = '(?![' . self::STROKES . '])[' . self::EAST_ASIAN . ']';

        return self::without('/(?<!' . $other . ')[' . self::STROKES . ']++(?!' . $other . ')/u', $word);
    }

    /** $word is a run of letters, marks, digits and `_`. */
    private static function word(string $word): string
    {
        $letters = (string) \preg_replace('/[^\p{L}]++/u', '', $word);
        if (\preg_match('/^\p{Latin}+$/Du', $letters) === 1) {
            return self::without('/[^\x00-\x7e' . self::LATIN . ']/u', $word);
        }
        foreach (self::SCRIPTS as $script) {
            if (\preg_match('/^\p{' . $script . '}+$/Du', $letters) === 1) {
                return \preg_match('/^[' . self::LIKE_LATIN . ']+$/Du', $letters) === 1
                    ? self::escaped($word)
                    // Marks of the script's own; the Khmer two are invisible.
                    : self::without('/(?:(?=\p{L})\p{' . $script . '}(?:(?=[\p{Mn}\p{Mc}])[^\P{' . $script . '}\x{17B4}\x{17B5}]){0,' . self::MARKS . '})(*SKIP)(*FAIL)|[^\x00-\x7e]/u', $word);
            }
        }

        return self::escaped($word);
    }

    private static function without(string $pattern, string $word): string
    {
        return \preg_replace_callback($pattern, static fn (array $match): string => self::escaped($match[0]), $word) ?? self::escaped($word);
    }

    /** $text in ASCII, as JSON writes it. */
    private static function escaped(string $text): string
    {
        return (string) \preg_replace_callback(
            '/[^\x00-\x7e]/u',
            static fn (array $match): string => $match[0] === "\x7f" ? '\u007f' : \substr((string) \json_encode($match[0]), 1, -1),
            $text,
        );
    }
}
