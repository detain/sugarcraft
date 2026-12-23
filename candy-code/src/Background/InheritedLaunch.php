<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Cli\LaunchContext;

/**
 * What a background session takes over from the command line of the launch
 * that starts it: the file `--config` names, with the permission mode and
 * rules in it, the two locks `--restricted` and `--safe-mode`, and
 * `--incognito`, under which no session is stored.
 *
 * A daemon inherits the environment and reads the settings files by itself,
 * but not the flags. Without these it judged by `~/.candy-code/config.json`
 * what its session had judged by another file, and had the tools and the trust
 * its session was launched without. The permission mode is the one the session
 * has when it delegates, not one of the launch, and travels with the work
 * ({@see BackgroundSupervisor::spawnSessionAsync()},
 * {@see DelegatedPermissionGate}); a `/bg` session has a mode of its own. An
 * answer given in the session is not packed: it answers what the run asks,
 * where that is put to the session ({@see BackgroundPermissionRelay}).
 *
 * Only the file's path goes over the command line, which others can read.
 */
final class InheritedLaunch
{
    private function __construct()
    {
    }

    /** @return array{config?: string, restricted?: true, safeMode?: true, incognito?: true} this launch's, for the daemon's start */
    public static function pack(): array
    {
        $config = LaunchContext::configPathOverride();
        if ($config !== null && !str_starts_with($config, '/') && \DIRECTORY_SEPARATOR === '/') {
            $config = (getcwd() ?: '') . '/' . $config;
        }

        return [
            ...($config === null ? [] : ['config' => $config]),
            ...(LaunchContext::restricted() ? ['restricted' => true] : []),
            ...(LaunchContext::safeMode() ? ['safeMode' => true] : []),
            ...(LaunchContext::incognito() ? ['incognito' => true] : []),
        ];
    }

    /** Take over what {@see pack()} said, in the daemon, before it reads any setting. */
    public static function adopt(mixed $launch): void
    {
        if (!\is_array($launch)) {
            return;
        }
        if (\is_string($launch['config'] ?? null)) {
            LaunchContext::useConfigPath($launch['config']);
        }
        if (($launch['restricted'] ?? null) === true) {
            LaunchContext::useRestricted(true);
        }
        if (($launch['safeMode'] ?? null) === true) {
            LaunchContext::useSafeMode(true);
        }
        if (($launch['incognito'] ?? null) === true) {
            LaunchContext::useIncognito(true);
        }
    }

    /**
     * Refuse to go on without the file `--config` names: read as an empty one,
     * a file that is gone would drop its rules, the ones that deny among them.
     *
     * @throws \RuntimeException
     */
    public static function requireConfig(): void
    {
        $config = LaunchContext::configPathOverride();
        if ($config !== null && (!is_file($config) || !is_readable($config))) {
            throw new \RuntimeException("the config file {$config}, which the session that started this was launched with (--config), cannot be read, so its permission rules are not known and nothing was run");
        }
    }
}
