<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Context\EnvironmentBlock;
use SugarCraft\Code\Context\OwnChangesScope;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Tools\BuiltIn\ApplyPatch;
use SugarCraft\Code\Tools\BuiltIn\Edit;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\TaskTool;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\ReadLedger;

/**
 * The turn-context git section's own-changes mode: while background agents
 * share the working tree it lists only the files this session's write tools
 * changed, plus a count of the rest; with none running it shows the whole tree.
 */
final class OwnChangesContextTest extends TestCase
{
    /** The own-changes caption line, written out rather than read from the constant. */
    private const OWN_NOTE = 'Background agents share this working tree, so the status and diffs below list only the files this session changed with its Edit, Write, NotebookEdit and ApplyPatch tools; files changed through Bash are counted with the others.';

    private const SHARED_NOTE = 'The working tree may be shared: uncommitted changes below can be other people\'s or other agents\' work in progress, not yours.';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/own_changes_test_' . uniqid((string) getmypid(), true);
        mkdir($this->dir, 0777, true);
        $this->dir = (string) realpath($this->dir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    // ─── the ledger's written set ──────────────────────────────────

    public function testWriteAndEditAreRecordedAsWrittenAndReadIsNot(): void
    {
        file_put_contents($this->dir . '/read.txt', "r\n");
        file_put_contents($this->dir . '/edit.txt', "alpha\n");
        $ledger = ReadLedger::new();

        self::assertFalse((new Read($this->dir, readLedger: $ledger))->execute(['file_path' => 'read.txt'])->isError());
        self::assertFalse((new Read($this->dir, readLedger: $ledger))->execute(['file_path' => 'edit.txt'])->isError());
        self::assertSame([], $ledger->writtenPaths(), 'a Read is not a write');

        self::assertFalse((new Edit($this->dir, readLedger: $ledger))->execute(['file_path' => 'edit.txt', 'old_string' => 'alpha', 'new_string' => 'beta'])->isError());
        self::assertFalse((new Write($this->dir, readLedger: $ledger))->execute(['file_path' => 'new.txt', 'content' => "n\n"])->isError());

        self::assertSame([$this->dir . '/new.txt', $this->dir . '/edit.txt'], $ledger->writtenPaths(), 'most recently written first');
    }

    public function testAPatchDeleteCountsAsWritten(): void
    {
        file_put_contents($this->dir . '/gone.txt', "bye\n");
        $ledger = ReadLedger::new();
        $patch = "*** Begin Patch\n*** Delete File: gone.txt\n*** End Patch";

        $result = (new ApplyPatch($this->dir, readLedger: $ledger))->execute(['patch' => $patch]);

        self::assertFalse($result->isError(), $result->content());
        self::assertFileDoesNotExist($this->dir . '/gone.txt');
        self::assertSame([$this->dir . '/gone.txt'], $ledger->writtenPaths());
    }

    public function testTheWrittenSetCrossesAPayloadAndALedgerWithoutWritesExportsOnlyBaselines(): void
    {
        file_put_contents($this->dir . '/a.txt', "a\n");
        $quiet = ReadLedger::new();
        $quiet->observe($this->dir . '/a.txt', 1, 2, 3, null);
        self::assertArrayNotHasKey(ReadLedger::WRITTEN_KEY, $quiet->toArray());

        $child = ReadLedger::new();
        $before = $child->toArray();
        $child->record($this->dir . '/a.txt', "a\n");
        $since = $child->recordedSince($before);
        self::assertArrayHasKey(ReadLedger::WRITTEN_KEY, $since);

        $parent = ReadLedger::new();
        $parent->merge($since);
        self::assertSame([$this->dir . '/a.txt'], $parent->writtenPaths());
        self::assertTrue($parent->has($this->dir . '/a.txt'), 'the baseline still merges beside the set');

        // Nothing new since the export: nothing written to carry.
        self::assertArrayNotHasKey(ReadLedger::WRITTEN_KEY, $child->recordedSince($child->toArray()));
    }

    public function testAMalformedWrittenSetIsSkippedNotFatal(): void
    {
        $ledger = ReadLedger::new();
        $ledger->merge([ReadLedger::WRITTEN_KEY => 'nope']);
        $ledger->merge([ReadLedger::WRITTEN_KEY => ['/x' => 'later', 7 => 1.0, '' => 1.0, '/ok' => 2]]);

        self::assertSame(['/ok'], $ledger->writtenPaths());
    }

    // ─── the git section in own-changes mode ───────────────────────

    public function testOnlyThisSessionsFilesAreListedAndTheRestAreCounted(): void
    {
        $this->seedRepo();
        file_put_contents($this->dir . '/mine.txt', "mine changed\n");
        file_put_contents($this->dir . '/theirs.txt', "theirs changed\n");
        file_put_contents($this->dir . '/their-new.txt', "x\n");
        mkdir($this->dir . '/fresh');
        file_put_contents($this->dir . '/fresh/mine-new.txt', "y\n");

        $section = $this->block()
            ->withOwnChanges([$this->dir . '/mine.txt', $this->dir . '/fresh/mine-new.txt'])
            ->renderVolatile();

        self::assertStringContainsString(self::OWN_NOTE, $section);
        self::assertStringNotContainsString(self::SHARED_NOTE, $section);
        self::assertStringContainsString(
            "Status:\n M mine.txt\n?? fresh/mine-new.txt\n2 other changed files not from this session — `git status` to see them.\n",
            $section,
        );
        self::assertStringNotContainsString('theirs.txt', $section);
        self::assertStringNotContainsString('their-new.txt', $section);
        self::assertStringContainsString('+mine changed', $section, 'the diff is read for this session\'s file');
        self::assertStringNotContainsString('theirs changed', $section, 'and not for anyone else\'s');
    }

    public function testWithNoOwnChangesTheSectionSaysSoAndCountsOne(): void
    {
        $this->seedRepo();
        file_put_contents($this->dir . '/theirs.txt', "theirs changed\n");

        $section = $this->block()->withOwnChanges([])->renderVolatile();

        self::assertStringContainsString(
            "Status:\n(none from this session)\n1 other changed file not from this session — `git status` to see it.\n",
            $section,
        );
        self::assertStringContainsString("Unstaged changes (git diff, working tree vs index): (none)", $section);
        self::assertStringNotContainsString('theirs changed', $section);
    }

    public function testAWrittenFileThatIsNoLongerDirtyDropsOut(): void
    {
        $this->seedRepo();
        file_put_contents($this->dir . '/mine.txt', "mine changed\n");
        $this->git('commit -qam mine');

        $section = $this->block()->withOwnChanges([$this->dir . '/mine.txt'])->renderVolatile();

        self::assertStringContainsString("Status:\n(none from this session)\n\n", $section);
    }

    public function testARenameIsShownWithBothPathsAndTheDiffSeesTheRename(): void
    {
        $this->seedRepo();
        $this->git('mv mine.txt moved.txt');

        $section = $this->block()->withOwnChanges([$this->dir . '/moved.txt'])->renderVolatile();

        self::assertStringContainsString("Status:\nR  mine.txt -> moved.txt\n", $section);
        self::assertStringContainsString('rename from mine.txt', $section);
    }

    public function testTheWholeTreeModeIsUnchanged(): void
    {
        $this->seedRepo();
        file_put_contents($this->dir . '/theirs.txt', "theirs changed\n");

        $block = $this->block();
        self::assertSame($block, $block->withOwnChanges(null), 'no change keeps the instance');
        $section = $block->renderVolatile();

        self::assertStringContainsString(self::SHARED_NOTE, $section);
        self::assertStringContainsString("Status:\n M theirs.txt\n", $section);
        self::assertStringContainsString('theirs changed', $section);
        self::assertNull($block->ownChanges());
        self::assertSame(['/a'], $block->withOwnChanges(['/a', '/a', ''])->ownChanges());
    }

    // ─── when the mode applies ─────────────────────────────────────

    public function testTheScopeIsTheWholeTreeUnlessABackgroundSessionIsActive(): void
    {
        $ledger = ReadLedger::new();
        $ledger->record($this->dir . '/x.txt', '');
        $write = new Write($this->dir, readLedger: $ledger);
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $task = new TaskTool(backgroundSupervisor: $supervisor);

        self::assertNull(OwnChangesScope::of([$write]), 'no Task tool: nothing to share the tree with');
        self::assertNull(OwnChangesScope::of([$write, $task]), 'no background session');

        $supervisor->addSession($this->session('bg_done', BackgroundSessionStatus::Completed));
        self::assertNull(OwnChangesScope::of([$write, $task]), 'a finished session no longer shares the tree');
        $supervisor->addSession($this->session('bg_late', BackgroundSessionStatus::TimedOut));
        self::assertNull(OwnChangesScope::of([$write, $task]), 'a timed-out session has ended too, so it shares nothing');

        $supervisor->addSession($this->session('bg_live', BackgroundSessionStatus::Running));
        self::assertSame([$this->dir . '/x.txt'], OwnChangesScope::of([$write, $task]));
        self::assertNull(OwnChangesScope::of([$task]), 'no ledger: nothing says what this session wrote');
    }

    public function testTheRuntimeTurnContextIsLimitedWhileABackgroundSessionRuns(): void
    {
        $this->seedRepo();
        file_put_contents($this->dir . '/theirs.txt', "theirs changed\n");
        $ledger = ReadLedger::new();
        self::assertFalse((new Edit($this->dir, readLedger: $ledger))->execute(['file_path' => 'mine.txt', 'old_string' => 'mine', 'new_string' => 'mine changed'])->isError());
        $supervisor = new BackgroundSupervisor(tempRoot: $this->dir);
        $tools = [new Write($this->dir, readLedger: $ledger), new TaskTool(backgroundSupervisor: $supervisor)];

        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('test-provider');
        $app = App::new($provider, 'gpt-4')->withRoot($this->dir)->withTools($tools);

        $whole = (new Runtime($provider, new HookManager(new HookRegistry())))->turnContext($app)->gitState();
        self::assertStringContainsString(' M theirs.txt', $whole);

        $supervisor->addSession($this->session('bg_live', BackgroundSessionStatus::Running));
        $own = (new Runtime($provider, new HookManager(new HookRegistry())))->turnContext($app)->gitState();
        self::assertStringContainsString("Status:\n M mine.txt\n1 other changed file not from this session", $own);
        self::assertStringNotContainsString('theirs changed', $own);
    }

    // ─── helpers ───────────────────────────────────────────────────

    private function block(): EnvironmentBlock
    {
        return new EnvironmentBlock($this->dir, 'test-model');
    }

    private function seedRepo(): void
    {
        $this->git('init -q');
        if (!is_dir($this->dir . '/.git')) {
            self::markTestSkipped('git is unavailable in this environment');
        }
        $this->git('config user.email t@example.test');
        $this->git('config user.name t');
        file_put_contents($this->dir . '/mine.txt', "mine\n");
        file_put_contents($this->dir . '/theirs.txt', "theirs\n");
        $this->git('add -A');
        $this->git('commit -qm seed');
    }

    private function git(string $args): void
    {
        shell_exec('git -C ' . escapeshellarg($this->dir) . ' ' . $args . ' 2>/dev/null');
    }

    private function session(string $id, BackgroundSessionStatus $status): BackgroundSession
    {
        return new BackgroundSession(
            id: $id,
            name: $id,
            agent: new Agent(
                name: 'bg-agent',
                description: 'Background agent',
                prompt: '',
                model: '',
                provider: '',
                tools: [],
                skillNames: [],
                hooks: [],
                isActive: true,
            ),
            task: 'work',
            workingDirectory: $this->dir,
            status: $status,
        );
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDir($path);
                continue;
            }
            @chmod($path, 0o666);
            @unlink($path);
        }
        @rmdir($dir);
    }
}
