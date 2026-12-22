<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\ShellsCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// C-TOOL-3.d (plan_comparison.md §3): the background-shell read/stop surface.
// CC-UXD-04: like its `/schedules` sibling the palette row runs the list —
// bare `/shells` IS the list, so there is no unintended action a
// prefix-less name could take. Deliberately
// NOT an alias of `/tasks`: that command answers the agent-task line, a
// different table, and blending the two risks the wrong kill. READ-ONLY
// JUDGEMENT: list and output are admitted in a read-only window, stop is not
// (Chat::isReadOnlySafeCommand routes through ShellsCommand::isReadOnlyVerb).
return BuiltInCommand::new(
    CommandSpec::new('shells', Lang::t('cmd.shells.description'), Lang::t('cmd.category.session'), argumentHint: Lang::t('cmd.shells.hint'), paletteAction: PaletteAction::ShowShells, paletteLabel: Lang::t('cmd.shells.label')),
)->withHandler('handleShellsCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\ShellsCommand::class)
    // Mid-turn the same judgement: the read verbs run now, `send` and `stop`
    // touch a live child and queue, as does a word the command does not know.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => ShellsCommand::isReadOnlyVerb(CommandText::tokens($text)[1] ?? 'list')
        ? MidTurnPolicy::Run
        : MidTurnPolicy::Queue);
