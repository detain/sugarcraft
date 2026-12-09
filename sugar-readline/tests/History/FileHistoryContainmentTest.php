<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Readline\History\FileHistory;

/**
 * Containment jail for FileHistory (P2-10, merged from the sugar-quickpick
 * FileHistory copy before that copy was deleted per the one-copy-kept ruling).
 *
 * With a baseDir every refusal happens BEFORE the first touch: a missing
 * base, a path resolving above the base, a missing intermediate directory,
 * and a symlinked leaf are all rejected, and no victim file is ever created
 * or rewritten through them.
 */
final class FileHistoryContainmentTest extends TestCase
{
    private string $root;
    private string $baseDir;
    private string $outsideDir;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/sugar_rl_contain_' . \uniqid();
        $this->baseDir = $this->root . '/base';
        $this->outsideDir = $this->root . '/outside';
        mkdir($this->root, 0700);
        mkdir($this->baseDir, 0700);
        mkdir($this->outsideDir, 0700);
    }

    protected function tearDown(): void
    {
        foreach ([$this->baseDir, $this->outsideDir, $this->root] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*') ?: [] as $entry) {
                @unlink($entry);
            }
            @rmdir($dir);
        }
    }

    public function testRelativeNameLandsInsideTheBaseAndRoundTrips(): void
    {
        $history = new FileHistory('jail.jsonl', baseDir: $this->baseDir);

        self::assertSame($this->baseDir . '/jail.jsonl', $history->path());
        $history->push('keep-me');

        $reopened = new FileHistory('jail.jsonl', baseDir: $this->baseDir);
        self::assertSame(['keep-me'], $reopened->entries());
    }

    public function testAbsoluteInsideBaseIsAccepted(): void
    {
        $history = new FileHistory($this->baseDir . '/abs.jsonl', baseDir: $this->baseDir);

        self::assertSame($this->baseDir . '/abs.jsonl', $history->path());
    }

    public function testRelativeParentEscapeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('escapes its base directory');

        new FileHistory('../outside/evil.jsonl', baseDir: $this->baseDir);
    }

    public function testAbsoluteOutsideBaseIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('escapes its base directory');

        new FileHistory($this->outsideDir . '/evil.jsonl', baseDir: $this->baseDir);
    }

    public function testMissingBaseDirectoryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('base directory does not exist');

        new FileHistory('hist.jsonl', baseDir: $this->root . '/no-such-base');
    }

    public function testMissingIntermediateDirectoryIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('escapes its base directory');

        new FileHistory('sub2/hist.jsonl', baseDir: $this->baseDir);
    }

    public function testSymlinkLeafIsRefusedAndTheVictimStaysUntouched(): void
    {
        $victim = $this->outsideDir . '/victim.jsonl';
        file_put_contents($victim, "precious\n");
        $link = $this->baseDir . '/through.jsonl';
        symlink($victim, $link);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('refusing symlinked history path');

            new FileHistory('through.jsonl', baseDir: $this->baseDir);
        } finally {
            self::assertSame("precious\n", file_get_contents($victim));
        }
    }

    public function testDanglingSymlinkLeafIsRefused(): void
    {
        $link = $this->baseDir . '/dangling.jsonl';
        symlink($this->root . '/nowhere', $link);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('refusing symlinked history path');

        new FileHistory('dangling.jsonl', baseDir: $this->baseDir);
    }

    public function testTryOpenDeclinesAnEscapingPathInsteadOfThrowing(): void
    {
        $log = $this->root . '/decline.log';
        $previous = ini_set('error_log', $log);

        try {
            self::assertNull(FileHistory::tryOpen('../outside/evil.jsonl', baseDir: $this->baseDir));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }

        self::assertFileExists($log);
        self::assertStringContainsString('escapes its base directory', (string) file_get_contents($log));
    }
}
