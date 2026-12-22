<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\ForeignAgentPresetRegistry;
use SugarCraft\Code\Agents\OpencodeToolRules;
use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Support\Frontmatter;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;

final class OpencodeToolRulesTest extends TestCase
{
    use TemporaryDirectoryTrait;

    private const WRITERS = ['Edit', 'Write', 'ApplyPatch', 'NotebookEdit'];

    /** @return iterable<string, array{string, list<string>, list<string>, int}> */
    public static function files(): iterable
    {
        yield 'nothing said' => ['mode: all', [], [], 0];
        yield 'allows restrict nothing' => ["permission:\n  edit: allow\n  task: allow", [], [], 0];
        yield 'a denial' => ["permission:\n  edit: deny", [], self::WRITERS, 0];
        yield 'the shorthand' => ['permission: deny', [], ['*'], 0];
        yield 'the shorthand, open' => ['permission: allow', [], [], 0];
        yield 'the 2.x spelling' => ["permissions:\n  shell: deny", [], ['Bash'], 0];
        yield 'an allow list' => ["permission:\n  \"*\": deny\n  read: allow\n  list: allow", ['Read', 'Ls'], [], 0];
        yield 'a denied listing takes the search too' => ["permission:\n  list: deny", [], ['Ls', 'Glob'], 0];
        yield 'an allowed wildcard is not about writing' => ["permission:\n  \"*\": deny\n  \"w*\": allow\n  \"s*\": allow", ['WebFetch', 'WebSearch', 'Skill'], [], 0];
        yield 'a tools map as an allow list' => ["tools:\n  \"*\": false\n  read: true", ['Read'], [], 0];
        yield 'a comma list' => ['tools: read, bash', ['Read', 'Bash'], [], 0];
        yield 'allows before the catch-all are dead' => ["permission:\n  read: allow\n  \"*\": deny", [], ['*'], 0];
        yield 'a denial survives a later catch-all allow' => ["permission:\n  bash: deny\n  \"*\": allow", [], ['Bash'], 0];
        yield 'an unknown tool in an allow list' => ["permission:\n  \"*\": deny\n  read: allow\n  codesearch: allow", ['Read'], [], 1];
        yield 'a question in an allow list' => ["permission:\n  \"*\": deny\n  read: allow\n  bash: ask", ['Read'], [], 1];
        yield 'an MCP denial' => ["permission:\n  github_*: deny", [], ['github_*', 'mcp__github**'], 0];
        yield 'a wildcard denial reaches MCP tools too' => ["permission:\n  web*: deny", [], ['WebFetch', 'WebSearch', 'web*', 'mcp__web*'], 0];
        yield 'a list is not widened by an allow' => ["tools: [read]\npermission:\n  edit: allow\n  bash:\n    \"*\": deny\n    \"git *\": allow", ['Read'], [], 0];
        yield 'a path map takes its strictest rule' => ["permission:\n  edit:\n    \"*\": deny\n    \"docs/*\": allow", [], self::WRITERS, 1];
        yield 'a path map that only allows, below a denial' => [
            "permission:\n  \"*\": deny\n  read: allow\n  edit:\n    \"src/*\": allow\n    \"*.md\": allow",
            ['Read', 'Edit(src/*)', 'Edit(*.md)', 'Write(src/*)', 'Write(*.md)', 'ApplyPatch(src/*)', 'ApplyPatch(*.md)', 'NotebookEdit(src/*)', 'NotebookEdit(*.md)'], [], 0,
        ];
        yield 'two path maps for one tool leave what both allow' => [
            "permission:\n  \"*\": deny\n  edit:\n    \"src/*\": allow\n    \"docs/*\": allow\n  write:\n    \"src/*\": allow",
            ['Edit(src/*)', 'Write(src/*)', 'ApplyPatch(src/*)', 'NotebookEdit(src/*)'], [], 0,
        ];
        yield 'a plain allow beside a path map does not lift it' => [
            "permission:\n  \"*\": deny\n  apply_patch:\n    \"src/*\": allow\n  patch: allow", ['ApplyPatch(src/*)'], [], 0,
        ];
        yield 'path patterns with no equal here stay denied' => [
            "permission:\n  \"*\": deny\n  read:\n    \"/tmp/*\": allow\n    \"~/x\": allow\n    \"*test*\": allow\n    \"src/../*\": allow\n    \"**/a.md\": allow", [], ['*'], 1,
        ];
        yield 'a path map cancelled by a later catch-all' => ["permission:\n  edit:\n    \"src/*\": allow\n  \"*\": deny", [], ['*'], 1];
        yield 'a path map that allows everything' => ["permission:\n  \"*\": deny\n  read:\n    \"*\": allow\n    \"src/*\": allow", ['Read'], [], 1];
        yield 'patterns on names and addresses' => [
            "permission:\n  \"*\": deny\n  task:\n    \"review*\": allow\n  skill:\n    pdf: allow\n  webfetch:\n    \"https://php.net/*\": allow",
            ['Task(review*)', 'Skill(pdf)', 'WebFetch(https://php.net/*)'], [], 0,
        ];
        yield 'patterns on a search stay denied' => ["permission:\n  \"*\": deny\n  read: allow\n  grep:\n    \"TODO*\": allow", ['Read'], [], 1];
        yield 'an allowed wildcard that is about MCP tools there' => ["permission:\n  \"*\": deny\n  read: allow\n  mcp_*: allow", ['Read'], [], 1];
        yield 'no tool of ours' => ["permission:\n  external_directory: allow\n  doom_loop: ask", [], [], 0];
        yield 'the border of the project' => ["permission:\n  external_directory: deny", [], [], 1];
        yield 'the border of the project, by pattern' => ["permission:\n  external_directory:\n    \"*\": ask\n    \"/tmp/*\": allow", [], [], 1];
        yield 'shell denials' => [
            "permission:\n  bash:\n    \"*\": allow\n    \"rm *\": deny\n    \"git push*\": deny",
            [], ['Bash(rm *)', 'Bash(rm)', 'Bash(git push*)'], 0,
        ];
        yield 'shell grants in an allow list' => [
            "permission:\n  \"*\": deny\n  read: allow\n  bash:\n    \"git log*\": allow\n    \"[ *\": allow",
            ['Bash(git log*)', 'Bash(\[ *)', 'Bash(\[)', 'Read'], [], 0,
        ];
        yield 'a question inside a denied shell stays refused' => [
            "permission:\n  \"*\": deny\n  bash:\n    \"*\": deny\n    \"git *\": allow\n    \"git push*\": ask",
            ['Bash(git *)', 'Bash(git)'], ['Bash(git push*)'], 0,
        ];
        yield 'a shell with nothing allowed' => ["permission:\n  bash:\n    \"*\": deny", [], ['Bash'], 0];
        yield 'shell allows before its catch-all are dead' => ["permission:\n  bash:\n    \"git *\": allow\n    \"*\": deny", [], ['Bash'], 0];
        yield 'a shell denial that has no pattern here' => ["permission:\n  bash:\n    \"* *\": deny", [], ['Bash'], 1];
        yield 'a shell denial under the home directory' => ["permission:\n  bash:\n    \"~/bin/*\": deny", [], ['Bash'], 1];
        yield 'a question inside an open shell is lost' => ["permission:\n  bash:\n    \"*\": allow\n    \"git push*\": ask", [], [], 1];
        yield 'a shell denied elsewhere' => ["tools:\n  bash: false\npermission:\n  bash:\n    \"rm *\": deny", [], ['Bash'], 0];
        yield 'two shell maps that differ' => ["permission:\n  bash:\n    \"rm *\": deny\n  shell:\n    \"mv *\": deny", [], ['Bash'], 1];
    }

    /**
     * @param list<string> $tools
     * @param list<string> $denied
     */
    #[DataProvider('files')]
    public function testTheBlocksBecomeToolLists(string $yaml, array $tools, array $denied, int $warnings): void
    {
        $rules = OpencodeToolRules::translate((array) Frontmatter::parse($yaml), 'x');

        $this->assertSame($tools, $rules->tools);
        $this->assertSame($denied, $rules->disallowedTools);
        $this->assertCount($warnings, $rules->warnings, implode("\n", $rules->warnings));
    }

    /** Only a roster can hold `Bash(pattern)` grants, so the file's other tools are named beside them. */
    public function testShellGrantsAloneKeepTheOtherTools(): void
    {
        $rules = OpencodeToolRules::translate((array) Frontmatter::parse(
            "permission:\n  edit: deny\n  task: allow\n  bash:\n    \"*\": deny\n    \"git status*\": allow",
        ), 'x');

        $this->assertSame('Bash(git status*)', $rules->tools[0]);
        foreach (['Read', 'Task', 'WebFetch', 'mcp__*'] as $kept) {
            $this->assertContains($kept, $rules->tools);
        }
        foreach (['Bash', 'PtyRun', 'ShellSend', ...self::WRITERS] as $gone) {
            $this->assertNotContains($gone, $rules->tools);
        }

        $agent = new Agent('x', 'd', 'p', 'm', 'test', $rules->tools, [], [], true, disallowedTools: $rules->disallowedTools);
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [new Read(), new Bash()], toolUniverse: [new Read(), new Bash()]);
        $manager->register($agent);
        $this->assertNull($manager->primaryGrantRefusal($agent), 'tools this session lacks do not refuse the import');

        $run = $manager->createSubAgent('x', 't');
        $this->assertNull($manager->grantRefusalFor(new ToolCall('Bash', ['command' => 'git status -s']), $run));
        $refusal = (string) $manager->grantRefusalFor(new ToolCall('Bash', ['command' => 'npm publish']), $run);
        $this->assertStringContainsString('Bash(git status*)', $refusal);
        $this->assertLessThan(700, strlen($refusal), 'the refusal does not print the whole roster');
        $this->assertNotNull($manager->grantRefusalFor(new ToolCall('PtyRun', ['command' => 'git status -s']), $run));
        $this->assertNotNull($manager->grantRefusalFor(new ToolCall('Write', ['file_path' => 'a', 'content' => '']), $run));
    }

    /**
     * The file refuses every other shell command by name, so the commands a
     * scoped grant covers because they only read stay refused too.
     */
    public function testAnImportThatRefusesTheRestOfTheShellGetsItsPatternsOnly(): void
    {
        $directory = sys_get_temp_dir() . '/ocr-' . bin2hex(random_bytes(4));
        mkdir($directory . '/.opencode/agents', 0o700, true);
        file_put_contents(
            $directory . '/.opencode/agents/narrow.md',
            "---\ndescription: d\npermission:\n  webfetch: deny\n  bash:\n    \"*\": deny\n    \"git log*\": allow\n---\nbody\n",
        );
        try {
            $preset = (new ForeignAgentPresetRegistry())->discoverOpencode($directory)['narrow'];
        } finally {
            $this->removeDirectory($directory);
        }
        $this->assertTrue($preset->bashPatternsOnly);
        $agent = Agent::fromPreset($preset, 'test', 'm');
        $this->assertContains('Read', $agent->tools);

        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [new Read(), new Bash()], toolUniverse: [new Read(), new Bash()]);
        $manager->register($agent);
        $run = $manager->createSubAgent('narrow', 't');
        $refusal = static fn (string $command): ?string => $manager->grantRefusalFor(new ToolCall('Bash', ['command' => $command]), $run, \dirname(__DIR__, 2));
        $this->assertNull($refusal('git log -3'));
        foreach (['git status', 'cat README.md', 'git log -3 | head', 'npm view x', 'git remote show origin'] as $command) {
            $this->assertNotNull($refusal($command), $command);
        }
        $this->assertStringNotContainsString('only read files', (string) ScopedBashGrant::promptNote($agent, [new Read(), new Bash()]));
    }

    /** The grant is matched on the path in the project, whatever the project's own directory is called. */
    public function testAnImportedPathMapHoldsTheAgentToItsPaths(): void
    {
        $rules = OpencodeToolRules::translate((array) Frontmatter::parse(
            "permission:\n  \"*\": deny\n  edit:\n    \"src/*\": allow\n    \"[a]/*\": allow",
        ), 'x');
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry(), toolRegistry: [new Read()], toolUniverse: [new Read()]);
        $manager->register(new Agent('x', 'd', 'p', 'm', 'test', $rules->tools, [], [], true, disallowedTools: $rules->disallowedTools));
        $run = $manager->createSubAgent('x', 't');
        $root = \dirname(__DIR__, 2);
        $allowed = static fn (string $path): bool => $manager->grantRefusalFor(new ToolCall('Edit', ['file_path' => $path]), $run, $root) === null;

        $this->assertTrue($allowed('src/Chat.php'));
        $this->assertTrue($allowed($root . '/src/Chat.php'));
        $this->assertTrue($allowed('[a]/x'));
        foreach (['.env', 'src/../.env', '/etc/src/x', $root . '/tests/x', 'a/x'] as $path) {
            $this->assertFalse($allowed($path), $path);
        }
    }

    public function testAWarningQuotesThreeRulesAndCountsTheRest(): void
    {
        $rules = OpencodeToolRules::translate(['permission' => ['edit' => array_fill_keys(['a', 'b', 'c', 'd', 'e'], 'deny')]], 'x');

        $this->assertStringContainsString('(a: deny, b: deny, c: deny and 2 more)', $rules->warnings[0]);
    }
}
