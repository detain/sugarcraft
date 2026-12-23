<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Channels\ChannelToolPolicyService;
use SugarCraft\Code\Host\Commands\HandoffHostCommand;
use SugarCraft\Code\Host\Commands\HandoffSeededMsg;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Session\ChannelIdentity;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\EngineFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;

/**
 * A chat session stays the channel's whatever is done to its name, so the
 * channel's tool limits stay on it.
 */
final class ChannelIdentityTest extends TestCase
{
    private const NAME = 'agent:main:discord:group:g1';

    private string $dir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/chanid' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o700);
        $this->store = new EnhancedSessionStore($this->dir . '/session.db');
        EngineFixture::limit($this->dir, ['deny' => ['Bash']], 'g1');
    }

    protected function tearDown(): void
    {
        foreach (['channels.json', 'session.db', 'session.db-wal', 'session.db-shm'] as $file) {
            @unlink($this->dir . '/' . $file);
        }
        @rmdir($this->dir);
    }

    /** @return iterable<string, array{\Closure(EnhancedSessionStore): mixed}> */
    public static function newNames(): iterable
    {
        yield 'a person renames it' => [static fn (EnhancedSessionStore $store): bool => $store->renameSession('s', 'my notes')];
        yield 'a blank rename' => [static fn (EnhancedSessionStore $store): bool => $store->clearSessionName('s')];
        yield 'the titler names a cleared one' => [static fn (EnhancedSessionStore $store): bool => $store->clearSessionName('s') && $store->renameSessionIfUnnamed('s', 'A title')];
    }

    #[DataProvider('newNames')]
    public function testANewNameKeepsTheLimits(\Closure $rename): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);

        self::assertTrue($rename($this->store));

        self::assertNotSame(self::NAME, $this->store->session('s')['name'] ?? null);
        self::assertSame('discord group g1', $this->limitsOf('s'));
    }

    #[DataProvider('newNames')]
    public function testASessionFromBeforeTheIdentityWasStoredKeepsItsLimitsToo(\Closure $rename): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $this->store->pdo()->exec("UPDATE sessions SET metadata = NULL WHERE id = 's'");
        self::assertSame('discord group g1', $this->limitsOf('s'), 'its name still says it');

        self::assertTrue($rename($this->store));

        self::assertSame('discord group g1', $this->limitsOf('s'));
    }

    public function testRenamingAnOpenSessionThroughItsCommandKeepsTheLimits(): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $host = $this->host('s');

        $host->submit('/rename my notes');

        self::assertSame('my notes', $this->store->session('s')['name'] ?? null);
        self::assertSame('discord group g1', $host->permissionGate()?->channelScope()?->label());
        self::assertSame('discord group g1', $this->limitsOf('s'), 'and for the next host that opens it');
    }

    public function testACopyOfAChannelsSessionIsHeldToTheSameLimits(): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $this->store->saveTranscript('s', [Message::user('hello')]);

        $branch = $this->store->forkSession('s');
        $second = $this->store->forkSession($branch);
        $child = $this->store->createChildSession('s', SessionKind::Subagent, 'coder', null, 'p', 'm');

        foreach ([$branch, $second, $child] as $id) {
            self::assertSame('discord group g1', $this->limitsOf($id));
        }
    }

    /** A handoff opens a new session whose transcript is a summary. */
    public function testAHandoffKeepsTheLimits(): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $history = [Message::user('hello'), Message::assistant('hi')];
        $transcripts = TranscriptStore::new($this->store);
        $transcripts->save('s', $history);

        $opened = null;
        HandoffHostCommand::call($this->store, $transcripts, 's', $history, null)()->then(static function (HandoffSeededMsg $msg) use (&$opened): void {
            $opened = $msg->sessionId;
        });

        self::assertIsString($opened);
        self::assertSame('discord group g1', $this->limitsOf($opened));
    }

    #[TestWith([self::NAME . ' (branch)'])]
    #[TestWith([self::NAME . ' (branch 2)'])]
    public function testABranchFromBeforeTheIdentityWasStoredIsReadByItsName(string $name): void
    {
        self::assertSame(self::NAME, ChannelIdentity::of(null, $name));
    }

    public function testRememberedAnswersAndTheIdentityLiveSideBySide(): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);

        self::assertTrue($this->store->savePermissionGrants('s', ['Read']));
        $this->store->renameSession('s', 'my notes');

        self::assertSame(['Read'], $this->store->permissionGrants('s'));
        self::assertSame(self::NAME, $this->store->channelIdentity('s'));
    }

    public function testAnOpenSessionKeepsItsLimitsWhenItsRowGoes(): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $host = $this->host('s');
        self::assertSame('discord group g1', $host->permissionGate()?->channelScope()?->label());

        $this->store->deleteSession('s');

        self::assertSame('discord group g1', $host->permissionGate()?->channelScope()?->label());
    }

    /** A renamed session says only in its metadata whose it is, so nobody can tell any more. */
    #[TestWith(['{"channelIdentity":"' . self::NAME . '"'])]
    #[TestWith(['not json'])]
    #[TestWith(['"text"'])]
    #[TestWith(['null'])]
    #[TestWith(['["a list"]'])]
    #[TestWith(['{"channelIdentity":7}'])]
    #[TestWith(['{"channelIdentity":""}'])]
    public function testDamagedMetadataRefusesEveryToolWhereChannelsHaveLimits(string $damaged): void
    {
        $this->damaged($damaged);
        $gate = $this->host('s')->permissionGate();

        self::assertTrue($gate?->channelScope()?->blocksEverything());
        self::assertStringContainsString('which chat this session belongs to is damaged', (string) $gate->channelScope()->verdict('Read'));

        $branch = $this->store->forkSession('s');
        $child = $this->store->createChildSession('s', SessionKind::Subagent, 'coder', null, 'p', 'm');
        $this->store->renameSession($branch, 'other');
        foreach ([$branch, $child] as $copy) {
            self::assertTrue($this->host($copy)->permissionGate()?->channelScope()?->blocksEverything(), 'a copy knows no more');
        }
    }

    #[TestWith([null])]
    #[TestWith(['{}'])]
    #[TestWith(['{"channels":{}}'])]
    #[TestWith(['{"channels":{"candy-discord|discord":{"enabled":true,"tools":{"deny":[]},"groups":{"g1":{"requireMention":true}}}}}'])]
    #[TestWith(['{"channels":{"nobody-trusts|discord":{"tools":{"deny":["Bash"]}}}}'])]
    public function testDamagedMetadataChangesNothingWhereNoChannelHasLimits(?string $channels): void
    {
        $channels === null ? unlink($this->dir . '/channels.json') : file_put_contents($this->dir . '/channels.json', $channels);
        $this->damaged('{"channelIdentity":');

        self::assertNull($this->host('s')->permissionGate()?->channelScope());
    }

    #[TestWith(['{"channels":{"candy-discord|discord":{"toolsBySender":{"u1":{"tools":{"allow":["Read"]}}}}}}'])]
    #[TestWith(['{"channels":{"candy-discord|discord":{"tools":{"deny":"Bash"}}}}'])]
    #[TestWith(['{"channels":{"candy-discord|discord":{"groups":"all"}}}'])]
    #[TestWith(['{"channels":{"candy-discord|discord":7}}'])]
    #[TestWith(['{"channels":7}'])]
    #[TestWith(['{"channels":'])]
    public function testLimitsOfAnyKindOrUnreadableOnesCount(string $channels): void
    {
        file_put_contents($this->dir . '/channels.json', $channels);
        $this->damaged('{"channelIdentity":');

        self::assertTrue($this->host('s')->permissionGate()?->channelScope()?->blocksEverything());
    }

    public function testDamagedMetadataIsNeverWrittenOver(): void
    {
        $this->damaged('{"channelIdentity":"' . self::NAME . '"');

        self::assertFalse($this->store->savePermissionGrants('s', ['Read']));
        $this->store->renameSession('s', 'a third name');
        $this->store->clearSessionName('s');
        $this->store->renameSessionIfUnnamed('s', 'A title');

        self::assertSame('{"channelIdentity":"' . self::NAME . '"', $this->store->session('s')['metadata'] ?? null);
        self::assertSame([], $this->store->permissionGrants('s'));
    }

    #[TestWith([''])]
    #[TestWith(['{}'])]
    #[TestWith(['[]'])]
    public function testEmptyMetadataIsNotDamaged(string $metadata): void
    {
        $this->damaged($metadata);

        self::assertNull($this->limitsOf('s'));
        self::assertTrue($this->store->savePermissionGrants('s', ['Read']));
        self::assertSame(['Read'], $this->store->permissionGrants('s'));
    }

    public function testAnOrdinarySessionHasNoIdentity(): void
    {
        $this->store->createSession('s', 'p', 'm', name: 'sprint notes');
        $this->store->renameSession('s', 'other notes');

        self::assertNull($this->store->channelIdentity('s'));
        self::assertNull($this->store->channelIdentity('nobody'));
        self::assertNull($this->store->session('s')['metadata'] ?? null, 'and nothing is written for it');
        self::assertNull($this->limitsOf('s'));
    }

    /** A chat's session somebody renamed, whose metadata is then $metadata. */
    private function damaged(string $metadata): void
    {
        $this->store->createSession('s', 'p', 'm', name: self::NAME);
        $this->store->renameSession('s', 'my notes');
        $this->store->pdo()->prepare("UPDATE sessions SET metadata = ? WHERE id = 's'")->execute([$metadata]);
    }

    private function limitsOf(string $id): ?string
    {
        return $this->host($id)->permissionGate()?->channelScope()?->label();
    }

    private function host(string $id): SessionHost
    {
        $engine = EngineBackend::new(new ScriptedProvider([]), 'm')->withoutHooks()
            ->withPermissionGate(new PermissionGate(PermissionMode::BypassPermissions));
        $workspace = WorkspaceContext::new(sessionStore: $this->store, backend: $engine)->withService(
            ChannelToolPolicyService::class,
            ChannelToolPolicyService::forStore(ChannelsStore::new(fn (): string => $this->dir), ['candy-discord']),
        );

        return SessionHost::new($id, $workspace, history: [], customCommands: []);
    }
}
