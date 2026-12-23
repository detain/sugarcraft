<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Cli\LaunchToolFilter;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\Catalog\CatalogEntry;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;

/**
 * What a session's whole chain would answer to a tool call nobody has made:
 * its tools, its permission gate and the guards of its hook chain, strictest
 * answer first.
 *
 * For text that asks for the same thing as a call without being one, such as a
 * `!` line of a chat. Nothing of the session moves: the gate is asked for a
 * forecast, and the guards run on a copy of the chain. That also bounds it. A
 * hook of the project's own is a program or a model call, which may not run
 * for a question, so a call one of them would see is refused as
 * {@see $unseen}; and what only the paid `auto` reviewer could tell is a
 * question for a person.
 */
final class CallForecast
{
    private function __construct(
        public readonly PermissionDecision $decision,
        /** Whether it is refused only because a hook of the project's own would have to see the real call. */
        public readonly bool $unseen = false,
    ) {
    }

    /**
     * @param list<string>|null $tools the names the session may call, or null when it cannot say
     * @param HookManager|null $hooks the session's chain, which is left as it is
     */
    public static function of(
        ToolCall $call,
        string $root,
        ?array $tools,
        ?PermissionGate $gate,
        ?HookManager $hooks,
        ?SubAgentGrantHook $grant = null,
        ?PolicyPathGrants $policyGrants = null,
        string $sessionId = '',
    ): self {
        if (!\in_array($call->name, $tools ?? [], true) && self::isTakenAway($call->name, $tools !== null)) {
            return new self(PermissionDecision::Deny);
        }

        // No gate says nothing about the call, which is not a yes.
        $decision = $gate === null ? PermissionDecision::Ask : $gate->foresee($call, $root) ?? PermissionDecision::Ask;
        if ($decision === PermissionDecision::Deny) {
            return new self($decision);
        }

        $context = new HookContext(
            $sessionId,
            $call->name,
            $call->arguments,
            (string) json_encode((object) $call->arguments, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE),
            '',
            '',
            '',
            $root,
        );
        $chain = $hooks === null ? null : clone $hooks;
        if ($gate !== null) {
            // For the guards, which read the mode off it; foresee() never runs it.
            $chain?->register(new PermissionGateHook(clone $gate));
        }
        $chain?->rebindBuiltInGuards($policyGrants);
        if ($grant !== null && !$grant->execute($context)->permitsExecution()) {
            return new self(PermissionDecision::Deny);
        }
        $guards = $chain === null ? PermissionDecision::Allow : $chain->foresee($context);

        return match (true) {
            $guards === null => new self(PermissionDecision::Deny, true),
            $guards === PermissionDecision::Allow => new self($decision),
            default => new self($guards),
        };
    }

    /**
     * Whether a tool the session does not list is one somebody took from it.
     * One that the settings would let through may be missing for want of a key
     * or a server, which its own code reports better.
     *
     * @param bool $listed whether the session said which tools it has
     */
    private static function isTakenAway(string $name, bool $listed): bool
    {
        if (!LaunchToolFilter::current()->offers($name)) {
            return true;
        }

        return $listed
            && !\in_array($name, ToolCatalog::CONDITIONAL_BUILDS, true)
            && \in_array($name, array_map(static fn (CatalogEntry $entry): string => $entry->name, ToolCatalog::entries()), true);
    }
}
