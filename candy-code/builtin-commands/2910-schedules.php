<?php

declare(strict_types=1);

use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\SchedulesCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteAction;

// AUT-1 (plan_comparison.md §3): the schedules control surface. CC-UXD-04:
// the palette row runs the list — bare `/schedules` IS the list, so there is
// no unintended action a prefix-less name could take. READ-ONLY JUDGEMENT: the
// list verb is admitted in a read-only window, the mutating verbs are not
// (Chat::isReadOnlySafeCommand routes through SchedulesCommand::isReadOnlyVerb).
return BuiltInCommand::new(
    CommandSpec::new('schedules', Lang::t('cmd.schedules.description'), Lang::t('cmd.category.session'), argumentHint: Lang::t('cmd.schedules.hint'), paletteAction: PaletteAction::ShowSchedules, paletteLabel: Lang::t('cmd.schedules.label')),
)->withHandler('handleSchedulesCommand')->withAliases('schedule')
    ->withHostCommand(\SugarCraft\Code\Host\Commands\SchedulesCommand::class)
    // Mid-turn the same judgement: the list runs now; `add`, `enable`,
    // `disable` and `delete` persist rows and queue, as does an unknown word.
    ->withMidTurnForms(static fn (string $text): MidTurnPolicy => SchedulesCommand::isReadOnlyVerb(CommandText::tokens($text)[1] ?? 'list')
        ? MidTurnPolicy::Run
        : MidTurnPolicy::Queue);
