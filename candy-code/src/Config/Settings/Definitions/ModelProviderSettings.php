<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Definitions;

use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Config\Settings\ApplyMode;
use SugarCraft\Code\Config\Settings\OptionsSource;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SettingCategory;
use SugarCraft\Code\Config\Settings\SettingDefinition;
use SugarCraft\Code\Config\Settings\SettingDefinitionSet;
use SugarCraft\Code\Config\Settings\SettingType;
use SugarCraft\Code\Config\Settings\UiEditability;
use SugarCraft\Code\Config\Settings\Validator\ModelAliasesValidator;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Providers\ProviderFactory;
use SugarCraft\Code\Providers\ShapesServiceTier;

/**
 * The "Model & Provider" category's keys. One file per category so a step adding a
 * key edits only its category's file (DH-KEYS); {@see \SugarCraft\Code\Config\Settings\SettingsSchema}
 * collects every set.
 */
final class ModelProviderSettings implements SettingDefinitionSet
{
    public static function category(): SettingCategory
    {
        return SettingCategory::ModelProvider;
    }

    public static function definitions(): array
    {
        return [
            SettingDefinition::new('provider', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Egress)
                ->withLayered()
                ->withApplyMode(ApplyMode::Live)
                ->withEnvVar('CANDY_CODE_PROVIDER')
                ->withOptionsSource(OptionsSource::Providers)
                ->withLabel(Lang::t('settings.provider.label'))
                ->withHelp(Lang::t('settings.provider.help'))
                ->withReaderSymbol(Bootstrap::class . '::selectedProviderName')
                ->withReadBy('`Bootstrap::selectedProviderName()`, `backend()`'),
            // D9: the model choice persists per provider, user tier only, so a
            // provider switch lands on the model last chosen FOR THAT provider
            // and a model id is never sent to a provider it was not chosen for.
            // `--model` and $CANDY_CODE_MODEL still outrank it for every provider.
            SettingDefinition::new('models', SettingType::Map, [])
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_MODEL')
                ->withCliFlag('--model')
                ->withLabel(Lang::t('settings.models.label'))
                ->withHelp(Lang::t('settings.models.help'))
                ->withReaderSymbol(Bootstrap::class . '::selectedModelName')
                ->withReadBy('`Bootstrap::selectedModelName()`, `backendFor()`, `selectedProviderLabel()`'),
            // rv-enduser-1: the endpoint lockout fix. A map of provider NAME
            // => partial provider config ({type, baseUrl, apiKey, model?}),
            // layered over the built-in defaults by
            // `Bootstrap::providerConfigFor()` on every wire path. User tier
            // only — the whole map's direction is Egress (it decides where
            // prompts and credentials go), and the doctrine behind
            // `RiskClass::projectSettableAllowed()` refuses to let a
            // checked-out repository redirect the operator's key. Project-side
            // provider NAMES keep flowing through the package's own
            // .candy-code/config.dev.json fixture, unchanged.
            SettingDefinition::new('providers', SettingType::Map, [])
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Egress)
                ->withLayered()
                ->withUi(UiEditability::Complex)
                ->withLabel(Lang::t('settings.providers.label'))
                ->withHelp(Lang::t('settings.providers.help'))
                ->withReaderSymbol(Bootstrap::class . '::providerOverrides')
                ->withReadBy('`Bootstrap::providerOverrides()`, `providerConfigFor()` → `provider()`, `backendFor()`, `workerProviderSpec()`, `toollessBackend()`, `selectedProviderLabel()`, `availableProviders()`'),
            SettingDefinition::new('titleModel', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_TITLE_MODEL')
                ->withLabel(Lang::t('settings.titleModel.label'))
                ->withHelp(Lang::t('settings.titleModel.help'))
                ->withReaderSymbol(Bootstrap::class . '::titleBackend'),
            SettingDefinition::new('summaryModel', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_SUMMARY_MODEL')
                ->withLabel(Lang::t('settings.summaryModel.label'))
                ->withHelp(Lang::t('settings.summaryModel.help'))
                ->withReaderSymbol(Bootstrap::class . '::summaryModel')
                ->withReadBy('`Bootstrap::summaryModel()`, `summaryBackend()`'),
            // C-PRV-3.d: the Advisor tool's model. RISK AND ABSENCE BOTH
            // MATTER — Spend like its siblings, but unlike the titler this key
            // IS the feature's switch: unset, the tool is not offered at all
            // (Bootstrap::advisorBackend() answers null with no fallback
            // ladder, and the catalog lists Advisor among
            // ToolCatalog::CONDITIONAL_BUILDS).
            SettingDefinition::new('advisorModel', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_ADVISOR_MODEL')
                ->withLabel(Lang::t('settings.advisorModel.label'))
                ->withHelp(Lang::t('settings.advisorModel.help'))
                ->withReaderSymbol(Bootstrap::class . '::advisorBackend'),
            SettingDefinition::new('maxOutputTokens', SettingType::Int)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(1)
                ->withLabel(Lang::t('settings.maxOutputTokens.label'))
                ->withHelp(Lang::t('settings.maxOutputTokens.help'))
                ->withReaderSymbol(EngineBackend::class . '::complete'),
            SettingDefinition::new('modelPrices', SettingType::Map, [])
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withUi(UiEditability::Complex)
                ->withLabel(Lang::t('settings.modelPrices.label'))
                ->withHelp(Lang::t('settings.modelPrices.help'))
                ->withReaderSymbol(ProviderFactory::class . '::userTierModelPrices')
                ->withReadBy('`ProviderFactory::createOpenAI()`, `createAnthropic()`, `createVertex()`, `createBedrock()`, `createCustom()` → `userTierModelPrices()`'),
            // A name → model id map for the names presets and plans ask for
            // (Claude Code's `sonnet`, …). Spend like `models`: it decides
            // which model every delegated run bills, so no project may set it.
            SettingDefinition::new(ModelAliases::SETTINGS_KEY, SettingType::Map, [])
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withUi(UiEditability::Complex)
                ->withApplyMode(ApplyMode::NextTurn)
                ->withValidators(ModelAliasesValidator::new())
                ->withLabel(Lang::t('settings.modelAliases.label'))
                ->withHelp(Lang::t('settings.modelAliases.help'))
                ->withReaderSymbol(ModelAliases::class . '::current')
                ->withReadBy('`ModelChoice::decide()` / `resolveAsk()` → `ModelAliases::current()`, for `TaskTool`, workflow stages (`EngineExecutor::modelDecision()`), command `model:` (`TurnController::commandTurnModel()`) and a primary agent\'s preset (`PrimaryAgent::apply()`); `ModelAliases::dialed()` for `--model`, `models`, `/model`, the `titleModel` family, `LaunchContext::summaryModel()`, `autoReviewModel`, skill and prompt-hook `model:`, process-pool stages and the unbound `Task` fallback'),
            SettingDefinition::new('extraBody', SettingType::Map)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Egress)
                ->withLayered()
                ->withUi(UiEditability::Complex)
                ->withLabel(Lang::t('settings.extraBody.label'))
                ->withHelp(Lang::t('settings.extraBody.help'))
                ->withReaderSymbol(ProviderFactory::class . '::createCustom')
                ->withReadBy('`ProviderFactory::createCustom()` → `CustomProvider`'),
            SettingDefinition::new('thinkingBudget', SettingType::Int)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withRange(0)
                ->withLabel(Lang::t('settings.thinkingBudget.label'))
                ->withHelp(Lang::t('settings.thinkingBudget.help'))
                ->withReaderSymbol(ProviderFactory::class . '::createVertex')
                ->withReadBy('`ProviderFactory::createVertex()` → `VertexProvider`, `createAnthropic()` → `AnthropicProvider`'),
            // PRV-2 (§6.5): the reasoning-effort tier, named in words instead
            // of tokens. The number a `thinkingBudget` is for the Anthropic
            // family, this is for every family: each shaped provider maps the
            // tier to its own control (Anthropic/Vertex-anthropic arms map it
            // to a thinking budget, Gemini derives its `thinkingConfig` from
            // it when `thinkingBudget` is unset, OpenAI sends its
            // `reasoning_effort` string, SGLang its validated level), and a
            // provider that shapes nothing refuses `/effort` loudly rather
            // than storing a knob no wire reads.
            SettingDefinition::new('reasoningEffort', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                // Live: a save re-applies it to the running engine
                // (`Chat::applySettings()` → `EngineBackend::withReasoningEffort()`),
                // held until a running turn ends — the same door `maxToolSteps`
                // walks, so `/effort` and the settings panel cannot disagree.
                ->withApplyMode(ApplyMode::Live)
                ->withEnumValues(array_map(static fn (\SugarCraft\Code\Agents\Effort $level): string => $level->value, \SugarCraft\Code\Agents\Effort::cases()))
                ->withLabel(Lang::t('settings.reasoningEffort.label'))
                ->withHelp(Lang::t('settings.reasoningEffort.help'))
                ->withReaderSymbol(Bootstrap::class . '::resolvedReasoningEffort')
                ->withReadBy('`Bootstrap::backend()`, `backendFor()`, `Chat::applySettings()` → `resolvedReasoningEffort()`'),
            // C-PRV-3.a: the service tier, named in words the user can say;
            // each shaped provider spells its own wire value (OpenAI's
            // `service_tier: "priority"` on both arms, Anthropic's
            // `speed: "fast"` on the fast-mode families only). Applied at
            // the launch door (`LaunchContext::backendFor()`'s tail) and by
            // every later engine rebuild — deliberately NOT Live: the live
            // re-apply needs a `Chat::applySettings()` sink, which is the
            // C-PRV-3.b seam. RiskClass::Spend because the fast lane bills
            // a premium no model-keyed price table can derive: while a
            // tiered pair is live the ledger answers unpriced, loudly,
            // never a guessed rate.
            SettingDefinition::new('serviceTier', SettingType::String)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_SERVICE_TIER')
                ->withEnumValues([ShapesServiceTier::WORD_DEFAULT, ShapesServiceTier::WORD_FAST])
                ->withLabel(Lang::t('settings.serviceTier.label'))
                ->withHelp(Lang::t('settings.serviceTier.help'))
                ->withReaderSymbol(LaunchContext::class . '::resolvedServiceTier')
                ->withReadBy('`LaunchContext::backendFor()` launch tail → `withResolvedServiceTier()`'),
            SettingDefinition::new('promptCache', SettingType::Bool, true)
                ->withCategory(SettingCategory::ModelProvider)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withEnvVar('CANDY_CODE_DISABLE_PROMPT_CACHE')
                ->withLabel(Lang::t('settings.promptCache.label'))
                ->withHelp(Lang::t('settings.promptCache.help'))
                ->withReaderSymbol(ProviderFactory::class . '::promptCacheEnabled')
                ->withReadBy('`ProviderFactory::createVertex()`, `createBedrock()` → `promptCacheEnabled()`'),
        ];
    }
}
