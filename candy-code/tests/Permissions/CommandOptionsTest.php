<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\CommandOptions;
use SugarCraft\Code\Permissions\ReadOnlyOptions;
use SugarCraft\Code\Permissions\ReadTargets;

/**
 * The reading of a command's words the read-only judgement rests on: which are
 * options, which are values, which are files.
 */
final class CommandOptionsTest extends TestCase
{
    private const SPEC = [
        'flags' => 'ab', 'valued' => 'v', 'optional' => 'o', 'next' => 'L', 'digits' => true,
        'long' => 'all', 'longValued' => 'value', 'longOptional' => 'color',
    ];

    public function testOptionsTheirValuesAndTheOperandsAreToldApart(): void
    {
        $read = CommandOptions::read(['-abv1', 'x', '-v', '-a', '-o', 'y', '-ored', '-L2', '-aL', '3', '-5', '-'], self::SPEC);

        self::assertNotNull($read);
        self::assertSame(['x', 'y', '-'], $read->operands);
        self::assertSame(['1', '-a'], $read->values('v'));
        self::assertSame(['red'], $read->values('o'), 'an optional value is only ever the rest of its word');
        self::assertSame(['2', '3'], $read->values('L'));
        self::assertTrue($read->has('b', 'zzz'));
        self::assertFalse($read->has('zzz'));
    }

    public function testLongOptionsAndTheEndOfOptions(): void
    {
        $read = CommandOptions::read(['--all', '--value', '--all', '--value=1', '--color', '--color=auto', '--', '--all', '-z'], self::SPEC);

        self::assertNotNull($read);
        self::assertSame(['--all', '-z'], $read->operands);
        self::assertSame(['--all', '1'], $read->values('value'));
        self::assertSame(['auto'], $read->values('color'));
    }

    public function testAnythingOffTheListMakesTheReadingNull(): void
    {
        foreach ([['-z'], ['-az'], ['--al'], ['--all=1'], ['--other'], ['--value'], ['-v'], ['-Lo', '2'], ['--=x']] as $args) {
            self::assertNull(CommandOptions::read($args, self::SPEC), implode(' ', $args));
        }
    }

    public function testFindNamesItsStartingPointsAndTheFilesItComparesWith(): void
    {
        self::assertSame(['src', 'tests', 'ref'], ReadOnlyOptions::findPaths(['-L', 'src', 'tests', '-name', '-delete', '-newer', 'ref', '-size', '-1k']));
        self::assertSame([], ReadOnlyOptions::findPaths([]));
        self::assertNull(ReadOnlyOptions::findPaths(['.', '-delete']));
        self::assertNull(ReadOnlyOptions::findPaths(['.', '-name']));
    }

    public function testBracesBecomeTheWordsBashMakesOfThem(): void
    {
        self::assertSame(['a/x', 'b/x', '/x'], ReadTargets::expandBraces('{a,b,}/x'));
        self::assertSame(['a1c', 'a1d', 'a2c', 'a2d'], self::sorted(ReadTargets::expandBraces('a{1,2}{c,d}')));
        self::assertSame(['f1', 'f9'], ReadTargets::expandBraces('f{1..9}'), 'the ends of a sequence stand for the rest');
        self::assertSame(['a{2}'], ReadTargets::expandBraces('a{2}'), 'bash leaves a single word in braces alone');
        self::assertNull(ReadTargets::expandBraces('{a,{b,c}}'));
        self::assertNull(ReadTargets::expandBraces(str_repeat('{a,b}', 9)), 'too many to judge');
    }

    /**
     * @param list<string>|null $words
     *
     * @return list<string>
     */
    private static function sorted(?array $words): array
    {
        $words ??= [];
        sort($words);

        return $words;
    }
}
