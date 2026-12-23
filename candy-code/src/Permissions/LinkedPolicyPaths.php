<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\HomeDirectory;

/**
 * The places a policy path of the project or the home directory leads to by a
 * symbolic link.
 *
 * `.candy-code/workflows` may be a link to `wf/`. A write to `wf/deploy.yaml`
 * then saves a workflow, and its own path says nothing about that. This class
 * gives such a path the name it has through the link, so that the patterns of
 * {@see \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook} meet it.
 *
 * The file `--config` names is such a place too, without a link: it is read
 * for `~/.candy-code/config.json` ({@see LaunchConfigFile}).
 */
final readonly class LinkedPolicyPaths
{
    /** What the hook's patterns name in each dot directory; the directory itself may be the link too. */
    private const NAMES = [
        '.candy-code' => [
            'config.json', 'hooks.yaml', 'settings.json', 'settings.local.json',
            'skills', 'commands', 'rules', 'agents', 'workflows', 'skills-proposed',
        ],
        '.claude' => ['settings.json', 'settings.local.json', 'skills', 'agents', 'commands'],
        '.opencode' => ['skills', 'agents', 'agent', 'commands', 'command'],
    ];

    /** @param array<string, string> $places where a link leads => the policy path that leads there */
    private function __construct(private string $root, private array $places, private ?LaunchConfigFile $config = null) {}

    public static function of(string $projectRoot): self
    {
        $root = $projectRoot === '' ? (string) getcwd() : $projectRoot;
        // An earlier call may have made the link; PHP remembers for two minutes.
        clearstatcache(true);
        $places = [];
        foreach (array_unique(array_filter([$root, HomeDirectory::resolved()])) as $base) {
            $real = realpath($base);
            if ($real === false) {
                continue;
            }
            foreach (self::names() as $name) {
                $path = rtrim($real, '/') . '/' . $name;
                $leads = is_link($path) && !file_exists($path)
                    ? self::target($path) // nothing is there yet, and what is made there counts
                    : realpath($path);
                if (is_string($leads) && $leads !== $path) {
                    $places[$leads] ??= $path;
                }
            }
        }
        $config = LaunchConfigFile::of($root);
        foreach ($config->paths ?? [] as $path) {
            // Over what the path is besides: this one is never only asked about.
            $places[$path] = LaunchConfigFile::JUDGED_AS;
        }
        // The nearest place first: one link may lead below another.
        uksort($places, static fn (string $a, string $b): int => \strlen($b) <=> \strlen($a));

        return new self($root, $places, $config);
    }

    /** The policy path $path is reached by through a link, what the file of `--config` is judged as, or null. */
    public function nameOf(string $path): ?string
    {
        if ($this->places === [] || $path === '') {
            return null;
        }
        if ($this->config?->isNamedIn($path) === true) {
            return LaunchConfigFile::JUDGED_AS;
        }
        if (str_contains($path, "\0")) {
            return null;
        }
        $real = PolicyAskScope::canonical($path, $this->root, false);
        if ($real === null) {
            return null;
        }
        foreach ($this->places as $place => $name) {
            if ($real === $place || str_starts_with($real, rtrim($place, '/') . '/')) {
                return $name . substr($real, \strlen(rtrim($place, '/')));
            }
        }

        return null;
    }

    /**
     * $paths and the policy path of each that a link leads to.
     *
     * @param list<string> $paths
     * @param list<string> $lines the shell lines $paths were read from, which may
     *        change the `--config` file, or put another in its place, without naming it ({@see LaunchConfigLine})
     * @param bool $whole whether they are all that is run: they may then name it when they only read
     * @return list<string>
     */
    public function named(array $paths, array $lines = [], bool $whole = false): array
    {
        if ($this->places === []) {
            return $paths;
        }

        $names = array_unique(array_filter(array_map($this->nameOf(...), $paths)));
        $launch = array_filter($names, static fn (string $name): bool => str_starts_with($name, LaunchConfigFile::JUDGED_AS));
        if ($this->config !== null && $lines !== []) {
            $line = LaunchConfigLine::of($this->config, $this->root);
            if ($launch !== [] && $whole && array_filter($lines, static fn (string $said): bool => !$line::onlyReads($said)) === []) {
                $names = array_diff($names, $launch);
            } elseif ($launch === [] && array_filter($lines, $line->mayReach(...)) !== []) {
                $names[] = LaunchConfigFile::JUDGED_AS;
            }
        }

        return [...$paths, ...array_values($names)];
    }

    /** @return list<string> */
    private static function names(): array
    {
        $names = ['.mcp.json'];
        foreach (self::NAMES as $directory => $entries) {
            $names[] = $directory;
            foreach ($entries as $entry) {
                $names[] = $directory . '/' . $entry;
            }
        }

        return $names;
    }

    private static function target(string $link): ?string
    {
        $target = @readlink($link);

        return $target === false ? null : PolicyAskScope::canonical($target, \dirname($link), false);
    }
}
