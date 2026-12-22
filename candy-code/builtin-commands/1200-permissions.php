<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Commands\Specs\WebAction;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// Category 'App', matching /keys and /budget: the gate is built once per LAUNCH
// by Cli\Bootstrap::permissionGate() and carried across /new, /clear and a
// provider switch by object identity, so filing it under Session would
// advertise a scope it does not have.
//
// Bare, the terminal opens the list of modes; `report` prints what gates the
// session. The report is read-only; two subcommands change things, both typed by the
// user (the model cannot run a slash command): `mode <name>` switches the mode
// for the session's next turns — the in-session way to `accept-edits` or
// `auto` that Alt+M (plan only) does not give; `bypass-permissions` and
// `dont-ask` only when the launch chose them — and `revoke <n>|all` takes back
// the "always" grants the report lists.
//
// Takes the WHOLE text, unlike `/keys`, which it otherwise resembles: measured,
// `permissions` once shipped argument-less and so `/permissions rules` went to
// the MODEL — a question about the local gate answered by the one participant
// that cannot see it. Any other argument is IGNORED: the report is total, so
// every spelling gets a superset rather than a "no such subcommand".
return BuiltInCommand::new(CommandSpec::new(
    'permissions',
    Lang::t('cmd.permissions.description'),
    Lang::t('cmd.category.app'),
    paletteAction: PaletteAction::ShowPermissions,
    argumentHint: Lang::t('cmd.permissions.hint'),
    paletteLabel: Lang::t('cmd.permissions.label'),
))->withHandler('handlePermissionsCommand')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\PermissionsCommand::class)
    // Mid-turn the mode list, `report`, `saved` and `explain` only read, so they run now;
    // `mode`, `revoke` and `forget` change the gate or the saved rules, and
    // any other word queues too: the table cannot prove a word the command
    // learns later only reads, and the report it gets today waits a moment.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => \in_array(
        strtolower(CommandText::words($text)[0] ?? ''),
        ['', 'report', 'saved', 'explain'],
        true,
    ) ? MidTurnPolicy::Run : MidTurnPolicy::Queue)
    ->withWebAction(WebAction::PickMode);
