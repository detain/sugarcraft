<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Session\Housekeeping;
use SugarCraft\Code\Support\PrivateDir;

/**
 * The redo of the lost C1-FOLLOWUP surface: checkActive() is the JUDGMENT half
 * of session housekeeping — every refusal is an honest sentence, never a
 * fatal, and a directory's mode is preserved, never repaired.
 *
 * Fixture modes are set with an explicit chmod after mkdir because the ambient
 * umask (0002 on this fleet) masks mkdir's mode argument; each test asserts
 * its fixture landed as intended before judging it, so a silent umask story
 * cannot hollow out a pin.
 */
final class HousekeepingTest extends TestCase
{
    private string $scratch;

    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir() . '/crush-housekeeping-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0o700, true);
        chmod($this->scratch, 0o700);
    }

    protected function tearDown(): void
    {
        // Every fixture this suite plants is one entry deep (symlinks point at
        // sibling dirs, never nested trees), so a flat pass is enough — and no
        // tightened fixture mode can block removing ITS OWN empty inode: unlink
        // and rmdir consult the PARENT, which stays 0700 ours.
        foreach (scandir($this->scratch) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $this->scratch . '/' . $entry;
            if (@is_link($path) || @is_file($path)) {
                @unlink($path);
                continue;
            }
            foreach (scandir($path) ?: [] as $inner) {
                if ($inner !== '.' && $inner !== '..') {
                    @unlink($path . '/' . $inner);
                }
            }
            @rmdir($path);
        }
        @rmdir($this->scratch);
    }

    public function testAnUnconfiguredDirectoryIsRefusedWithHonestWords(): void
    {
        self::assertSame('no active session directory is configured', Housekeeping::checkActive(''));
        self::assertSame('no active session directory is configured', Housekeeping::checkActive('   '));
        self::assertFalse(Housekeeping::isActive(''));
    }

    public function testAMissingDirectoryIsRefusedWithoutThrowing(): void
    {
        $dir = $this->scratch . '/never-made';

        $reason = Housekeeping::checkActive($dir);

        self::assertIsString($reason, 'a missing directory is a refusal, not an exception');
        self::assertStringContainsString('does not exist', $reason);
        self::assertStringContainsString($dir, $reason, 'the refusal names the path the operator must fix');
        self::assertFalse(Housekeeping::isActive($dir));
    }

    public function testTheCheckCreatesNothingWhenItRefuses(): void
    {
        $before = scandir($this->scratch);
        $nested = $this->scratch . '/missing/deeper/still';

        self::assertIsString(Housekeeping::checkActive($nested));

        self::assertSame($before, scandir($this->scratch), 'judging is not minting: the sweep creates no directories');
    }

    public function testAPlantedSymlinkIsRefusedNotFollowed(): void
    {
        $target = $this->scratch . '/real-home';
        mkdir($target, 0o700);
        chmod($target, 0o700);
        $link = $this->scratch . '/planted';
        symlink($target, $link);

        $reason = Housekeeping::checkActive($link);

        self::assertIsString($reason, 'a symlink to a good directory is still refused');
        self::assertStringContainsString('symbolic link', $reason);
    }

    public function testARegularFileIsRefused(): void
    {
        $file = $this->scratch . '/not-a-dir';
        file_put_contents($file, 'x');

        $reason = Housekeeping::checkActive($file);

        self::assertIsString($reason);
        self::assertStringContainsString('exists and is not a directory', $reason);
    }

    public function testAForeignAccessModeIsRefusedAndNeverRepaired(): void
    {
        $dir = $this->scratch . '/world-readable';
        mkdir($dir, 0o700);
        chmod($dir, 0o750);
        self::assertSame(0o750, fileperms($dir) & 0o777, 'fixture landed as intended');

        $reason = Housekeeping::checkActive($dir);

        self::assertIsString($reason);
        self::assertStringContainsString('access beyond its owner', $reason);
        self::assertStringContainsString('0750', $reason, 'the refusal names the offending mode');
        self::assertSame(0o750, fileperms($dir) & 0o777, 'JUDGES never repair: a housekeeping sweep does not chmod an operator\'s directory');
    }

    public function testANonWritableOwnedDirectoryIsRefused(): void
    {
        $dir = $this->scratch . '/read-only-home';
        mkdir($dir, 0o700);
        chmod($dir, 0o500);
        self::assertSame(0o500, fileperms($dir) & 0o777, 'fixture landed as intended');

        $reason = Housekeeping::checkActive($dir);

        self::assertIsString($reason, 'an active session must be able to WRITE its store');
        self::assertStringContainsString('not writable', $reason);
        self::assertSame(0o500, fileperms($dir) & 0o777, 'refusing still never repairs');
    }

    public function testATightenedOwnerOnlyDirectoryIsAcceptedAndNeverRepaired(): void
    {
        $dir = $this->scratch . '/tightened';
        mkdir($dir, 0o700);
        chmod($dir, 0o600);
        self::assertSame(0o600, fileperms($dir) & 0o777, 'fixture landed as intended');

        self::assertNull(
            Housekeeping::checkActive($dir),
            'tighter than asked is still ours alone — the audit precedent judges foreign BITS, not equality',
        );
        self::assertTrue(Housekeeping::isActive($dir));
        self::assertSame(0o600, fileperms($dir) & 0o777, 'an accepted directory is never widened back to 0700 either');
    }

    public function testAPrivateHomeDirectoryPassesViaThePrivateDirIdiom(): void
    {
        $home = $this->scratch . '/session-home';

        self::assertIsString(Housekeeping::checkActive($home), 'before minting, the home is simply missing');

        PrivateDir::ensure($home, 'session home');

        self::assertNull(Housekeeping::checkActive($home), 'the minting half and the judging half must agree on 0700');
        self::assertSame(
            Housekeeping::PRIVATE_MODE,
            fileperms($home) & 0o777,
            'the private home is exactly 0700 — not merely not-world-writable',
        );
    }
}
