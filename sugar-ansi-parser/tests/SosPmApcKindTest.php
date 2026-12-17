<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use SugarCraft\AnsiParser\Parser\DebugHandler;
use SugarCraft\AnsiParser\Parser\Handler;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Parser\SosPmApcKind;
use PHPUnit\Framework\TestCase;

final class SosPmApcKindTest extends TestCase
{
    public function testAllKindsHaveStringValues(): void
    {
        foreach (SosPmApcKind::cases() as $case) {
            $this->assertIsString($case->value);
        }
    }

    public function testAllKindValuesAreUnique(): void
    {
        $values = array_map(fn (SosPmApcKind $k) => $k->value, SosPmApcKind::cases());
        $this->assertSame(count($values), count(array_unique($values)), 'SosPmApcKind values must be unique');
    }

    /**
     * The acceptance pins (finding sugar-ansi-parser-029): the enum carries
     * EXACTLY the historical lowercase strings, so no row type or filter key
     * ever churns.
     */
    public function testCaseValuesAreExactlyTheHistoricalStrings(): void
    {
        $this->assertSame('sos', SosPmApcKind::Sos->value);
        $this->assertSame('pm', SosPmApcKind::Pm->value);
        $this->assertSame('apc', SosPmApcKind::Apc->value);
    }

    public function testKindCountIs3(): void
    {
        $this->assertCount(3, SosPmApcKind::cases());
    }

    public function testTryFromReturnsNullForInvalidValue(): void
    {
        // The typo the finding names: 'APC' was a magic string that compiled
        // and only mis-filtered at debug time; as an enum value it refuses.
        $this->assertNull(SosPmApcKind::tryFrom('APC'));
        $this->assertNull(SosPmApcKind::tryFrom('nope'));
        $this->assertNull(SosPmApcKind::tryFrom(''));
    }

    public function testTryFromReturnsCaseForValidValue(): void
    {
        $this->assertSame(SosPmApcKind::Sos, SosPmApcKind::tryFrom('sos'));
        $this->assertSame(SosPmApcKind::Pm, SosPmApcKind::tryFrom('pm'));
        $this->assertSame(SosPmApcKind::Apc, SosPmApcKind::tryFrom('apc'));
    }

    /**
     * @dataProvider kindCaseProvider
     */
    public function testKindFromValueRoundTrips(SosPmApcKind $expected): void
    {
        $this->assertSame($expected, SosPmApcKind::from($expected->value));
    }

    /**
     * @return list<array{SosPmApcKind}>
     */
    public static function kindCaseProvider(): array
    {
        return array_map(fn (SosPmApcKind $k) => [$k], SosPmApcKind::cases());
    }

    public function testWireFoldsBothSpellingsToTheRowKey(): void
    {
        $this->assertSame('apc', SosPmApcKind::wire(SosPmApcKind::Apc));
        $this->assertSame('apc', SosPmApcKind::wire('apc'));
    }

    public function testParserMintsTheEnumAtItsOriginSites(): void
    {
        // The origin normalisation is load-bearing: a Handler declaring the
        // union must RECEIVE the enum case from a feed, not a bare string,
        // or the typed vocabulary never reaches its consumers.
        $seen = new class implements Handler {
            /** @var list<array{0: string|SosPmApcKind, 1: string}> */
            public array $calls = [];
            public function printChar(string $rune): void {}
            public function execute(int $byte): void {}
            public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void {}
            public function escDispatch(int $final, int $intermediate): void {}
            public function oscDispatch(string $data): void {}
            public function dcsDispatch(int $final, array $params, int $prefix, int $intermediate, string $data): void {}
            public function sosPmApcDispatch(string|SosPmApcKind $kind, string $data): void
            {
                $this->calls[] = [$kind, $data];
            }
        };

        $parser = new Parser($seen);
        $parser->feed("\x98a\x9c"); // C1 SOS introducer, C1 ST terminator
        $parser->feed("\x9eb\x9c"); // C1 PM
        $parser->feed("\x9fc\x9c"); // C1 APC

        $this->assertCount(3, $seen->calls);
        $this->assertSame(SosPmApcKind::Sos, $seen->calls[0][0], 'a fed SOS must dispatch the Sos case');
        $this->assertSame('a', $seen->calls[0][1]);
        $this->assertSame(SosPmApcKind::Pm, $seen->calls[1][0], 'a fed PM must dispatch the Pm case');
        $this->assertSame('b', $seen->calls[1][1]);
        $this->assertSame(SosPmApcKind::Apc, $seen->calls[2][0], 'a fed APC must dispatch the Apc case');
        $this->assertSame('c', $seen->calls[2][1]);
    }

    public function testDebugRowsPublishTheLowercaseKeyForEitherSpelling(): void
    {
        // BC door: the historical string call and the enum call must land the
        // same row type, so filter('sos') fixtures keep working untouched.
        $handler = new DebugHandler();
        $handler->sosPmApcDispatch('sos', 'string spelling');
        $handler->sosPmApcDispatch(SosPmApcKind::Pm, 'enum spelling');

        $log = $handler->log;
        $this->assertSame('sos', $log[0]['type']);
        $this->assertSame('string spelling', $log[0]['detail']);
        $this->assertSame('pm', $log[1]['type']);
        $this->assertSame('enum spelling', $log[1]['detail']);
        $this->assertCount(1, $handler->filter('sos'));
        $this->assertCount(1, $handler->filter('pm'));
    }

    /**
     * @dataProvider feedKindProvider
     */
    public function testFedSequenceLandsALowercaseRowKey(string $stream, string $expectedType): void
    {
        $handler = new DebugHandler();
        (new Parser($handler))->feed($stream);

        $this->assertCount(1, $handler->filter($expectedType), "fed stream must key its row '$expectedType'");
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function feedKindProvider(): array
    {
        return [
            'esc sos' => ["\x1bXdata\x1b\\", 'sos'],
            'esc pm' => ["\x1b^data\x1b\\", 'pm'],
            'esc apc' => ["\x1b_data\x1b\\", 'apc'],
            'c1 sos' => ["\x98data\x9c", 'sos'],
            'c1 pm' => ["\x9edata\x9c", 'pm'],
            'c1 apc' => ["\x9fdata\x9c", 'apc'],
        ];
    }
}
