<?php
declare(strict_types=1);

namespace SugarCraft\Code\MCP;

use SugarCraft\Code\Agents\AgentPreset;
use SugarCraft\McpClient\McpRouter as LibraryMcpRouter;

/**
 * PRODUCT ADAPTER — maps an AgentPreset onto the library router's law.
 *
 * The routing law itself (deny-before-allow, `fnmatch` globs, the raw-key
 * both-sides doctrine, the fail-loud allowlist entry check) is canonical in
 * {@see LibraryMcpRouter} (sugarcraft/sugar-mcp-client) since the lane-A2 fold;
 * this class keeps only the product-coupled half that cannot live in a
 * library: reading the allow-list out of an {@see AgentPreset}'s
 * `mcpServers` field, merging `listTools()` over the surviving servers of
 * THIS package's {@see McpServer} interface, and returning server NAMES
 * (the shape the preset-facing product surfaces consume) where the library
 * returns the keyed server objects. It is a mapping, not a fork: every
 * membership question is delegated to the library's two public statics so
 * the router view and the grant-resolution roster can never diverge.
 *
 * An agent preset's `mcpServers` field names only the servers that preset
 * actually needs. Wildcard deny patterns like "untrusted_*" block whole
 * families of servers regardless of which preset is active.
 */
final class McpRouter
{
    /**
     * @param array<string, McpServer|\SugarCraft\McpClient\McpServer>  $servers     Globally configured servers, keyed by name
     * @param array<string, string>      $denyPatterns Map of server-name pattern => "deny"
     */
    public function __construct(
        private array $servers,
        private array $denyPatterns = [],
    ) {}

    /**
     * Filter tools to only those the given preset is allowed to see.
     *
     * Logic (in order):
     *  1. Strip servers matching any global deny pattern (fnmatch wildcards)
     *  2. If the preset has a non-empty mcpServers list, strip everything else
     *
     * @return array<McpTool>
     */
    public function resolveAllowedTools(AgentPreset $preset): array
    {
        $allowed = $this->applyDenyPatterns(array_keys($this->servers));
        $allowed = $this->applyAllowList($allowed, $preset->mcpServers);

        $tools = [];
        foreach ($allowed as $serverName) {
            $tools = array_merge($tools, array_map(
                // P3-7 S5: the moved HTTP-family transports hand back library
                // rows; the merge converts them to product rows so callers
                // still see one shape (the stdio facade fold, applied to
                // whichever entries ride the lib side of the boundary).
                static fn (object $tool): McpTool => $tool instanceof \SugarCraft\McpClient\McpTool
                    ? new McpTool($tool->name, $tool->description, $tool->inputSchema, $tool->serverName, $tool->annotations)
                    : $tool,
                $this->servers[$serverName]->listTools(),
            ));
        }

        return $tools;
    }

    /**
     * Returns the list of server names that would be allowed for a given preset,
     * after both deny patterns and allowlist have been applied.
     *
     * @return array<string>
     */
    public function resolveAllowedServers(AgentPreset $preset): array
    {
        $allowed = $this->applyDenyPatterns(array_keys($this->servers));

        return $this->applyAllowList($allowed, $preset->mcpServers);
    }

    /**
     * Remove servers matching any deny pattern (fnmatch wildcards supported).
     *
     * @param array<string> $serverNames
     * @return array<string>
     */
    private function applyDenyPatterns(array $serverNames): array
    {
        if ($this->denyPatterns === []) {
            return $serverNames;
        }

        return array_values(array_filter(
            $serverNames,
            fn(string $name): bool => !LibraryMcpRouter::serverDenied($name, $this->denyPatterns)
        ));
    }

    /**
     * Apply the preset's mcpServers allowlist. An empty allowlist means "all are
     * allowed" (after deny patterns have been applied).
     *
     * @param array<string> $serverNames
     * @param array<string> $allowList
     * @return array<string>
     */
    private function applyAllowList(array $serverNames, array $allowList): array
    {
        return array_values(array_filter(
            $serverNames,
            static fn(string $name): bool => LibraryMcpRouter::serverAllowed($name, $allowList),
        ));
    }
}
