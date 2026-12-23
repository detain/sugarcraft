<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixtureGuard;

final class ProtocolFixtureGuardTest extends TestCase
{
    /** @var array<string, int> */
    private array $offenders = [];

    private string|false $report = false;

    protected function setUp(): void
    {
        $this->offenders = ProtocolFixtureGuard::offenders();
        $this->report = \getenv('CANDY_CODE_SUITE_GUARD_REPORT');
        // The probes are no findings of the real run.
        \putenv('CANDY_CODE_SUITE_GUARD_REPORT');
    }

    protected function tearDown(): void
    {
        (new \ReflectionProperty(ProtocolFixtureGuard::class, 'offenders'))->setValue(null, $this->offenders);
        if ($this->report !== false) {
            \putenv('CANDY_CODE_SUITE_GUARD_REPORT=' . $this->report);
        }
    }

    public function testAPassedTestThatLeftItsFixtureIsNamedAndTheDirectoryGoes(): void
    {
        $dir = ProtocolFixture::new()->dir;
        $held = ProtocolFixture::new();

        ProtocolFixtureGuard::finished('probe::left');

        self::assertSame(2, ProtocolFixtureGuard::offenders()['probe::left'] ?? null);
        self::assertDirectoryDoesNotExist($dir, 'a fixture nobody holds any more');
        self::assertDirectoryDoesNotExist($held->dir, 'a fixture that is still held');
    }

    public function testAFailedTestsFixtureGoesWithoutAWordAndTheNextTestIsLookedAtAgain(): void
    {
        $dir = ProtocolFixture::new()->dir;

        ProtocolFixtureGuard::failed();
        ProtocolFixtureGuard::finished('probe::failed');

        self::assertDirectoryDoesNotExist($dir);
        self::assertArrayNotHasKey('probe::failed', ProtocolFixtureGuard::offenders());

        ProtocolFixture::new();
        ProtocolFixtureGuard::finished('probe::next');
        self::assertArrayHasKey('probe::next', ProtocolFixtureGuard::offenders());
    }

    public function testAFixtureThatWasTornDownIsNoFinding(): void
    {
        ProtocolFixture::new()->tearDown();

        ProtocolFixtureGuard::finished('probe::clean');

        self::assertArrayNotHasKey('probe::clean', ProtocolFixtureGuard::offenders());
    }
}
