<?php

declare(strict_types=1);

namespace SugarCraft\GifView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\WatchMsg;
use SugarCraft\GifView\Cli;

/**
 * E-02: the front end honours the AUTHORED loop count (a spliced NETSCAPE
 * block lands on the Player as total playthroughs, raw 1 -> 2), and E-10:
 * --watch arms Player::withWatch over a real sugar-async PollingWatcher.
 * The real Program loop is never entered — the $play seam captures the
 * wired Player; the change pins mutate the temp file on its own polls.
 *
 * @covers \SugarCraft\GifView\Cli
 */
final class CliLoopWatchTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->paths = [];
        parent::tearDown();
    }

    /** @return resource */
    private function memory()
    {
        $s = fopen('php://memory', 'w+');
        self::assertIsResource($s);

        return $s;
    }

    /** @param resource $stream */
    private static function drain($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** A solid black single-frame GIF written by GD (no loop extension). */
    private function blackGifPath(): string
    {
        $img = imagecreatetruecolor(8, 6);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $black);
        $path = $this->paths[] = sys_get_temp_dir() . '/gifview-e02-' . uniqid('', true) . '.gif';
        imagegif($img, $path);
        imagedestroy($img);

        return $path;
    }

    /** A gradient GIF whose decoded cells are provably NOT all black. */
    private function gradientGifBytes(): string
    {
        $img = imagecreatetruecolor(8, 6);
        for ($y = 0; $y < 6; $y++) {
            for ($x = 0; $x < 8; $x++) {
                imagesetpixel($img, $x, $y, imagecolorallocate($img, $x * 31 % 256, $y * 47 % 256, 200));
            }
        }
        $path = $this->paths[] = sys_get_temp_dir() . '/gifview-e10-grad-' . uniqid('', true) . '.gif';
        imagegif($img, $path);
        imagedestroy($img);

        return (string) file_get_contents($path);
    }

    /** Insert a NETSCAPE2.0 loop app-extension after the GCT of GD bytes. */
    private function withLoopBlock(string $bytes, int $raw): string
    {
        $packed = ord($bytes[10]);
        $gctBytes = ($packed & 0x80) !== 0 ? (1 << (($packed & 0x07) + 1)) * 3 : 0;
        $block = "\x21\xFF\x0B" . 'NETSCAPE2.0' . "\x03\x01" . pack('v', $raw) . "\x00";

        return substr($bytes, 0, 13 + $gctBytes) . $block . substr($bytes, 13 + $gctBytes);
    }

    /**
     * @param ?\Closure(Player): int $play
     * @param ?\Closure(string, int, int): array{list<\SugarCraft\Animation\Frame>, ?int} $decode
     */
    private function cli(array $argv, ?\Closure $play = null, ?\Closure $decode = null): array
    {
        $out = $this->memory();
        $err = $this->memory();
        $exit = Cli::main(array_merge(['candy-gifview'], $argv), $out, $err, $play, $decode);

        return [$exit, self::drain($out), self::drain($err)];
    }

    public function testPlainGifPlayerLoopsStayInfinite(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $seen = null;
        [$exit, , $err] = $this->cli([$this->blackGifPath()], function (Player $p) use (&$seen): int {
            $seen = $p;

            return 0;
        });
        $this->assertSame(0, $exit, $err);
        $this->assertNotNull($seen);
        $this->assertNull($seen->loops, 'no loop extension -> infinite (gif.c:1601 divergence pinned)');
    }

    public function testAuthoredLoopCountBindsThePlayer(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $path = $this->blackGifPath();
        $spliced = $this->withLoopBlock((string) file_get_contents($path), 1);
        $looped = $this->paths[] = sys_get_temp_dir() . '/gifview-e02-loop-' . uniqid('', true) . '.gif';
        file_put_contents($looped, $spliced);

        $seen = null;
        [$exit, , $err] = $this->cli([$looped], function (Player $p) use (&$seen): int {
            $seen = $p;

            return 0;
        });
        $this->assertSame(0, $exit, $err);
        // raw 1 means ONE extra repeat -> 2 total playthroughs (gif.c:862).
        $this->assertSame(2, $seen->loops);
    }

    public function testWatchWithAValueIsRefused(): void
    {
        [$exit, , $err] = $this->cli(['--watch=5', 'x.gif']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--watch takes no value', $err);
    }

    public function testWatchArmsTheProbeAndNoWatchDoesNot(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $path = $this->blackGifPath();

        [$exit] = $this->cli(['--watch', $path], function (Player $p): int {
            // P4-3d C3: the file never moves — the watcher's tick reports no
            // change, so the probe keeps the Player and re-arms the poll.
            [$same, $cmd] = $p->update(new WatchMsg());
            self::assertSame($p, $same);
            self::assertInstanceOf(\Closure::class, $cmd);

            return 0;
        });
        $this->assertSame(0, $exit);

        [$exit2] = $this->cli([$path], function (Player $p): int {
            [$same, $cmd] = $p->update(new WatchMsg());
            self::assertSame($p, $same);
            self::assertNull($cmd, 'un-armed Player ignores WatchMsg');

            return 0;
        });
        $this->assertSame(0, $exit2);
    }

    public function testInodeChangeRebindsFramesAndLoopCount(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $path = $this->blackGifPath();

        // The swap happens AFTER wiring: the captured Player must hold the
        // black frames, and the reload must land on the looped gradient.
        // P4-3d C3: rename installs a fresh inode — deterministic under the
        // watcher's [dev,ino,mtime,size] signature.
        $other = $this->paths[] = sys_get_temp_dir() . '/gifview-e10-swap-' . uniqid('', true) . '.gif';
        file_put_contents($other, $this->withLoopBlock($this->gradientGifBytes(), 1));

        [$exit, , $err] = $this->cli(['--watch', $path], function (Player $p) use ($path, $other): int {
            $before = $p;
            self::assertTrue(rename($other, $path), 'replace-by-rename failed to install');
            [$next, $cmd] = $p->update(new WatchMsg());
            self::assertNotSame($before, $next, 'the inode flip must rebind');
            self::assertNotNull($cmd, 'poll ticks stay armed across the reload');
            self::assertSame(0, $next->index);
            self::assertSame(2, $next->loops, 'reloaded loop count is re-derived');
            self::assertNotSame($before->frames[0]->cells, $next->frames[0]->cells);
            // The signature settled: another poll reports quiet.
            [$same, $cmd2] = $next->update(new WatchMsg());
            self::assertSame($next, $same);
            self::assertNotNull($cmd2);

            return 0;
        });
        $this->assertSame(0, $exit, $err);
    }

    public function testBrokenReloadKeepsPlayingStale(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $path = $this->blackGifPath();

        [$exit] = $this->cli(['--watch', $path], function (Player $p) use ($path): int {
            file_put_contents($path, 'not a gif at all');
            [$same, $cmd] = $p->update(new WatchMsg());
            self::assertSame($p, $same, 'half-written file keeps the stale frames (chicle guard shape)');
            self::assertNotNull($cmd, 'and the poll stays armed');

            return 0;
        });
        $this->assertSame(0, $exit);
    }

    /**
     * Security m11: a raw \Error escaping the reload walk (outside the
     * Decoder's documented RuntimeException contract) must not kill the
     * watch loop. The $decode seam answers the wiring-time intake with the
     * real frames and throws \Error on the reload — the widened rescue catch
     * keeps the stale frames playing and the poll armed.
     */
    public function testRawErrorOnReloadKeepsPlayingStale(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('GD required to build test GIFs');
        }
        $path = $this->blackGifPath();

        $decodeCalls = 0;
        $decode = static function (string $p, int $w, int $h) use (&$decodeCalls): array {
            $decodeCalls++;
            if ($decodeCalls === 1) {
                $bytes = \SugarCraft\Animation\Decoder::readFile($p);

                return [iterator_to_array(
                    \SugarCraft\Animation\Decoder::decodeBytes($bytes, $w, $h),
                    preserve_keys: false,
                ), \SugarCraft\Animation\Decoder::loopCount($bytes)];
            }

            throw new \Error('simulated walk failure on reload');
        };

        [$exit, , $err] = $this->cli(['--watch', $path], function (Player $p) use ($path, &$decodeCalls): int {
            self::assertSame(1, $decodeCalls, 'wiring consumed the first intake');
            // P4-3d C3: a real size flip drives the watcher — no stat seam.
            file_put_contents($path, 'garbage bytes: longer than the black gif');
            [$same, $cmd] = $p->update(new WatchMsg());
            self::assertSame($p, $same, 'an \Error on reload keeps the stale frames');
            self::assertNotNull($cmd, 'and the poll stays armed');

            return 0;
        }, $decode);

        $this->assertSame(0, $exit, $err);
        $this->assertSame(2, $decodeCalls, 'the reload was attempted — the \Error came from inside the guarded walk');
    }
}
