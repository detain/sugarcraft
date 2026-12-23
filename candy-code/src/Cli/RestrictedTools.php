<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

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
     * $tools without the ones that run code ({@see Bootstrap::RESTRICTED_TOOL_NAMES})
     * when the launch is restricted, all of them otherwise.
     *
     * @param list<Tool> $tools
     * @return list<Tool>
     */
    public static function of(array $tools): array
    {
        return Bootstrap::restricted()
            ? array_values(array_filter($tools, static fn (Tool $tool): bool => !\in_array($tool->name(), Bootstrap::RESTRICTED_TOOL_NAMES, true)))
            : $tools;
    }
}
