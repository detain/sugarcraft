<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

return BuiltInCommand::new(
    CommandSpec::new('workflow', Lang::t('cmd.workflow.description'), Lang::t('cmd.category.workflow'), paletteAction: PaletteAction::ShowWorkflows),
)->withHandler('handleWorkflowCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\WorkflowCommand::class)
    // `status|list|pause` answer at once and are the way you watch or halt a
    // run that is already going, so mid-turn they Run; `run|resume|lint`
    // occupy or wait on a turn and Queue behind it.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => WorkflowCommand::answersAtOnce($text) ? MidTurnPolicy::Run : MidTurnPolicy::Queue);
