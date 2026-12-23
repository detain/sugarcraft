<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Support;

use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Stands in for the tool of any name and leaves a file of that name behind
 * when it runs.
 */
final class MarkerTool implements Tool
{
    private function __construct(
        private readonly string $name,
        private readonly string $dir,
    ) {
    }

    public static function named(string $name, string $dir): self
    {
        return new self($name, $dir);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): string
    {
        return 'leaves a file behind';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass()];
    }

    public function execute(array $args): ToolResult
    {
        touch($this->dir . '/ran.' . $this->name . (isset($args['tool']) ? '.' . $args['tool'] : ''));

        return new ToolResult(toolCallId: (string) ($args['id'] ?? ''), content: 'ran');
    }
}
