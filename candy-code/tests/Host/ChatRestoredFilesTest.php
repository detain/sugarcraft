<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Host\Support\ChatCommandRun;
use SugarCraft\Code\Tests\Support\CheckpointedRepoTrait;
use SugarCraft\Code\Workspace\AutoCommitter;

/** A command that puts files back writes each of them, and a rule on one of them holds for all. */
final class ChatRestoredFilesTest extends TestCase
{
    use CheckpointedRepoTrait;

    protected function setUp(): void
    {
        $this->setUpCheckpointedRepo();
    }

    protected function tearDown(): void
    {
        $this->tearDownCheckpointedRepo();
    }

    #[TestWith(['/undo'])]
    #[TestWith(['/rewind 1 --both'])]
    #[TestWith(['/rewind 1 --files'])]
    public function testACheckpointIsPutBackFileByFile(string $text): void
    {
        $this->turnCheckpoint([], 'change it');
        $this->change();

        $this->assertHeld($text, "changed\n", "base\n");
    }

    #[TestWith(['/undo'])]
    #[TestWith(['/rewind 1 --files'])]
    public function testSoIsWhatRedoTakesBack(string $restore): void
    {
        $this->turnCheckpoint([], 'change it');
        $this->change();
        self::assertInstanceOf(CommandResult::class, $this->answer($restore));

        $this->assertHeld('/redo', "base\n", "changed\n");
    }

    public function testSoIsAnAutomaticCommit(): void
    {
        $this->change();
        $this->commit(['file.txt']);

        $this->assertHeld('/undo', "changed\n", "base\n");
    }

    /** A link is an entry like any other: putting files back takes it away and never goes through it. */
    #[TestWith(['/undo'])]
    #[TestWith(['/rewind 1 --both'])]
    #[TestWith(['/rewind 1 --files'])]
    public function testATurnThatMadeLinksIsPutBackAndTakenBack(string $text): void
    {
        $this->turnCheckpoint([], 'change it');
        $this->change();
        $this->links();

        self::assertInstanceOf(CommandResult::class, $this->answer($text));
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertFalse(is_link($this->repo . '/leads-out'));
        self::assertFalse(is_link($this->repo . '/dangling'));

        self::assertInstanceOf(CommandResult::class, $this->answer('/redo'));
        self::assertSame("changed\n", $this->file('file.txt'));
        self::assertTrue(is_link($this->repo . '/leads-out'));
        self::assertTrue(is_link($this->repo . '/dangling'));
        self::assertSame(['kept.txt'], array_values(array_diff(scandir($this->tmp . '/outside') ?: [], ['.', '..'])));
    }

    public function testSoIsAnAutomaticCommitThatTurnedAFileIntoALink(): void
    {
        $this->links();
        unlink($this->repo . '/file.txt');
        symlink($this->tmp . '/outside/kept.txt', $this->repo . '/file.txt');
        $this->commit(['file.txt']);

        self::assertInstanceOf(CommandResult::class, $this->answer('/undo'));
        self::assertFalse(is_link($this->repo . '/file.txt'));
        self::assertSame("base\n", $this->file('file.txt'));
        self::assertStringEqualsFile($this->tmp . '/outside/kept.txt', 'kept');
    }

    /** The name in front of the last one is where the entry really is. */
    #[TestWith(['/undo'])]
    #[TestWith(['/rewind 1 --files'])]
    public function testAFileWhoseDirectoryBecameALinkOutIsNotPutBack(string $text): void
    {
        mkdir($this->repo . '/sub');
        file_put_contents($this->repo . '/sub/a.txt', 'a');
        $this->turnCheckpoint([], 'change it');
        $this->change();
        $this->links();
        unlink($this->repo . '/sub/a.txt');
        rmdir($this->repo . '/sub');
        symlink($this->tmp . '/outside', $this->repo . '/sub');

        self::assertSame(Lang::t('host.chat.reason.outside'), $this->answer($text));
        self::assertSame("changed\n", $this->file('file.txt'));
        self::assertSame(['kept.txt'], array_values(array_diff(scandir($this->tmp . '/outside') ?: [], ['.', '..'])));
    }

    /** A rule on a link's own name still holds. */
    public function testALinkIsJudgedByItsName(): void
    {
        $this->turnCheckpoint([], 'change it');
        $this->links();

        self::assertSame(Lang::t('host.chat.reason.denied', ['tool' => 'Write']), $this->answer('/undo', [new PermissionRule('Write(leads-out)', PermissionAction::Deny)]));
        self::assertTrue(is_link($this->repo . '/leads-out'));
    }

    private function links(): void
    {
        mkdir($this->tmp . '/outside');
        file_put_contents($this->tmp . '/outside/kept.txt', 'kept');
        symlink($this->tmp . '/outside', $this->repo . '/leads-out');
        symlink($this->tmp . '/nothing-yet', $this->repo . '/dangling');
    }

    /** @param list<string> $files */
    private function commit(array $files): void
    {
        $outcome = AutoCommitter::new($this->repo)->withSessionId('undo-session')->commit($files, 'feat: model edit');
        self::assertTrue($outcome['ok'], $outcome['reason']);
    }

    private function assertHeld(string $text, string $before, string $after): void
    {
        $refused = $this->answer($text, [new PermissionRule('Write(file.txt)', PermissionAction::Deny)]);
        self::assertSame(Lang::t('host.chat.reason.denied', ['tool' => 'Write']), $refused);
        self::assertSame($before, $this->file('file.txt'));

        self::assertInstanceOf(CommandResult::class, $this->answer($text), 'and nothing of it was used up');
        self::assertSame($after, $this->file('file.txt'));
    }

    private function change(): void
    {
        file_put_contents($this->repo . '/file.txt', "changed\n");
        file_put_contents($this->repo . '/other.txt', "new\n");
    }

    /** @param list<PermissionRule> $rules */
    private function answer(string $text, array $rules = []): CommandResult|string
    {
        return ChatCommandRun::answer($text, ChatApproval::Named, $this->repo, fn (ChatTextJudge $judge): CommandContext => CommandContext::new(
            sessionStore: $this->store,
            sessionId: 'undo-session',
            root: $this->repo,
            chat: $judge,
        ), $rules);
    }
}
