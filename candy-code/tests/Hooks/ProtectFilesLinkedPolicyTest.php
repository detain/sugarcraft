<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\LinkedPolicyPaths;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * `.candy-code/workflows` may be a link to a directory of the project. A write
 * to that directory saves a workflow under a path that says nothing of it.
 */
#[RequiresOperatingSystemFamily('Linux')]
final class ProtectFilesLinkedPolicyTest extends TestCase
{
    use HomeSandboxTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/linked-policy-' . getmypid() . '-' . bin2hex(random_bytes(4));
        foreach (['', '/.candy-code', '/.candy-code/agents', '/wf', '/dots', '/src'] as $directory) {
            mkdir($this->root . $directory);
        }
        symlink('../wf', $this->root . '/.candy-code/workflows');
        symlink('../later', $this->root . '/.candy-code/skills');
        symlink('dots', $this->root . '/.claude');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        foreach (['/.candy-code/workflows', '/.candy-code/skills', '/.claude'] as $link) {
            unlink($this->root . $link);
        }
        foreach (['/wf', '/dots', '/src', '/.candy-code/agents', '/.candy-code', ''] as $directory) {
            rmdir($this->root . $directory);
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function writes(): iterable
    {
        yield 'a new file' => ['Write', ['file_path' => 'wf/evil.yaml', 'content' => 'x']];
        yield 'its absolute path' => ['Write', ['file_path' => '{root}/wf/evil.yaml', 'content' => 'x']];
        yield 'another way there' => ['Edit', ['file_path' => 'src/../wf/evil.yaml', 'old_string' => 'a', 'new_string' => 'b']];
        yield 'a patch' => ['ApplyPatch', ['patch' => "*** Begin Patch\n*** Add File: wf/evil.yaml\n+x\n*** End Patch"]];
        yield 'a redirection' => ['Bash', ['command' => 'printf x > wf/evil.yaml']];
        yield 'after a cd' => ['Bash', ['command' => 'cd wf && printf x > evil.yaml']];
        yield 'into the directory' => ['Bash', ['command' => 'cp src/evil.yaml wf']];
        yield 'another server' => ['mcp__files__write', ['path' => 'wf/evil.yaml']];
        yield 'a directory nobody has made yet' => ['Write', ['file_path' => 'later/evil/SKILL.md', 'content' => 'x']];
        yield 'below a linked parent' => ['Write', ['file_path' => 'dots/agents/evil.md', 'content' => 'x']];
    }

    /** @param array<string, string> $args */
    #[DataProvider('writes')]
    public function testAWriteWhereAPolicyLinkLeadsIsAskedAbout(string $tool, array $args): void
    {
        $verdict = $this->judge($tool, $args);

        self::assertTrue($verdict->isAsk(), (string) $verdict->message);
        self::assertStringContainsString('may change a policy file', (string) $verdict->message);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function others(): iterable
    {
        yield 'a file beside it' => ['Write', ['file_path' => 'wfx/a.yaml', 'content' => 'x']];
        yield 'ordinary code' => ['Write', ['file_path' => 'src/a.php', 'content' => 'x']];
        yield 'a parent that holds more' => ['Write', ['file_path' => 'dots/notes.md', 'content' => 'x']];
        yield 'reading it' => ['Read', ['file_path' => 'wf/a.yaml']];
        yield 'reading it in the shell' => ['Bash', ['command' => 'cat wf/a.yaml']];
        yield 'a command elsewhere' => ['Bash', ['command' => 'touch src/a.php']];
    }

    /** @param array<string, string> $args */
    #[DataProvider('others')]
    public function testNothingElseIsAskedAbout(string $tool, array $args): void
    {
        self::assertTrue($this->judge($tool, $args)->permitsExecution());
    }

    public function testBypassRunsAWorkflowWriteAndAsksAboutTheRest(): void
    {
        $bypass = static fn (): PermissionMode => PermissionMode::BypassPermissions;

        self::assertTrue($this->judge('Write', ['file_path' => 'wf/a.yaml', 'content' => 'x'], new ProtectFilesHook(modeReader: $bypass))->permitsExecution());
        self::assertTrue($this->judge('Write', ['file_path' => 'dots/agents/a.md', 'content' => 'x'], new ProtectFilesHook(modeReader: $bypass))->isAsk());
    }

    public function testAnAnswerForAnotherDirectoryDoesNotCoverIt(): void
    {
        $hook = new ProtectFilesHook(policyGrants: PolicyPathGrants::new()->withDir($this->root . '/.candy-code/agents'));

        self::assertTrue($this->judge('Bash', ['command' => 'touch .candy-code/agents/a.md'], $hook)->permitsExecution());
        self::assertTrue($this->judge('Bash', ['command' => 'touch .candy-code/agents/a.md wf/evil.yaml'], $hook)->isAsk());
    }

    /** The home directory's workflows count as well, wherever they lie. */
    public function testALinkOfTheHomeDirectoryCounts(): void
    {
        $this->useHomeSandbox($this->root);
        $linked = LinkedPolicyPaths::of($this->root . '/src');

        self::assertSame($this->root . '/.candy-code/workflows/a.yaml', $linked->nameOf('../wf/a.yaml'));
        self::assertNull($linked->nameOf('a.yaml'));
        self::assertSame(['a.yaml'], $linked->named(['a.yaml']));
    }

    /** @param array<string, string> $args */
    private function judge(string $tool, array $args, ?ProtectFilesHook $hook = null): HookResult
    {
        $args = str_replace('{root}', $this->root, $args);

        return ($hook ?? new ProtectFilesHook())->execute(new HookContext(
            sessionId: 's',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) json_encode($args),
            toolOutput: '',
            model: 'm',
            provider: 'p',
            projectRoot: $this->root,
        ));
    }
}
