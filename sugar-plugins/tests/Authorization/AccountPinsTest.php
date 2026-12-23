<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Tests\Support\Scratch;

final class AccountPinsTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = Scratch::dir('pins');
        $this->path = AccountPins::pathIn($this->dir, 'msteams');
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    public function testTheFirstMatchTiesAUserAndAnAccountBothWays(): void
    {
        $pins = AccountPins::open($this->path);

        self::assertTrue($pins->pin('msteams', 't', 'u-1', '42'));
        self::assertTrue($pins->pin('msteams', 't', 'u-1', '42'), 'the same pair again');
        self::assertFalse($pins->pin('msteams', 't', 'u-1', '43'), 'the user with another account');
        self::assertFalse($pins->pin('msteams', 't', 'u-2', '42'), 'the account with another user');
        self::assertSame('42', $pins->accountOf('msteams', 't', 'u-1'));
        self::assertSame('u-1', $pins->userOf('msteams', 't', '42'));
        self::assertNull($pins->accountOf('msteams', 't', 'u-2'));
        self::assertNull($pins->userOf('msteams', 't', '43'));
    }

    public function testAgreesAnswersTheSameWithoutWriting(): void
    {
        $pins = AccountPins::open($this->path);
        self::assertTrue($pins->agrees('msteams', 't', 'u-1', '42'));
        self::assertNull($pins->accountOf('msteams', 't', 'u-1'));

        $pins->pin('msteams', 't', 'u-1', '42');
        self::assertTrue($pins->agrees('msteams', 't', 'u-1', '42'));
        self::assertFalse($pins->agrees('msteams', 't', 'u-1', '43'));
        self::assertFalse($pins->agrees('msteams', 't', 'u-2', '42'));
        self::assertTrue($pins->agrees('msteams', 't', 'u-2', '43'));
    }

    public function testTenantsAndPlatformsAreSeparate(): void
    {
        $pins = AccountPins::open($this->path);
        $pins->pin('msteams', 't-1', 'u-1', '42');

        self::assertTrue($pins->pin('msteams', 't-2', 'u-1', '43'));
        self::assertTrue($pins->pin('discord', 't-1', 'u-1', '42'));
    }

    public function testIdsAreComparedExactly(): void
    {
        $pins = AccountPins::open($this->path);
        $pins->pin('msteams', 't', 'u-a', '42');

        self::assertFalse($pins->pin('msteams', 't', 'U-A', '42'), 'another spelling is another user');
        self::assertTrue($pins->pin('msteams', 't', 'u-b', '042'), 'account ids are text, not numbers');
        self::assertTrue($pins->pin('msteams', 't', "x'; DROP TABLE account_pins; --", "' OR 1=1"));
        self::assertSame('42', $pins->accountOf('msteams', 't', 'u-a'));
    }

    public function testAGuidIsTheSameIdInCapitals(): void
    {
        $guid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeee01';
        $pins = AccountPins::open($this->path);
        self::assertTrue($pins->pin('msteams', \strtoupper($guid), \strtoupper($guid), '42'));

        self::assertSame('42', $pins->accountOf('msteams', $guid, $guid));
        self::assertSame($guid, $pins->userOf('msteams', \strtoupper($guid), '42'));
        self::assertTrue($pins->agrees('msteams', $guid, \strtoupper($guid), '42'));
        self::assertTrue($pins->forget('msteams', \strtoupper($guid), \strtoupper($guid)));
        self::assertNull($pins->accountOf('msteams', $guid, $guid));
    }

    public function testForgetRemovesOnePin(): void
    {
        $pins = AccountPins::open($this->path);
        $pins->pin('msteams', 't', 'u-1', '42');
        $pins->pin('msteams', 't', 'u-2', '43');

        self::assertFalse($pins->forget('msteams', 'other', 'u-1'));
        self::assertTrue($pins->forget('msteams', 't', 'u-1'));
        self::assertFalse($pins->forget('msteams', 't', 'u-1'));
        self::assertTrue($pins->pin('msteams', 't', 'u-3', '42'));
        self::assertSame('43', $pins->accountOf('msteams', 't', 'u-2'));
    }

    public function testPinsOutliveTheProcessAndAreSharedBetweenOpenFiles(): void
    {
        $bot = AccountPins::open($this->path);
        $bot->pin('msteams', 't', 'u-1', '42');
        $tool = AccountPins::openExisting($this->path);

        self::assertNotNull($tool);
        self::assertSame('42', $tool->accountOf('msteams', 't', 'u-1'));
        $tool->forget('msteams', 't', 'u-1');
        self::assertNull($bot->accountOf('msteams', 't', 'u-1'));
    }

    public function testLookingForAMissingFileCreatesNothing(): void
    {
        self::assertNull(AccountPins::openExisting($this->path));
        self::assertDirectoryDoesNotExist(\dirname($this->path));
    }

    public function testManyProcessesMayCreateTheFileAndClaimOneAccount(): void
    {
        $autoload = \var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $code = "require {$autoload}; while (!file_exists(\$argv[1] . '.go')) { usleep(500); }"
            . ' $pins = SugarCraft\Plugins\Authorization\AccountPins::open($argv[1]);'
            . ' echo $pins->pin("msteams", "t", $argv[2], "42") ? "mine" : "taken";';
        $children = [];
        foreach (\range(1, 6) as $i) {
            $process = \proc_open([\PHP_BINARY, '-r', $code, '--', $this->path, "u-{$i}"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $children[] = [$process, $pipes];
        }
        \mkdir(\dirname($this->path), 0700);
        \touch($this->path . '.go');

        $said = [];
        foreach ($children as [$process, $pipes]) {
            $said[] = \stream_get_contents($pipes[1]) . \stream_get_contents($pipes[2]);
            \proc_close($process);
        }
        \sort($said);
        self::assertSame(['mine', 'taken', 'taken', 'taken', 'taken', 'taken'], $said);
    }

    public function testTheFileIsPrivate(): void
    {
        $this->posixOnly();
        $umask = \umask(0);
        try {
            AccountPins::open($this->path)->pin('msteams', 't', 'u-1', '42');
        } finally {
            self::assertSame(0, \umask($umask), 'the caller keeps its own mask');
        }

        self::assertSame(0600, \fileperms($this->path) & 0777);
        self::assertSame(0700, \fileperms(\dirname($this->path)) & 0777);
        self::assertSame(['account-pins.db'], \array_values(\array_diff(\scandir(\dirname($this->path)) ?: [], ['.', '..'])));
    }

    public function testAFileOthersCouldHaveChangedIsRefused(): void
    {
        $this->posixOnly();
        AccountPins::open($this->path);

        foreach ([0602, 0620] as $mode) {
            \chmod($this->path, $mode);
            $this->assertRefused('changed by other users');
        }
        \chmod($this->path, 0644);
        AccountPins::open($this->path);
        \clearstatcache();
        self::assertSame(0600, \fileperms($this->path) & 0777, 'one that others could only read is closed to them');

        foreach ([0777, 0770, 0720, 0702] as $mode) {
            \chmod(\dirname($this->path), $mode);
            $this->assertRefused('changed by other users');
        }
        \chmod(\dirname($this->path), 0750);
        AccountPins::open($this->path);
    }

    public function testASymlinkIsRefused(): void
    {
        $this->posixOnly();
        \mkdir(\dirname($this->path), 0700);
        \symlink($this->dir . '/elsewhere.db', $this->path);

        $this->assertRefused('symbolic link');
        self::assertFileDoesNotExist($this->dir . '/elsewhere.db');
    }

    public function testAFileOfANewerVersionOrOfAnotherKindIsRefused(): void
    {
        AccountPins::open($this->path);
        $db = new \PDO('sqlite:' . $this->path);
        $db->exec('PRAGMA user_version = 99');
        unset($db);
        $this->assertRefused('newer version');

        \file_put_contents($this->path, \str_repeat('not a database ', 100));
        $this->assertRefused('cannot be opened');
    }

    private function assertRefused(string $why): void
    {
        try {
            AccountPins::open($this->path);
            self::fail('opened pins that cannot be trusted');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString($why, $e->getMessage());
            self::assertStringNotContainsString($this->dir, $e->getMessage());
        }
    }

    private function posixOnly(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('File modes are a POSIX matter.');
        }
    }
}
