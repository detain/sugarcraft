<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Log\Rotator;

/**
 * @covers \SugarCraft\Log\Rotator
 */
final class RotatorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/sugar-log-rotator-' . \getmypid() . '-' . \spl_object_id($this);
        \mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }

        @\rmdir($this->dir);
    }

    private function path(string $name = 'app.log'): string
    {
        return $this->dir . '/' . $name;
    }

    private function write(string $path, string $bytes): void
    {
        \file_put_contents($path, $bytes);
        \clearstatcache(true, $path);
    }

    public function testNewKeepsItsBounds(): void
    {
        $rotator = Rotator::new(1024, 3);

        self::assertSame(1024, $rotator->maxBytes());
        self::assertSame(3, $rotator->keep());
    }

    public function testKeepDefaultsToOne(): void
    {
        self::assertSame(1, Rotator::new(10)->keep());
    }

    public function testNewRefusesNonPositiveByteBound(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('rotation byte bound must be greater than zero; got 0');

        Rotator::new(0);
    }

    public function testNewRefusesNegativeKeep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('rotated generations to keep must be zero or more; got -1');

        Rotator::new(10, -1);
    }

    public function testWithMaxBytesReturnsANewInstanceAndRevalidates(): void
    {
        $rotator = Rotator::new(100, 2);
        $wider = $rotator->withMaxBytes(200);

        self::assertNotSame($rotator, $wider);
        self::assertSame(100, $rotator->maxBytes());
        self::assertSame(200, $wider->maxBytes());
        self::assertSame(2, $wider->keep(), 'the untouched knob must carry over');

        try {
            $rotator->withMaxBytes(-5);
            self::fail('withMaxBytes must revalidate through new()');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('got -5', $e->getMessage());
        }
    }

    public function testWithKeepReturnsANewInstanceAndRevalidates(): void
    {
        $rotator = Rotator::new(100, 2);
        $kept = $rotator->withKeep(5);

        self::assertNotSame($rotator, $kept);
        self::assertSame(100, $kept->maxBytes());
        self::assertSame(5, $kept->keep());

        $this->expectException(\InvalidArgumentException::class);
        $rotator->withKeep(-1);
    }

    public function testShouldRotateTripsAtTheBoundAndNotBelow(): void
    {
        $rotator = Rotator::new(10);

        self::assertFalse($rotator->shouldRotate(9));
        self::assertTrue($rotator->shouldRotate(10), 'the bound is reached, not overshot, when it trips');
        self::assertTrue($rotator->shouldRotate(11));
    }

    public function testGenerationPathSpellsTheClassicScheme(): void
    {
        self::assertSame('/tmp/app.log.1', Rotator::generationPath('/tmp/app.log', 1));
        self::assertSame('/tmp/app.log.2', Rotator::generationPath('/tmp/app.log', 2));
    }

    public function testRotateMovesTheCurrentFileIntoGenerationOne(): void
    {
        $path = $this->path();
        $this->write($path, 'first bytes');

        Rotator::new(10)->rotate($path);

        self::assertFileDoesNotExist($path, 'the current name is vacated by the rename');
        self::assertStringEqualsFile(Rotator::generationPath($path, 1), 'first bytes');
    }

    public function testRotateShiftsTheKeptChainDownOneGeneration(): void
    {
        $path = $this->path();
        $this->write($path, 'gen-now');
        $this->write(Rotator::generationPath($path, 1), 'gen-1');
        $this->write(Rotator::generationPath($path, 2), 'gen-2');

        Rotator::new(1, 3)->rotate($path);

        self::assertStringEqualsFile(Rotator::generationPath($path, 1), 'gen-now');
        self::assertStringEqualsFile(Rotator::generationPath($path, 2), 'gen-1');
        self::assertStringEqualsFile(Rotator::generationPath($path, 3), 'gen-2');
    }

    public function testRotateDropsTheGenerationThatFallsOffTheEnd(): void
    {
        $path = $this->path();
        $this->write($path, 'now');
        $this->write(Rotator::generationPath($path, 1), 'one');
        $this->write(Rotator::generationPath($path, 2), 'two');

        Rotator::new(1, 2)->rotate($path);

        self::assertStringEqualsFile(Rotator::generationPath($path, 1), 'now');
        self::assertStringEqualsFile(Rotator::generationPath($path, 2), 'one');
        self::assertFileDoesNotExist(Rotator::generationPath($path, 3), 'keep is a ceiling: .2 fell off, .3 never appears');
    }

    public function testRotateWithKeepOneOverwritesOnlyGenerationOne(): void
    {
        $path = $this->path();
        $this->write($path, 'second');
        $this->write(Rotator::generationPath($path, 1), 'first');

        Rotator::new(1, 1)->rotate($path);

        self::assertStringEqualsFile(Rotator::generationPath($path, 1), 'second');
    }

    public function testRotateWithKeepZeroTruncatesInPlaceUnderTheSameInode(): void
    {
        $path = $this->path();
        $this->write($path, 'filler bytes here');
        $inode = (int) \stat($path)['ino'];

        Rotator::new(1, 0)->rotate($path);

        self::assertSame(0, \filesize($path));
        self::assertSame($inode, \stat($path)['ino'], 'keep 0 truncates: the current file is never renamed');
        self::assertFileDoesNotExist(Rotator::generationPath($path, 1));
    }

    public function testRotateOfAMissingPathIsASilentNoOp(): void
    {
        $path = $this->path('absent.log');

        Rotator::new(10, 2)->rotate($path);

        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist(Rotator::generationPath($path, 1));
    }

    public function testRotateReportsAFailedRenameAsRuntimeError(): void
    {
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory write permissions; the failure cannot be provoked here');
        }

        $path = $this->path();
        $this->write($path, 'bytes');
        \chmod($this->dir, 0500);

        try {
            Rotator::new(1)->rotate($path);
            self::fail('the rename must report the permission failure');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($path, $e->getMessage());
        } finally {
            \chmod($this->dir, 0700);
        }
    }
}
