<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Support\FrontmatterKeyAudit;

/**
 * Which roster agents the primary-agent cycle presents, and which one the
 * next press lands on.
 */
final class PrimaryAgentRoster
{
    private function __construct() {}

    /**
     * The `mode:` a preset declares, read back from its own file.
     *
     * Preset MODE is a presenting property that never rides the loaded Agent
     * ({@see \SugarCraft\Code\Tests\Agents\AgentPresetFieldCarryTest}), so it
     * is read from the file the preset came from ({@see Agent::$sourcePath}).
     * A launch-trusted file: the roster arm that registered it already walked
     * the anchored tiers, and reading one more key from it grants nothing.
     * A built-in (no path), an unreadable file and a value the enum does not
     * hold all answer `all`: a disk hiccup must not reshape the roster.
     */
    public static function modeOf(Agent $agent): AgentMode
    {
        $path = $agent->sourcePath;
        $contents = $path === null || $path === '' ? false : @file_get_contents($path);
        if (!is_string($contents)) {
            return AgentMode::All;
        }
        $mode = FrontmatterKeyAudit::metaOf($contents)['mode'] ?? null;

        return is_string($mode) ? AgentMode::tryFrom(strtolower(trim($mode))) ?? AgentMode::All : AgentMode::All;
    }

    /**
     * The agents the cycle offers, by name.
     *
     * @return list<string>
     */
    public static function presented(AgentManager $manager): array
    {
        $names = [];
        foreach ($manager->all() as $agent) {
            if (self::modeOf($agent) !== AgentMode::Subagent) {
                $names[$agent->name] = true;
            }
        }
        $names = array_map(strval(...), array_keys($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * Where the press after $current lands (null: the session default), and
     * the agents it passed over because their definition cannot run here.
     *
     * One lap at most: an agent that cannot be applied is stepped over and
     * reported, never raised — the cycle must always be able to come back to
     * the default, whatever the files under an agents directory say. A
     * $current off the offer (a preset lost since launch) restarts from the
     * default.
     *
     * @return array{next: ?string, skipped: array<string, string>} skipped maps name to reason
     */
    public static function after(AgentManager $manager, ?string $current): array
    {
        $offered = self::presented($manager);
        $at = $current === null ? false : array_search($current, $offered, true);

        $skipped = [];
        foreach (array_slice($offered, $at === false ? 0 : $at + 1) as $name) {
            $agent = $manager->get($name);
            $why = $agent === null ? null : $manager->primaryGrantRefusal($agent);
            if ($why === null) {
                return ['next' => $name, 'skipped' => $skipped];
            }
            $skipped[$name] = $why;
        }

        return ['next' => null, 'skipped' => $skipped];
    }
}
