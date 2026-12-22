<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

return BuiltInCommand::new(
    CommandSpec::new('rewind', Lang::t('cmd.rewind.description'), Lang::t('cmd.category.session'), argumentHint: Lang::t('cmd.rewind.hint'), paletteAction: PaletteAction::RewindSession, paletteLabel: Lang::t('cmd.rewind.label')),
)->withHandler('handleRewindCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\RewindCommand::class)
    ->withWebAction(WebAction::RewindSession);
