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
     * Free text for an `array` parameter is never cut into pieces: a sentence
     * with commas, or a quoted string, arrives as one whole trimmed value with
     * a single note, and only a value that decodes to a JSON array becomes a
     * list. An empty string is left alone for the tool to refuse in its words.
     */
    public function testAFreeTextArrayParameterIsPassedWholeAndAJsonListIsStillDecoded(): void
    {
        $tool = new MemoryTool();

        [$args, $notes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => 'wait for the build, then run tests, quietly']);
        $this->assertSame(['wait for the build, then run tests, quietly'], $args['tags']);
        $this->assertSame(['`tags` arrived as one string and was passed as a single value'], $notes);

        [$quoted] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => '"red, green"']);
        $this->assertSame(['"red, green"'], $quoted['tags']);

        [$decoded, $jsonNotes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => '["red", "green"]']);
        $this->assertSame(['red', 'green'], $decoded['tags']);
        $this->assertSame(['`tags` arrived as a JSON string and was read as the array it spells'], $jsonNotes);

        [$blank, $noNotes] = ArgumentCheck::coerce($tool, ['action' => 'save', 'tags' => '']);
        $this->assertSame('', $blank['tags']);
        $this->assertSame([], $noNotes);
    }
}
