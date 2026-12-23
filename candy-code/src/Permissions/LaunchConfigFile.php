<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Support\HomeDirectory;

/**
 * The file `--config` names, under every path and spelling a call can name it
 * by.
 *
 * It takes the place of `~/.candy-code/config.json`: the permission mode, the
 * rules and the trust lists are read from it, now and at the start of every
 * background session. A write to it is the self-grant the pattern of the home
 * file is there for, and nothing in its own path says so.
 *
 * A background session has the path from the launch that started it
 * ({@see \SugarCraft\Code\Background\InheritedLaunch}).
 */
final readonly class LaunchConfigFile
{
    /** What a call that names the file is judged as: {@see \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook::WRITE_ONLY_PATTERNS} meets it. */
    public const JUDGED_AS = 'the file this session was launched with (--config), protected as ~/.candy-code/config.json';

    /** More links than this in a row lead nowhere. */
    private const MAX_LINKS = 8;

    /**
     * @param list<string> $paths the file and each link on the way to it, absolute
     * @param string $mention the pattern of a text that names one of them
     */
    private function __construct(public array $paths, private string $mention) {}

    /** The file of this launch, or null when it has none of its own. */
    public static function of(string $projectRoot): ?self
    {
        $named = LaunchContext::configPathOverride();
        if ($named === null || $named === '') {
            return null;
        }
        $base = (string) getcwd();
        $paths = [];
        for ($next = $named; $next !== null && \count($paths) < self::MAX_LINKS;) {
            $paths[] = str_starts_with($next, '/') || \DIRECTORY_SEPARATOR !== '/' ? $next : $base . '/' . $next;
            $at = end($paths);
            // Its directory resolved, the last name not: that one may be the link.
            $directory = realpath(\dirname($at));
            if ($directory !== false) {
                $at = $paths[] = rtrim($directory, '/') . '/' . basename($at);
            }
            $target = is_link($at) ? @readlink($at) : false;
            $next = $target === false ? null : $target;
            $base = \dirname($at);
        }
        $real = realpath($paths[0]);
        $paths = array_values(array_unique($real === false ? $paths : [...$paths, $real]));

        return new self($paths, self::mention($paths, $projectRoot));
    }

    /** Whether $text, a word of a call or a whole line of it, names the file. */
    public function isNamedIn(string $text): bool
    {
        return preg_match($this->mention, $text) === 1;
    }

    /** @param list<string> $paths */
    private static function mention(array $paths, string $projectRoot): string
    {
        $home = HomeDirectory::resolved();
        $names = [];
        foreach ($paths as $path) {
            $names[] = '(?<![\w.-])' . preg_quote($path, '#');
            foreach (self::spellingsOf($home) as $directory) {
                if (str_starts_with($path, $directory)) {
                    $names[] = '(?<![\w.-])(?:~|\$HOME|\$\{HOME\})/' . preg_quote(substr($path, \strlen($directory)), '#');
                }
            }
            foreach (self::spellingsOf($projectRoot) as $directory) {
                if (str_starts_with($path, $directory)) {
                    $names[] = '(?<![\w./-])(?:(?:\$PWD|\$\{PWD\}|\.)/)*' . preg_quote(substr($path, \strlen($directory)), '#');
                }
            }
        }

        return '#(?:' . implode('|', array_unique($names)) . ')(?![\w.-])#';
    }

    /** @return list<string> $directory as given and resolved, each with a slash at its end */
    private static function spellingsOf(?string $directory): array
    {
        if ($directory === null || $directory === '') {
            return [];
        }

        return array_values(array_unique(array_map(
            static fn (string $path): string => rtrim($path, '/') . '/',
            array_filter([$directory, realpath($directory)], is_string(...)),
        )));
    }
}
