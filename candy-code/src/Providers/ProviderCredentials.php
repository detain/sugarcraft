<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use SugarCraft\Code\Support\ProcessContainment;

/**
 * What each provider type needs before it can answer, and whether this machine
 * already has it.
 *
 * `candy-code login` and the provider setup wizard used to keep separate ideas
 * of this: the wizard asked for an API key for every type, also for those that
 * have none.
 */
final class ProviderCredentials
{
    /**
     * The environment variable each key provider reads.
     *
     * @var array<string, string>
     */
    private const KEY_ENVS = [
        'openai' => 'OPENAI_API_KEY',
        'azure' => 'AZURE_OPENAI_API_KEY',
        'anthropic' => 'ANTHROPIC_API_KEY',
        'gemini' => 'GEMINI_API_KEY',
        'openrouter' => 'OPENROUTER_API_KEY',
    ];

    /**
     * The vendor's own login command.
     *
     * @var array<string, list<string>>
     */
    private const LOGIN_COMMANDS = [
        'claude-code' => ['claude', 'auth', 'login'],
        'codex' => ['codex', 'login'],
    ];

    /**
     * What gives the remaining types access. Variables that only configure
     * them (a region, say) are left out: finding one means nothing.
     *
     * @var array<string, list<string>>
     */
    private const ENVIRONMENT = [
        'sglang' => ['OPENAI_BASE_URL'],
        'custom' => ['OPENAI_BASE_URL'],
        'bedrock' => ['AWS_ACCESS_KEY_ID', 'AWS_PROFILE'],
        'vertex' => ['GOOGLE_APPLICATION_CREDENTIALS', 'GCP_PROJECT_ID'],
    ];

    private function __construct()
    {
    }

    public static function kind(string $type): ProviderCredentialKind
    {
        return match (true) {
            isset(self::LOGIN_COMMANDS[$type]) => ProviderCredentialKind::VendorLogin,
            isset(self::KEY_ENVS[$type]) => ProviderCredentialKind::ApiKey,
            $type === 'bedrock', $type === 'vertex' => ProviderCredentialKind::Ambient,
            // `custom`, `sglang` and any name a config file declares: all of
            // them are an address the user has to supply.
            default => ProviderCredentialKind::Endpoint,
        };
    }

    /** @return list<string> argv of the vendor's login, empty for the other kinds */
    public static function loginCommand(string $type): array
    {
        return self::LOGIN_COMMANDS[$type] ?? [];
    }

    /** The variable a key provider reads, or null for the other kinds. */
    public static function keyEnv(string $type): ?string
    {
        return self::KEY_ENVS[$type] ?? null;
    }

    /** @return list<string> the variables that give the provider access */
    public static function environment(string $type): array
    {
        return isset(self::KEY_ENVS[$type]) ? [self::KEY_ENVS[$type]] : (self::ENVIRONMENT[$type] ?? []);
    }

    /**
     * What this machine already has for the type — `$OPENAI_API_KEY`, `claude`,
     * `config.json` — or null. It names a source and never returns a value.
     *
     * A hit means "worth trying first", not "works": a key may be revoked and
     * a CLI may be logged out. Credentials the cloud SDKs keep in files are not
     * looked for.
     *
     * @param array<string, mixed>           $stored the user config's `providers` map
     * @param (\Closure(string): bool)|null  $envSet whether a variable is set and not empty
     * @param (\Closure(string): bool)|null  $onPath whether a program is on PATH
     */
    public static function detected(string $type, array $stored = [], ?\Closure $envSet = null, ?\Closure $onPath = null): ?string
    {
        $envSet ??= static fn (string $name): bool => \trim((string) \getenv($name)) !== '';
        $onPath ??= static fn (string $binary): bool => ProcessContainment::locateOnPath($binary) !== '';

        $binary = self::LOGIN_COMMANDS[$type][0] ?? null;
        if ($binary !== null) {
            return $onPath($binary) ? $binary : null;
        }

        $block = $stored[$type] ?? null;
        $slot = self::kind($type) === ProviderCredentialKind::Endpoint ? 'baseUrl' : 'apiKey';
        if (\is_array($block) && \is_string($block[$slot] ?? null) && $block[$slot] !== '') {
            return 'config.json';
        }

        foreach (self::environment($type) as $name) {
            if ($envSet($name)) {
                return '$' . $name;
            }
        }

        return null;
    }

    /**
     * {@see detected()} for a whole roster, hits only.
     *
     * @param list<string>         $types
     * @param array<string, mixed> $stored
     * @return array<string, string> type => source
     */
    public static function detectedAmong(array $types, array $stored = []): array
    {
        $found = [];
        foreach ($types as $type) {
            $source = self::detected($type, $stored);
            if ($source !== null) {
                $found[$type] = $source;
            }
        }

        return $found;
    }
}
