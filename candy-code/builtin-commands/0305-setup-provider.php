<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Palette-only: opens the provider setup wizard that a blank first launch
// offers. Without this row the wizard was gone for good after one Esc.
return BuiltInCommand::new(CommandSpec::new(
    'setup-provider',
    Lang::t('cmd.setup-provider.description'),
    Lang::t('cmd.category.model'),
    paletteAction: PaletteAction::SetUpProvider,
    paletteLabel: Lang::t('cmd.setup-provider.label'),
    slashVisible: false,
));
