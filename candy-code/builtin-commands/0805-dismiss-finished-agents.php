<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Palette-only: the bulk form of a finished chip's `×` — every finished run
// leaves the window strip and the agent strip now instead of lingering. The
// palette arms send App\DismissFinishedAgentsMsg through Chat::closeDeckTab().
return BuiltInCommand::new(CommandSpec::new(
    'dismiss-finished-agents',
    Lang::t('cmd.dismiss-finished-agents.description'),
    Lang::t('cmd.category.agents'),
    paletteAction: PaletteAction::DismissFinishedAgents,
    paletteLabel: Lang::t('cmd.dismiss-finished-agents.label'),
    slashVisible: false,
));
