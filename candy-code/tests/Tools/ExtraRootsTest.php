<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentPreset;
use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Context\EnvironmentBlock;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\AcceptsExtraRoots;
use SugarCraft\Code\Tools\BuiltIn\ApplyPatch;
use SugarCraft\Code\Tools\BuiltIn\Edit;
use SugarCraft\Code\Tools\BuiltIn\Glob;
use SugarCraft\Code\Tools\BuiltIn\Grep;
use SugarCraft\Code\Tools\BuiltIn\Ls;
use SugarCraft\Code\Tools\BuiltIn\NotebookEdit;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\ExtraRoots;
use SugarCraft\Code\Tools\FileToolConfinement;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;

/**
 * The user's `additionalDirectories` and a preset's `jailAllow` without a
 * worktree: what the file tools reach beyond the workspace root, and what
 * keeps that from reaching further.
 */
final class ExtraRootsTest extends TestCase
{
    use HomeSandboxTrait;

    private string $base;
    private string $root;
    private string $extra;
    private string $outside;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/candy_code_extra_' . uniqid((string) getmypid(), true);
        mkdir($base, 0700, true);
        $this->base = (string) realpath($base);
        foreach (['root', 'home', 'rp-one', 'outside'] as $dir) {
            mkdir($this->base . '/' . $dir, 0700);
        }
        $this->root = $this->base . '/root';
        $this->extra = $this->base . '/rp-one';
        $this->outside = $this->base . '/outside';
        file_put_contents($this->extra . '/plan.md', "the plan\n");
        file_put_contents($this->outside . '/secret.md', "the secret\n");
        file_put_contents($this->extra . '/book.ipynb', self::NOTEBOOK);
        file_put_contents($this->outside . '/book.ipynb', self::NOTEBOOK);
        $this->useHomeSandbox($this->base . '/home');
        LaunchNotices::reset();
    }

    protected function tearDown(): void
    {
        LaunchNotices::reset();
        $this->restoreHomeSandbox();
        self::removeTree($this->base);
    }

    private const NOTEBOOK = '{"cells":[{"cell_type":"code","id":"c1","metadata":{},"outputs":[],"execution_count":null,"source":["the plan"]}],"metadata":{},"nbformat":4,"nbformat_minor":5}';

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);

            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        @rmdir($path);
    }

    /**
     * Every file tool, with the arguments that make it act on `$dir`'s plan.
     *
     * @return iterable<string, array{class-string<Tool&AcceptsExtraRoots>, \Closure(string, string): array<string, mixed>}>
     */
    public static function fileTools(): iterable
    {
        yield 'Read' => [Read::class, static fn (string $dir, string $file): array => ['file_path' => "$dir/$file"]];
        yield 'Write' => [Write::class, static fn (string $dir, string $file): array => ['file_path' => "$dir/new-$file", 'content' => 'x']];
        yield 'Edit' => [Edit::class, static fn (string $dir, string $file): array => ['file_path' => "$dir/$file", 'old_string' => 'the', 'new_string' => 'our']];
        yield 'NotebookEdit' => [NotebookEdit::class, static fn (string $dir): array => ['file_path' => "$dir/book.ipynb", 'edit_mode' => 'replace', 'cell_id' => 'c1', 'new_source' => 'ours']];
        yield 'ApplyPatch' => [ApplyPatch::class, static fn (string $dir, string $file): array => ['patch' => "*** Begin Patch\n*** Add File: $dir/patched-$file\n+x\n*** End Patch"]];
        yield 'Grep' => [Grep::class, static fn (string $dir): array => ['path' => $dir, 'pattern' => 'the']];
        yield 'Glob' => [Glob::class, static fn (string $dir): array => ['path' => $dir, 'pattern' => '*.md']];
        yield 'Ls' => [Ls::class, static fn (string $dir): array => ['path' => $dir]];
    }

    /** @param class-string<Tool&AcceptsExtraRoots> $class */
    private function tool(string $class, ?ExtraRoots $extra): Tool
    {
        return new $class(root: $this->root, extraRoots: $extra);
    }

    /**
     * @param class-string<Tool&AcceptsExtraRoots> $class
     * @param \Closure(string, string): array<string, mixed> $arguments
     */
    #[DataProvider('fileTools')]
    public function testAnAdditionalDirectoryIsReachedAndItsNeighborIsNot(string $class, \Closure $arguments): void
    {
        $extra = ExtraRoots::new($this->root, [$this->base . '/rp*']);

        $without = $this->tool($class, null)->execute(['id' => 'a'] + $arguments($this->extra, 'plan.md'));
        self::assertTrue($without->isError(), 'the control: nothing is reached with no setting');
        self::assertStringContainsString('outside workspace root', $without->content());

        $with = $this->tool($class, $extra)->execute(['id' => 'b'] + $arguments($this->extra, 'plan.md'));
        self::assertFalse($with->isError(), $with->content());

        $neighbor = $this->tool($class, $extra)->execute(['id' => 'c'] + $arguments($this->outside, 'secret.md'));
        self::assertTrue($neighbor->isError(), $neighbor->content());
        self::assertStringContainsString($this->base . '/rp*', $neighbor->content(), 'the refusal names what is reachable');
    }

    /**
     * @param class-string<Tool&AcceptsExtraRoots> $class
     * @param \Closure(string, string): array<string, mixed> $arguments
     */
    #[DataProvider('fileTools')]
    public function testALinkOutOfAnAdditionalDirectoryIsRefused(string $class, \Closure $arguments): void
    {
        HostFs::symlinkOrSkip($this->outside, $this->extra . '/link');

        $result = $this->tool($class, ExtraRoots::new($this->root, [$this->extra]))
            ->execute(['id' => 'a'] + $arguments($this->extra . '/link', 'secret.md'));

        self::assertTrue($result->isError(), $result->content());
        self::assertSame("the secret\n", file_get_contents($this->outside . '/secret.md'));
        self::assertSame(['.', '..', 'book.ipynb', 'secret.md'], scandir($this->outside), 'nothing was created through the link');
    }

    /**
     * @param class-string<Tool&AcceptsExtraRoots> $class
     * @param \Closure(string, string): array<string, mixed> $arguments
     */
    #[DataProvider('fileTools')]
    public function testAWorktreeRunDoesNotGetTheAdditionalDirectories(string $class, \Closure $arguments): void
    {
        $jail = new AgentPathJail($this->root, new PathJailConfig());
        $result = $this->tool($class, ExtraRoots::new($this->root, [$this->extra]))->withWorktreeJail($jail)
            ->execute(['id' => 'a'] + $arguments($this->extra, 'plan.md'));

        self::assertTrue($result->isError(), $result->content());
        self::assertStringContainsString('outside worktree', $result->content());
    }

    public function testAGlobWalkDropsAFileThatLinksOutOfTheDirectory(): void
    {
        HostFs::symlinkOrSkip($this->outside . '/secret.md', $this->extra . '/leak.md');

        $result = $this->tool(Glob::class, ExtraRoots::new($this->root, [$this->extra]))
            ->execute(['id' => 'a', 'path' => $this->extra, 'pattern' => '*.md']);

        self::assertStringContainsString('plan.md', $result->content());
        self::assertStringNotContainsString('leak.md', $result->content());
    }

    public function testAPatternSkipsLinksAndFindsDirectoriesMadeLater(): void
    {
        HostFs::symlinkOrSkip($this->outside, $this->base . '/rp-link');
        $extra = ExtraRoots::new($this->root, [$this->base . '/rp*']);

        self::assertSame([$this->extra], $extra->directories(), 'a planted link does not match');

        mkdir($this->base . '/rp-two');
        self::assertSame([$this->extra, $this->base . '/rp-two'], array_values(array_intersect([$this->extra, $this->base . '/rp-two'], $extra->directories())));
    }

    /** A plain entry nobody had created yet can be created by somebody else first. */
    public function testAPlainEntryThatAppearsLaterMustBeTheUsersOwnDirectory(): void
    {
        HostFs::symlinkOrSkip($this->outside, $this->base . '/there');
        $entries = [$this->base . '/there', $this->base . '/late', $this->base . '/late-link/'];
        $extra = ExtraRoots::new($this->root, $entries)->withGrants(new PathJailConfig());

        mkdir($this->base . '/late');
        symlink($this->extra, $this->base . '/late-link');
        self::assertSame([$this->outside, $this->base . '/late'], $extra->directories(), 'a link the user already had is followed, one put there later is not');
        self::assertSame([$this->outside, $this->base . '/late', $this->extra], ExtraRoots::new($this->root, $entries)->directories(), 'the control: what stands when the setting is read is taken as it is');
    }

    /**
     * @param class-string<Tool&AcceptsExtraRoots> $class
     */
    #[DataProvider('editingTools')]
    public function testAnEditOfAMissingFileInAnAdditionalDirectoryNamesItsNeighbors(string $class): void
    {
        $result = $this->tool($class, ExtraRoots::new($this->root, [$this->extra]))->execute([
            'id' => 'a', 'file_path' => $this->extra . '/nodir/plan.ipynb', 'old_string' => 'a', 'new_string' => 'b',
            'edit_mode' => 'replace', 'cell_id' => 'c1', 'new_source' => 'x',
        ]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('no such file or directory: ' . $this->extra . '/nodir/plan.ipynb', $result->content());
        self::assertStringContainsString('plan.md', $result->content());
        self::assertStringNotContainsString('outside', $result->content());
    }

    /** @return iterable<string, array{class-string<Tool&AcceptsExtraRoots>}> */
    public static function editingTools(): iterable
    {
        yield 'Edit' => [Edit::class];
        yield 'NotebookEdit' => [NotebookEdit::class];
    }

    public function testADirectoryHoldingTheHomeOrTheWorkspaceIsNeverAdmitted(): void
    {
        $entries = ['/', $this->base, $this->base . '/home', $this->root, $this->base . '/*'];

        self::assertSame(
            [$this->outside, $this->extra],
            self::sorted(ExtraRoots::new($this->root, $entries)->directories()),
            'the wildcard keeps the neighbors and drops the home and the workspace',
        );
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    public function testReachIsNotApproval(): void
    {
        $gate = new PermissionGate(PermissionMode::AcceptEdits);
        $write = static fn (string $path): ToolCall => new ToolCall(id: 'w', name: 'Write', arguments: ['file_path' => $path, 'content' => 'x']);

        Bootstrap::writeUserConfig(['additionalDirectories' => [$this->extra]]);
        self::assertSame(PermissionDecision::Allow, $gate->evaluate($write($this->root . '/a.md'), $this->root), 'the control: inside the root accept-edits does not ask');
        self::assertSame(PermissionDecision::Ask, $gate->evaluate($write($this->extra . '/a.md'), $this->root));
    }

    public function testTheLaunchReadsTheUserSettingAndAnnouncesWhatItRefuses(): void
    {
        self::assertNull(LaunchContext::additionalDirectories($this->root), 'empty by default');

        Bootstrap::writeUserConfig(['additionalDirectories' => [
            $this->extra, $this->base . '/rp*', '~/later', 'relative/dir', $this->base, 42,
        ]]);
        $extra = LaunchContext::additionalDirectories($this->root);

        self::assertNotNull($extra);
        self::assertSame([$this->extra, $this->base . '/rp*', $this->base . '/home/later'], $extra->places());
        $rows = implode("\n", LaunchNotices::rows());
        self::assertStringContainsString($this->base . '/home/later does not exist yet', $rows);
        self::assertStringContainsString('relative/dir is not an absolute path', $rows);
        self::assertStringContainsString($this->base . ' holds your home directory', $rows);
        self::assertStringNotContainsString('rp*', $rows, 'a pattern is not announced');

        $read = array_values(array_filter(Bootstrap::tools($this->root), static fn (Tool $tool): bool => $tool instanceof Read))[0];
        self::assertFalse($read->execute(['id' => 'a', 'file_path' => $this->extra . '/plan.md'])->isError(), 'the built tool set carries it');
    }

    public function testAProjectCannotSetIt(): void
    {
        self::assertContains('additionalDirectories', LayeredSettings::userTierOnlyKeys());

        mkdir($this->root . '/.candy-code');
        file_put_contents($this->root . '/.candy-code/settings.json', json_encode(['additionalDirectories' => [$this->extra], 'theme' => 'ansi']));

        self::assertSame(['theme' => 'ansi'], LayeredSettings::projectLayer($this->root, true), 'a trusted project gets its theme and not this');
    }

    public function testThePromptNamesTheAdditionalDirectories(): void
    {
        $block = (new EnvironmentBlock($this->root, 'm'))->withFileToolConfinement(
            EnvironmentBlock::CONFINEMENT_BASH_FREE,
            FileToolConfinement::extraPlaces(ExtraRoots::new($this->root, ['/tmp/rp*'])),
        );

        self::assertStringContainsString('they also reach /tmp/rp*;', $block->render());
        self::assertSame('', FileToolConfinement::extraPlaces(null));
    }

    // --- a preset's jailAllow without a worktree ---------------------------

    /** @param list<array{path: string, mode: string}> $jailAllow */
    private function granted(string $class, array $jailAllow, array $arguments): ToolResult
    {
        $engine = EngineBackend::new(new EchoProvider(), 'echo')->withRoot($this->root)
            ->withTools([new $class(root: $this->root)])
            ->withJailAllow($jailAllow);

        return $engine->tools()[0]->execute(['id' => 'a'] + $arguments);
    }

    /**
     * @param class-string<Tool&AcceptsExtraRoots> $class
     * @param \Closure(string, string): array<string, mixed> $arguments
     */
    #[DataProvider('fileTools')]
    public function testJailAllowReachesOutsideTheRootWithItsMode(string $class, \Closure $arguments): void
    {
        $call = $arguments($this->extra, 'plan.md');
        $writes = in_array($class, [Write::class, Edit::class, NotebookEdit::class, ApplyPatch::class], true);

        // The wildcard sits inside a directory name, the spelling a run
        // directory such as /tmp/rp-<id> needs.
        $readOnly = $this->granted($class, [['path' => $this->base . '/rp-*/**', 'mode' => 'r']], $call);
        self::assertSame($writes, $readOnly->isError(), $readOnly->content());

        $writable = $this->granted($class, [['path' => $this->base . '/rp-*/**', 'mode' => 'rw']], $call);
        self::assertFalse($writable->isError(), $writable->content());

        $neighbor = $this->granted($class, [['path' => $this->base . '/rp-*/**', 'mode' => 'rw']], $arguments($this->outside, 'secret.md'));
        self::assertTrue($neighbor->isError(), $neighbor->content());
    }

    public function testANarrowPatternDoesNotOpenItsWholeDirectory(): void
    {
        file_put_contents($this->extra . '/key.pem', 'the key');
        $grant = [['path' => $this->extra . '/*.md', 'mode' => 'r']];
        $jail = new AgentPathJail($this->root, (new PathJailConfig())->withAllowGlobs($grant));

        foreach (['a run with a worktree' => new Read(worktreeJail: $jail), 'a run without' => (new Read(root: $this->root))->withJailGrants($jail->config(), $this->root)] as $which => $read) {
            self::assertFalse($read->execute(['id' => 'a', 'file_path' => $this->extra . '/plan.md'])->isError(), $which);
            self::assertTrue($read->execute(['id' => 'b', 'file_path' => $this->extra . '/key.pem'])->isError(), $which);
        }
        foreach ([new Ls(worktreeJail: $jail), new Grep(worktreeJail: $jail), new Glob(worktreeJail: $jail)] as $walker) {
            $result = $walker->execute(['id' => 'c', 'path' => $this->extra, 'pattern' => '*']);
            self::assertTrue($result->isError(), $walker->name() . ' would show every file, not only the granted ones');
        }
    }

    public function testAReadOnlyGrantIsNotEditableFromAWorktree(): void
    {
        $jail = new AgentPathJail($this->root, (new PathJailConfig())->withAllowGlobs([['path' => $this->extra . '/**', 'mode' => 'r']]));

        $edit = (new Edit(worktreeJail: $jail))->execute(['id' => 'a', 'file_path' => $this->extra . '/plan.md', 'old_string' => 'the', 'new_string' => 'our']);

        self::assertTrue($edit->isError());
        self::assertSame("the plan\n", file_get_contents($this->extra . '/plan.md'));
    }

    public function testADelegatedRunDoesNotInheritItsParentsGrant(): void
    {
        $parent = EngineBackend::new(new EchoProvider(), 'echo')->withRoot($this->root)
            ->withTools([new Read(root: $this->root, extraRoots: ExtraRoots::new($this->root, [$this->outside]))])
            ->withJailAllow([['path' => $this->extra . '/**', 'mode' => 'r']]);
        $child = $parent->withJailAllow([])->tools()[0];

        self::assertTrue($child->execute(['id' => 'a', 'file_path' => $this->extra . '/plan.md'])->isError());
        self::assertFalse($child->execute(['id' => 'b', 'file_path' => $this->outside . '/secret.md'])->isError(), 'the user setting stays');
    }

    public function testOnlyAUserPresetOrATrustedProjectHasItsJailAllowHonored(): void
    {
        // Trust is read once per config file, so the trusting user is another home.
        foreach (['home' => 'mine', 'home2' => 'mine', 'root' => 'theirs'] as $tier => $name) {
            mkdir($this->base . "/$tier/.candy-code/agents", 0700, true);
            file_put_contents(
                $this->base . "/$tier/.candy-code/agents/$name.md",
                "---\nname: $name\ndescription: d\njailAllow:\n  - path: {$this->extra}/**\n    mode: r\n---\nbody\n",
            );
        }
        $honored = function (): array {
            $agents = [];
            foreach (Bootstrap::agentRoster($this->root, 'echo', 'm') as $agent) {
                $agents[$agent->name] = $agent->openJailAllow($this->root) !== [];
            }

            return ['mine' => $agents['mine'], 'theirs' => $agents['theirs']];
        };

        self::assertSame(['mine' => true, 'theirs' => false], $honored());

        $this->useHomeSandbox($this->base . '/home2');
        Bootstrap::writeUserConfig([LayeredSettings::PROJECT_SETTINGS_TRUST_KEY => [$this->root]]);
        self::assertSame(['mine' => true, 'theirs' => true], $honored());
    }

    public function testAnUntrustedGrantIsReportedAndDoesNotSurviveAStoredAgent(): void
    {
        $preset = new AgentPreset('a', 'd', jailAllow: [['path' => $this->extra . '/**', 'mode' => 'r']]);
        $agent = Agent::fromPreset($preset, 'echo', 'm');

        self::assertSame([], $agent->openJailAllow($this->root));
        self::assertStringContainsString('jailAllow: ' . $this->extra . '/** ignored', (string) $agent->jailAllowNote($this->root));

        $trusted = $agent->withJailAllowTrusted(true);
        self::assertSame($preset->jailAllow, $trusted->openJailAllow($this->root));
        self::assertNull($trusted->jailAllowNote($this->root));
        self::assertSame([], Agent::fromArray($trusted->toArray())->openJailAllow($this->root));
    }

    public function testAPatternStaysInsideTheProjectOnlyWithEveryLinkFollowed(): void
    {
        mkdir($this->root . '/reviews');
        HostFs::symlinkOrSkip($this->outside, $this->root . '/linked');
        symlink($this->base . '/nowhere', $this->root . '/dangling');
        $stays = fn (string $pattern): bool => PathJailConfig::staysInside($pattern, $this->root);

        foreach (['reviews/**', './reviews/*.md', $this->root . '/not/yet/**', '**', $this->root . '/reviews/a.md'] as $inside) {
            self::assertTrue($stays($inside), $inside);
        }
        foreach (['linked/**', 'linked/deeper/**', 'dangling/**', '../outside/**', 'reviews/../../outside/**', '~/x/**', '/**', $this->root . '-other/**', $this->root . '*/x', $this->base . '/*/secret.md'] as $outside) {
            self::assertFalse($stays($outside), $outside);
        }
        self::assertFalse(PathJailConfig::staysInside('**', ''), 'no project, nothing inside it');
    }
}
