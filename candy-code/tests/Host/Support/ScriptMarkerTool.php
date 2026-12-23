<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Support;

use SugarCraft\Code\Tools\DispatchesNestedTools;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;

/** Stands in for `Script`: makes the calls of its argument `calls`, the way a script does, without a jail. */
final class ScriptMarkerTool implements Tool, DispatchesNestedTools
{
    public function __construct(private readonly MarkerTool $marker, private readonly ?\Closure $nested = null)
    {
    }

    public function name(): string
    {
        return 'Script';
    }

    public function description(): string
    {
        return $this->marker->description();
    }

    public function inputSchema(): array
    {
        return $this->marker->inputSchema();
    }

    public function withNestedDispatch(\Closure $call, \Closure $catalog): static
    {
        return new self($this->marker, $call);
    }

    public function execute(array $args): ToolResult
    {
        foreach ($this->nested === null ? [] : $args['calls'] ?? [] as [$tool, $arguments]) {
            ($this->nested)($tool, $arguments);
        }

        return $this->marker->execute($args);
    }
}
