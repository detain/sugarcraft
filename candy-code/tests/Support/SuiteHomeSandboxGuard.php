<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Event\EventFacadeIsSealedException;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\Test\Finished as TestFinished;
use PHPUnit\Event\Test\FinishedSubscriber as TestFinishedSubscriber;
use PHPUnit\Event\Test\PreparationStarted;
use PHPUnit\Event\Test\PreparationStartedSubscriber;
use PHPUnit\Event\TestSuite\Finished as SuiteFinished;
use PHPUnit\Event\TestSuite\FinishedSubscriber as SuiteFinishedSubscriber;

/**
 * Fails the run, naming the test, when a test leaves HOME changed, and when
 * anything appears under the launch home's `.candy-code`.
 *
 * WHY: `tests/bootstrap.php` pins HOME once. A tearDown that cleared HOME
 * instead of putting it back sent every later test of that process to the
 * passwd database's home, which is the developer's real one: exports, session
 * stores and workflow files of tests appeared there. Each file run alone was
 * clean, so only the order showed it.
 *
 * HOME is put back after each finding, so one test is named for its own leak
 * and the tests after it still run in the sandbox. Like
 * {@see SharedLoopResidueGuard} it cannot turn the test itself red: it reports
 * on stderr and ends the process with 1. Under ParaTest a worker's exit code
 * is not looked at, so findings also go to {@see SuiteGuardReport}, which
 * `scripts/paratest.sh` reads.
 */
final class SuiteHomeSandboxGuard
{
    /** @var array<string, string> test or suite id => what it left */
    private static array $offenders = [];

    private static bool $installed = false;

    /** @var array{0: string|false, 1: mixed} HOME in both spellings, before the running test */
    private static array $before = [false, null];

    /** @param string $sandbox the HOME that tests/bootstrap.php pinned */
    public static function install(string $sandbox, ?string $launchHome): void
    {
        if (self::$installed) {
            return;
        }
        self::$before = [$sandbox, $sandbox];

        try {
            EventFacade::instance()->registerSubscriber(new class implements PreparationStartedSubscriber {
                public function notify(PreparationStarted $event): void
                {
                    SuiteHomeSandboxGuard::started();
                }
            });
            EventFacade::instance()->registerSubscriber(new class implements TestFinishedSubscriber {
                public function notify(TestFinished $event): void
                {
                    SuiteHomeSandboxGuard::finished($event->test()->id());
                }
            });
            EventFacade::instance()->registerSubscriber(new class ($sandbox) implements SuiteFinishedSubscriber {
                public function __construct(private readonly string $sandbox) {}

                public function notify(SuiteFinished $event): void
                {
                    if ($event->testSuite()->isForTestClass()) {
                        SuiteHomeSandboxGuard::expect([$this->sandbox, $this->sandbox], $event->testSuite()->name());
                    }
                }
            });
        } catch (EventFacadeIsSealedException) {
            // ParaTest's parent: it only builds the suite, see SharedLoopResidueGuard.
            return;
        }
        self::$installed = true;

        // The developer's real home is in use by other programs; only a launch
        // home made for the run can tell what the suite wrote.
        $watched = $launchHome !== null && $launchHome !== '' && !self::isPasswdHome($launchHome)
            ? \rtrim($launchHome, '/') . '/.candy-code'
            : null;
        $known = $watched === null ? [] : self::filesUnder($watched);
        $owner = \getmypid();
        \register_shutdown_function(static function () use ($owner, $watched, $known): void {
            if (\getmypid() !== $owner) {
                return;
            }
            $new = $watched === null ? [] : \array_diff(self::filesUnder($watched), $known);
            if (self::$offenders === [] && $new === []) {
                return;
            }
            $lines = [];
            foreach (self::$offenders as $id => $what) {
                $lines[] = "  - {$id}: {$what}\n";
            }
            foreach ($new as $path) {
                $lines[] = "  - appeared in the launch home: {$path}\n";
            }
            \fwrite(\STDERR, "\nSuiteHomeSandbox: the suite did not keep to its own HOME:\n" . \implode('', $lines));
            exit(1);
        });
    }

    /** @internal subscriber entry point */
    public static function started(): void
    {
        self::$before = self::current();
    }

    /** @internal subscriber entry point */
    public static function finished(string $testId): void
    {
        self::expect(self::$before, $testId);
    }

    /**
     * @internal subscriber entry point
     *
     * @param array{0: string|false, 1: mixed} $wanted
     */
    public static function expect(array $wanted, string $id): void
    {
        $now = self::current();
        if ($now === $wanted) {
            return;
        }
        $what = \sprintf(
            'left HOME as %s in the environment and %s in $_SERVER',
            \var_export($now[0] === false ? null : $now[0], true),
            \var_export($now[1], true),
        );
        self::$offenders[$id] = $what;
        SuiteGuardReport::add("HOME: {$id}: {$what}");

        $wanted[0] === false ? \putenv('HOME') : \putenv('HOME=' . $wanted[0]);
        if ($wanted[1] === null) {
            unset($_SERVER['HOME']);
        } else {
            $_SERVER['HOME'] = $wanted[1];
        }
    }

    /** @return array<string, string> */
    public static function offenders(): array
    {
        return self::$offenders;
    }

    /** @return list<string> every file and link below $dir, without following links */
    public static function filesUnder(string $dir): array
    {
        $found = [];
        $stack = [$dir];
        while ($stack !== []) {
            $at = \array_pop($stack);
            foreach (@\scandir($at) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $at . '/' . $name;
                if (\is_dir($path) && !\is_link($path)) {
                    $stack[] = $path;
                } else {
                    $found[] = $path;
                }
            }
        }
        \sort($found);

        return $found;
    }

    /** @return array{0: string|false, 1: mixed} */
    private static function current(): array
    {
        return [\getenv('HOME'), $_SERVER['HOME'] ?? null];
    }

    private static function isPasswdHome(string $home): bool
    {
        if (!\function_exists('posix_getpwuid') || !\function_exists('posix_geteuid')) {
            return true;
        }
        $entry = @\posix_getpwuid(\posix_geteuid());
        $real = \is_array($entry) ? \realpath($entry['dir']) : false;

        return $real === false || \realpath($home) === $real;
    }
}
