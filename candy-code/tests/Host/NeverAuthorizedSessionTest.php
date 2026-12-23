<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * A session nobody was ever authorized in is as it was before there were
 * people to authorize. What each kind of work does there is next to what it
 * does in a guarded one, in the tests of that work.
 */
final class NeverAuthorizedSessionTest extends TestCase
{
    public function testItsGateIsTheOneItWasGiven(): void
    {
        $gate = new PermissionGate(PermissionMode::BypassPermissions);
        $host = SessionHost::new('s', WorkspaceContext::new(backend: EngineBackend::new(new ScriptedProvider([]), 'm')->withPermissionGate($gate)), customCommands: []);

        self::assertSame($gate, $host->permissionGate());
        self::assertFalse($gate->isLimited());
    }

    /** Everything that waits is one sender's there, who sees that it does and sends or drops it. */
    public function testWhatWaitsBehindAStoppedTurnWaitsOn(): void
    {
        $chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)]);
        try {
            $chat->hold();
            $chat->send('WAIT', null, 'named');
            $chat->send('later', null, 'named');

            self::assertSame(['cancelled' => true, 'cleared' => 0], $chat->session()->stopFor(null, null, false, false));
            $chat->reap();
            self::assertFalse($chat->session()->isBusy());
            self::assertSame(['later'], $chat->session()->queued());
            $chat->release();
        } finally {
            $chat->close();
        }
    }

    public function testNothingOfItSaysAnythingOfPeople(): void
    {
        $chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)], PermissionMode::Default);
        try {
            $before = $chat->fixture->store->session($chat->id)['metadata'] ?? null;
            $chat->send('CALL Bash {"command":"touch made"}', null, 'named');
            $chat->until(static fn (): bool => $chat->session()->pendingAsks() !== []);
            $chat->respond($chat->session()->pendingAsks()[0]->askId, 'always', null);
            $chat->settle();
            self::assertIsArray($chat->exec('status', '', null));

            self::assertTrue($chat->has('made'));
            self::assertNull($before);
            self::assertSame(['permissionGrants'], array_keys(json_decode((string) ($chat->fixture->store->session($chat->id)['metadata'] ?? ''), true)));
            self::assertSame('CALL Bash {"command":"touch made"}', array_values(array_filter($chat->session()->history(), static fn (Message $row): bool => $row->role === Role::User && !$row->uiOnly))[0]->content);
            self::assertSame(
                ['turnId', 'askId', 'toolCallId', 'tool', 'arguments', 'reason', 'source', 'mode', 'options', 'alwaysScope', 'askedAt', 'expiresAt'],
                array_keys($chat->events(SessionEvent::PERMISSION_REQUESTED)[0]),
            );
            self::assertNotSame([], $chat->session()->grants()->grants(), 'an answer for good is kept with the session');
        } finally {
            $chat->close();
        }
    }
}
