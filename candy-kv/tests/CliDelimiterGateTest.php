<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Kv\Cli\ArgParser;

/**
 * candy-kv-047 structural gate-parity pin: the attached `-dX` and separated
 * `-d X` spellings clear ONE delimiter rule — exactly one visible character.
 * Before this step the separated arm accepted any token raw (multi-char,
 * ESC, BEL, NUL, newline) while the printer emits the delimiter UNTOUCHED
 * (help contract), so control bytes reached the caller's terminal through
 * the one column that never scrubs. Same input, same verdict, both doors.
 *
 * The refuse shape is deliberate: silently sanitizing an operator's field
 * separator is its own defect class, so the no-silent-failures law answers
 * a bad value with exit 2 (via InvalidArgumentException in the parser).
 */
final class CliDelimiterGateTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: bool}> candidate => must-accept
     */
    public static function delimiterCandidates(): array
    {
        return [
            'pipe' => ['|', true],
            'colon' => [':', true],
            'bare dash (kv-036 exemption)' => ['-', true],
            'comma space is two characters' => [', ', false],
            'two letters' => ['XY', false],
            'single multibyte e-acute' => ['é', true],
            'single multibyte check' => ['✓', true],
            'ESC' => ["\x1b", false],
            'BEL' => ["\x07", false],
            'NUL' => ["\x00", false],
            'newline' => ["\n", false],
            'tab' => ["\t", false],
            'DEL' => ["\x7f", false],
            'C1 U+0080' => ["\xC2\x80", false],
            'invalid UTF-8' => ["\xFF", false],
        ];
    }

    #[DataProvider('delimiterCandidates')]
    public function testBothSpellingsReachTheSameVerdict(string $delimiter, bool $acceptable): void
    {
        $attached = self::verdict(static fn (): array => ArgParser::list(['candy-kv', 'list', '-d' . $delimiter], 2));
        $separated = self::verdict(static fn (): array => ArgParser::list(['candy-kv', 'list', '-d', $delimiter], 2));

        $this->assertSame(
            $attached[0],
            $separated[0],
            'the two -d spellings must never disagree on what is a delimiter'
        );
        $this->assertSame($acceptable, $attached[0], 'the shared rule is exactly-one-visible-character');
        if ($acceptable) {
            $this->assertSame($delimiter, $attached[1], 'an accepted delimiter survives parsing byte-exact');
            $this->assertSame($delimiter, $separated[1], 'an accepted delimiter survives parsing byte-exact');
        }
    }

    public function testRefusalsEchoTheTokenScrubbed(): void
    {
        // kv-004 echo law at the new door: a refusal naming a control byte
        // must not itself write that byte into the terminal.
        foreach (["\x1b", "\x07", "\x00", "\n", "\t"] as $control) {
            try {
                ArgParser::list(['candy-kv', 'list', '-d', $control], 2);
                $this->fail('a control byte is not a delimiter');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('single visible character', $e->getMessage());
                $this->assertStringNotContainsString($control, $e->getMessage(), 'the echoed token is argv bytes — scrubbed on construction');
            }
        }
    }

    public function testRefusalNamesTheRouteToTheTabDefault(): void
    {
        // The tab itself is now refused as a delimiter (it is invisible on
        // the command line); the message must point at the documented door.
        try {
            ArgParser::list(['candy-kv', 'list', '-d', "\t"], 2);
            $this->fail('tab must refuse as an invisible delimiter');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Omit -d for the tab default.', $e->getMessage());
        }
    }

    /**
     * @return array{0: bool, 1: string|null} [accepted, delimiter-or-null]
     */
    private static function verdict(callable $parse): array
    {
        try {
            return [true, $parse()['delimiter']];
        } catch (\InvalidArgumentException) {
            return [false, null];
        }
    }
}
