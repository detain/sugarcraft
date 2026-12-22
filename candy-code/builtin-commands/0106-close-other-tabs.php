<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Palette-only: closes every tab but the foreground one, keeping any tab whose
// turn is still running (closing it would cancel the turn, which needs that
// tab's own two-press close). The palette arms send App\Tabs\CloseOtherTabsMsg
// through Chat::closeDeckTab().
return BuiltInCommand::new(CommandSpec::new(
    'close-other-tabs',
    Lang::t('cmd.close-other-tabs.description'),
    Lang::t('cmd.category.session'),
    paletteAction: PaletteAction::CloseOtherTabs,
    paletteLabel: Lang::t('cmd.close-other-tabs.label'),
    slashVisible: false,
))->withWebAction(WebAction::CloseOtherTabs);
