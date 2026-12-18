<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Top\Config\Config;
use SugarCraft\Top\Config\ConfigFile;
use SugarCraft\Top\Config\ConfigWriter;

final class ConfigFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-top-config-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->rmrf($this->dir);
    }

    public function testDefaultPathPrefersAbsoluteXdgConfigHome(): void
    {
        $this->assertSame(
            '/x/cfg/candy-top/config.conf',
            ConfigFile::defaultPath(['XDG_CONFIG_HOME' => '/x/cfg/', 'HOME' => '/home/u']),
        );
    }

    public function testDefaultPathFallsBackToHome(): void
    {
        $this->assertSame('/home/u/.config/candy-top/config.conf', ConfigFile::defaultPath(['HOME' => '/home/u']));
        $this->assertSame(
            '/home/u/.config/candy-top/config.conf',
            ConfigFile::defaultPath(['XDG_CONFIG_HOME' => 'relative/cfg', 'HOME' => '/home/u']),
            'relative XDG_CONFIG_HOME is invalid per the XDG spec',
        );
        $this->assertSame(
            '/home/u/.config/candy-top/config.conf',
            ConfigFile::defaultPath(['XDG_CONFIG_HOME' => '', 'HOME' => '/home/u']),
        );
    }

    public function testDefaultPathNullWithoutEnvironment(): void
    {
        $this->assertNull(ConfigFile::defaultPath([]));
    }

    public function testDefaultPathConsultsTheWindowsNativeTail(): void
    {
        // Native cmd/PowerShell hosts (candy-top-128): neither HOME nor
        // XDG_CONFIG_HOME exists there, APPDATA/USERPROFILE are the
        // convention, and boot used to refuse outright.
        $this->assertSame(
            'C:\\Users\\u\\AppData\\Roaming/candy-top/config.conf',
            ConfigFile::defaultPath(['APPDATA' => 'C:\\Users\\u\\AppData\\Roaming\\']),
            'APPDATA is the config-home equivalent; a trailing native separator is trimmed',
        );
        $this->assertSame(
            'C:\\Users\\u/.config/candy-top/config.conf',
            ConfigFile::defaultPath(['USERPROFILE' => 'C:\\Users\\u']),
            'USERPROFILE is the home equivalent, mirroring the HOME/.config shape',
        );
        $this->assertSame(
            'C:\\Users\\u\\AppData\\Roaming/candy-top/config.conf',
            ConfigFile::defaultPath(['USERPROFILE' => 'C:\\Users\\u', 'APPDATA' => 'C:\\Users\\u\\AppData\\Roaming']),
            'APPDATA wins over USERPROFILE, as XDG_CONFIG_HOME wins over HOME',
        );
        $this->assertSame(
            'C:\\Users\\u/.config/candy-top/config.conf',
            ConfigFile::defaultPath(['APPDATA' => '', 'USERPROFILE' => 'C:\\Users\\u']),
            'an empty APPDATA falls through, like an empty HOME does',
        );
    }

    public function testDefaultPathKeepsHomeAheadOfTheWindowsTail(): void
    {
        // Git-Bash sets HOME alongside the Windows vars; the established
        // location must not churn for existing installs.
        $this->assertSame(
            '/home/u/.config/candy-top/config.conf',
            ConfigFile::defaultPath([
                'HOME' => '/home/u',
                'USERPROFILE' => 'C:\\Users\\u',
                'APPDATA' => 'C:\\Users\\u\\AppData\\Roaming',
            ]),
        );
    }

    public function testDefaultPathReadsProcessEnvWhenNoOverride(): void
    {
        $xdg = getenv('XDG_CONFIG_HOME');
        $home = getenv('HOME');
        putenv('XDG_CONFIG_HOME=/proc-env/cfg');
        try {
            $this->assertSame('/proc-env/cfg/candy-top/config.conf', ConfigFile::defaultPath());
        } finally {
            putenv($xdg === false ? 'XDG_CONFIG_HOME' : 'XDG_CONFIG_HOME=' . $xdg);
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
        }
    }

    public function testNewWithoutAnyPathThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not determine config path');
        ConfigFile::new(null, []);
    }

    public function testNewResolvesFromEnv(): void
    {
        $file = ConfigFile::new(null, ['XDG_CONFIG_HOME' => $this->dir]);
        $this->assertSame($this->dir . '/candy-top/config.conf', $file->path());
        $this->assertFalse($file->exists());
    }

    public function testLoadMissingFileGivesDefaultsAndRequestsWrite(): void
    {
        $result = ConfigFile::new($this->dir . '/none.conf')->load();
        $this->assertSame(Config::new()->toArray(), $result->config->toArray());
        $this->assertSame([], $result->warnings);
        $this->assertTrue($result->needsRewrite);
    }

    public function testLoadMissingFileKeepsBase(): void
    {
        $base = Config::new()->with('vim_keys', true);
        $this->assertTrue(ConfigFile::new($this->dir . '/none.conf')->load($base)->config->bool('vim_keys'));
    }

    public function testLoadUnreadableFileWarnsAndKeepsDefaults(): void
    {
        $file = $this->dir . '/locked.conf';
        file_put_contents($file, "update_ms = 500\n");
        chmod($file, 0000);
        if (is_readable($file)) {
            $this->markTestSkipped('running as root — permission bits are not enforced');
        }
        $result = ConfigFile::new($file)->load();
        $this->assertSame(['Could not read config file ' . $file], $result->warnings);
        $this->assertSame(2000, $result->config->updateMs());
    }

    public function testAFileBeyondTheCeilingIsNeverParsed(): void
    {
        // Finding 155: the tree-state sibling refuses to hand a runaway
        // file to its parser before a byte is read; config.conf now mirrors
        // that posture — one warning line instead of a memory spike.
        $path = $this->dir . '/huge.conf';
        file_put_contents($path, "update_ms = 500\n" . str_repeat('x', ConfigFile::MAX_BYTES));

        $result = ConfigFile::new($path)->load();

        $this->assertCount(1, $result->warnings);
        $this->assertStringContainsString('larger than 1 MiB', $result->warnings[0]);
        $this->assertStringContainsString($path, $result->warnings[0]);
        $this->assertSame(2000, $result->config->updateMs());
        $this->assertFalse($result->needsRewrite, 'a file we never read is not ours to rewrite');
    }

    public function testASaveAfterAForeignEditIsRefusedAsStale(): void
    {
        // Finding 156: two candy-tops each holding a settings panel used to
        // silently last-write-wins. The reader remembers the bytes it saw,
        // and a save that no longer agrees with the file is refused loudly —
        // App.php rides the refusal out through the S-X13 pendingWarning
        // channel instead of losing it.
        $path = $this->dir . '/config.conf';
        $file = ConfigFile::new($path);
        $file->write(Config::new()->with('update_ms', 500));
        $file->load();

        file_put_contents($path, "update_ms = 900\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('saved by another candy-top');
        $file->write(Config::new()->with('update_ms', 1200));
    }

    public function testRepeatedSavesByTheSameReaderAreNotStale(): void
    {
        // The digest updates with each own write: a panel toggling two
        // settings back to back must not fight its own last rename.
        $path = $this->dir . '/config.conf';
        $file = ConfigFile::new($path);
        $file->write(Config::new()->with('update_ms', 500));
        $file->load();
        $file->write(Config::new()->with('update_ms', 900));

        $file->write(Config::new()->with('update_ms', 1200));

        $this->assertSame(1200, ConfigFile::new($path)->load()->config->updateMs());
    }

    public function testWriteCreatesDirectoryAndRoundTrips(): void
    {
        $file = ConfigFile::new(null, ['XDG_CONFIG_HOME' => $this->dir]);
        $config = Config::new()->with('update_ms', 900)->with('color_theme', 'nord')->with('proc_tree', true);

        $file->write($config);

        $this->assertTrue($file->exists());
        $this->assertSame(ConfigWriter::render($config), file_get_contents($file->path()));
        $result = $file->load();
        $this->assertSame($config->toArray(), $result->config->toArray());
        $this->assertSame([], $result->warnings);
        $this->assertFalse($result->needsRewrite);
    }

    public function testWriteIsAtomicAndLeavesNoTempFiles(): void
    {
        $path = $this->dir . '/config.conf';
        file_put_contents($path, "old\n");
        $inodeBefore = fileinode($path);

        ConfigFile::new($path)->write(Config::new());

        $this->assertSame(['config.conf'], array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])));
        $this->assertNotSame($inodeBefore, fileinode($path), 'replaced by rename, not rewritten in place');
        $this->assertStringStartsWith('#? ', (string) file_get_contents($path));
    }

    public function testWritePreservesExistingPermissions(): void
    {
        $path = $this->dir . '/config.conf';
        file_put_contents($path, "old\n");
        chmod($path, 0600);

        ConfigFile::new($path)->write(Config::new());
        clearstatcache();

        $this->assertSame(0600, fileperms($path) & 0777);
    }

    public function testWriteForcesAFreshConfigToOwnerOnly(): void
    {
        // Finding 144: a fresh config used to land 0644 under the default
        // umask while its directory is 0700 and the sibling TreeStateFile
        // publishes 0600 — one asymmetry too many for private state.
        $path = $this->dir . '/fresh/config.conf';
        ConfigFile::new($path)->write(Config::new());
        clearstatcache();
        $this->assertSame(0600, fileperms($path) & 0777, 'a fresh config never carries the world bits');

        // The forced mode is fresh-only: a deliberately wide existing mode
        // stays the user's own choice (the inheritance arm still wins).
        $wide = $this->dir . '/wide.conf';
        file_put_contents($wide, "old\n");
        chmod($wide, 0644);
        ConfigFile::new($wide)->write(Config::new());
        clearstatcache();
        $this->assertSame(0644, fileperms($wide) & 0777, 'an existing mode is inherited, not flattened');
    }

    public function testWriteFailureLeavesOldFileIntact(): void
    {
        $path = $this->dir . '/config.conf';
        file_put_contents($path, "update_ms = 500\n");
        chmod($this->dir, 0500);
        clearstatcache();
        if (is_writable($this->dir)) {
            chmod($this->dir, 0700);
            $this->markTestSkipped('running as root — permission bits are not enforced');
        }

        try {
            ConfigFile::new($path)->write(Config::new());
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not write config file ' . $path, $e->getMessage());
        } finally {
            chmod($this->dir, 0700);
        }

        $this->assertSame("update_ms = 500\n", file_get_contents($path));
    }

    public function testWriteRefusesWhenFreshTempModeCannotBeSet(): void
    {
        // STEP-12: the fresh 0600 promise is enforced, not best-effort —
        // an unsettable mode refuses before the payload lands, so no file
        // ever ships with umask-loose bits behind the caller's back.
        $path = $this->dir . '/config.conf';
        ConfigFile::pretendChmodForTesting(static fn (string $tmp, int $mode): bool => false);
        try {
            ConfigFile::new($path)->write(Config::new());
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not write config file ' . $path, $e->getMessage());
            $this->assertStringContainsString('cannot set mode 0600 on temp file', $e->getMessage());
        } finally {
            ConfigFile::pretendChmodForTesting(null);
        }

        $this->assertFalse(is_file($path), 'no file landed');
        $this->assertSame(
            [],
            array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])),
            'the temp inode is cleaned before the refusal propagates',
        );
    }

    public function testWriteRefusesWhenInheritedTempModeCannotBeSet(): void
    {
        // The inheritance leg is checked too: an existing 0640 config whose
        // bits cannot be re-settled on the temp refuses the save, old bytes
        // byte-intact.
        $path = $this->dir . '/config.conf';
        file_put_contents($path, "update_ms = 500\n");
        chmod($path, 0640);

        ConfigFile::pretendChmodForTesting(static fn (string $tmp, int $mode): bool => false);
        try {
            ConfigFile::new($path)->write(Config::new());
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot set mode 0640 on temp file', $e->getMessage());
        } finally {
            ConfigFile::pretendChmodForTesting(null);
        }

        $this->assertSame("update_ms = 500\n", file_get_contents($path), 'old file intact');
        $this->assertSame(
            ['config.conf'],
            array_values(array_diff(scandir($this->dir) ?: [], ['.', '..'])),
            'no temp residue',
        );
    }

    public function testTempModeSettlerRunsOnTheGreenPathWithTheRequestedModes(): void
    {
        // The seam standing in for chmod must not change the green path:
        // delegating to the real syscall keeps both arms' on-disk bits and
        // proves each leg routes its own mode through the settler.
        $seen = [];
        ConfigFile::pretendChmodForTesting(static function (string $tmp, int $mode) use (&$seen): bool {
            $seen[] = $mode;
            return chmod($tmp, $mode);
        });
        try {
            $fresh = $this->dir . '/fresh.conf';
            ConfigFile::new($fresh)->write(Config::new());

            $wide = $this->dir . '/wide.conf';
            file_put_contents($wide, "old\n");
            chmod($wide, 0644);
            ConfigFile::new($wide)->write(Config::new());
        } finally {
            ConfigFile::pretendChmodForTesting(null);
        }

        clearstatcache();
        $this->assertSame([0600, 0644], $seen, 'fresh arm forces 0600, inheritance arm re-sets the existing mode');
        $this->assertSame(0600, fileperms($fresh) & 0777);
        $this->assertSame(0644, fileperms($wide) & 0777);
    }

    public function testTempModeIsSettledBeforeThePayloadAndNeverAfterTheRename(): void
    {
        // Same fail-closed order pin sugar-core ships for
        // AtomicJsonFile::applyPermissions: the behavioral tests above pin
        // the refusal, none of them can see the ORDER, and a refactor that
        // moved the settle after the rename would keep them all green
        // while re-opening the world-readable window.
        $src = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Config/ConfigFile.php');

        $write = self::methodBody($src, 'public function write');
        $settler = self::methodBody($src, 'private function setTempMode');

        $settle = strpos($write, '$this->setTempMode($tmp,');
        $payload = strpos($write, '@fwrite($handle, $payload)');
        $rename = strpos($write, '@rename($tmp, $target)');

        $this->assertIsInt($settle, 'write() no longer settles the mode via $this->setTempMode($tmp, ...)');
        $this->assertIsInt($payload);
        $this->assertIsInt($rename);
        $this->assertLessThan($payload, $settle, 'the mode must be settled before any payload byte is written');
        $this->assertLessThan($rename, $payload, 'the rename publishes bytes written after the settle');

        // The banned shapes: a raw chmod still loose inside write(), and a
        // re-permissioning of the PUBLISHED path after the rename.
        $this->assertStringNotContainsString('chmod($tmp', $write, 'write() must route every chmod through setTempMode');
        $this->assertStringNotContainsString('chmod($target', $write);
        $this->assertStringNotContainsString('chmod($this->path', $write);
        $this->assertStringContainsString('@chmod($tmp, $mode)', $settler, 'the settler still drives the real syscall');
    }

    /**
     * Extract a method's source from a file's text, from its signature to
     * the first 4-space-indented closing brace (sugar-core
     * AtomicJsonFileTest idiom, fail-closed).
     */
    private static function methodBody(string $src, string $signature): string
    {
        $start = strpos($src, $signature);
        if ($start === false) {
            self::fail("ConfigFile no longer declares {$signature}() — update this pin, do not delete it.");
        }

        $end = strpos($src, "\n    }\n", $start);
        if ($end === false) {
            self::fail("Could not find the end of {$signature}().");
        }

        return substr($src, $start, $end - $start);
    }

    public function testWriteCreatesNewDirectoryPrivate(): void
    {
        $path = $this->dir . '/fresh/candy-top/config.conf';
        ConfigFile::new($path)->write(Config::new());
        clearstatcache();
        $this->assertSame(0700, fileperms(\dirname($path)) & 0777);
    }

    public function testWriteFollowsSymlinkAndKeepsIt(): void
    {
        mkdir($this->dir . '/dotfiles');
        $target = $this->dir . '/dotfiles/top.conf';
        file_put_contents($target, "old\n");
        $link = $this->dir . '/config.conf';
        symlink('dotfiles/top.conf', $link);

        ConfigFile::new($link)->write(Config::new()->with('update_ms', 1234));
        clearstatcache();

        $this->assertTrue(is_link($link), 'link survives');
        $this->assertSame('dotfiles/top.conf', readlink($link));
        $this->assertStringContainsString("\nupdate_ms = 1234\n", (string) file_get_contents($target));
        $this->assertSame(['top.conf'], array_values(array_diff(scandir($this->dir . '/dotfiles') ?: [], ['.', '..'])));
        $this->assertSame(1234, ConfigFile::new($link)->load()->config->updateMs());
    }

    public function testWriteFollowsChainedAndDanglingSymlinks(): void
    {
        mkdir($this->dir . '/real');
        $target = $this->dir . '/real/config.conf';
        symlink($target, $this->dir . '/hop');          // dangling: target not created yet
        symlink('hop', $this->dir . '/config.conf');

        ConfigFile::new($this->dir . '/config.conf')->write(Config::new());
        clearstatcache();

        $this->assertTrue(is_link($this->dir . '/config.conf'));
        $this->assertTrue(is_link($this->dir . '/hop'));
        $this->assertFileExists($target);
    }

    public function testWriteRejectsSymlinkLoop(): void
    {
        symlink('b', $this->dir . '/a');
        symlink('a', $this->dir . '/b');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too many levels of symbolic links');
        ConfigFile::new($this->dir . '/a')->write(Config::new());
    }

    public function testWriteRefusesReadOnlyFile(): void
    {
        $path = $this->dir . '/config.conf';
        file_put_contents($path, "update_ms = 500\n");
        chmod($path, 0444);
        clearstatcache();
        if (is_writable($path)) {
            $this->markTestSkipped('running as root — permission bits are not enforced');
        }

        try {
            ConfigFile::new($path)->write(Config::new());
            $this->fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            $this->assertSame('Config file ' . $path . ' is read-only; settings were not saved.', $e->getMessage());
        }

        $this->assertSame("update_ms = 500\n", file_get_contents($path));
        clearstatcache();
        $this->assertSame(0444, fileperms($path) & 0777);
    }

    public function testWriteFailsWhenDirectoryCannotBeCreated(): void
    {
        $blocker = $this->dir . '/blocker';
        file_put_contents($blocker, 'x');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cannot create directory');
        ConfigFile::new($blocker . '/sub/config.conf')->write(Config::new());
    }

    private function rmrf(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0700);
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                $this->rmrf($path . '/' . $entry);
            }
            @rmdir($path);

            return;
        }
        @chmod($path, 0600);
        @unlink($path);
    }
}
