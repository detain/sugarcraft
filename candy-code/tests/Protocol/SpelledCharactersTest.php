<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Protocol\Schema\SpelledCharacters;
use SugarCraft\Code\Tui\PermissionModal\LookAlikes;
use SugarCraft\Code\Tui\PermissionModal\PermissionText;
use SugarCraft\Code\Tui\PermissionModal\TextKind;

/**
 * The browser's permission card spells the characters the terminal's prompt
 * spells, from the list the protocol schema publishes.
 */
final class SpelledCharactersTest extends TestCase
{
    public function testTheRangesAreExactlyWhatTheTerminalSpells(): void
    {
        $ranges = SpelledCharacters::ranges();
        foreach ([0x00, 0x07, 0x0D, 0x1B, 0x7F, 0x85, 0xAD, 0x200B, 0x200D, 0x202E, 0x2028, 0x2060, 0x3164, 0xE000, 0xFE0F, 0xFEFF, 0xE0041, 0xF0000, 0x10FFFF] as $code) {
            self::assertTrue(self::isIn($ranges, $code), \sprintf('U+%04X is spelled', $code));
        }
        foreach ([0x09, 0x0A, 0x20, 0x41, 0xE9, 0x2014, 0x4E2D, 0xE002, 0x1F44D] as $code) {
            self::assertFalse(self::isIn($ranges, $code), \sprintf('U+%04X stands', $code));
        }

        $last = -2;
        foreach ($ranges as [$from, $to]) {
            self::assertGreaterThan($last + 1, $from, 'sorted, and neighbors joined');
            self::assertGreaterThanOrEqual($from, $to);
            foreach ([$from, $to] as $code) {
                self::assertNotSame(\mb_chr($code), PermissionText::visible(\mb_chr($code)));
            }
            $last = $to;
        }
    }

    public function testTheSchemaPublishesThemWithoutHoldingOne(): void
    {
        $spelled = ProtocolSchema::new()->document()['spelled'];

        self::assertSame(SpelledCharacters::ranges(), $spelled['ranges']);
        self::assertStringStartsWith('[\p{So}\u{203C}', $spelled['emoji']);
        foreach ($spelled['samples'] as $sample) {
            $text = \implode('', \array_map(\mb_chr(...), $sample['codes']));
            foreach (TextKind::cases() as $kind) {
                self::assertSame(PermissionText::visible($text, $kind), $sample[$kind->value]);
            }
        }
        self::assertSame(LookAlikes::LETTERS, \implode('', \array_map(\mb_chr(...), $spelled['lookAlikes']['letters'])));
        self::assertSame(LookAlikes::PUNCTUATION, \implode('', \array_map(\mb_chr(...), $spelled['lookAlikes']['punctuation'])));
        self::assertSame(0, \preg_match('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{E000}\x{F0000}-\x{10FFFF}]/u', ProtocolSchema::new()->json()));
    }

    /** @param list<array{int, int}> $ranges */
    private static function isIn(array $ranges, int $code): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($code >= $from && $code <= $to) {
                return true;
            }
        }

        return false;
    }
}
