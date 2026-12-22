<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Providers;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Providers\ProviderCredentialKind;
use SugarCraft\Code\Providers\ProviderCredentials;
use SugarCraft\Code\Providers\ProviderFactory;

/** The one table `candy-code login`, the provider setup wizard and the palette share. */
final class ProviderCredentialsTest extends TestCase
{
    public function testEveryBuiltInTypeHasItsKind(): void
    {
        $kinds = [];
        foreach ((new ProviderFactory())->availableTypes() as $type) {
            $kinds[$type] = ProviderCredentials::kind($type);
        }
        ksort($kinds);

        self::assertSame([
            'anthropic' => ProviderCredentialKind::ApiKey,
            'azure' => ProviderCredentialKind::ApiKey,
            'bedrock' => ProviderCredentialKind::Ambient,
            'claude-code' => ProviderCredentialKind::VendorLogin,
            'codex' => ProviderCredentialKind::VendorLogin,
            'custom' => ProviderCredentialKind::Endpoint,
            'gemini' => ProviderCredentialKind::ApiKey,
            'openai' => ProviderCredentialKind::ApiKey,
            'openrouter' => ProviderCredentialKind::ApiKey,
            'sglang' => ProviderCredentialKind::Endpoint,
            'vertex' => ProviderCredentialKind::Ambient,
        ], $kinds, 'a new provider type says here how it gets its credential');
    }

    /** The variable named to the user is the one the factory reads. */
    public function testTheKeyVariableIsTheOneTheFactoryReads(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(ProviderFactory::class))->getFileName());
        foreach ((new ProviderFactory())->availableTypes() as $type) {
            $env = ProviderCredentials::keyEnv($type);
            self::assertSame(ProviderCredentials::kind($type) === ProviderCredentialKind::ApiKey, $env !== null, $type);
            if ($env !== null) {
                self::assertStringContainsString("getenv('{$env}')", $source, $type);
            }
        }
    }

    public function testDetectionNamesTheSourceAndNeverTheValue(): void
    {
        $no = static fn (string $name): bool => false;
        $only = static fn (string $wanted): \Closure => static fn (string $name): bool => $name === $wanted;

        self::assertSame('claude', ProviderCredentials::detected('claude-code', [], $no, $only('claude')));
        self::assertNull(ProviderCredentials::detected('codex', [], $no, $only('claude')));
        self::assertSame('$GEMINI_API_KEY', ProviderCredentials::detected('gemini', [], $only('GEMINI_API_KEY'), $no));
        self::assertNull(ProviderCredentials::detected('gemini', [], $only('OPENAI_API_KEY'), $no));
        self::assertSame('$AWS_PROFILE', ProviderCredentials::detected('bedrock', [], $only('AWS_PROFILE'), $no));
        self::assertNull(ProviderCredentials::detected('bedrock', [], $only('AWS_REGION'), $no), 'a region is not a credential');
        self::assertSame('config.json', ProviderCredentials::detected('openai', ['openai' => ['type' => 'openai', 'apiKey' => 'sk-secret']], $no, $no));
        self::assertSame('config.json', ProviderCredentials::detected('sglang', ['sglang' => ['type' => 'sglang', 'baseUrl' => 'http://x']], $no, $no));
        self::assertNull(ProviderCredentials::detected('sglang', ['sglang' => ['type' => 'sglang', 'apiKey' => 'sk']], $no, $no), 'a key without an address reaches nothing');
        self::assertNull(ProviderCredentials::detected('openai', ['openai' => ['type' => 'openai', 'apiKey' => '']], $no, $no));
        self::assertNull(ProviderCredentials::detected('openai', ['openai' => ['apiKey' => 'sk-secret']], $no, $no), 'a launch does not read a block without a type');
    }
}
