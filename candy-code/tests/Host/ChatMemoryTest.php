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
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Host\Support\ChatCommandRun;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/** `/memory` in a chat: the notes of the project, and the operator's own for a named approver only. */
final class ChatMemoryTest extends TestCase
{
    private string $dir;

    private MemoryStore $memory;

    /** @var array<string, string> scope => the id of its note */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/cme' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/project', 0o700, true);
        mkdir($this->dir . '/memory', 0o700, true);
        $this->memory = new MemoryStore($this->dir . '/memory');
        foreach (['user', 'agent', 'project'] as $scope) {
            $this->ids[$scope] = $this->memory->add("the {$scope} note 4711", $scope);
        }
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    #[TestWith(['/memory list user'])]
    #[TestWith(['/memory list --scope agent'])]
    #[TestWith(['/memory search 4711'])]
    #[TestWith(['/memory log'])]
    #[TestWith(['/memory restore HEAD'])]
    #[TestWith(['/memory export notes.md'])]
    #[TestWith(['/memory add --scope user more'])]
    #[TestWith(['/memory add more --scope agent'])]
    #[TestWith(['/memory clear --scope user --confirm'])]
    public function testTheOperatorsNotesNeedANamedApprover(string $text): void
    {
        foreach ([ChatApproval::None, ChatApproval::Open] as $approval) {
            self::assertSame(Lang::t('host.chat.reason.named'), $this->answer($text, $approval));
        }
        self::assertCount(1, $this->memory->list('user'));
        self::assertCount(1, $this->memory->list('agent'));

        self::assertInstanceOf(CommandResult::class, $this->answer($text, ChatApproval::Named));
    }

    public function testTheNotesOfTheProjectAreForEverybodyWhoMay(): void
    {
        $said = ChatCommandRun::said($this->answer('/memory list', ChatApproval::None));

        self::assertStringContainsString('the project note 4711', $said);
        self::assertStringNotContainsString('the user note', $said);
        foreach (['list', 'list user', 'search 4711', 'log', 'delete ' . $this->ids['project']] as $words) {
            self::assertSame(
                Lang::t('host.chat.reason.denied', ['tool' => 'Memory']),
                $this->answer('/memory ' . $words, ChatApproval::Named, [new PermissionRule('Memory', PermissionAction::Deny)]),
            );
        }
    }

    /** Whether the operator has a note of that id is not said either. */
    #[TestWith(['/memory delete %s'])]
    #[TestWith(['/memory edit %s other words'])]
    public function testAnotherScopesNoteIsNotThere(string $form): void
    {
        foreach (['user', 'agent'] as $scope) {
            $id = $this->ids[$scope];
            self::assertSame(
                Lang::t('host.memory.not_found', ['id' => $id]),
                ChatCommandRun::said($this->answer(sprintf($form, $id), ChatApproval::Open)),
            );
            self::assertSame("the {$scope} note 4711", $this->memory->list($scope)[0]->content());
        }

        $changed = ChatCommandRun::said($this->answer(sprintf($form, $this->ids['project']), ChatApproval::Open));
        self::assertStringNotContainsString(Lang::t('host.memory.not_found', ['id' => $this->ids['project']]), $changed);
        self::assertNotSame('the project note 4711', ($this->memory->list('project')[0] ?? null)?->content());
    }

    /** @param list<PermissionRule> $rules */
    private function answer(string $text, ChatApproval $approval, array $rules = []): CommandResult|string
    {
        return ChatCommandRun::answer($text, $approval, $this->dir . '/project', fn (ChatTextJudge $judge): CommandContext => CommandContext::new(
            sessionId: 's1',
            root: $this->dir . '/project',
            memoryStore: $this->memory,
            chat: $judge,
        ), $rules);
    }
}
