<?php

declare(strict_types=1);

namespace SugarCraft\Top\Support;

/**
 * The one environment ladder behind every per-user path in candy-top.
 *
 * Three loaders used to carry three different shapes of the same lookup:
 * ConfigFile's five-arm chain (XDG → HOME → APPDATA → USERPROFILE),
 * ThemeRegistry's two-arm slash-only chain (XDG accepted even when relative)
 * and TreeStateFile's two-arm POSIX-gated chain (a Windows host with only
 * APPDATA got null and the state silently never landed). candy-top-002/005
 * fold them onto this resolver with ConfigFile's ladder as the reference
 * semantics; each caller keeps its own subdir and file name.
 *
 * The lookup is env-driven, not OS-gated, so a Git-Bash `$HOME` keeps its
 * existing path untouched while native cmd/PowerShell hosts (candy-top-128,
 * which carry neither HOME nor XDG_*) resolve through the Windows tail
 * instead of refusing.
 */
final class UserDirs
{
    /**
     * First usable root of the ladder, with $segments appended:
     *  1. `$xdgVar`, when absolute — per the XDG base-directory spec a
     *     relative value is invalid and ignored;
     *  2. `$HOME/$homeSubdir`;
     *  3. `$APPDATA` — the platform's config-home equivalent (like Go's
     *     os.UserConfigDir), joined directly;
     *  4. `$USERPROFILE/$homeSubdir` — the home equivalent, mirroring the
     *     `$HOME/$homeSubdir` shape;
     *  5. null.
     *
     * Windows-shaped roots mix both separators freely ('C:\Users\x'); PHP
     * and the Win32 file APIs accept '/' in every position, so only a
     * trailing native separator is trimmed before joining.
     *
     * @param array<string, string>|null $env Environment override (tests); null reads the process env.
     * @param non-empty-string           $xdgVar    XDG base-directory variable to consult first.
     * @param string                     $homeSubdir Home-relative subpath (e.g. '.config', '.local/state').
     * @param string                     $segments  Path parts appended to the resolved root.
     */
    public static function resolve(?array $env, string $xdgVar, string $homeSubdir, string ...$segments): ?string
    {
        $get = static function (string $name) use ($env): string {
            if ($env !== null) {
                return (string) ($env[$name] ?? '');
            }
            $value = getenv($name);

            return $value === false ? '' : $value;
        };

        $xdg = $get($xdgVar);
        if ($xdg !== '' && str_starts_with($xdg, '/')) {
            return self::join(rtrim($xdg, '/'), $segments);
        }
        $home = $get('HOME');
        if ($home !== '') {
            return self::join(rtrim($home, '/') . '/' . $homeSubdir, $segments);
        }
        $appData = $get('APPDATA');
        if ($appData !== '') {
            return self::join(rtrim($appData, '/\\'), $segments);
        }
        $userProfile = $get('USERPROFILE');
        if ($userProfile !== '') {
            return self::join(rtrim($userProfile, '/\\') . '/' . $homeSubdir, $segments);
        }

        return null;
    }

    /**
     * @param list<string> $segments
     */
    private static function join(string $root, array $segments): string
    {
        return $segments === [] ? $root : $root . '/' . implode('/', $segments);
    }
}
