<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\State;

use PHPUnit\Framework\TestCase;
use SugarCraft\Top\State\TreeState;
use SugarCraft\Top\State\TreeStateFile;

final class TreeStateFileTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-top-treestate-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            @chmod($f->getPathname(), 0700);
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testDefaultPathPrefersAbsoluteXdgStateHome(): void
    {
        $this->assertSame('/x/state/candy-top/tree-state.json', TreeStateFile::defaultPath(['XDG_STATE_HOME' => '/x/state/', 'HOME' => '/h']));
        $this->assertSame('/h/.local/state/candy-top/tree-state.json', TreeStateFile::defaultPath(['XDG_STATE_HOME' => 'rel', 'HOME' => '/h']), 'relative XDG is ignored');
        $this->assertSame('/h/.local/state/candy-top/tree-state.json', TreeStateFile::defaultPath(['HOME' => '/h']));
        $this->assertNull(TreeStateFile::defaultPath([]));
    }

    /**
     * candy-top-005: the old two-arm POSIX gate returned null on a native
     * cmd/PowerShell host, so the tree state silently never landed. The
     * shared UserDirs ladder replaces that gate with an absolute-path rule,
     * and the Windows tail must now resolve here exactly as it does in
     * ConfigFile — a revert of the fold reddens this pin.
     */
    public function testDefaultPathLandsOnTheWindowsTail(): void
    {
        $this->assertSame(
            'C:\\Users\\u\\AppData\\Roaming/candy-top/tree-state.json',
            TreeStateFile::defaultPath(['APPDATA' => 'C:\\Users\\u\\AppData\\Roaming\\']),
            'APPDATA-only resolves instead of refusing',
        );
        $this->assertSame(
            'C:\\Users\\u/.local/state/candy-top/tree-state.json',
            TreeStateFile::defaultPath(['USERPROFILE' => 'C:\\Users\\u']),
            'USERPROFILE mirrors the HOME/.local/state shape',
        );
        $this->assertSame(
            '/h/.local/state/candy-top/tree-state.json',
            TreeStateFile::defaultPath(['HOME' => '/h', 'APPDATA' => 'C:\\Users\\u\\AppData\\Roaming']),
            'Git-Bash HOME stays ahead of the Windows vars',
        );
    }

    public function testMissingFileLoadsEmpty(): void
    {
        $result = TreeStateFile::new($this->dir . '/none.json')->load(self::NOW);
        $this->assertSame(0, $result->state->count());
        $this->assertSame([], $result->warnings, 'there is nothing to warn about when there is no file');
    }

    /**
     * S-X02: a state larger than the read-side MAX_BYTES gate is pruned to the
     * file's own budget at write time instead of landing whole and being
     * silently discarded by the next start. The dropped entries are the
     * oldest head of the least-recently-used store, and the count surfaces
     * through the write's return (treeStateSave turns it into the msg note).
     */
    public function testOversizedStateIsPrunedAtWriteNotDiscardedAtLoad(): void
    {
        $make = static function (int $i): string {
            $names = [];
            for ($d = 0; $d < 32; $d++) {
                $names[] = str_pad("e{$i}-{$d}-", 255, 'x');
            }

            return implode(TreeState::SEPARATOR, $names);
        };
        $state = TreeState::empty();
        for ($i = 0; $i < 160; $i++) {
            $state = $state->remember($make($i), true);
        }
        $file = TreeStateFile::new($this->dir . '/big.json');
        $dropped = $file->write($state, self::NOW);

        $this->assertGreaterThan(0, $dropped, 'the oversized least-recently-used head is pruned');
        $this->assertLessThanOrEqual(TreeStateFile::MAX_BYTES, filesize($this->dir . '/big.json'));
        $back = $file->load(self::NOW)->state;
        $this->assertGreaterThan(0, $back->count(), 'the next start still reads it');
        $this->assertSame($state->count() - $dropped, $back->count());
        $this->assertNull($back->lookup($make(0)), 'the oldest choice went first');
        $this->assertNotNull($back->lookup($make(159)), 'the newest survives');
    }

    public function testRoundTripCreatesPrivateDirectoryAndFile(): void
    {
        $path = $this->dir . '/state/candy-top/tree-state.json';
        $file = TreeStateFile::new($path);
        $this->assertSame($path, $file->path());
        $this->assertSame(0, $file->write(TreeState::empty()->remember("systemd\x1fchromium", true), self::NOW), 'a payload inside the budget is written untouched');

        $this->assertFileExists($path);
        $this->assertSame(0600, fileperms($path) & 0777);
        $this->assertSame(0700, fileperms(\dirname($path)) & 0777);
        $json = json_decode((string) file_get_contents($path), true);
        $this->assertSame(['version' => 1, 'entries' => [['path' => ['systemd', 'chromium'], 'collapsed' => true, 'at' => self::NOW]]], $json);

        $loaded = $file->load(self::NOW + 10);
        $this->assertSame([], $loaded->warnings, 'a healthy file loads without warnings');
        $this->assertTrue($loaded->state->lookup("systemd\x1fchromium"));
    }

    /** @return iterable<string, array{string}> */
    public static function corrupt(): iterable
    {
        yield 'malformed json' => ['{"version":1,"entries":[{'];
        yield 'scalar' => ['42'];
        yield 'empty' => [''];
        yield 'wrong version' => ['{"version":9,"entries":[]}'];
        yield 'binary' => ["\x00\xff\xfe"];
    }

    /** @dataProvider corrupt */
    public function testCorruptFileLoadsEmpty(string $payload): void
    {
        $path = $this->dir . '/tree-state.json';
        file_put_contents($path, $payload);
        $result = TreeStateFile::new($path)->load(self::NOW);
        $this->assertSame(0, $result->state->count());
        $this->assertCount(1, $result->warnings, 'a corrupt convenience file says so once');
        $this->assertStringContainsString($path, $result->warnings[0], 'the warning names the path the user can fix');
    }

    public function testOversizedFileIsIgnored(): void
    {
        $path = $this->dir . '/tree-state.json';
        $entry = '{"path":["a"],"collapsed":true,"at":' . self::NOW . '}';
        file_put_contents($path, '{"version":1,"entries":[' . $entry . ']' . str_repeat(' ', TreeStateFile::MAX_BYTES) . '}');
        $result = TreeStateFile::new($path)->load(self::NOW);
        $this->assertSame(0, $result->state->count());
        $this->assertCount(1, $result->warnings, 'a file past the gate is not silently discarded');
        $this->assertStringContainsString($path, $result->warnings[0], 'the warning names the path the user can fix');
    }

    public function testUnreadableFileLoadsEmpty(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root reads a 0000 file');
        }
        $path = $this->dir . '/tree-state.json';
        file_put_contents($path, '{"version":1,"entries":[]}');
        chmod($path, 0000);
        $result = TreeStateFile::new($path)->load(self::NOW);
        $this->assertSame(0, $result->state->count());
        $this->assertCount(1, $result->warnings, 'a file we cannot open says so once');
        $this->assertStringContainsString($path, $result->warnings[0], 'the warning names the path the user can fix');
    }

    public function testDirectoryInPlaceOfTheFileLoadsEmpty(): void
    {
        $path = $this->dir . '/tree-state.json';
        mkdir($path);
        $result = TreeStateFile::new($path)->load(self::NOW);
        $this->assertSame(0, $result->state->count());
        $this->assertSame([], $result->warnings, 'a directory is indistinguishable from absent at this gate');
    }

    public function testWriteFailureThrowsAndKeepsNothingBehind(): void
    {
        $blocker = $this->dir . '/blocker';
        file_put_contents($blocker, 'x');
        $file = TreeStateFile::new($blocker . '/sub/tree-state.json');
        try {
            $file->write(TreeState::empty()->remember('a', true), self::NOW);
            $this->fail('expected a RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($blocker . '/sub/tree-state.json', $e->getMessage());
        }
        $this->assertSame('x', file_get_contents($blocker));
    }
}
