<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Workflow;

use SugarCraft\Code\App\App;
use SugarCraft\Code\Tui\Runs\RunListKeys;

/**
 * The keys of an open workflow run's step list: `↑` and `↓` on a blank prompt,
 * `Alt+N` and `Alt+P` with a draft in the box too. The rest of the view's keys
 * are those of every open run ({@see \SugarCraft\Code\Tui\KeyboardHandler}).
 */
final class WorkflowViewKeys
{
    private function __construct()
    {
    }

    public static function claims(string $key, App $app): bool
    {
        // Whatever follows the leader is its chord, and an open run list has its own arrows.
        if ($app->workflowView === null || $app->agentViewLeader || $app->runList !== null || !RunListKeys::hasTheKeys($app)) {
            return false;
        }

        return match (strtolower($key)) {
            'up', 'down' => $app->chat?->atBlankPrompt() === true,
            'alt+n', 'alt+p' => true,
            default => false,
        };
    }

    /** @return array{0: App, 1: ?object}|null null when the step list does not answer $key */
    public static function handle(string $key, App $app): ?array
    {
        return self::claims($key, $app)
            ? [$app->moveWorkflowStep(\in_array(strtolower($key), ['down', 'alt+n'], true) ? 1 : -1), null]
            : null;
    }
}
