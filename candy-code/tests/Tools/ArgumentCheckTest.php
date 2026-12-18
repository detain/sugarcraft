<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\ArgumentCheck;
use SugarCraft\Code\Tools\BuiltIn\Edit;
use SugarCraft\Code\Tools\BuiltIn\MemoryTool;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;

/**
 * {@see ArgumentCheck::problem()} and {@see ArgumentCheck::coerce()} on their
 * own; the dispatch they guard is driven end to end in
 * RuntimeMalformedToolArgumentsTest.
 */
final class ArgumentCheckTest extends TestCase
{
    public function testAMisspeltPathIsNamedWithItsLikelyMeaning(): void
    {
        $problem = ArgumentCheck::problem(new Edit(sys_get_temp_dir()), ['path' => 'a.php', 'old_string' => 'a', 'new_string' => 'b']);

        $this->assertNotNull($problem);
        $this->assertStringStartsWith('Edit was not run: missing required parameter `file_path`.', $problem);
        $this->assertStringContainsString('`path` (did you mean `file_path`?)', $problem);
    }

    public function testACompleteCallPassesWhateverElseItCarries(): void
    {
        $this->assertNull(ArgumentCheck::problem(new Read(sys_get_temp_dir()), ['file_path' => 'a.php']));
        $this->assertNull(ArgumentCheck::problem(new Read(sys_get_temp_dir()), ['file_path' => 'a.php', 'extra' => 1]));
    }

    public function testAnUnrelatedUnknownKeyIsListedWithoutAGuessWhenSeveralAreMissing(): void
    {
        $problem = ArgumentCheck::problem(new Edit(sys_get_temp_dir()), ['zzz' => 1]);

        $this->assertNotNull($problem);
        $this->assertStringContainsString('missing required parameters `file_path`, `old_string`, `new_string`.', $problem);
        $this->assertStringContainsString('parameter `zzz`, which Edit does not take', $problem);
        $this->assertStringNotContainsString('did you mean', $problem);
    }

    public function testAToolOutsideTheBuiltInNamespaceIsNotPoliced(): void
    {
        $tool = new class implements Tool {
            public function name(): string { return 'outside'; }
            public function description(): string { return 'x'; }
            public function inputSchema(): array { return ['type' => 'object', 'required' => ['needed']]; }
            public function execute(array $args): ToolResult { return new ToolResult(toolCallId: 'x', content: 'ran'); }
        };

        $this->assertNull(ArgumentCheck::problem($tool, []));
    }

    /**
     * How a plain string for a list of strings is read is the schema's call,
     * never a guess: a tag list splits on commas (a bracketed `[a, b]` that is
     * not JSON reads without its brackets), free text arrives whole, and only
     * a value that decodes to a JSON array is read as JSON. An empty string is
     * left alone for the tool to refuse in its words.
     */
    public function testATagListSplitsOnCommasAndFreeTextIsPassedWhole(): void
    {
        $tool = new MemoryTool();

        [$args, $notes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => 'red, green ,blue']);
        $this->assertSame(['red', 'green', 'blue'], $args['tags']);
        $this->assertSame(['`tags` arrived as one comma-separated string and was split into 3 items'], $notes);

        [$bracketed] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => "[red, 'green']"]);
        $this->assertSame(['red', 'green'], $bracketed['tags'], 'the list intent survives a non-JSON bracket');

        [$one, $oneNote] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => 'solo']);
        $this->assertSame(['solo'], $one['tags']);
        $this->assertSame(['`tags` arrived as one comma-separated string and was split into 1 item'], $oneNote);

        [$decoded, $jsonNotes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => '["red, green", "blue"]']);
        $this->assertSame(['red, green', 'blue'], $decoded['tags'], 'JSON is read as JSON, never re-split');
        $this->assertSame(['`tags` arrived as a JSON string and was read as the array it spells'], $jsonNotes);

        [$blank, $noNotes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => '']);
        $this->assertSame('', $blank['tags']);
        $this->assertSame([], $noNotes);

        $board = \SugarCraft\Code\Tools\BuiltIn\BoardPostTool::new();
        [$paths, $pathNotes] = ArgumentCheck::coerce($board, ['kind' => 'CLAIM', 'paths' => 'docs/a, b.md']);
        $this->assertSame(['docs/a, b.md'], $paths['paths'], 'a path is free text: its comma is part of the name');
        $this->assertSame(['`paths` arrived as one string and was passed as a single value'], $pathNotes);
    }

    /**
     * Every list-of-strings parameter a built-in tool takes declares how a
     * plain string is read, so a new one cannot fall into either reading by
     * accident, and the declaration never leaves the process: the providers'
     * and the MCP server's schema is plain JSON Schema.
     */
    public function testEveryBuiltInStringListDeclaresItsReadingAndTheWireNeverSeesIt(): void
    {
        $declared = [];
        foreach (\SugarCraft\Code\Tests\Tools\BuiltInToolCorpus::instances() as $tool) {
            $schema = $tool->inputSchema();
            foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
                if (!\is_array($property) || ($property['type'] ?? null) !== 'array' || (($property['items'] ?? [])['type'] ?? null) !== 'string') {
                    continue;
                }
                $mark = $property[ArgumentCheck::COMMA_LIST] ?? null;
                $this->assertIsBool($mark, sprintf('%s.%s must declare %s true (ids, tags) or false (free text, paths)', $tool->name(), $name, ArgumentCheck::COMMA_LIST));
                $declared[$tool->name() . '.' . $name] = $mark;
                $this->assertStringNotContainsString(ArgumentCheck::COMMA_LIST, (string) json_encode(ArgumentCheck::wireSchema($schema)), $tool->name());
            }
        }
        ksort($declared);

        $this->assertSame([
            'AskUser.options' => false,
            'BoardPost.paths' => false,
            'Memory.tags' => true,
            'PlanQueue.ids' => true,
            'PlanQueue.satisfies' => true,
            'RepoMap.focus_files' => false,
            'RepoMap.mentioned_files' => false,
            'RepoMap.mentioned_idents' => true,
            'Subagents.ids' => true,
            'Team.blocked_by' => true,
        ], $declared);
    }
}
