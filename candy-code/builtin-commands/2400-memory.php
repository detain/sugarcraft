<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

return BuiltInCommand::new(
    CommandSpec::new('memory', Lang::t('cmd.memory.description'), Lang::t('cmd.category.memory'), paletteAction: PaletteAction::BrowseMemory, paletteLabel: Lang::t('cmd.memory.label')),
)->withHandler('handleMemoryCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\MemoryCommand::class)
    ->withMidTurn(MidTurnPolicy::Queue);
