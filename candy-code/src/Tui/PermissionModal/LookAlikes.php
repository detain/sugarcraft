<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

/**
 * The characters of a text that a reader takes for others: `ѕudo` with a
 * Cyrillic first letter, `rm –rf` with a dash that is no option, a full-width
 * semicolon, a space that does not separate words.
 *
 * Not every foreign letter. In prose one counts only inside a word that mixes
 * it with ASCII letters. In a command, a path or a name ({@see TextKind::Exact})
 * a word made of look-alikes alone counts too, because `сору` may be a
 * program's name; so a short Russian word like `как` is written out there,
 * while one with any letter of its own (`файл`) is read as what it is.
 * Punctuation and spaces count as well.
 *
 * The text of a file ({@see TextKind::Code}) is both. A word of look-alikes
 * alone is a word where its line has others of that kind, and punctuation is
 * where it touches such a letter.
 *
 * The browser's card goes by the same rule (`lib/lookAlikes.ts`): the two
 * lists reach it with the protocol, and samples of this class hold it to the
 * rest ({@see \SugarCraft\Code\Protocol\Schema\SpelledCharacters}).
 */
final class LookAlikes
{
    /** Letters drawn like ASCII ones: Cyrillic, Greek, Armenian. Not the whole Unicode list: what common fonts draw the same. */
    public const LETTERS = 'аеорсухѕіјԁԛԝһӏѵкАВЕКМНОРСТУХЅІЈԌԚԜҮ'
        . 'οναρικυχγωηΑΒΕΖΗΙΚΜΝΟΡΤΥΧϲϳϹϺ'
        . 'օոսցհզԼՕՍՏ';

    /** Punctuation taken for an ASCII one, apart from the dashes and quotes that have rules of their own. */
    public const PUNCTUATION = '‐‑‒−⁃﹣' // hyphen
        . '⁄∕⧸╱' // slash
        . '∖⧵⧹﹨' // backslash
        . '∣│ǀǁ❘￨' // pipe
        . '‘‛′‵ʹʼˈˊˋ´ꞌ＇' // single quote
        . '“”„‟″‶ʺ' // double quote
        . '∗⁎٭⋆' // star
        . '˜∼' // tilde
        . '‚' // comma
        . '։׃∶ː˸꞉' // colon
        . '․‧' // dot
        . 'ǃⵑ' // exclamation mark
        . '‹›⟨⟩˂˃' // angle brackets
        . '❨❩❲❳❴❵';

    /**
     * The letters above, and scripts whose capitals are drawn like Latin ones
     * nearly throughout: Cherokee, Lisu, Coptic, Deseret, Osage, Old Italic.
     * By their blocks: `\p{Coptic}` takes in the accents and marks a script
     * borrows as well, or not, by the version of PCRE.
     */
    private const LIKE_ASCII = '(?=\p{L})[' . self::LETTERS . '\x{13A0}-\x{13FF}\x{AB70}-\x{ABBF}\x{A4D0}-\x{A4FF}\x{11FB0}'
        . '\x{3E2}-\x{3EF}\x{2C80}-\x{2CFF}\x{10400}-\x{1044F}\x{104B0}-\x{104FF}\x{10300}-\x{1032F}]';

    /** Latin letters of their own that are drawn like ASCII ones: ı, ɑ, ɡ, small capitals. */
    private const LATIN = '\x{0131}\x{0237}\x{0250}-\x{02AF}\x{1D00}-\x{1D2B}\x{A730}\x{A731}\x{A78C}';

    /** A letter of another language, Latin ones with accents left out: they stand beside ASCII anyway. */
    private const OWN_LETTER = '[^\P{L}\p{Latin}]';

    private function __construct()
    {
    }

    /** $text, which is valid UTF-8, with each such character as `<U+XXXX>`. */
    public static function spelled(string $text, TextKind $kind): string
    {
        if (\preg_match('/[^\x00-\x7E]/', $text) !== 1) {
            return $text;
        }
        $found = self::letters($text, $kind);
        if ($kind !== TextKind::Prose) {
            $found += self::punctuation($text, $kind, $found);
        }
        \ksort($found);

        $shown = '';
        $from = 0;
        foreach ($found as $at => $character) {
            $shown .= \substr($text, $from, $at - $from) . \sprintf('<U+%04X>', \mb_ord($character, 'UTF-8'));
            $from = $at + \strlen($character);
        }

        return $shown . \substr($text, $from);
    }

    /** @return array<int, string> the letters to write out, by their byte offset */
    private static function letters(string $text, TextKind $kind): array
    {
        $found = [];
        $start = 0;
        foreach ($kind === TextKind::Code ? \explode("\n", $text) : [$text] as $line) {
            $foreign = $kind === TextKind::Code
                && \preg_match('/' . self::OWN_LETTER . '/u', (string) \preg_replace('/' . self::LIKE_ASCII . '/u', '', $line)) === 1;
            \preg_match_all('/[\p{L}\p{M}\p{N}_]+/u', $line, $words, \PREG_OFFSET_CAPTURE);
            foreach ($words[0] as [$word, $at]) {
                foreach (self::lettersOf($word, $foreign ? TextKind::Prose : $kind) as $offset => $letter) {
                    $found[$start + $at + $offset] = $letter;
                }
            }
            $start += \strlen($line) + 1;
        }

        return $found;
    }

    /** @return array<int, string> */
    private static function lettersOf(string $word, TextKind $kind): array
    {
        if (\preg_match('/[^\x00-\x7E]/', $word) !== 1) {
            return [];
        }
        $like = $kind === TextKind::Exact ? '(?:' . self::LIKE_ASCII . '|[' . self::LATIN . '])' : self::LIKE_ASCII;
        $mixed = \preg_match('/[A-Za-z]/', $word) === 1;
        if (!$mixed && ($kind === TextKind::Prose || \preg_match('/\p{L}/u', (string) \preg_replace('/' . $like . '/u', '', $word)) === 1)) {
            return [];
        }
        \preg_match_all('/' . $like . '/u', $word, $hits, \PREG_OFFSET_CAPTURE);

        return \array_column($hits[0], 0, 1);
    }

    /**
     * @param array<int, string> $letters
     *
     * @return array<int, string> the other characters to write out, by their byte offset
     */
    private static function punctuation(string $text, TextKind $kind, array $letters): array
    {
        $found = [];
        \preg_match_all('/[^\x00-\x7E]/u', $text, $characters, \PREG_OFFSET_CAPTURE);
        foreach ($characters[0] as [$character, $at]) {
            if (isset($letters[$at])) {
                continue;
            }
            $before = \preg_match('/.\z/us', self::lastBytes($text, $at), $match) === 1 ? $match[0] : '';
            $after = \preg_match('/\G./us', $text, $match, 0, $at + \strlen($character)) === 1 ? $match[0] : '';
            $inForeignText = $kind === TextKind::Code && \preg_match('/\p{M}/u', $character) !== 1
                && \preg_match('/' . self::OWN_LETTER . '/u', $before . $after) === 1;
            if (!$inForeignText && self::misleads($character, $before, $after)) {
                $found[$at] = $character;
            }
        }

        return $found;
    }

    /** The character that ends at byte $at of $text, with nothing cut in half before it. */
    private static function lastBytes(string $text, int $at): string
    {
        $from = $at;
        while ($from > 0 && (\ord($text[--$from]) & 0xC0) === 0x80) {
            // a continuation byte: its character starts further left
        }

        return \substr($text, $from, $at - $from);
    }

    private static function misleads(string $character, string $before, string $after): bool
    {
        if (\mb_strpos(self::PUNCTUATION, $character, 0, 'UTF-8') !== false || \preg_match('/\p{Zs}/u', $character) === 1) {
            return true;
        }
        // A variation selector and the keycap frame have their own rule.
        if (\in_array($character, ["\u{FE0E}", "\u{FE0F}", "\u{20E3}"], true)) {
            return false;
        }
        // An accent put on an ASCII character: `rm̲` is not `rm`.
        if (\preg_match('/\p{M}/u', $character) === 1) {
            return \preg_match('/[!-~]/', $before) === 1;
        }
        $betweenLetters = \preg_match('/^\p{L}\p{L}$/u', $before . $after) === 1;

        return match ($character) {
            // A dash between words is punctuation; anywhere else it is read as `-`.
            '–' => !($before === ' ' && $after === ' '),
            '—', '―' => !($before === ' ' && $after === ' ') && !$betweenLetters,
            '’' => !$betweenLetters,
            '…' => $before === '/' || $after === '/',
            default => self::isAsciiInDisguise($character),
        };
    }

    /** Whether an ASCII character, or a run of them, is what $character stands for. */
    private static function isAsciiInDisguise(string $character): bool
    {
        if (\preg_match('/[\p{So}‼⁉]/u', $character) === 1) {
            return false;
        }
        $plain = \Normalizer::normalize($character, \Normalizer::FORM_KC);

        return \is_string($plain) && $plain !== $character && \preg_match('/^[\x20-\x7E]+$/', $plain) === 1;
    }
}
