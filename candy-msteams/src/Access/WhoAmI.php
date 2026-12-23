<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use CandyCode\Bundles\MsTeams\Lang;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Bridge\Speaker;

/** The answer to `/whoami`: who the bot takes somebody for, and what they may do where they ask. */
final class WhoAmI
{
    public static function text(Speaker $who): string
    {
        $policy = $who->policy;
        $lines = [
            Lang::t('channels.msteams.whoami.person', ['name' => $who->principal->label, 'account' => $who->principal->account]),
            $who->place === Place::Dm ? Lang::t('channels.msteams.whoami.in_dm') : Lang::t('channels.msteams.whoami.in_room'),
            Lang::t('channels.msteams.whoami.profiles', ['list' => self::listed($who->decision->profiles)]),
            Lang::t('channels.msteams.whoami.tools', ['list' => self::listed($policy->tools)]),
        ];
        if ($policy->deny !== []) {
            $lines[] = Lang::t('channels.msteams.whoami.deny', ['list' => self::listed($policy->deny)]);
        }
        $lines[] = Lang::t('channels.msteams.whoami.commands', ['list' => self::listed(\array_map(static fn (string $name): string => "/{$name}", $policy->commands))]);
        $lines[] = match ($policy->approve) {
            ApproveLevel::Any => Lang::t('channels.msteams.whoami.approve_any'),
            ApproveLevel::Own => Lang::t('channels.msteams.whoami.approve_own'),
            ApproveLevel::None => Lang::t('channels.msteams.whoami.approve_none'),
        };

        return \implode("\n", $lines);
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        return $names === [] ? Lang::t('channels.msteams.whoami.none') : \implode(', ', $names);
    }
}
