<?php
declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Permissions\PolicyAskScope;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * What a protect-files question IS ABOUT, expressed as canonical paths.
 *
 * The whole remember-answer machinery stands or falls on this mapping: an
 * answer may cover only the exact file or protected directory the human saw,
 * judged on the CANONICAL spelling, and anything the command line cannot be
 * reduced to closes the list over stays uncoverable — the question then asks
 * every time and offers no remember. The scratch root below uses REAL
 * directories so the resolution runs through the same ancestor algorithm the
 * Write tool jails with (including symlinks, which is the point).
 */
final class PolicyAskScopeTest extends TestCase
{
    use HomeSandboxTrait;

    private string $root;

    /** @var list<string> */
    private array $patterns;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/pask-' . \getmypid() . '-root';
        $workflows = $this->root . '/.candy-code/workflows';
        $agents = $this->root . '/.candy-code/agents';
        @\mkdir($workflows, 0777, true);
        @\mkdir($agents, 0777, true);
        @\file_put_contents($this->root . '/.mcp.json', '{}');

        $this->patterns = ProtectFilesHook::POLICY_ASK_PATTERNS;
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        \array_map('unlink', \glob($this->root . '/.candy-code/workflows/' . \chr(42)) ?: []);
        \array_map('unlink', \glob($this->root . '/.candy-code/agents/' . \chr(42)) ?: []);
        @\unlink($this->root . '/.mcp.json');
        @\rmdir($this->root . '/.candy-code/workflows');
        @\rmdir($this->root . '/.candy-code/agents');
        @\rmdir($this->root . '/.candy-code');
        @\rmdir($this->root);
    }

    public function testRelativeAbsoluteAndHomeSpellingsCollapseToOneSubject(): void
    {
        $expected = [
            [
                'path' => $this->root . '/.candy-code/workflows/deploy.php',
                'root' => $this->root . '/.candy-code/workflows',
                'glob' => false,
            ],
        ];

        $relative = PolicyAskScope::of('Write', ['file_path' => '.candy-code/workflows/deploy.php'], $this->patterns, $this->root);
        $absolute = PolicyAskScope::of('Write', ['file_path' => $this->root . '/.candy-code/workflows/deploy.php'], $this->patterns, $this->root);

        self::assertNotNull($relative);
        self::assertNotNull($absolute);
        self::assertSame($expected, $relative->subjects());
        self::assertSame($absolute->subjects(), $relative->subjects());

        // '~' is expanded against HOME, not the project root.
        $this->useHomeSandbox($this->root, false);
        $home = PolicyAskScope::of('Write', ['file_path' => '~/.candy-code/workflows/deploy.php'], $this->patterns, '/somewhere/else');
        self::assertNotNull($home);
        self::assertSame($expected, $home->subjects());
    }

    public function testEscapeThroughParentDirectoriesIsUncoverable(): void
    {
        // The raw spelling matches; the canonical one lands outside the ask
        // class. Failing closed here is what stops a dir grant leaking.
        $scope = PolicyAskScope::of(
            'Write',
            ['file_path' => '.candy-code/workflows/../../outside/x.php'],
            $this->patterns,
            $this->root,
        );

        self::assertNull($scope);
    }

    public function testASymlinkOntoAnotherPolicyDirectoryIsJudgedByItsTarget(): void
    {
        $link = $this->root . '/.candy-code/workflows/linkdir';
        @\symlink($this->root . '/.candy-code/agents', $link);

        try {
            $scope = PolicyAskScope::of(
                'Write',
                ['file_path' => '.candy-code/workflows/linkdir/x.md'],
                $this->patterns,
                $this->root,
            );

            self::assertNotNull($scope);
            $subjects = $scope->subjects();
            self::assertSame(
                $this->root . '/.candy-code/agents/x.md',
                $subjects[0]['path'],
                'the subject is the file the write really touches',
            );
            self::assertSame($this->root . '/.candy-code/agents', $subjects[0]['root']);

            $workflowsGrant = PolicyPathGrants::new()->withDir($this->root . '/.candy-code/workflows');
            self::assertFalse(
                $scope->coveredBy($workflowsGrant),
                'a workflows dir grant must NOT cover a write that lands in agents/',
            );

            $agentsGrant = PolicyPathGrants::new()->withDir($this->root . '/.candy-code/agents');
            self::assertTrue($scope->coveredBy($agentsGrant));
        } finally {
            @\unlink($link);
        }
    }

    public function testMissingParentDirectoriesStillResolveToTheProtectedRoot(): void
    {
        $scope = PolicyAskScope::of(
            'Write',
            ['file_path' => '.candy-code/workflows/no/such/dir/new.php'],
            $this->patterns,
            $this->root,
        );

        self::assertNotNull($scope);
        self::assertSame($this->root . '/.candy-code/workflows', $scope->subjects()[0]['root']);
    }

    public function testApplyPatchWithTwoRootsAsksAboutBoth(): void
    {
        $patch = "*** Begin Patch\n*** Update File: .candy-code/workflows/a.php\n@@\n-a\n+a\n*** Update File: .candy-code/agents/b.md\n@@\n-b\n+b\n*** End Patch";
        $scope = PolicyAskScope::of('ApplyPatch', ['patch' => $patch], $this->patterns, $this->root);

        self::assertNotNull($scope, 'two policy files in one patch are two subjects');

        self::assertSame(
            [
                $this->root . '/.candy-code/workflows/a.php',
                $this->root . '/.candy-code/agents/b.md',
            ],
            $scope->files(),
        );
        self::assertSame(
            [$this->root . '/.candy-code/workflows', $this->root . '/.candy-code/agents'],
            $scope->roots(),
        );

        $oneGrant = PolicyPathGrants::new()->withDir($this->root . '/.candy-code/workflows');
        self::assertFalse($scope->coveredBy($oneGrant), 'both subjects must be covered');
    }

    public function testUnparseablePatchIsUncoverable(): void
    {
        self::assertNull(PolicyAskScope::of('ApplyPatch', ['patch' => 'not a patch at all'], $this->patterns, $this->root));
    }

    /**
     * @return array<array{0: string, 1: string}>
     */
    public static function bashProvider(): array
    {
        $w = '.candy-code/workflows/deploy.php';

        return [
            'a plain word' => ['cat ' . $w, $w],
            'a redirection target' => ['echo x >> ' . $w, $w],
            'an option value' => ['touch --target=' . $w, $w],
            'a quoted word' => ['cat "' . $w . '"', $w],
        ];
    }

    /**
     * @param array{0: string, 1: string} $_ unused tail
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('bashProvider')]
    public function testBashWordsMapToTheirCanonicalPaths(string $command, string $word): void
    {
        $scope = PolicyAskScope::of('Bash', ['command' => $command], $this->patterns, $this->root);

        self::assertNotNull($scope, $command);
        $paths = \array_column($scope->subjects(), 'path');
        self::assertContains($this->root . '/' . $word, $paths);
    }

    public function testAGlobUnderADirectoryNeedsTheDirectoryAnswer(): void
    {
        $glob = '.candy-code/agents/' . \chr(42) . '.md';
        $scope = PolicyAskScope::of('Bash', ['command' => 'ls ' . $glob], $this->patterns, $this->root);

        // The glob segment carries the wildcard; the subject is the agents
        // directory and ONLY a dir grant may answer it.
        self::assertNotNull($scope);
        $subject = $scope->subjects()[0];
        self::assertTrue($subject['glob'] || $subject['path'] === $this->root . '/.candy-code/agents');

        $fileGrant = PolicyPathGrants::new()->withFile($this->root . '/.candy-code/agents');
        self::assertFalse(
            $scope->coveredBy($fileGrant),
            'a file answer names no file for a glob — it must not cover',
        );

        $dirGrant = PolicyPathGrants::new()->withDir($this->root . '/.candy-code/agents');
        self::assertTrue($scope->coveredBy($dirGrant));
    }

    public function testAGlobTheShellCouldExpandOntoTheSurfaceMakesTheQuestionUncoverable(): void
    {
        $star = \chr(42);
        @\mkdir($this->root . '/src');
        try {
            foreach ([
                'rm -rf .candy-code/agents/a.md .candy-code/' . $star,
                'rm -rf .candy-code/agents/a.md .candy-code/age' . $star,
                'rm -rf .candy-code/agents/a.md .c' . $star . '/agents',
                'rm .candy-code/agents/a.md .' . $star,
                'rm .candy-code/agents/a.md src/.' . $star,
                'shopt -s dotglob; rm .candy-code/agents/a.md src/' . $star,
                // Bash removes the quotes before shopt reads the option, so
                // these spellings turn dotglob on as surely as the bare one.
                "shopt -s dot''glob; rm .candy-code/agents/a.md src/" . $star,
                'shopt -s dot\\glob; rm .candy-code/agents/a.md src/' . $star,
                'shopt -s "dotglob"; rm .candy-code/agents/a.md src/' . $star,
                'rm .candy-code/agents/a.md nowhere/' . $star,
            ] as $command) {
                $scope = PolicyAskScope::of('Bash', ['command' => $command], $this->patterns, $this->root);
                self::assertNull($scope, $command . ' must not drop the wildcard and answer for the file alone');
            }
        } finally {
            @\rmdir($this->root . '/src');
        }
    }

    public function testADirectoryWordIsJudgedLikeAWildcardNeverAsAFile(): void
    {
        // Each of these writes whatever lands INSIDE agents/: a file answer
        // naming the directory's path would answer for every one of them.
        $agents = $this->root . '/.candy-code/agents';
        foreach ([
            'cp evil.md .candy-code/agents/',
            'cp evil.md .candy-code/agents',
            'mv evil.md .candy-code/agents',
            'tar -xf evil.tar -C .candy-code/agents',
            'unzip -o evil.zip -d .candy-code/agents',
            'mkdir -p .candy-code/agents',
        ] as $command) {
            $scope = PolicyAskScope::of('Bash', ['command' => $command], $this->patterns, $this->root);
            self::assertNotNull($scope, $command);
            self::assertSame([], $scope->files(), $command . ': no file answer is offered for a directory');
            self::assertSame([$agents], $scope->globs(), $command . ': only a directory grant answers it');
            self::assertSame([$agents], $scope->roots(), $command . ': the directory answer is on offer');
        }

        // A directory `mkdir` is about to create is judged the same before
        // it exists.
        $created = PolicyAskScope::of('Bash', ['command' => 'mkdir -p .candy-code/agents/fresh'], $this->patterns, $this->root);
        self::assertNotNull($created);
        self::assertSame([], $created->files());
        self::assertSame([$agents . '/fresh'], $created->globs());

        // A file in it stays a file.
        $file = PolicyAskScope::of('Bash', ['command' => 'cp evil.md .candy-code/agents/evil.md'], $this->patterns, $this->root);
        self::assertSame([$agents . '/evil.md'], $file?->files());
    }

    public function testAGlobThatCannotReachTheSurfaceStaysOutOfTheScope(): void
    {
        @\mkdir($this->root . '/src');
        try {
            $scope = PolicyAskScope::of('Bash', ['command' => 'cp src/' . \chr(42) . '.md .candy-code/agents/x.md'], $this->patterns, $this->root);
            self::assertNotNull($scope, 'an ordinary source wildcard keeps the question answerable');
            self::assertSame([$this->root . '/.candy-code/agents/x.md'], $scope->files());
            self::assertSame([], $scope->globs());
        } finally {
            @\rmdir($this->root . '/src');
        }
    }

    public function testADotDotAfterASymlinkLeavesTheQuestionUncoverable(): void
    {
        $outside = $this->root . '/outside';
        @\mkdir($outside . '/sub', 0777, true);
        @\mkdir($this->root . '/.candy-code/agents/real');
        \symlink($outside . '/sub', $this->root . '/.candy-code/agents/link');
        try {
            // The kernel resolves `link/..` from the link's target, so the
            // write lands on outside/x.md, not agents/x.md. The question
            // still asks, but it carries no scope: nothing can be granted
            // for it, and no grant over agents/x.md is minted from it.
            $escaped = PolicyAskScope::of('Bash', ['command' => 'echo hi > .candy-code/agents/link/../x.md'], $this->patterns, $this->root);
            self::assertNull($escaped, 'a `..` after a symlink leaves the question with no scope, so no answer can be remembered');

            // A real directory's `..` stays where it is spelled.
            $plain = PolicyAskScope::of('Bash', ['command' => 'echo hi > .candy-code/agents/real/../y.md'], $this->patterns, $this->root);
            self::assertNotNull($plain);
            self::assertSame([$this->root . '/.candy-code/agents/y.md'], $plain->files());

            // A `..` after a directory that does not exist cannot be resolved.
            self::assertNull(PolicyAskScope::of('Write', ['file_path' => '.candy-code/agents/missing/../z.md'], $this->patterns, $this->root));
        } finally {
            @\unlink($this->root . '/.candy-code/agents/link');
            @\rmdir($this->root . '/.candy-code/agents/real');
            @\rmdir($outside . '/sub');
            @\rmdir($outside);
        }
    }

    public function testSubstitutionsAndHomeVariablesDiscardTheScope(): void
    {
        $w = $this->root . '/.candy-code/workflows/deploy.php';

        self::assertNull(PolicyAskScope::of('Bash', ['command' => 'cat $(echo ' . $w . ')'], $this->patterns, $this->root));
        self::assertNull(PolicyAskScope::of('Bash', ['command' => 'cat $HOME/.candy-code/workflows/x.php'], $this->patterns, $this->root));
        self::assertNull(PolicyAskScope::of('Bash', ['command' => 'cat `echo x` .candy-code/workflows/y.php'], $this->patterns, $this->root));
    }

    public function testOneLeadingInProjectCdIsHonouredAndAnyOtherIsNot(): void
    {
        $honoured = PolicyAskScope::of(
            'Bash',
            ['command' => 'cd .candy-code/workflows && cat deploy.php'],
            $this->patterns,
            $this->root,
        );
        self::assertNotNull($honoured);
        self::assertSame(
            $this->root . '/.candy-code/workflows/deploy.php',
            $honoured->subjects()[0]['path'],
            'the relative word means what it says under the cd target',
        );

        self::assertNull(
            PolicyAskScope::of(
                'Bash',
                ['command' => 'echo now && cd /etc && cat deploy.php'],
                $this->patterns,
                $this->root,
            ),
            'a cd that is not the single leading one makes relatives unknowable',
        );
    }

    public function testASingleFileTargetOffersNoDirectoryAnswer(): void
    {
        $scope = PolicyAskScope::of('Write', ['file_path' => $this->root . '/.mcp.json'], $this->patterns, $this->root);

        self::assertNotNull($scope);
        self::assertSame($this->root . '/.mcp.json', $scope->subjects()[0]['path']);
        self::assertNull($scope->subjects()[0]['root']);
        self::assertSame([], $scope->roots(), 'the modal must not offer d here');

        $grant = PolicyPathGrants::new()->withFile($this->root . '/.mcp.json');
        self::assertTrue($scope->coveredBy($grant));
    }

    public function testOpaqueToolsAreUncoverable(): void
    {
        self::assertNull(PolicyAskScope::of('mcp__fs__write_file', ['path' => '.candy-code/workflows/x.php'], $this->patterns, $this->root));
        self::assertNull(PolicyAskScope::of('Bash', ['command' => ''], $this->patterns, $this->root));
        self::assertNull(PolicyAskScope::of('Write', [], $this->patterns, $this->root));
        self::assertNull(PolicyAskScope::of('Read', ['file_path' => '.candy-code/workflows/x.php'], $this->patterns, $this->root));
    }

    public function testACommandThatNamesThePathOnlyInProseIsUncoverable(): void
    {
        // The path hides inside a quoted prose word. As written the word
        // carries a policy spelling; as a PATH it resolves to a filename
        // with spaces that is no policy file at all — fail closed.
        $command = "echo 'the file .candy-code/workflows/deploy.php is policy'";
        $scope = PolicyAskScope::of('Bash', ['command' => $command], $this->patterns, $this->root);

        self::assertNull(
            $scope,
            'quoted prose is not a writable word — no remembered answer may follow it',
        );
    }
}
