<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Definitions;

use SugarCraft\Code\Agents\AgentLimits;
use SugarCraft\Code\Agents\AgentPoolConfig;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\ApplyMode;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SettingCategory;
use SugarCraft\Code\Config\Settings\SettingDefinition;
use SugarCraft\Code\Config\Settings\SettingDefinitionSet;
use SugarCraft\Code\Config\Settings\SettingType;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\ToolLimits;
use SugarCraft\Code\Workflows\WorkflowRunRetention;

/**
 * The "Sub-agents" category's keys. One file per category so a step adding a
 * key edits only its category's file (DH-KEYS); {@see \SugarCraft\Code\Config\Settings\SettingsSchema}
 * collects every set.
 *
 * THE DELEGATION BOUNDS (roadmap N-P4f, design Appendix N §2.2). Each default
 * is the constant it replaced, cited rather than restated; the step cap and
 * the timeout have none, because an agent carries no default bound. All are
 * Spend and user tier only: every one of them multiplies the provider calls a
 * turn may fan out on the operator's credential, so a checked-out repository
 * cannot raise them. `task.backgroundDefault` is the one Tuning key here: it
 * moves a run to the background, which changes when its result arrives.
 */
final class SubagentSettings implements SettingDefinitionSet
{
    public static function category(): SettingCategory
    {
        return SettingCategory::Subagents;
    }

    public static function definitions(): array
    {
        return [
            // Roadmap 4.1-1. Spend, like titleModel/summaryModel: it picks
            // which model every inheriting delegation bills against, so it is
            // a user-tier key a cloned project cannot set.
            SettingDefinition::new('subagentModel', SettingType::String)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withLabel(Lang::t('settings.subagentModel.label'))
                ->withHelp(Lang::t('settings.subagentModel.help'))
                ->withReaderSymbol(Bootstrap::class . '::agentManager'),
            // No default: an agent runs uncapped unless something sets a
            // cap (AgentLimits names the precedence). 0 lifts a cap a lower
            // tier set, the subagentMaxConcurrent idiom.
            SettingDefinition::new(AgentLimits::MAX_TURNS_SETTINGS_KEY, SettingType::Int)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(0)
                ->withLabel(Lang::t('settings.subagentMaxTurns.label'))
                ->withHelp(Lang::t('settings.subagentMaxTurns.help'))
                ->withDefaultText('no cap')
                ->withReaderSymbol(AgentLimits::class . '::maxTurns')
                ->withReadBy('`TaskTool` (engine path) and `EngineExecutor::execute()` → `AgentLimits::maxTurns()`, as each run starts'),
            SettingDefinition::new(AgentLimits::TIMEOUT_SETTINGS_KEY, SettingType::Int)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(0)
                ->withLabel(Lang::t('settings.subagentTimeoutSeconds.label'))
                ->withHelp(Lang::t('settings.subagentTimeoutSeconds.help'))
                ->withDefaultText('no limit')
                ->withReaderSymbol(AgentLimits::class . '::timeoutSeconds')
                ->withReadBy('`TaskTool` (foreground and background), `WorkflowEngine` stage dispatch and `AgentPoolConfig::withSettings()` → `AgentLimits::timeoutSeconds()`, as each run starts'),
            SettingDefinition::new(AgentPoolConfig::MAX_CONCURRENT_SETTINGS_KEY, SettingType::Int)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withRange(0)
                ->withLabel(Lang::t('settings.subagentMaxConcurrent.label'))
                ->withHelp(Lang::t('settings.subagentMaxConcurrent.help'))
                ->withDefaultText('no cap')
                ->withReaderSymbol(AgentPoolConfig::class . '::withSettings')
                ->withReadBy('`Bootstrap::agentPoolConfig()` → `AgentPoolConfig::withSettings()`'),
            SettingDefinition::new(ToolLimits::SUBAGENT_MAX_DEPTH_KEY, SettingType::Int, TaskTool::MAX_DELEGATION_DEPTH)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(1, 5)
                ->withLabel(Lang::t('settings.subagentMaxDepth.label'))
                ->withHelp(Lang::t('settings.subagentMaxDepth.help'))
                ->withReaderSymbol(ToolLimits::class . '::applyTo')
                ->withReadBy('`EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()`'),
            SettingDefinition::new(ToolLimits::SUBAGENT_MAX_ACTIVE_KEY, SettingType::Int)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Spend)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(0)
                ->withLabel(Lang::t('settings.subagentMaxActive.label'))
                ->withHelp(Lang::t('settings.subagentMaxActive.help'))
                ->withDefaultText('no cap')
                ->withReaderSymbol(ToolLimits::class . '::applyTo')
                ->withReadBy('`EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withDelegationLimits()`'),
            // Tuning, not Spend: where a run executes changes when its result
            // arrives, not what it bills.
            SettingDefinition::new(ToolLimits::TASK_BACKGROUND_DEFAULT_KEY, SettingType::Bool, false)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Tuning)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withLabel(Lang::t('settings.task.backgroundDefault.label'))
                ->withHelp(Lang::t('settings.task.backgroundDefault.help'))
                ->withReaderSymbol(ToolLimits::class . '::applyTo')
                ->withReadBy('`EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `TaskTool::withBackgroundDefault()`'),
            // Tuning, not Spend, like the task key above it: where a run
            // executes changes when its result arrives, not what it bills.
            // The shipped default is ON — the behavior every plan has seen —
            // so this key only ever opts a session out.
            SettingDefinition::new(ToolLimits::WORKFLOW_BACKGROUND_DEFAULT_KEY, SettingType::Bool, true)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Tuning)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withLabel(Lang::t('settings.workflow.background.label'))
                ->withHelp(Lang::t('settings.workflow.background.help'))
                ->withReaderSymbol(ToolLimits::class . '::applyTo')
                ->withReadBy('`EngineBackend::turnTools()` → `ToolLimits::applyTo()` → `WorkflowTool::withBackgroundDefault()`, and `WorkflowDaemonControl::run()`'),
            SettingDefinition::new(WorkflowRunRetention::KEEP_RUNS_KEY, SettingType::Int, WorkflowRunRetention::KEEP_RUNS)
                ->withCategory(SettingCategory::Subagents)
                ->withRiskClass(RiskClass::Tuning)
                ->withLayered()
                ->withApplyMode(ApplyMode::NextTurn)
                ->withRange(0)
                ->withLabel(Lang::t('settings.workflow.keepRuns.label'))
                ->withHelp(Lang::t('settings.workflow.keepRuns.help'))
                ->withReaderSymbol(WorkflowRunRetention::class . '::configured')
                ->withReadBy('`WorkflowEngine::pruneRuns()` → `WorkflowRunRetention::configured()`, when a run starts'),
        ];
    }
}
