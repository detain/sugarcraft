<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Agents\ModelChoice;
use SugarCraft\Code\Agents\ModelDecision;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Providers\ReportsServedModel;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * The one model ladder: session equality, then `modelAliases`, then the
 * tier-name walk, then what the server says it serves — and never a refusal.
 */
final class ModelChoiceTest extends TestCase
{
    public function testTheSessionModelAndAnEmptyAskPinNothing(): void
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm');

        self::assertNull(self::ask($engine, 'm')->pin);
        self::assertFalse(self::ask($engine, 'm')->fellBack());
        self::assertNull(ModelChoice::decide($engine, self::agent(inherits: true), '', ModelAliases::none())->pin);
    }

    public function testAnInheritAskDefersToTheAgentsOwnModel(): void
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm');

        $decision = ModelChoice::decide($engine, self::agent(model: 'other'), 'inherit', ModelAliases::none());

        self::assertSame('other', $decision->pin);
        self::assertSame('agent "a"', $decision->origin);
    }

    public function testAnAliasIsConsultedBeforeTheTierWalk(): void
    {
        $engine = EngineBackend::new(self::served('Served/Model'), 'default');
        $aliases = ModelAliases::fromConfig(['modelAliases' => ['sonnet' => 'Served/Model']]);

        $decision = self::ask($engine, 'Sonnet', $aliases);

        self::assertSame('Served/Model', $decision->pin);
        self::assertTrue($decision->aliased());
        self::assertFalse($decision->fellBack());
        self::assertSame('Sonnet', $decision->asked);
    }

    public function testAnInheritTargetRunsOnTheSessionModelSilently(): void
    {
        $engine = EngineBackend::new(self::served('Served/Model'), 'default');

        // Any letter case: an `Inherit` target was once pinned as a model id.
        foreach (['inherit', 'Inherit', 'INHERIT'] as $spelling) {
            $decision = self::ask($engine, 'sonnet', ModelAliases::fromConfig(['modelAliases' => ['sonnet' => $spelling]]));

            self::assertNull($decision->pin, $spelling);
            self::assertTrue($decision->silent(), $spelling);
            self::assertFalse($decision->fellBack(), $spelling);
            self::assertFalse($decision->aliased(), $spelling);
        }
    }

    public function testATargetTheServerDoesNotServeFallsBackNamingTheEntry(): void
    {
        $engine = EngineBackend::new(self::served('Served/Model'), 'default');

        $decision = self::ask($engine, 'sonnet', ModelAliases::fromConfig(['modelAliases' => ['sonnet' => 'Other/Model']]));

        self::assertNull($decision->pin);
        self::assertTrue($decision->fellBack());
        self::assertSame('Other/Model', $decision->via);
        self::assertSame('which modelAliases maps to "Other/Model", a model this sglang server does not serve', $decision->why());
    }

    public function testAnUnmappedTierNameFallsBackUnlessTheSessionIsOfThatTier(): void
    {
        $fallback = self::ask(EngineBackend::new(new ScriptedProvider([]), 'qwen'), 'sonnet');
        self::assertTrue($fallback->fellBack());
        self::assertSame('a Claude Code tier name no scripted model answers to', $fallback->why());

        $sameTier = self::ask(EngineBackend::new(new ScriptedProvider([]), 'claude-sonnet-4-6'), 'sonnet');
        self::assertFalse($sameTier->fellBack());
        self::assertNull($sameTier->pin);
    }

    public function testWhatTheServerServesDecidesTheRest(): void
    {
        $engine = EngineBackend::new(self::served('Served/Model'), 'default');

        self::assertSame('Served/Model', self::ask($engine, 'Served/Model')->pin);
        self::assertSame('which this sglang server does not serve', self::ask($engine, 'Other/Model')->why());
        self::assertSame('which is not a model id', self::ask($engine, "two words")->why());
        self::assertSame('free/model', self::ask(EngineBackend::new(new ScriptedProvider([]), 'm'), 'free/model')->pin, 'a provider that names its model per request is trusted with the id');
    }

    private static function ask(EngineBackend $engine, string $model, ?ModelAliases $aliases = null): ModelDecision
    {
        return ModelChoice::resolveAsk($engine, $model, 'this Task call', $aliases ?? ModelAliases::none());
    }

    private static function agent(string $model = '', bool $inherits = false): Agent
    {
        return new Agent(
            name: 'a',
            description: 'a',
            prompt: '',
            model: $model,
            provider: 'test',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: false,
            inheritsModel: $inherits,
        );
    }

    /** A provider named "sglang" that reports serving one model. */
    private static function served(string $model): ProviderInterface
    {
        return new class ($model) implements ProviderInterface, ReportsServedModel {
            public function __construct(private string $served)
            {
            }

            public function servedModel(): ?string
            {
                return $this->served;
            }

            public function noteServedModel(string $servedModel): void
            {
            }

            public function name(): string
            {
                return 'sglang';
            }

            public function supportsStreaming(): bool
            {
                return false;
            }

            public function supportsFunctionCalling(): bool
            {
                return true;
            }

            public function supportsVision(): bool
            {
                return false;
            }

            public function supportsDocuments(): bool
            {
                return false;
            }

            public function supportsJsonSchema(): bool
            {
                return false;
            }

            public function contextWindow(): int
            {
                return 100000;
            }

            public function costPer1kTokens(string $model, string $direction): ?float
            {
                return 0.0;
            }

            public function complete(CompleteRequest $request): CompleteResponse
            {
                return new CompleteResponse(content: 'ok');
            }

            public function completeStream(CompleteRequest $request): \Generator
            {
                yield $this->complete($request);
            }

            public function embeddings(\SugarCraft\Code\Providers\EmbeddingsRequest $request): \SugarCraft\Code\Providers\EmbeddingsResponse
            {
                throw new \LogicException('not used');
            }
        };
    }
}
