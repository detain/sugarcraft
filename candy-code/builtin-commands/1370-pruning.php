<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Roadmap 3.B-2 (DCP manual mode). The choice is the session's, kept on its
// context ledger; bare `/pruning` reports the mode in force and its source.
return BuiltInCommand::new(CommandSpec::new(
    'pruning',
    Lang::t('cmd.pruning.description'),
    Lang::t('cmd.category.app'),
    paletteAction: PaletteAction::ShowPruning,
    argumentHint: Lang::t('cmd.pruning.hint'),
    paletteLabel: Lang::t('cmd.pruning.label'),
))->withHandler('handlePruningCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\PruningHostCommand::class)
    // Mid-turn the bare report runs now; a mode word (or `default`) moves the
    // ledger the running turn reads, so it queues — and so does any other
    // word, which only earns the usage line.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => CommandText::argument($text) === ''
        ? MidTurnPolicy::Run
        : MidTurnPolicy::Queue);
