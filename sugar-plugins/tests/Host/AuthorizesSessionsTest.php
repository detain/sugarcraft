<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Host\AuthorizesSessions;
use SugarCraft\Plugins\Host\HostServices;

/** The interface a plugin with access control relies on, and that a host without it is still a host. */
final class AuthorizesSessionsTest extends TestCase
{
    public function testAHostWithoutItIsRecognizable(): void
    {
        self::assertTrue((new \ReflectionClass(AuthorizesSessions::class))->isSubclassOf(HostServices::class));
        self::assertFalse((new \ReflectionClass(HostServices::class))->hasMethod('authorizeSession'));
    }

    #[TestWith(['sendTurn'])]
    #[TestWith(['execCommand'])]
    #[TestWith(['respondPermission'])]
    #[TestWith(['cancelSession'])]
    public function testWhoeverIsActedForComesLastAndIsNobodyByDefault(string $method): void
    {
        $parameters = (new \ReflectionMethod(AuthorizesSessions::class, $method))->getParameters();
        $last = $parameters[\count($parameters) - 1];

        self::assertSame('authorizationId', $last->getName());
        self::assertSame('?string', (string) $last->getType());
        self::assertNull($last->getDefaultValue());
    }

    public function testTheRefusalKindsAreTheOnesOfTheWire(): void
    {
        self::assertSame(
            ['authorization_required', 'authorization_unknown', 'authorization_denied'],
            [AuthorizesSessions::REQUIRED, AuthorizesSessions::UNKNOWN, AuthorizesSessions::DENIED],
        );
    }
}
