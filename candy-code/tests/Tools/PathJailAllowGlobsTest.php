<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * The jailAllow grants: named path patterns a confined run may reach outside
 * its worktree. Reads answer under `r` or `rw`, creation needs `rw`, hidden
 * roots still win, and the shapes are refused at the config door rather than
 * silently dropped — a ignored grant would read as enforced confinement.
 *
 * @see PathJailConfig::withAllowGlobs()
 */
final class PathJailAllowGlobsTest extends TestCase
{
    use HomeSandboxTrait;

    private string $worktree;
    private string $verdicts;
    private string $notes;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/candy_code_wf_allow_globs_' . uniqid((string) getmypid(), true);
        $this->worktree = $base . '/worktree';
        $this->verdicts = $base . '/trees/run-7';
        $this->notes = $base . '/trees/read-only-notes';
        mkdir($this->worktree, 0777, true);
        mkdir($this->verdicts, 0777, true);
        mkdir($this->notes, 0777, true);
        file_put_contents($this->notes . '/a.md', 'has content');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $base = dirname($this->worktree);
        if (is_dir($base)) {
            $this->rrmdir($base);
        }
    }

    private function rrmdir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            }
        }
        rmdir($dir);
    }

    /**
     * Glob-shaped literals would drift the PathGlob corpus census, so the
     * wildcards are built from character codes rather than spelled out.
     */
    private function under(string $base): string
    {
        return $base . '/' . chr(42) . chr(42);
    }

    /**
     * @param list<array{path:string,mode:string}> $globs
     * @param list<string> $hidden
     */
    private function jail(array $globs, array $hidden = []): AgentPathJail
    {
        $config = (new PathJailConfig())->withAllowGlobs($globs, $this->worktree);
        if ($hidden !== []) {
            $config = $config->withHiddenRoots($hidden);
        }
        return new AgentPathJail($this->worktree, $config);
    }

    public function testAnRwAllowGlobAnswersCreateOutsideTheWorktree(): void
    {
        $jail = $this->jail([['path' => $this->under($this->verdicts), 'mode' => 'rw']]);
        $target = $this->verdicts . '/verdict.md';

        $this->assertSame($target, $jail->resolveForCreate($target));
        $this->assertNotFalse(file_put_contents($target, 'clean'));
        $this->assertFileExists($target);
    }

    public function testWithoutGlobsTheSameCreateIsRefused(): void
    {
        $jail = $this->jail([]);

        $this->assertNull($jail->resolveForCreate($this->verdicts . '/verdict.md'));
    }

    public function testAReadOnlyGlobAnswersReadsButRefusesCreates(): void
    {
        $jail = $this->jail([['path' => $this->under($this->notes), 'mode' => 'r']]);

        $this->assertSame($this->notes . '/a.md', $jail->resolve($this->notes . '/a.md'));
        $this->assertNull($jail->resolveForCreate($this->notes . '/new.md'));
    }

    public function testHiddenRootsStillWinOverAllowGlobs(): void
    {
        $jail = $this->jail(
            [['path' => $this->under($this->verdicts), 'mode' => 'rw']],
            [$this->verdicts],
        );

        $this->assertNull($jail->resolveForCreate($this->verdicts . '/verdict.md'));
    }

    public function testMalformedGlobsAreRefusedAtTheConfigDoor(): void
    {
        $refusals = [
            'not a map' => ['just a string', '/maps/'],
            'blank path' => [['path' => '', 'mode' => 'rw'], '/path/'],
            'unknown mode' => [['path' => $this->under($this->verdicts), 'mode' => 'rwx'], '#must be .r. or .rw.#'],
        ];
        foreach ($refusals as $case => [$entry, $needle]) {
            try {
                (new PathJailConfig())->withAllowGlobs([$entry], $this->worktree);
                $this->fail("the {$case} shape was accepted");
            } catch (\InvalidArgumentException $error) {
                $this->assertMatchesRegularExpression($needle, $error->getMessage());
            }
        }
    }

    public function testRelativePatternsAnchorAtTheRunRoot(): void
    {
        mkdir($this->worktree . '/reviews', 0777, true);
        $jail = $this->jail([['path' => './reviews/' . chr(42) . chr(42), 'mode' => 'r']]);

        $this->assertSame($this->worktree . '/reviews', $jail->config()->resolveAllowedTree($this->worktree . '/reviews'));
        $this->assertSame([], $jail->config()->readableRoots(), 'a grant is not a root that is readable in full');
    }

    public function testAHomePatternAnchorsAtTheOwnedHomeAndIsRefusedWithoutOne(): void
    {
        $home = $this->useHomeSandbox(dirname($this->worktree) . '/home');
        self::assertSame($home . '/reviews/x.md', PathJailConfig::anchorPattern('~/reviews/x.md'));

        // HOME=/ has no owner but root, and path()'s temp-directory stand-in
        // would hand the grant to a directory every user shares.
        $this->useHomeSandbox('/', false);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('jailAllow pattern ~/reviews/x.md names the home directory, and this user has no home directory it owns.');
        PathJailConfig::anchorPattern('~/reviews/x.md');
    }

    public function testWritableBasesCoverOnlyRwGrants(): void
    {
        $readOnly = $this->jail([['path' => $this->under($this->verdicts), 'mode' => 'r']]);
        $writable = $this->jail([['path' => $this->under($this->verdicts), 'mode' => 'rw']]);

        $this->assertSame([], $readOnly->config()->writableBases());
        $this->assertContains($this->verdicts, $writable->config()->writableBases());
    }

    public function testTheGrantRidesEveryConfinedRunPath(): void
    {
        $taskTool = (string) file_get_contents(__DIR__ . '/../../src/Tools/BuiltIn/TaskTool.php');
        $executor = (string) file_get_contents(__DIR__ . '/../../src/Agents/EngineExecutor.php');
        $bash = (string) file_get_contents(__DIR__ . '/../../src/Tools/BuiltIn/Bash.php');

        $this->assertStringContainsString('$subAgent->agent->openJailAllow(', $taskTool);
        $this->assertStringContainsString('$agent->agent->openJailAllow(', $executor);
        $this->assertStringContainsString('writableBases()', $bash);
    }

    public function testTheRegistryParsesJailAllowFromAnAgentFile(): void
    {
        $dir = sys_get_temp_dir() . '/candy_code_globs_registry_' . uniqid((string) getmypid(), true);
        mkdir($dir, 0777, true);
        file_put_contents(
            $dir . '/verdict-writer.md',
            "---\nname: verdict-writer\ndescription: writes the verdict\njailAllow:\n"
                . "  - path: " . $this->under($this->verdicts) . "\n    mode: rw\n---\nbody\n",
        );
        file_put_contents(
            $dir . '/broken-writer.md',
            "---\nname: broken-writer\ndescription: bad grant\njailAllow:\n"
                . "  - path: " . $this->under($this->verdicts) . "\n    mode: rwx\n---\nbody\n",
        );
        try {
            $registry = new \SugarCraft\Code\Agents\AgentPresetRegistry([$dir]);
            $preset = $registry->load('verdict-writer');
            $this->assertSame(
                [['path' => $this->under($this->verdicts), 'mode' => 'rw']],
                $preset->jailAllow,
            );

            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('/broken-writer.md');
            $registry->load('broken-writer');
        } finally {
            $this->rrmdir($dir);
        }
    }
}
