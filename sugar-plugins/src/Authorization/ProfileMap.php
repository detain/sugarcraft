<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Turns the grants of one person into one policy.
 *
 * Several profiles may match. Tools, denials and commands add up, the most
 * permissive mode and the highest approval level count, and a denial from any of
 * them wins when the policy is applied. In a room the mode is then held to the
 * room's own ceiling.
 */
final class ProfileMap
{
    /** What everybody who is allowed in may type. Not `stop`: listed, it means stopping what runs for others; the host lets everybody stop their own. */
    public const DEFAULT_COMMANDS = ['help', 'whoami', 'status'];

    /**
     * @param array<array-key, Profile> $profiles                by name
     * @param list<array{grant: string, profile: string}> $assign
     * @param null|string $default for a person none of whose grants is assigned
     */
    public function __construct(
        private readonly array $profiles,
        private readonly array $assign,
        private readonly ?string $default,
        private readonly ModeCeiling $roomCeiling,
    ) {
        foreach ([...\array_column($assign, 'profile'), ...($default === null ? [] : [$default])] as $name) {
            if (!isset($profiles[$name])) {
                throw new \InvalidArgumentException('An assigned profile does not exist.');
            }
        }
    }

    /**
     * The names of the profiles that count for these grants, in configuration order.
     *
     * The default profile is for people without any assigned grant. Somebody whose
     * only profile is `dmOnly` therefore gets nothing in a room.
     *
     * @param list<string> $grants
     *
     * @return list<string>
     */
    public function matching(array $grants, Place $place): array
    {
        $assigned = [];
        foreach ($this->assign as $rule) {
            if (\in_array($rule['grant'], $grants, true)) {
                $assigned[$rule['profile']] = true;
            }
        }
        if ($assigned === [] && $this->default !== null) {
            $assigned[$this->default] = true;
        }

        $names = [];
        foreach ($this->profiles as $name => $profile) {
            if (isset($assigned[$name]) && !($profile->dmOnly && $place === Place::Room)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    /**
     * The merged policy, or null for somebody who has no profile here and is refused.
     *
     * @param list<string> $grants
     */
    public function policy(array $grants, Place $place): ?AccessPolicy
    {
        $names = $this->matching($grants, $place);
        if ($names === []) {
            return null;
        }

        $tools = $deny = [];
        $commands = self::DEFAULT_COMMANDS;
        $mode = ModeCeiling::Plan;
        $approve = ApproveLevel::None;
        foreach ($names as $name) {
            $profile = $this->profiles[$name];
            $tools = [...$tools, ...$profile->tools];
            $deny = [...$deny, ...$profile->deny];
            $commands = [...$commands, ...$profile->commands];
            $mode = $mode->looser($profile->modeCeiling);
            $approve = $approve->higher($profile->approve);
        }

        return new AccessPolicy(
            \array_values(\array_unique($tools)),
            \array_values(\array_unique($deny)),
            $place === Place::Room ? $mode->stricter($this->roomCeiling) : $mode,
            \array_values(\array_unique($commands)),
            $approve,
        );
    }
}
