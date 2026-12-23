<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Code\Runtime;
use SugarCraft\Code\Tools\Tool;

/**
 * What a `--restricted` launch leaves of a set of tools. Every set an agent is
 * given goes through here: the session's, `Task` included, and those of its
 * sub-agents and of a workflow's stages.
 */
final class RestrictedTools
{
    private function __construct()
    {
    }

    /**
     * $tools without the ones that run code when the launch is restricted, all
     * of them otherwise: those of {@see Bootstrap::RESTRICTED_TOOL_NAMES}, and
     * under their own names what `mcp_call` and `Script` would run, the tools
     * of the MCP servers and the user's scripts.
     *
     * @param list<Tool> $tools
     * @return list<Tool>
     */
    public static function of(array $tools): array
    {
        return Bootstrap::restricted()
            ? array_values(array_filter($tools, static fn (Tool $tool): bool => !self::runsCode($tool->name())))
            : $tools;
    }

    /** Whether the restricted mode takes the tool $name away. */
    public static function runsCode(string $name): bool
    {
        return \in_array($name, Bootstrap::RESTRICTED_TOOL_NAMES, true)
            || str_starts_with($name, Runtime::MCP_TOOL_PREFIX)
            || str_starts_with($name, Runtime::USER_TOOL_PREFIX);
    }
}
