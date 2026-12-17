<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Palette-only: the row twin of Ctrl+B — every foreground sub-agent of the
// running turn is asked to move to the background. The palette arms send
// App\DetachForegroundAgentsMsg through Chat's shellPaletteAction(); the row
// means something only mid-turn, so the palette's in-flight refusal lets it
// through.
return BuiltInCommand::new(CommandSpec::new(
    'detach-agents',
    Lang::t('cmd.detach-agents.description'),
    Lang::t('cmd.category.agents'),
    paletteAction: PaletteAction::DetachForegroundAgents,
    paletteLabel: Lang::t('cmd.detach-agents.label'),
    slashVisible: false,
));
