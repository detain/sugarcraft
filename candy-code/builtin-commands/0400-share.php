<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// X-35a: a local export, `~/.candy-code/exports/` by default or a path inside
// the project; SES-3 (COMPARISON §6.5) added `serve [days]` and
// `revoke [token]` for self-hosted snapshot pages. See ShareCommand.
return BuiltInCommand::new(CommandSpec::new(
    'share',
    Lang::t('cmd.share.description'),
    Lang::t('cmd.category.session'),
    paletteAction: PaletteAction::ShareSession,
    paletteLabel: Lang::t('cmd.share.label'),
    argumentHint: Lang::t('cmd.share.hint'),
))->withHandler('handleShareCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\ShareHostCommand::class)
    // Mid-turn only `list` runs now: it reads the shares table. Every other
    // form writes outside the session — the export file, a published page, a
    // revocation — and an export taken now would catch half a turn, so it
    // queues, as does a word the command does not know.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => strtolower(CommandText::words($text)[0] ?? '') === 'list'
        ? MidTurnPolicy::Run
        : MidTurnPolicy::Queue)
    ->withWebAction(WebAction::ShareSession);
