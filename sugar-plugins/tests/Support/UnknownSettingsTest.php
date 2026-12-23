<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Support\UnknownSettings;

final class UnknownSettingsTest extends TestCase
{
    private const KNOWN = [
        'enabled' => true,
        'access' => ['allowFrom' => true],
        'accounts' => ['*' => ['access' => ['allowFrom' => true]]],
    ];

    public function testKnownSettingsNameNothing(): void
    {
        self::assertSame([], UnknownSettings::names([], self::KNOWN));
        self::assertSame([], UnknownSettings::names([
            'enabled' => true,
            'access' => ['allowFrom' => ['jane', 'joe']],
            'accounts' => ['work' => ['access' => ['allowFrom' => []]]],
        ], self::KNOWN));
    }

    public function testUnknownKeysAreNamedAtEveryLevelWithoutTheirValues(): void
    {
        self::assertSame(['enable', 'access.allowForm'], UnknownSettings::names([
            'enable' => 'value-1',
            'access' => ['allowForm' => ['value-2' => 'value-3']],
        ], self::KNOWN));
    }

    /** The name an operator gave an account or a group is not a setting's name. */
    public function testAFreelyChosenKeyIsNotRepeated(): void
    {
        self::assertSame(['accounts.*.acces'], UnknownSettings::names([
            'accounts' => ['work' => ['acces' => 1], 'home' => ['acces' => 2]],
        ], self::KNOWN));
    }

    public function testASectionOfTheWrongTypeIsLeftToItsReader(): void
    {
        self::assertSame([], UnknownSettings::names(['access' => 'x', 'accounts' => null], self::KNOWN));
    }

    public function testANameCannotForgeALogLine(): void
    {
        self::assertSame(['a b'], UnknownSettings::names(["a\n\tb" => 1], self::KNOWN));
    }
}
