<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Cli\LaunchContext;

/**
 * What a background session takes over from the command line of the launch
 * that starts it: the file `--config` names, with the permission mode and
 * rules in it, the two locks `--restricted` and `--safe-mode`,
 * `--incognito`, under which no session is stored, and `--model`,
 * `--max-cost` and `--max-turns`. None of the last three has a value here
 * that the user did not give, and the model a session was started for goes
 * before the one of the launch ({@see BackgroundSessionRunner::backend()}).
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

    /** @return array{config?: string, restricted?: true, safeMode?: true, incognito?: true, model?: string, maxCost?: string, maxTurns?: string} this launch's, for the daemon's start */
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
            ...array_filter([
                'model' => LaunchContext::modelOverride(),
                'maxCost' => LaunchContext::maxCostOverride(),
                'maxTurns' => LaunchContext::maxTurnsOverride(),
            ], static fn (?string $value): bool => $value !== null),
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
        if (\is_string($launch['model'] ?? null)) {
            LaunchContext::useModel($launch['model']);
        }
        if (\is_string($launch['maxCost'] ?? null)) {
            LaunchContext::useMaxCost($launch['maxCost']);
        }
        if (\is_string($launch['maxTurns'] ?? null)) {
            LaunchContext::useMaxTurns($launch['maxTurns']);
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
