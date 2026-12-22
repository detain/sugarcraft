<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support\Directories;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Server\Workspace\AnsweringDirectories;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\Code\Support\Directories\DirectoryReads;
use SugarCraft\Code\Support\Directories\DirectoryRound;
use SugarCraft\Code\Support\ForkedWork;
use SugarCraft\Code\Tests\Support\AwaitsForkedWorkTrait;

/**
 * Asking about directories in a child ({@see DirectoryReads}, and
 * {@see DirectoryRound} for several): what answers is answered, what does not
 * is reported slow. A directory that hangs is one whose child sleeps.
 */
final class DirectoryReadsTest extends TestCase
{
    use AwaitsForkedWorkTrait;

    protected function setUp(): void
    {
        DirectoryReads::beforeLookForTesting(static function (string $path): void {
            while (\str_contains($path, 'dead')) {
                \sleep(60);
            }
        });
    }

    protected function tearDown(): void
    {
        DirectoryReads::beforeLookForTesting(null);
    }

    public function testAnAnswerAndARefusalComeBackFromTheChild(): void
    {
        self::assertSame(['a' => 1], self::settled(DirectoryReads::one('/x', static fn (): array => ['a' => 1])));

        $refused = self::settled(DirectoryReads::one('/x', static fn (): never => throw new DirectoryBrowserException(DirectoryBrowserException::REASON_NOT_FOUND, 'no such place')));
        self::assertInstanceOf(DirectoryBrowserException::class, $refused);
        self::assertSame([DirectoryBrowserException::REASON_NOT_FOUND, 'no such place'], [$refused->reason, $refused->getMessage()]);
    }

    public function testADirectoryThatDoesNotAnswerIsSlowAndNotAskedAgainMeanwhile(): void
    {
        $started = ForkedWork::started();
        $again = null;
        $answer = DirectoryReads::one('/dead/x', static fn (): bool => true, 0.2);
        $answer->catch(static function () use (&$again): void {
            self::assertSame(1, DirectoryReads::stuck());
            DirectoryReads::one('/dead/x', static fn (): bool => true)->catch(static function (\Throwable $e) use (&$again): void {
                $again = $e;
            });
        });
        $slow = self::settled($answer);

        self::assertInstanceOf(DirectoryBrowserException::class, $slow);
        self::assertSame(DirectoryBrowserException::REASON_SLOW, $slow->reason);
        self::assertStringContainsString('/dead/x', $slow->getMessage());
        self::assertInstanceOf(DirectoryBrowserException::class, $again);
        self::assertSame(1, ForkedWork::started() - $started, 'its child is still there, so no second one waits beside it');
        self::assertSame(0, DirectoryReads::stuck(), 'and once that is gone the directory may be asked about again');
    }

    public function testOneOfSeveralThatDoesNotAnswerIsLeftOutAndItsNeighborsAskedLast(): void
    {
        $order = \tempnam(\sys_get_temp_dir(), 'crush-reads-');
        self::assertIsString($order);
        try {
            $paths = ['/a', '/mnt/dead', '/mnt/beside', '/b'];
            $found = self::settled(DirectoryReads::each($paths, static function (string $path) use ($order): string {
                \file_put_contents($order, $path . ' ', \FILE_APPEND);

                return \strtoupper($path);
            }, static fn (array $answers): bool => false));

            self::assertSame([0 => '/A', 2 => '/MNT/BESIDE', 3 => '/B'], $found);
            self::assertSame('/a /b /mnt/beside ', \file_get_contents($order));
        } finally {
            \unlink($order);
        }
    }

    public function testItStopsAskingOnceThereAreEnough(): void
    {
        self::assertSame(
            ['/a', '/b'],
            self::settled(DirectoryReads::each(['/a', '/b', '/dead'], static fn (string $path): string => $path, static fn (array $answers): bool => \count($answers) === 2)),
        );
        self::assertSame([], self::settled(DirectoryReads::each([], static fn (): bool => true, static fn (): bool => false)));
    }

    /** The gateway looks at a directory itself only after a child has, and asks again after a while. */
    public function testADirectoryIsAskedAboutOnceAndItsRequestsKeepTheirOrder(): void
    {
        $now = 100.0;
        $directories = AnsweringDirectories::new(static function () use (&$now): float {
            return $now;
        });
        $started = ForkedWork::started();
        $order = [];
        foreach ([1, 2, 3] as $i) {
            $directories->ask('/some/where')?->then(static function () use (&$order, $i): void {
                $order[] = $i;
            });
        }
        self::awaitForkedWork();
        self::assertSame([1, 2, 3], $order);
        self::assertSame(1, ForkedWork::started() - $started);
        self::assertNull($directories->ask('/some/where'), 'it answered, though nothing is there');

        $now += AnsweringDirectories::TTL_SECONDS;
        self::assertNotNull($directories->ask('/some/where'));
        self::awaitForkedWork();
    }

    /** What $promise settled with, value or reason, once every child is gone. */
    private static function settled(PromiseInterface $promise): mixed
    {
        $outcome = null;
        $keep = static function (mixed $value) use (&$outcome): void {
            $outcome = $value;
        };
        $promise->then($keep, $keep);
        self::awaitForkedWork();

        return $outcome;
    }
}
