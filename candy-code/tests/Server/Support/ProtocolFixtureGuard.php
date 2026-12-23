<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server\Support;

use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Errored;
use PHPUnit\Event\Test\ErroredSubscriber;
use PHPUnit\Event\Test\Failed;
use PHPUnit\Event\Test\FailedSubscriber;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use SugarCraft\Code\Tests\Support\SuiteGuardReport;

/**
 * Removes a {@see ProtocolFixture} that a test left standing, and fails the
 * run, naming the test, when the test had passed.
 *
 * WHY: each fixture is a directory in the temp directory. Seven tests without
 * a tearDown left seven of them in every run, for weeks, and nothing said so.
 * Many tests tear their fixture down at the end of their body, which a failed
 * assertion never reaches: that is no mistake of the test, so it is cleaned up
 * without a word. Reported as {@see \SugarCraft\Code\Tests\Support\SuiteHomeSandboxGuard}
 * does it, since a finished test cannot be turned red.
 */
final class ProtocolFixtureGuard
{
    /** @var array<string, int> test id => fixtures it left */
    private static array $offenders = [];

    private static bool $installed = false;

    private static bool $testFailed = false;

    public static function install(): void
    {
        if (self::$installed) {
            return;
        }
        try {
            EventFacade::instance()->registerSubscribers(
                new class implements FailedSubscriber {
                    public function notify(Failed $event): void
                    {
                        ProtocolFixtureGuard::failed();
                    }
                },
                new class implements ErroredSubscriber {
                    public function notify(Errored $event): void
                    {
                        ProtocolFixtureGuard::failed();
                    }
                },
                new class implements FinishedSubscriber {
                    public function notify(Finished $event): void
                    {
                        ProtocolFixtureGuard::finished($event->test()->id());
                    }
                },
            );
        } catch (EventFacadeIsSealedException) {
            // ParaTest's parent: it only builds the suite, see SharedLoopResidueGuard.
            return;
        }
        self::$installed = true;

        $owner = \getmypid();
        \register_shutdown_function(static function () use ($owner): void {
            if (\getmypid() !== $owner || self::$offenders === []) {
                return;
            }
            $lines = '';
            foreach (self::$offenders as $id => $count) {
                $lines .= "  - {$id}: {$count}\n";
            }
            \fwrite(\STDERR, "\nProtocolFixtureGuard: these tests never tore their fixture down:\n" . $lines);
            exit(1);
        });
    }

    /** @internal subscriber entry point */
    public static function failed(): void
    {
        self::$testFailed = true;
    }

    /** @internal subscriber entry point */
    public static function finished(string $testId): void
    {
        $failed = self::$testFailed;
        self::$testFailed = false;
        // Most tests never load the fixture, and this must not do it for them.
        $left = \class_exists(ProtocolFixture::class, false) ? ProtocolFixture::tearDownStanding() : [];
        if ($left === [] || $failed) {
            return;
        }
        self::$offenders[$testId] = \count($left);
        SuiteGuardReport::add(\sprintf('ProtocolFixture: %s: %d never torn down', $testId, \count($left)));
    }

    /** @return array<string, int> */
    public static function offenders(): array
    {
        return self::$offenders;
    }
}
