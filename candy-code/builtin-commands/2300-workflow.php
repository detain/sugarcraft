<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

return BuiltInCommand::new(
    CommandSpec::new('workflow', Lang::t('cmd.workflow.description'), Lang::t('cmd.category.workflow'), paletteAction: PaletteAction::ShowWorkflows, argumentHint: Lang::t('cmd.workflow.hint'), paletteLabel: Lang::t('cmd.workflow.label')),
)->withHandler('handleWorkflowCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\WorkflowCommand::class)
    // `status|list|help` (and the bare name) answer at once and are the way you watch a
    // run, so mid-turn they Run; `run|resume|lint` Queue behind the turn they
    // would collide with; the rest — `pause` above all — Refuse. A live run
    // answers `pause` through Chat's mid-run control arm before this policy is
    // consulted, and while that run holds the turn the whole family except the
    // two control verbs is refused at that door.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => match (true) {
        WorkflowCommand::answersAtOnce($text) => MidTurnPolicy::Run,
        WorkflowCommand::planCarrying($text) => MidTurnPolicy::Queue,
        default => MidTurnPolicy::Refuse,
    });
