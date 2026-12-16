<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Top\Support\UserDirs;

/**
 * candy-top-002/005: the one env ladder behind ConfigFile, ThemeRegistry and
 * TreeStateFile. Each polarity is pinned here once, and again per-loader
 * through the callers' own path tests, so a reverted fold reddens both the
 * shared arm and the loader that lost its ladder.
 */
final class UserDirsTest extends TestCase
{
    public function testAbsoluteXdgWinsAndKeepsItsOwnShape(): void
    {
        $this->assertSame(
            '/x/cfg/candy-top/file',
            UserDirs::resolve(['XDG_CONFIG_HOME' => '/x/cfg/', 'HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'file'),
            'a trailing slash on the XDG root is trimmed once before joining',
        );
        $this->assertSame(
            '/x/cfg/candy-top/file',
            UserDirs::resolve(['XDG_CONFIG_HOME' => '/x/cfg', 'HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'file'),
        );
    }

    public function testRelativeXdgIsRejectedPerTheBaseDirectorySpec(): void
    {
        $this->assertSame(
            '/h/.config/candy-top/file',
            UserDirs::resolve(['XDG_CONFIG_HOME' => 'relative/cfg', 'HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'file'),
        );
        $this->assertSame(
            '/h/.config/candy-top/file',
            UserDirs::resolve(['XDG_CONFIG_HOME' => '', 'HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'file'),
            'an empty XDG value falls through like an absent one',
        );
    }

    public function testHomeFallbackUsesThePerPurposeSubdir(): void
    {
        $this->assertSame(
            '/h/.local/state/candy-top/file',
            UserDirs::resolve(['HOME' => '/h'], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
        );
        $this->assertSame(
            '/h/.config/candy-top/themes',
            UserDirs::resolve(['HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'themes'),
            'the subdir is per-purpose: state and config roots never collapse onto each other',
        );
    }

    public function testWindowsTailLandsWhenNoPosixRootExists(): void
    {
        $this->assertSame(
            'C:\\Users\\u\\AppData\\Roaming/candy-top/file',
            UserDirs::resolve(['APPDATA' => 'C:\\Users\\u\\AppData\\Roaming\\'], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
            'APPDATA is joined directly and only its trailing native separator is trimmed',
        );
        $this->assertSame(
            'C:\\Users\\u/.local/state/candy-top/file',
            UserDirs::resolve(['USERPROFILE' => 'C:\\Users\\u'], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
            'USERPROFILE mirrors the HOME/$homeSubdir shape',
        );
        $this->assertSame(
            'C:\\Users\\u\\AppData\\Roaming/candy-top/file',
            UserDirs::resolve(['USERPROFILE' => 'C:\\Users\\u', 'APPDATA' => 'C:\\Users\\u\\AppData\\Roaming'], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
            'APPDATA wins over USERPROFILE, as XDG wins over HOME',
        );
        $this->assertSame(
            'C:\\Users\\u/.local/state/candy-top/file',
            UserDirs::resolve(['APPDATA' => '', 'USERPROFILE' => 'C:\\Users\\u'], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
            'an empty APPDATA falls through, like an empty HOME does',
        );
    }

    public function testPosixRootsStayAheadOfTheWindowsTail(): void
    {
        // Git-Bash sets HOME alongside the Windows vars; the established
        // location must not churn for existing installs.
        $this->assertSame(
            '/h/.local/state/candy-top/file',
            UserDirs::resolve([
                'HOME' => '/h',
                'USERPROFILE' => 'C:\\Users\\u',
                'APPDATA' => 'C:\\Users\\u\\AppData\\Roaming',
            ], 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
        );
    }

    public function testNullWhenNothingIsUsable(): void
    {
        $this->assertNull(UserDirs::resolve([], 'XDG_CONFIG_HOME', '.config', 'candy-top', 'file'));
    }

    public function testNullEnvReadsTheProcessEnvironment(): void
    {
        $state = getenv('XDG_STATE_HOME');
        $home = getenv('HOME');
        $appData = getenv('APPDATA');
        $userProfile = getenv('USERPROFILE');
        putenv('XDG_STATE_HOME=');
        putenv('HOME=');
        putenv('APPDATA=C:\\Windows\\Temp\\AppData');
        putenv('USERPROFILE=');
        try {
            $this->assertSame(
                'C:\\Windows\\Temp\\AppData/candy-top/file',
                UserDirs::resolve(null, 'XDG_STATE_HOME', '.local/state', 'candy-top', 'file'),
                'with the POSIX roots cleared from the process env, the ladder must still reach APPDATA',
            );
        } finally {
            putenv($state === false ? 'XDG_STATE_HOME' : 'XDG_STATE_HOME=' . $state);
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
            putenv($appData === false ? 'APPDATA' : 'APPDATA=' . $appData);
            putenv($userProfile === false ? 'USERPROFILE' : 'USERPROFILE=' . $userProfile);
        }
    }

    public function testSegmentsMayBeEmptyForADirectoryRoot(): void
    {
        $this->assertSame(
            '/x/cfg/candy-top',
            UserDirs::resolve(['XDG_CONFIG_HOME' => '/x/cfg'], 'XDG_CONFIG_HOME', '.config', 'candy-top'),
        );
        $this->assertSame(
            '/h/.config/candy-top',
            UserDirs::resolve(['HOME' => '/h'], 'XDG_CONFIG_HOME', '.config', 'candy-top'),
        );
    }
}
