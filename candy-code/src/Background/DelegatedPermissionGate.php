<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;

/**
 * The permission mode a daemon runs delegated work under: NEVER WIDER THAN
 * THE SESSION THAT ASKED.
 *
 * A daemon that takes on delegated work starts in the mode the session has at
 * that moment, or in the one its server admitted it with
 * ({@see BackgroundSupervisor::spawnSessionAsync()}): the stricter of the two governs. Both
 * kinds of delegation a daemon runs — a background `Task` and a background
 * `Workflow` run — pass through this one clamp, so a plan-mode session's
 * workflow cannot widen into writes just because the daemon was launched in
 * bypass (the workflow ask-free pre-check judges a plan-mode denial as
 * ask-free, so the run reaches the daemon and must meet the same mode there).
 *
 * AMENDMENT (owner ruling 2026-10-06, mirroring
 * {@see \SugarCraft\Code\Agents\AgentManager::createSubAgent()}):
 * `bypass-permissions` inherits. The delegation payload carries the
 * delegating session's real mode, so a session that asked in bypass is
 * stating the operator waived the prompts for this spawn's whole tree — the
 * child runs bypass even when the daemon's own launch configured a stricter
 * gate. The session's Deny rules ride the new gate unchanged; only the mode
 * is replaced.
 */
final class DelegatedPermissionGate
{
    private function __construct()
    {
    }

    /**
     * $backend under the mode the delegating session named in $askedMode
     * (a {@see PermissionMode} value; '' or an unknown value changes
     * nothing). $starter names what was started, for the gate's provenance
     * line ("the session that started this background agent").
     */
    public static function clamp(EngineBackend $backend, string $askedMode, string $starter): EngineBackend
    {
        $gate = $backend->permissionGate();
        $asked = PermissionMode::tryFrom($askedMode);
        if ($gate === null || $asked === null) {
            return $backend;
        }

        if ($asked->isBypass() && !$gate->mode()->isBypass()) {
            return $backend->withPermissionGate((new PermissionGate(
                PermissionMode::BypassPermissions,
                $gate->rules(),
                null,
                'bypass-permissions inherited from the session that started ' . $starter,
            ))->withChannelScope($gate->channelScope()));
        }

        if ($asked === $gate->mode() || $asked->isStricterThan($gate->mode())) {
            // The same mode as well, for the name of its source. With its
            // classifier: under `auto` a gate without one refuses every command.
            return $backend->withPermissionGate($gate->relaunchedIn($asked, 'the session that started ' . $starter));
        }

        return $backend;
    }

    /**
     * The gate a daemon started by a session under $session would end up
     * with, as {@see clamp()} makes it: the user's rules without this
     * session's answers, under the mode the session has now, or under a
     * stricter one the supervisor names to its daemons.
     *
     * @param ?string $spawnMode the mode the supervisor names to its daemons ({@see BackgroundSupervisor::spawnPermissionMode()})
     */
    public static function foresee(PermissionGate $session, ?string $spawnMode = null): PermissionGate
    {
        $own = PermissionMode::tryFrom($spawnMode ?? '');
        $asked = $session->mode();

        return $session->relaunchedIn($own === null || $asked->isBypass() ? $asked : $asked->stricterOf($own));
    }
}
