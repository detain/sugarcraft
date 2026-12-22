<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentMode;
use SugarCraft\Code\Agents\AgentPreset;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Messages\Message;
use SugarCraft\Code\Agents\Effort;
use SugarCraft\Code\Agents\ForeignAgentPresetRegistry;
use SugarCraft\Code\Agents\Isolation;
use SugarCraft\Code\Agents\MemoryScope;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall as WireToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Tests for ForeignAgentPresetRegistry — imports Claude Code and opencode
 * agent definitions onto AgentPreset, tagged with the originating SkillSource,
 * and reports the permission rules that cannot survive the mapping.
 */
final class ForeignAgentPresetRegistryTest extends TestCase
{
    use TemporaryDirectoryTrait;

    private string $tempDir;
    private string $origHome;
    private string $origErrorLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/candy-code-foreign-agent-test-' . uniqid((string) getmypid(), true);
        mkdir($this->tempDir, 0777, true);
        $this->origHome = $_SERVER['HOME'] ?? '/root';
        // Every discover* call also scans the real HOME's foreign-agent dirs;
        // point HOME at an empty sandbox so the machine running the suite
        // cannot leak its own .claude/agents into an assertion.
        $_SERVER['HOME'] = $this->tempDir . '/default-empty-home';
        putenv('HOME=' . $_SERVER['HOME']);
        mkdir($_SERVER['HOME'], 0777, true);
        // Keep the lossy-mapping error_log() calls out of the suite's stderr.
        $this->origErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->tempDir . '/error.log');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->origErrorLog);
        $_SERVER['HOME'] = $this->origHome;
        putenv('HOME=' . $_SERVER['HOME']);
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    private function writeAgent(string $dir, string $name, string $frontmatter, string $body = 'Body.'): void
    {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/' . $name . '.md', "---\n{$frontmatter}\n---\n\n{$body}");
    }

    // -------------------------------------------------------------------------
    // discoverClaude()
    // -------------------------------------------------------------------------

    public function testDiscoverClaudeReturnsEmptyWhenNoDirExists(): void
    {
        $registry = new ForeignAgentPresetRegistry();

        $result = $registry->discoverClaude($this->tempDir . '/no-claude-here');

        $this->assertSame([], $result);
    }

    public function testDiscoverClaudeFindsProjectAgentsAndTagsSource(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/project';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'reviewer',
            "name: reviewer\ndescription: Reviews pull requests",
        );

        $result = $registry->discoverClaude($projectRoot);

        $this->assertCount(1, $result);
        $this->assertArrayHasKey('reviewer', $result);
        $this->assertSame('reviewer', $result['reviewer']->name);
        $this->assertSame('Reviews pull requests', $result['reviewer']->description);
        $this->assertSame(SkillSource::Claude, $result['reviewer']->source);
    }

    public function testDiscoverClaudeFindsUserHomeAgents(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $fakeHome = $this->tempDir . '/fake-home';
        $_SERVER['HOME'] = $fakeHome;
        putenv('HOME=' . $_SERVER['HOME']);
        $this->writeAgent($fakeHome . '/.claude/agents', 'home-agent', 'description: A home agent');

        $result = $registry->discoverClaude($this->tempDir . '/empty-project');

        $this->assertArrayHasKey('home-agent', $result);
        $this->assertSame(SkillSource::Claude, $result['home-agent']->source);
        // No `name:` key — the filename stem is the fallback, matching
        // AgentPresetRegistry's own name-from-filename behaviour.
        $this->assertSame('home-agent', $result['home-agent']->name);
    }

    public function testDiscoverClaudeMergesProjectAndHomeWithProjectWinning(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/project2';
        $fakeHome = $this->tempDir . '/fake-home2';
        $_SERVER['HOME'] = $fakeHome;
        putenv('HOME=' . $_SERVER['HOME']);
        $this->writeAgent($projectRoot . '/.claude/agents', 'shared', 'description: From project');
        $this->writeAgent($fakeHome . '/.claude/agents', 'shared', 'description: From home');
        $this->writeAgent($fakeHome . '/.claude/agents', 'home-only', 'description: Home only');

        $result = $registry->discoverClaude($projectRoot);

        $this->assertCount(2, $result);
        $this->assertSame('From project', $result['shared']->description);
        $this->assertArrayHasKey('home-only', $result);
    }

    public function testDiscoverClaudeMapsEveryFrontmatterField(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/full-claude';
        $this->writeAgent($projectRoot . '/.claude/agents', 'full', <<<'YAML'
            name: full-agent
            description: Every field set
            tools:
              - Read
              - Glob
            disallowedTools:
              - Bash
            model: opus
            permissionMode: accept-edits
            maxTurns: 12
            skills:
              - php-best-practices
            mcpServers:
              - filesystem
            memory: project
            background: true
            effort: xhigh
            isolation: worktree
            color: "#ff0000"
            initialPrompt: You are a reviewer.
            YAML);

        $preset = $registry->discoverClaude($projectRoot)['full'];

        $this->assertSame('full-agent', $preset->name);
        $this->assertSame(['Read', 'Glob'], $preset->tools);
        $this->assertSame(['Bash'], $preset->disallowedTools);
        $this->assertSame('opus', $preset->model);
        $this->assertSame(PermissionMode::AcceptEdits, $preset->permissionMode);
        $this->assertSame(12, $preset->maxTurns);
        $this->assertSame(['php-best-practices'], $preset->skills);
        $this->assertSame(['filesystem'], $preset->mcpServers);
        $this->assertSame(MemoryScope::Project, $preset->memory);
        $this->assertTrue($preset->background);
        $this->assertSame(Effort::XHigh, $preset->effort);
        $this->assertSame(Isolation::Worktree, $preset->isolation);
        $this->assertSame('#ff0000', $preset->color);
        $this->assertSame('You are a reviewer.', $preset->initialPrompt);
        $this->assertSame(SkillSource::Claude, $preset->source);
    }

    public function testDiscoverClaudeAcceptsCommaSeparatedToolStrings(): void
    {
        // Claude Code writes `tools: Read, Grep` as a scalar far more often
        // than as a YAML list; handing that straight to AgentPreset's array
        // parameter is a TypeError, so the string form must be split here.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/csv-tools';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'csv',
            "description: CSV tools\ntools: Read, Grep , Glob\ndisallowedTools: Bash",
        );

        $preset = $registry->discoverClaude($projectRoot)['csv'];

        $this->assertSame(['Read', 'Grep', 'Glob'], $preset->tools);
        $this->assertSame(['Bash'], $preset->disallowedTools);
    }

    public function testDiscoverClaudeSplitsCommaSeparatedSkillAndServerStrings(): void
    {
        // ISS-086: the `(array)` cast made `skills: a, b` ONE name no skill
        // can match, and AgentManager fail-closes every Task to the agent on
        // the unknown skill. Same grammar as `tools:` above, same split.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/csv-grants';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'csvg',
            "description: CSV grants\nskills: php-best-practices, security-audit\nmcpServers: alpha, beta",
        );

        $preset = $registry->discoverClaude($projectRoot)['csvg'];

        $this->assertSame(['php-best-practices', 'security-audit'], $preset->skills);
        $this->assertSame(['alpha', 'beta'], $preset->mcpServers);
        $this->assertSame([], $registry->warnings(), 'well-formed CSV must cost nothing');
    }

    public function testDiscoverClaudeKeepsInlineServerDefinitionNamesAndWarns(): void
    {
        // ISS-086: Claude files may define a server inline. AgentPreset
        // carries allow-list NAMES only — the name survives, the loss is
        // recorded, and the scalar-keyed form (alpha: true) names the server
        // through its key without any loss to report.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/inline-servers';
        $this->writeAgent($projectRoot . '/.claude/agents', 'inl', <<<'YAML'
            description: Inline servers
            mcpServers:
              alpha: true
              filesystem:
                command: npx
            YAML);

        $preset = $registry->discoverClaude($projectRoot)['inl'];

        $this->assertSame(['alpha', 'filesystem'], $preset->mcpServers);
        $this->assertCount(1, $registry->warnings());
        $this->assertStringContainsString('mcpServers.filesystem', $registry->warnings()[0]);
        $this->assertStringContainsString('inline definition', $registry->warnings()[0]);
    }

    public function testDiscoverClaudeReadsQuotedFalseBackgroundAsFalse(): void
    {
        // ISS-086: `(bool) "false"` is TRUE — the cast gave a quoted word the
        // exact opposite of what its author wrote.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/bool-words';
        $this->writeAgent($projectRoot . '/.claude/agents', 'quoted-false', "description: q\background: \"false\"");
        $this->writeAgent($projectRoot . '/.claude/agents', 'word-yes', "description: y\nbackground: yes");
        $this->writeAgent($projectRoot . '/.claude/agents', 'absent', 'description: a');

        $presets = $registry->discoverClaude($projectRoot);

        $this->assertFalse($presets['quoted-false']->background);
        $this->assertTrue($presets['word-yes']->background);
        $this->assertFalse($presets['absent']->background, 'an absent key is a default, not junk to warn about');
        $this->assertSame([], $registry->warnings());
    }

    public function testDiscoverClaudeReadsUnspellableBackgroundAsFalseAndWarns(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/bool-junk';
        $this->writeAgent($projectRoot . '/.claude/agents', 'odd', "description: o\nbackground: maybe");

        $preset = $registry->discoverClaude($projectRoot)['odd'];

        $this->assertFalse($preset->background, 'the conservative reading: foreground, not background');
        $this->assertCount(1, $registry->warnings());
        $this->assertStringContainsString('background was string', $registry->warnings()[0]);
    }

    /** A bound that is not a positive whole number is recorded and read as none, never cast to 0 silently. */
    public function testDiscoverClaudeReadsAJunkTimeoutAsNoBoundAndWarns(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/bound-junk';
        $this->writeAgent($projectRoot . '/.claude/agents', 'odd', "description: o\ntimeout: soon\nmaxTurns: '40'");

        $preset = $registry->discoverClaude($projectRoot)['odd'];

        $this->assertNull($preset->timeout);
        $this->assertSame(40, $preset->maxTurns, 'a digit string is a whole number');
        $this->assertCount(1, $registry->warnings());
        $this->assertStringContainsString("timeout is 'soon', not a positive whole number", $registry->warnings()[0]);
    }

    public function testDiscoverClaudeDropsJunkNameEntriesWithWarnings(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/junk-names';
        $this->writeAgent($projectRoot . '/.claude/agents', 'mixed', "description: m\nskills:\n  - good\n  - 42");
        $this->writeAgent($projectRoot . '/.claude/agents', 'scalar', "description: s\nskills: 5");

        $presets = $registry->discoverClaude($projectRoot);

        $this->assertSame(['good'], $presets['mixed']->skills);
        $this->assertSame([], $presets['scalar']->skills);
        $this->assertCount(2, $registry->warnings(), implode(' || ', $registry->warnings()));
        $this->assertStringContainsString('entry was int', $registry->warnings()[0]);
        $this->assertStringContainsString('was int, not a list of names', $registry->warnings()[1]);
    }

    public function testOpencodeCommaSeparatedSkillsSplitToo(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-csv-skills';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'csv', "description: d\nskills: alpha, beta");

        $preset = $registry->discoverOpencode($projectRoot)['csv'];

        $this->assertSame(['alpha', 'beta'], $preset->skills);
        $this->assertSame([], $registry->warnings());
    }

    public function testDiscoverClaudeFallsBackToDefaultsForUnknownEnumValues(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/bad-enums';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'odd',
            "description: Unknown enum values\npermissionMode: teleport\neffort: gigantic\nmemory: cloud\nisolation: container",
        );

        $preset = $registry->discoverClaude($projectRoot)['odd'];

        $this->assertSame(PermissionMode::Default, $preset->permissionMode);
        $this->assertNull($preset->effort, 'an unspellable effort is no effort, never an implied medium (4.1-1)');
        $this->assertNull($preset->memory, 'C-AGT-3.b: an unspellable tier is no store at all, never an implied user one');
        $this->assertNull($preset->isolation);
    }

    public function testDiscoverClaudeAcceptsCamelCasePermissionModeSpellings(): void
    {
        // A real Claude Code agent file spells these camelCase; candy-code's
        // PermissionMode is kebab-case. Lowercasing alone would leave both
        // silently falling back to PermissionMode::Default.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/camel-enums';
        $dir = $projectRoot . '/.claude/agents';
        $this->writeAgent($dir, 'cc', "description: camelCase mode\npermissionMode: acceptEdits");
        $this->writeAgent($dir, 'yolo', "description: camelCase mode\npermissionMode: bypassPermissions");
        $this->writeAgent($dir, 'quiet', "description: camelCase mode\npermissionMode: dontAsk");

        $result = $registry->discoverClaude($projectRoot);

        $this->assertSame(PermissionMode::AcceptEdits, $result['cc']->permissionMode);
        $this->assertSame(PermissionMode::BypassPermissions, $result['yolo']->permissionMode);
        $this->assertSame(PermissionMode::DontAsk, $result['quiet']->permissionMode);
    }

    /**
     * C-AGT-4.a (round-1 review MAJOR-1): the claude dialect's lenient `mode:`
     * parse. Without these rows the whole tolerant half of the mapping was
     * unpinned — deleting the mode argument from claudePreset() (falling to
     * the constructor default) or making its spelling check refuse-bearing
     * both survived every test this file held. A declared spelling lands;
     * absence and an unspellable value both read All — a foreign file is not
     * this project's to reject.
     */
    public function testDiscoverClaudeCarriesDeclaredModeAndReadsForeignSpellingsLeniently(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/claude-mode';
        $dir = $projectRoot . '/.claude/agents';
        $this->writeAgent($dir, 'lead', "description: Chat-side\nmode: primary");
        $this->writeAgent($dir, 'worker', "description: Delegation-side\nmode: subagent");
        $this->writeAgent($dir, 'odd', "description: Unspellable tier\nmode: sideways");
        $this->writeAgent($dir, 'plain', 'description: No mode key at all');

        $result = $registry->discoverClaude($projectRoot);

        $this->assertSame(AgentMode::Primary, $result['lead']->mode);
        $this->assertSame(AgentMode::Subagent, $result['worker']->mode);
        $this->assertSame(AgentMode::All, $result['odd']->mode, 'an unspellable foreign mode is no refusal — the import falls to All');
        $this->assertSame(AgentMode::All, $result['plain']->mode, 'absence says nothing, and nothing means offer-me-everywhere');
    }

    public function testDiscoverClaudeSkipsMalformedFilesWithoutAbortingTheDirectory(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/malformed';
        $dir = $projectRoot . '/.claude/agents';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/no-frontmatter.md', "Just a body, no YAML block.\n");
        $this->writeAgent($dir, 'good', 'description: Still imported');

        $result = $registry->discoverClaude($projectRoot);

        $this->assertSame(['good'], array_keys($result));
    }

    /**
     * E575, REACHED. The "Invalid YAML frontmatter in:" branch of
     * frontmatter() was suspected unreachable — the theory being the earlier
     * guards swallow every malformed input. Measured, it is not: the guards
     * only catch unreadable files and missing delimiters, and a genuinely
     * broken YAML body throws a ParseException from Frontmatter::parse()
     * BEFORE this check — neither of those classes reaches it. What DOES
     * reach it is frontmatter that parses CLEANLY to a non-array, which
     * Frontmatter::parse() documents as its contract — "an array for a
     * mapping, NULL for an empty or comment-only block, a scalar for a bare
     * value". All three shapes are valid YAML, so nothing before this line
     * fires. THE FINDING IS THEREFORE "untested", not "unreachable" — and
     * the standing rule is fix-or-wire, never delete, so the input arrives
     * here rather than in a comment. Each malformed file is then PAIRED with
     * its own error line (skipping <path> ... invalid in: <path>) rather
     * than merely sharing a log with it — otherwise any three files could
     * satisfy the assertion by naming each other.
     */
    public function testFrontmatterThatParsesToANonArrayIsReportedInvalidByNameAndSkipped(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/non-array-frontmatter';
        $dir = $projectRoot . '/.claude/agents';
        mkdir($dir, 0777, true);

        // One per non-array shape the parse contract publishes.
        file_put_contents($dir . '/scalar.md', "---\n42\n---\nBody.");
        file_put_contents($dir . '/comment-only.md', "---\n# just a note\n---\nBody.");
        file_put_contents($dir . '/empty-block.md', "---\n\n---\nBody.");
        $this->writeAgent($dir, 'good', 'description: Still imported');

        $result = $registry->discoverClaude($projectRoot);

        $this->assertSame(
            ['good'],
            array_keys($result),
            'non-array frontmatter is skipped per-file without aborting the directory',
        );

        $log = (string) file_get_contents($this->tempDir . '/error.log');
        $invalidLines = array_values(array_filter(
            explode("\n", $log),
            static fn (string $line): bool => str_contains($line, 'Invalid YAML frontmatter in: '),
        ));
        $this->assertCount(3, $invalidLines, 'exactly one invalid-frontmatter line per malformed fixture');

        // Bind each fixture to ITS OWN line: the scan guard logs
        // "skipping {path}: {message}", and the thrown message repeats the
        // same path — so a correct line names the fixture on BOTH sides.
        // Bare contains-checks would pass with any cross-referencing.
        foreach (['scalar.md', 'comment-only.md', 'empty-block.md'] as $name) {
            $pattern = '/skipping \S*' . preg_quote($name, '/') . ': Invalid YAML frontmatter in: \S*' . preg_quote($name, '/') . '(?!\S)/';
            $matching = array_filter(
                $invalidLines,
                static fn (string $line): bool => preg_match($pattern, $line) === 1,
            );
            $this->assertCount(1, $matching, "the report names {$name} in the line that skips {$name}");
        }

        $this->assertStringNotContainsString('good.md', $log, 'the well-formed preset is never reported invalid');
    }

    // -------------------------------------------------------------------------
    // The Claude prefix dialect (E645).
    //
    // Claude Code scopes an argument-bearing rule as `Bash(git:*)` (prefix
    // after a colon); PermissionRule reads it as `Bash(git *)` (glob after a
    // space). The foreign form PARSES CLEANLY and matches NOTHING — measured
    // at this base: fnmatch('git:*', 'git status') is false — so a verbatim
    // import grants the tool by name and refuses every call by argument. The
    // importer is the only place that knows the source dialect, so it is the
    // only place the translation can honestly live.
    // -------------------------------------------------------------------------

    public function testDiscoverClaudeTranslatesTheColonPrefixDialectToTheSpaceForm(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/dialect';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'git-safety',
            "description: Runs git\ntools: Bash(git:*), Read\ndisallowedTools: Bash(rm:*)",
        );
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'untouched',
            "description: No prefix rules here\ntools: Bash(git *), WebFetch(domain:github.com), Read",
        );

        $presets = $registry->discoverClaude($projectRoot);

        $this->assertSame(['Bash(git)', 'Bash(git *)', 'Read'], $presets['git-safety']->tools);
        $this->assertSame(['Bash(rm)', 'Bash(rm *)'], $presets['git-safety']->disallowedTools);

        // NON-DESTRUCTIVE PASS-THROUGH: the native form keeps its bytes, and a
        // colon that is NOT a `:*` prefix tail — Claude's exact-value rule
        // shape — is left alone rather than guessed at.
        $this->assertSame(
            ['Bash(git *)', 'WebFetch(domain:github.com)', 'Read'],
            $presets['untouched']->tools,
        );
    }

    /** A denied prefix covers the plain command, and a server name every tool of it. */
    public function testAPrefixDenialCoversTheBareCommandAndAServerNameItsTools(): void
    {
        $root = $this->tempDir . '/bare-forms';
        $this->writeAgent(
            $root . '/.claude/agents',
            'no-push',
            "description: Never pushes\ndisallowedTools: Bash(git push:*), mcp__github, mcp__my_server, mcp__gitlab__read, mcp__*",
        );
        $preset = (new ForeignAgentPresetRegistry())->discoverClaude($root)['no-push'];

        $this->assertSame(
            ['Bash(git push)', 'Bash(git push *)', 'mcp__github__*', 'mcp__my_server__*', 'mcp__gitlab__read', 'mcp__*'],
            $preset->disallowedTools,
        );
        $denies = static fn (ToolCall $call): bool => array_filter(
            $preset->disallowedTools,
            static fn (string $rule): bool => $rule !== 'mcp__*' && (new PermissionRule($rule, PermissionAction::Deny))->matches($call),
        ) !== [];
        $this->assertTrue($denies(new ToolCall(name: 'Bash', arguments: ['command' => 'git push'])));
        $this->assertTrue($denies(new ToolCall(name: 'Bash', arguments: ['command' => 'git push origin'])));
        $this->assertFalse($denies(new ToolCall(name: 'Bash', arguments: ['command' => 'git pushed'])));
        $this->assertTrue($denies(new ToolCall(name: 'mcp__github__create_issue', arguments: [])));
        $this->assertFalse($denies(new ToolCall(name: 'mcp__gitlab__write', arguments: [])));
    }

    /**
     * THE IMPORT ACTUALLY MATCHES A GIT CALL, end to end. The translation is
     * worthless if the imported declaration still cannot survive its own
     * grant, so this runs the FULL chain — foreign file -> preset -> Agent ->
     * AgentManager grant -> per-call enforcement on a Task delegation (the
     * SubAgentGrantHook) — in both directions: the
     * call the rule was written for goes THROUGH (the pre-fix shape died
     * here, refused by an argument half that matched nothing), and a call it
     * never covered is still refused (proving the translation did not widen
     * into a bare `Bash`).
     */
    public function testATranslatedForeignGrantAdmitsTheCallItWasWrittenFor(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/dialect-e2e';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'git-runner',
            "description: Commits things\ntools: Bash(git:*)",
        );
        $preset = $registry->discoverClaude($projectRoot)['git-runner'];

        [$subAgent, $refusal, $bashRuns] = $this->delegatePresetCalling($preset, 'git status');

        $this->assertNull($refusal, 'the imported rule must ADMIT the git call it was written for — the pre-fix verbatim import refused it here');
        $this->assertSame(1, $bashRuns, 'the admitted git call ran');
        $this->assertSame(SubAgent::STATUS_COMPLETE, $subAgent->status);

        [$subAgent2, $refusal2, $bashRuns2] = $this->delegatePresetCalling($preset, 'rm -rf /');

        // A refused call is that call's error result on the Task path, and
        // the run goes on: the refusal is what the model was told.
        $this->assertNotNull($refusal2, 'translation must not widen the rule past git');
        $this->assertStringContainsString('is outside the tool grant', $refusal2);
        $this->assertSame(0, $bashRuns2, 'the refused call never ran');
        $this->assertSame(SubAgent::STATUS_COMPLETE, $subAgent2->status);
    }

    /**
     * The one matcher the enforcement path uses, applied to the imported
     * string itself — a cheap pin that survives even if AgentManager's
     * plumbing moves, and the direct refutation of the measured `false`
     * the verbatim import produced.
     */
    public function testTheImportedDeclarationMatchesTheGitCallInTheSameMatcherTheGrantUses(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/dialect-matcher';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'git-only',
            "description: Runs git\ntools: Bash(git:*)",
        );
        $imported = $registry->discoverClaude($projectRoot)['git-only']->tools[1];

        $this->assertTrue(
            (new PermissionRule($imported, PermissionAction::Allow))
                ->matches(new ToolCall(name: 'Bash', arguments: ['command' => 'git status'])),
            'the imported rule must match the call it was written for',
        );
        $this->assertFalse(
            (new PermissionRule($imported, PermissionAction::Allow))
                ->matches(new ToolCall(name: 'Bash', arguments: ['command' => 'rm -rf /'])),
            'and only that',
        );
    }

    /**
     * Delegate one preset through {@see TaskTool} on a real AgentManager: its
     * first step calls Bash with $command and its second reports. The session
     * gate is the permissive BypassPermissions, so any refusal observed here
     * can only have come from the GRANT — the same control AgentManagerTest
     * uses.
     *
     * @return array{SubAgent, ?string, int} the settled row, the refusal the
     *         model received for the call (null when it ran), and how many
     *         times Bash ran
     */
    private function delegatePresetCalling(AgentPreset $preset, string $command): array
    {
        $bash = new class implements Tool {
            public int $runs = 0;

            public function name(): string
            {
                return 'Bash';
            }

            public function description(): string
            {
                return 'fake Bash';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object'];
            }

            public function execute(array $args): ToolResult
            {
                $this->runs++;

                return new ToolResult((string) ($args['id'] ?? ''), 'ok');
            }
        };
        $gate = new PermissionGate(PermissionMode::BypassPermissions);
        $manager = new AgentManager(
            provider: new ScriptedProvider([]),
            skillRegistry: new SkillRegistry(),
            permissionGateFactory: static fn(): PermissionGate => $gate,
            toolRegistry: [$bash],
        );
        $manager->register(Agent::fromPreset($preset, 'anthropic', 'claude-sonnet-4-6', true));

        $provider = new ScriptedProvider([
            new CompleteResponse(content: 'Result', toolCalls: [new WireToolCall('call-1', 'Bash', ['command' => $command])]),
            new CompleteResponse(content: 'reported'),
        ]);
        $result = (new TaskTool($manager, suspended: new SuspendedDelegations($this->tempDir . '/suspended')))
            ->withEngine(EngineBackend::new($provider, 'm')->withTools([$bash])->withPermissionGate($gate))
            ->execute(['description' => 'Preset check', 'prompt' => 'do it', 'agent' => $preset->name, 'id' => 'task-call']);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertCount(2, $provider->requests, 'the run carried the call\'s result back to the model');
        $runs = $manager->runs();
        $this->assertCount(1, $runs);

        $turns = array_values(array_filter(
            $provider->requests[1]->messages,
            static fn (mixed $message): bool => $message instanceof Message && $message->role() === 'tool',
        ));
        $this->assertCount(1, $turns);

        return [$runs[0], $bash->runs === 0 ? $turns[0]->content() : null, $bash->runs];
    }

    public function testDiscoverClaudeMapsItsOwnToolNamesAndDropsForeignOnes(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/claude-names';
        $dir = $projectRoot . '/.claude/agents';
        $this->writeAgent($dir, 'lead', "description: d\ntools: Agent(worker, scout), LS, TodoWrite, SlashCommand, mcp__docs__search\ndisallowedTools: MultiEdit");
        $this->writeAgent($dir, 'alien', "description: d\ntools: SlashCommand");
        $this->writeAgent($dir, 'starter', "description: d\ntools: Agent(worker)");

        $presets = $registry->discoverClaude($projectRoot);

        $this->assertSame(['Task(worker)', 'Task(scout)', 'Ls', 'Todo', 'mcp__docs__search'], $presets['lead']->tools);
        $this->assertSame(['Task(worker)'], $presets['starter']->tools);
        $this->assertSame(['Edit'], $presets['lead']->disallowedTools);
        $this->assertSame(['SlashCommand'], $presets['alien']->tools, 'an emptied list would grant every tool');
        $this->assertCount(1, $registry->warnings());
        $this->assertStringContainsString('"lead": tools names SlashCommand', $registry->warnings()[0]);
    }

    /** opencode does not offer a disabled agent, and the project's word on it stands over the user's file. */
    public function testADisabledOpencodeAgentIsNotImported(): void
    {
        $root = $this->tempDir . '/disabled';
        $this->writeAgent($_SERVER['HOME'] . '/.config/opencode/agents', 'retired', 'description: d');
        $this->writeAgent($root . '/.opencode/agents', 'kept', "description: d\ndisable: false");
        $names = static fn (): array => array_keys((new ForeignAgentPresetRegistry())->discoverOpencode($root));
        $this->assertSame(['retired', 'kept'], $names());

        $this->writeAgent($root . '/.opencode/agents', 'retired', "description: d\ndisable: true");
        $this->assertSame(['kept'], $names());
    }

    /** `mode: subagent` is read back from the file, so an import has to say which file it is. */
    public function testImportedPresetsCarryTheirFile(): void
    {
        $projectRoot = $this->tempDir . '/paths';
        $this->writeAgent($projectRoot . '/.claude/agents', 'one', "description: d\nmode: subagent");
        $this->writeAgent($projectRoot . '/.opencode/agents', 'two', "description: d\nmode: subagent");

        foreach ((new ForeignAgentPresetRegistry())->discover($projectRoot) as $name => $preset) {
            $this->assertStringEndsWith('/agents/' . $name . '.md', (string) $preset->sourcePath);
            $agent = \SugarCraft\Code\Agents\Agent::fromPreset($preset, 'test', 'm');
            $this->assertSame(AgentMode::Subagent, \SugarCraft\Code\Agents\PrimaryAgentRoster::modeOf($agent));
        }
    }

    public function testAnImportWithChangesLogsOneLinePerProcess(): void
    {
        $projectRoot = $this->tempDir . '/one-line';
        foreach (['a', 'b'] as $name) {
            $this->writeAgent($projectRoot . '/.opencode/agents', $name . '-one-line', "description: d\npermission:\n  edit:\n    x: deny\n  read:\n    x: deny");
        }

        // A launch in the same process may have left it muted.
        $muted = new \ReflectionProperty(ForeignAgentPresetRegistry::class, 'changeLogMuted');
        $muted->setValue(null, false);
        $registry = new ForeignAgentPresetRegistry();
        $registry->discover($projectRoot);
        (new ForeignAgentPresetRegistry())->discover($projectRoot);

        ForeignAgentPresetRegistry::muteChangeLog();
        try {
            $this->writeAgent($projectRoot . '/.opencode/agents', 'c-one-line', "description: d\npermission:\n  edit:\n    x: deny");
            (new ForeignAgentPresetRegistry())->discover($projectRoot);
        } finally {
            $muted->setValue(null, false);
        }

        $this->assertCount(4, $registry->warnings());
        $this->assertSame(2, $registry->changedFileCount());
        $log = (string) file_get_contents($this->tempDir . '/error.log');
        $this->assertSame(1, substr_count($log, 'with changes'), $log);
        $this->assertStringContainsString('imported 2 foreign agent file(s) with changes: a-one-line.md, b-one-line.md', $log);
    }

    // -------------------------------------------------------------------------
    // discoverOpencode()
    // -------------------------------------------------------------------------

    public function testDiscoverOpencodeReturnsEmptyWhenNoDirExists(): void
    {
        $registry = new ForeignAgentPresetRegistry();

        $this->assertSame([], $registry->discoverOpencode($this->tempDir . '/no-opencode-here'));
    }

    public function testDiscoverOpencodeMapsPromptAndTagsSource(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-project';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'builder',
            "description: Builds things\nmodel: minimax/m2\nprompt: You build things.",
        );

        $preset = $registry->discoverOpencode($projectRoot)['builder'];

        $this->assertSame(SkillSource::Opencode, $preset->source);
        $this->assertSame('Builds things', $preset->description);
        $this->assertSame('minimax/m2', $preset->model);
        $this->assertSame('You build things.', $preset->initialPrompt);
    }

    /**
     * C-AGT-4.a (round-1 review MAJOR-1): the opencode dialect's `mode:` is
     * the NATIVE spelling's source — it must land on AgentPreset::$mode, and
     * its lenient half (absence/unknown → All) must be pinned as lenient, not
     * inherited by accident from the constructor default. Deleting the mode
     * argument here or making the spelling check refuse-bearing reddens these
     * rows and nothing else in the file did before this pin existed.
     */
    public function testDiscoverOpencodeCarriesDeclaredModeAndReadsForeignSpellingsLeniently(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-mode';
        $dir = $projectRoot . '/.opencode/agents';
        $this->writeAgent($dir, 'lead', "description: Chat-side\nmode: primary");
        $this->writeAgent($dir, 'worker', "description: Delegation-side\nmode: subagent");
        $this->writeAgent($dir, 'odd', "description: Unspellable tier\nmode: sideways");
        $this->writeAgent($dir, 'plain', 'description: No mode key at all');

        $result = $registry->discoverOpencode($projectRoot);

        $this->assertSame(AgentMode::Primary, $result['lead']->mode);
        $this->assertSame(AgentMode::Subagent, $result['worker']->mode);
        $this->assertSame(AgentMode::All, $result['odd']->mode, 'opencode reads its own dialect leniently like the other one — no refusal, falls to All');
        $this->assertSame(AgentMode::All, $result['plain']->mode, 'absence says nothing, and nothing means offer-me-everywhere');
    }

    public function testDiscoverOpencodeFindsUserConfigAgents(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $fakeHome = $this->tempDir . '/fake-home-oc';
        $_SERVER['HOME'] = $fakeHome;
        putenv('HOME=' . $_SERVER['HOME']);
        $this->writeAgent($fakeHome . '/.config/opencode/agents', 'oc-home', 'description: Home opencode agent');

        $result = $registry->discoverOpencode($this->tempDir . '/empty-oc-project');

        $this->assertArrayHasKey('oc-home', $result);
        $this->assertSame(SkillSource::Opencode, $result['oc-home']->source);
    }

    public function testDiscoverOpencodeSplitsToolMapIntoAllowAndDenyLists(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-tools';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'tooled',
            "description: Tool map\ntools:\n  read: true\n  bash: false\n  custom-thing: true",
        );

        $preset = $registry->discoverOpencode($projectRoot)['tooled'];

        // opencode's lowercase names are canonicalised to candy-code's own
        // tool names. An allow is no roster: the agent keeps its other tools.
        $this->assertSame([], $preset->tools);
        $this->assertSame(['Bash'], $preset->disallowedTools);
    }

    public function testTruthyNonBooleanToolValueDoesNotGrantAccess(): void
    {
        // Regression: `$enabled ? 'allow' : 'deny'` promoted ANY truthy value
        // to an ALLOW, so a quoted "yes", a number, or a nested map — anything
        // malformed or newer than this mapping — widened the agent's
        // permissions instead of withholding them.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-truthy';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'truthy', <<<'YAML'
            description: Non-boolean tool values
            tools:
              bash: "yes"
              read: 1
              webfetch:
                enabled: true
            YAML);

        $preset = $registry->discoverOpencode($projectRoot)['truthy'];

        $this->assertSame([], $preset->tools);
        $this->assertSame([], $preset->disallowedTools);
        $warnings = $registry->warnings();
        $this->assertCount(3, $warnings);
        $this->assertStringContainsString('tools.bash was string', $warnings[0]);
        $this->assertStringContainsString('tools.read was int', $warnings[1]);
        $this->assertStringContainsString('tools.webfetch was array', $warnings[2]);
    }

    public function testToolsListFormImportsToolNamesNotArrayIndices(): void
    {
        // Regression: the list form was read as a map, so `- read` / `- bash`
        // imported the integer keys 0 and 1 as tool names.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-list-tools';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'listed',
            "description: List-form tools\ntools:\n  - read\n  - bash",
        );

        $preset = $registry->discoverOpencode($projectRoot)['listed'];

        $this->assertSame(['Read', 'Bash'], $preset->tools);
        $this->assertSame([], $preset->disallowedTools);
        $this->assertSame([], $registry->warnings());
    }

    public function testListedToolNameStillLosesToAPermissionDeny(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-list-deny';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'listed-denied',
            "description: List form vs permission\ntools:\n  - bash\npermission:\n  bash: deny",
        );

        $preset = $registry->discoverOpencode($projectRoot)['listed-denied'];

        // The list named one tool and the other block took it: nothing is
        // left, which an empty `tools` alone would turn into everything.
        $this->assertSame([], $preset->tools);
        $this->assertSame(['Bash', '*'], $preset->disallowedTools);
    }

    public function testDiscoverOpencodeMapsScalarPermissionRules(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-perm';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'permed',
            "description: Scalar permissions\npermission:\n  edit: allow\n  webfetch: deny\n  bash: ask",
        );

        $preset = $registry->discoverOpencode($projectRoot)['permed'];

        $this->assertSame([], $preset->tools);
        $this->assertSame(['WebFetch'], $preset->disallowedTools);
        // "ask" is the runtime default for an unlisted tool, so it belongs in
        // neither list.
        $this->assertNotContains('Bash', $preset->tools);
        $this->assertNotContains('Bash', $preset->disallowedTools);
        $this->assertSame([], $registry->warnings());
    }

    public function testUnrecognisedScalarPermissionRuleIsIgnoredAndWarned(): void
    {
        // An unreadable rule inside a fine-grained map is reported, so an
        // unreadable scalar rule has to be too — otherwise a typo silently
        // evaporates.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-bad-scalar';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'typo',
            "description: Typo'd permission\npermission:\n  bash: block",
        );

        $preset = $registry->discoverOpencode($projectRoot)['typo'];

        $this->assertNotContains('Bash', $preset->tools);
        $this->assertNotContains('Bash', $preset->disallowedTools);
        $warnings = $registry->warnings();
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('permission.bash', $warnings[0]);
        $this->assertStringContainsString('unrecognised value "block"', $warnings[0]);
    }

    public function testDiscoverOpencodeKeepsFineGrainedBashDenials(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-fine';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'fine', <<<'YAML'
            description: Fine-grained bash rules
            permission:
              bash:
                "git status": allow
                "git push": deny
            YAML);

        $preset = $registry->discoverOpencode($projectRoot)['fine'];

        $this->assertSame(['Bash(git push)'], $preset->disallowedTools);
        $this->assertSame([], $preset->tools);
        $this->assertSame([], $registry->warnings(), 'nothing was lost');
    }

    public function testFineGrainedAllowOnlyRulesRestrictNothing(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-fine-allow';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'lenient', <<<'YAML'
            description: Only allow rules
            permission:
              bash:
                "git status": allow
                "ls *": allow
            YAML);

        $preset = $registry->discoverOpencode($projectRoot)['lenient'];

        $this->assertSame([], $preset->tools);
        $this->assertSame([], $preset->disallowedTools);
        $this->assertSame([], $registry->warnings());
    }

    public function testFineGrainedRulesWithNoRecognisedKeywordCollapseToAsk(): void
    {
        // Regression: seeding the collapse with "allow" let a typo'd keyword
        // ("block" instead of "deny") promote bash into the ALLOW list, i.e.
        // an import widened the permissions its author wrote to restrict.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-typo';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'typo', <<<'YAML'
            description: Typo'd rule keyword
            permission:
              bash:
                "git push": block
            YAML);

        $preset = $registry->discoverOpencode($projectRoot)['typo'];

        $this->assertSame([], $preset->tools);
        $this->assertSame([], $preset->disallowedTools);
        $this->assertStringContainsString('unrecognised rule value(s) (git push: block)', $registry->warnings()[0]);
    }

    public function testEmptyFineGrainedRuleMapDecidesNothing(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-empty-map';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'empty',
            "description: Empty rule map\npermission:\n  bash: {}",
        );

        $preset = $registry->discoverOpencode($projectRoot)['empty'];

        $this->assertSame([], $preset->tools);
        $this->assertSame([], $preset->disallowedTools);
    }

    public function testWriteAndListFoldOntoTheToolThatPerformsTheCapability(): void
    {
        // opencode's `write: false` means no file changes, and candy-code has
        // more than one tool that makes them: denying one would deny nothing.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-write';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'writer',
            "description: Split capability names\ntools:\n  edit: true\n  write: false\n  list: true",
        );

        $preset = $registry->discoverOpencode($projectRoot)['writer'];

        $this->assertSame(['Edit', 'Write', 'ApplyPatch', 'NotebookEdit'], $preset->disallowedTools);
        $this->assertSame([], $preset->tools);
    }

    public function testStrictestDecisionWinsWhenToolsAndPermissionDisagree(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-conflict';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'conflicted',
            "description: Conflicting blocks\ntools:\n  bash: true\npermission:\n  bash: deny",
        );

        $preset = $registry->discoverOpencode($projectRoot)['conflicted'];

        $this->assertSame(['Bash'], $preset->disallowedTools);
        $this->assertSame([], $preset->tools);
    }

    // -------------------------------------------------------------------------
    // discover()
    // -------------------------------------------------------------------------

    public function testDiscoverMergesBothToolsWithClaudeWinningCollisions(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/both';
        $this->writeAgent($projectRoot . '/.claude/agents', 'shared', 'description: From Claude');
        $this->writeAgent($projectRoot . '/.opencode/agents', 'shared', 'description: From opencode');
        $this->writeAgent($projectRoot . '/.opencode/agents', 'oc-only', 'description: opencode only');

        $result = $registry->discover($projectRoot);

        $this->assertCount(2, $result);
        $this->assertSame('From Claude', $result['shared']->description);
        $this->assertSame(SkillSource::Claude, $result['shared']->source);
        $this->assertSame(SkillSource::Opencode, $result['oc-only']->source);
    }

    public function testDiscoverKeepsNumericFilenameStemsAsKeysAndStillHonoursPrecedence(): void
    {
        // Regression: PHP casts a numeric-string array key to int, and the
        // array spread that used to merge the two legs renumbers int keys —
        // `12.md` in both trees came back as two entries under 0 and 1.
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/numeric-stems';
        $this->writeAgent($projectRoot . '/.claude/agents', '12', 'description: From Claude');
        $this->writeAgent($projectRoot . '/.opencode/agents', '12', 'description: From opencode');

        $result = $registry->discover($projectRoot);

        $this->assertCount(1, $result);
        $this->assertArrayHasKey(12, $result);
        $this->assertSame('From Claude', $result[12]->description);
    }

    public function testDiscoverReturnsEmptyForAProjectWithNoForeignAgentDirs(): void
    {
        $registry = new ForeignAgentPresetRegistry();

        $this->assertSame([], $registry->discover($this->tempDir . '/bare-project'));
    }

    public function testDiscoverCollectsWarningsFromTheOpencodeLeg(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/both-warn';
        $this->writeAgent($projectRoot . '/.claude/agents', 'reviewer', 'description: Claude agent');
        $this->writeAgent($projectRoot . '/.opencode/agents', 'runner', <<<'YAML'
            description: Fine-grained
            permission:
              edit:
                "src/*": deny
            YAML);

        $registry->discover($projectRoot);

        // discover() resets warnings once at its own entry point — the nested
        // per-tool scans must not clear what the other leg recorded.
        $this->assertCount(1, $registry->warnings());
        $this->assertStringContainsString('runner', $registry->warnings()[0]);
    }

    // -------------------------------------------------------------------------
    // warnings()
    // -------------------------------------------------------------------------

    public function testWarningsStartEmptyAndResetBetweenRuns(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $this->assertSame([], $registry->warnings());

        $projectRoot = $this->tempDir . '/reset';
        $this->writeAgent($projectRoot . '/.opencode/agents', 'noisy', <<<'YAML'
            description: Fine-grained
            permission:
              edit:
                "src/*": deny
            YAML);

        $registry->discoverOpencode($projectRoot);
        $this->assertCount(1, $registry->warnings());

        $registry->discoverOpencode($this->tempDir . '/quiet-project');
        $this->assertSame([], $registry->warnings());
    }

    // -------------------------------------------------------------------------
    // Markdown body as the imported prompt
    // -------------------------------------------------------------------------

    /**
     * Claude Code writes a subagent's system prompt as the markdown BODY, and
     * `initialPrompt:` frontmatter is the rare form — so importing only the
     * frontmatter produced a preset with a null prompt for the common case.
     *
     * Fails if the fix is reverted: `initialPrompt` is null and the assertion
     * on the body text fails.
     */
    public function testDiscoverClaudeTakesThePromptFromTheMarkdownBody(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/claude-body';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'reviewer',
            "name: reviewer\ndescription: Reviews code",
            "You are a meticulous reviewer.\n\nCite line numbers.\n",
        );

        $preset = $registry->discoverClaude($projectRoot)['reviewer'];

        $this->assertSame("You are a meticulous reviewer.\n\nCite line numbers.", $preset->initialPrompt);
    }

    /** A declared `initialPrompt:` still wins over the body. */
    public function testDiscoverClaudePrefersADeclaredInitialPromptOverTheBody(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/claude-both';
        $this->writeAgent(
            $projectRoot . '/.claude/agents',
            'reviewer',
            "description: Reviews code\ninitialPrompt: The declared prompt.",
            "Notes for humans.\n",
        );

        $this->assertSame(
            'The declared prompt.',
            $registry->discoverClaude($projectRoot)['reviewer']->initialPrompt,
        );
    }

    /** Same convention, same fix, on the opencode side. */
    public function testDiscoverOpencodeTakesThePromptFromTheMarkdownBody(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-body';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'builder',
            'description: Builds things',
            "You build things carefully.\n",
        );

        $preset = $registry->discoverOpencode($projectRoot)['builder'];

        $this->assertSame('You build things carefully.', $preset->initialPrompt);
    }

    /** A declared `prompt:` still wins over the body. */
    public function testDiscoverOpencodePrefersADeclaredPromptOverTheBody(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/oc-both';
        $this->writeAgent(
            $projectRoot . '/.opencode/agents',
            'builder',
            "description: Builds things\nprompt: The declared prompt.",
            "Notes for humans.\n",
        );

        $this->assertSame(
            'The declared prompt.',
            $registry->discoverOpencode($projectRoot)['builder']->initialPrompt,
        );
    }

    /** Frontmatter-only files still report "no prompt" as null rather than ''. */
    public function testAnImportedAgentWithNoBodyAndNoPromptKeyHasANullInitialPrompt(): void
    {
        $registry = new ForeignAgentPresetRegistry();
        $projectRoot = $this->tempDir . '/claude-bare';
        $this->writeAgent($projectRoot . '/.claude/agents', 'bare', 'description: Nothing but frontmatter', '');

        $this->assertNull($registry->discoverClaude($projectRoot)['bare']->initialPrompt);
    }

    // -------------------------------------------------------------------------
    // AgentPreset::$source default (added for foreign-provenance badging)
    // -------------------------------------------------------------------------

    public function testAgentPresetSourceDefaultsToNative(): void
    {
        $preset = new AgentPreset(name: 'local', description: 'A candy-code-native preset');

        $this->assertSame(SkillSource::Native, $preset->source);
    }
}
