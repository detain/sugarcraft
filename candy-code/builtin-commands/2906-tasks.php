<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Commands\TasksCommand;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// The one place a user sees all background work at once: shells, background
// sessions and sub-agent runs, with tail and stop for shells. Bare `/tasks`
// IS the list, so the palette row can run it without an argument.
return BuiltInCommand::new(
    CommandSpec::new('tasks', Lang::t('cmd.tasks.description'), Lang::t('cmd.category.session'), argumentHint: Lang::t('cmd.tasks.hint'), paletteAction: PaletteAction::ShowTasks, paletteLabel: Lang::t('cmd.tasks.label')),
)->withHandler('handleTasksCommand')
    ->withHostCommand(\SugarCraft\Code\Commands\TasksCommand::class)
    // Mid-turn the list and `tail` only read and run now (the read-only
    // window's verbs); `stop` kills a shell and queues, as does a word the
    // command does not know.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => TasksCommand::isReadOnlyVerb(CommandText::tokens($text)[1] ?? 'list')
        ? MidTurnPolicy::Run
        : MidTurnPolicy::Queue);
