<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\RepeatedKey;

final class RepeatedKeyTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function documents(): iterable
    {
        yield 'empty' => ['{}', null];
        yield 'different' => ['{"a":1,"b":{"a":1},"c":[{"a":1},{"a":2}]}', null];
        yield 'equal values' => ['{"a":"a","b":"a","c":["a","a"]}', null];
        yield 'case' => ['{"a":1,"A":1}', null];
        yield 'digits' => ['{"1":0,"01":0,"1.0":0,"":0}', null];
        yield 'text that looks like keys' => ['{"a":"\",\"a\":{[","b":"\\\\","c":"}],"}', null];
        yield 'top' => ['{"a":1,"a":1}', 'a'];
        yield 'spaces' => ["{ \"a\" : 1 ,\n\t\"a\" : 1 }", 'a'];
        yield 'after an object' => ['{"a":{"b":[1,{}]},"b":[],"a":0}', 'a'];
        yield 'in an object' => ['{"a":{"b":1,"c":2,"b":3}}', 'a.b'];
        yield 'in a list' => ['{"a":[0,[1,2],{"b":[],"b":[]}]}', 'a[2].b'];
        yield 'escaped letter' => ['{"a":1,"\u0061":1}', 'a'];
        yield 'escaped slash' => ['{"x\/y":1,"x/y":1}', '(unprintable key)'];
        yield 'escaped quote and backslash' => ['{"\"\\\\":1,"\u0022\u005c":1}', '(unprintable key)'];
        yield 'letters outside ASCII' => ["{\"\u{e4}\":1,\"\\u00e4\":1}", '(unprintable key)'];
        yield 'pair of surrogates' => ["{\"\u{1F600}\":1,\"\\ud83d\\ude00\":1}", '(unprintable key)'];
        yield 'number as key' => ['{"1":0,"1":0}', '1'];
        yield 'empty key' => ['{"":0,"":0}', '(unprintable key)'];
        yield 'list at the top' => ['[{"a":1,"a":1}]', '[0].a'];
    }

    #[DataProvider('documents')]
    public function testFindsAKeyThatAnObjectHasTwice(string $json, ?string $path): void
    {
        self::assertNotNull(\json_decode($json, true), 'the document must be valid');
        self::assertSame($path, RepeatedKey::find($json));
    }

    public function testLooksOnlyWhereItIsAskedTo(): void
    {
        $within = ['ours', 'part'];

        self::assertNull(RepeatedKey::find('{"a":1,"a":1,"b":{"part":1,"part":1},"ours":{"x":1,"x":1}}', $within));
        self::assertSame('ours', RepeatedKey::find('{"ours":1,"ours":1}', $within));
        self::assertSame('ours.part', RepeatedKey::find('{"ours":{"part":1,"part":1}}', $within));
        self::assertSame('ours.part.x[1].y', RepeatedKey::find('{"a":1,"a":1,"ours":{"part":{"x":[0,{"y":1,"y":1}]}}}', $within));
    }

    public function testReadsALargeDocumentInOnePass(): void
    {
        // Large enough that work growing with the square of the size would not end in time,
        // and that a list of all tokens would not fit into the memory allowed here.
        $keys = \implode(',', \array_map(static fn (int $i): string => "\"k{$i}\":\"\\\\\\\"{$i}\"", \range(1, 40_000)));
        $json = '{"a":[' . \str_repeat('0,', 400_000) . '0],"b":{' . $keys . '}}';
        $before = \memory_get_usage();
        \memory_reset_peak_usage();

        self::assertNull(RepeatedKey::find($json));
        self::assertLessThan(16 * 1024 * 1024, \memory_get_peak_usage() - $before);
    }
}
