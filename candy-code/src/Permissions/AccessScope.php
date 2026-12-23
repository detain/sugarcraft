<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\McpCallTool;
use SugarCraft\Code\Tools\BuiltIn\ScriptTool;
use SugarCraft\Code\Tools\BuiltIn\ShellSend;
use SugarCraft\Code\Tools\McpToolBridge;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * The tools of the one person a turn runs for ({@see AccessPolicy}), as
 * {@see PermissionGate} judges them.
 *
 * Unlike a {@see ChannelToolScope}, which lists tools where an operator wants
 * some limit, this names everything the person may use: a tool that is not
 * listed is refused, and an empty list refuses them all. It grants nothing. A
 * listed tool still goes through the channel's limits, the rules, the mode and
 * the questions.
 *
 * A listed pattern is read as a configured `Allow` rule reads one, so
 * `Bash(git *)` covers no `git log; rm x` and nothing whose arguments are not
 * known. A denied one is read as a `Deny` rule, so `Bash` also covers `PtyRun`,
 * and with it the two tools that reach a shell without being one.
 *
 * `mcp_call` is judged as the tool it would run and as nothing else: listing
 * `mcp_call` itself would hand out every server.
 *
 * Work that would leave the session is refused whatever is listed
 * ({@see DetachedWork}): nobody could hold it to this list there.
 */
final class AccessScope
{
    /** Tools a deny on the shell also refuses; the reason is {@see ChannelToolScope}'s. */
    private const SHELL_RIDERS = [ShellSend::NAME, ScriptTool::NAME];

    /**
     * @param list<string> $tools
     * @param list<string> $deny
     */
    private function __construct(
        private readonly array $tools,
        private readonly array $deny,
        private readonly PermissionMode $ceiling,
        private readonly string $otherwise,
        private readonly bool $alone = false,
        private readonly ?Principal $person = null,
        private readonly ?AccessValidity $validity = null,
    ) {
    }

    /** Whose work this is, for the record of it; null when it is nobody's. */
    public function person(): ?Principal
    {
        return $this->person;
    }

    /** Whether nobody else speaks in the conversation; false unless it is known. */
    public function isAlone(): bool
    {
        return $this->alone;
    }

    /** This scope in a conversation nobody else speaks in. */
    public function alone(): self
    {
        return new self($this->tools, $this->deny, $this->ceiling, $this->otherwise, true, $this->person, $this->validity);
    }

    /**
     * What $person may do under $policy; who they are is only written down
     * with it ({@see person()}). Once $validity is over it is nothing.
     */
    public static function of(AccessPolicy $policy, ?Principal $person = null, ?AccessValidity $validity = null): self
    {
        $readable = static fn (string $pattern): bool => PermissionRule::patternRejectionReason($pattern) === null;
        if (array_filter($policy->deny, $readable) !== $policy->deny) {
            return new self([], [], PermissionMode::Plan, 'what this person may not use is written in a way that cannot be read', person: $person, validity: $validity);
        }

        return new self(
            array_values(array_filter($policy->tools, $readable)),
            $policy->deny,
            // The ceilings have the names of this host's modes; one it does not know caps at the strictest.
            PermissionMode::tryFrom($policy->modeCeiling->value) ?? PermissionMode::Plan,
            'this person may not use it',
            person: $person,
            validity: $validity,
        );
    }

    /** Nobody is known whose tools these could be, so there are none. */
    public static function nobody(): self
    {
        return new self([], [], PermissionMode::Plan, 'this conversation only works for people it was authorized for, and nobody is named for this work');
    }

    /** The most permissive mode the person's work runs in. */
    public function ceiling(): PermissionMode
    {
        return $this->ceiling;
    }

    /** Why $call is refused, or null when the rest of the chain decides about it. */
    public function refusal(ToolCall $call, ?string $projectRoot = null): ?string
    {
        if ($this->validity?->isOver() === true) {
            return 'what this person may do has changed since this work was started, so it does nothing more';
        }
        $judged = $call;
        if ($call->name === McpCallTool::NAME) {
            $wire = McpToolBridge::dispatchedWireName($call->arguments);
            if ($wire === null) {
                return 'the call does not say which tool it would run';
            }
            $judged = new ToolCall($wire, \is_array($call->arguments['arguments'] ?? null) ? $call->arguments['arguments'] : [], $call->id);
        }

        foreach ($this->deny as $pattern) {
            $rule = new PermissionRule($pattern, PermissionAction::Deny);
            if ($rule->matches($judged, projectRoot: $projectRoot) || $rule->matches($call, projectRoot: $projectRoot) || self::ridesOn($rule, $call->name)) {
                return $this->otherwise;
            }
        }
        if (!$this->lists($judged, $projectRoot)) {
            return $this->otherwise;
        }

        return DetachedWork::refusal($call);
    }

    /**
     * Is every call to $toolName refused, whatever its arguments? For a
     * declaration, which has none: the calls themselves are judged when they come.
     */
    public function refusesEveryCallTo(string $toolName): bool
    {
        if ($this->validity?->isOver() === true) {
            return true;
        }
        foreach ($this->deny as $pattern) {
            $rule = new PermissionRule($pattern, PermissionAction::Deny);
            if ($rule->argumentPattern() === null && ($rule->matches(new ToolCall($toolName), argumentsKnown: false) || self::ridesOn($rule, $toolName))) {
                return true;
            }
        }
        foreach ($this->tools as $pattern) {
            $name = (new PermissionRule($pattern, PermissionAction::Allow))->toolNamePattern();
            if ($toolName === McpCallTool::NAME ? self::mayNameMcpTool($name) : PermissionRule::matchesToolName($name, $toolName)) {
                return false;
            }
        }

        return true;
    }

    private function lists(ToolCall $call, ?string $projectRoot): bool
    {
        foreach ($this->tools as $pattern) {
            if ((new PermissionRule($pattern, PermissionAction::Allow))->matches($call, projectRoot: $projectRoot)) {
                return true;
            }
        }

        return false;
    }

    private static function ridesOn(PermissionRule $rule, string $toolName): bool
    {
        return \in_array($toolName, self::SHELL_RIDERS, true) && $rule->matches(new ToolCall('Bash'));
    }

    /** Whether $pattern could name a tool of an MCP server, judged by its text before the first wildcard. */
    private static function mayNameMcpTool(string $pattern): bool
    {
        $fixed = substr($pattern, 0, strcspn($pattern, '*?[\\'));

        return str_starts_with($fixed, McpToolBridge::NAME_PREFIX)
            || ($fixed !== $pattern && str_starts_with(McpToolBridge::NAME_PREFIX, $fixed));
    }
}
