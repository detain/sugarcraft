<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

return BuiltInCommand::new(CommandSpec::new(
    'sessions',
    Lang::t('cmd.sessions.description'),
    Lang::t('cmd.category.session'),
    paletteAction: PaletteAction::SwitchSession,
    paletteLabel: Lang::t('cmd.sessions.label'),
    argumentHint: Lang::t('cmd.sessions.hint'),
))->withHandler('handleSessionsCommand')
    // Every form opens the picker (an argument is its filter), as Ctrl+R does
    // mid-turn: browsing changes nothing, and the picker itself refuses the
    // one action that would swap the running session out from under the turn.
    ->withMidTurn(MidTurnPolicy::Run)
    ->withWebAction(WebAction::FindSession);
