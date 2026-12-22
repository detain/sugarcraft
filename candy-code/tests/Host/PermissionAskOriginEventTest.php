<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Permissions\AskOrigin;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\Schema\EventSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/**
 * W9 integration (W9-f handoff, P-E2 remainder): a question a delegated run
 * put carries its origin over the wire and into the session's event log, so a
 * web client's approvals drawer can say which sub-agent is asking, as the
 * TUI's agent view does.
 */
final class PermissionAskOriginEventTest extends TestCase
{
    public function testARelayedQuestionCarriesItsOriginAndTheTurnsOwnCarriesNone(): void
    {
        $projector = TranscriptProjector::new();

        $relayed = $projector->backendEvent(new PermissionAsked(self::ask(new AskOrigin('a7', 'reviewer', 'call_task_1'))), 's', 't');
        self::assertNotNull($relayed);
        self::assertSame(SessionEvent::PERMISSION_REQUESTED, $relayed->type);
        self::assertSame(['agentId' => 'a7', 'agentName' => 'reviewer', 'parentCallId' => 'call_task_1'], $relayed->data['origin']);

        $own = $projector->backendEvent(new PermissionAsked(self::ask(null)), 's', 't');
        self::assertNotNull($own);
        self::assertArrayNotHasKey('origin', $own->data);

        foreach ([$relayed, $own] as $event) {
            $schema = EventSchemas::data(SessionEvent::PERMISSION_REQUESTED);
            self::assertNotNull($schema);
            self::assertSame([], ProtocolSchema::errors($event->data, $schema), 'the payload fits permission.requested');
            $server = EventSchemas::data(EventType::PERMISSION_ASKED);
            self::assertNotNull($server);
            self::assertSame([], ProtocolSchema::errors(['sessionId' => 's', ...$event->data], $server), 'and permission.asked');
        }

        $back = PendingAsk::fromFrame([...$relayed->data, 'suggestions' => $relayed->data['options']], static function (): void {
        });
        self::assertSame('reviewer', $back?->origin?->agentName, 'a remote terminal reads it back');
    }

    /**
     * A lone Task asks through its turn's own channel, so nothing on the
     * question says whose it is: the host that sees the run go works it out,
     * and every client is told, whenever it comes.
     */
    public function testTheQuestionOfALoneTasksSubAgentNamesIt(): void
    {
        $fixture = ProtocolFixture::new();
        try {
            $client = $fixture->client();
            $sessionId = $fixture->session($client);
            $client->call('session.subscribe', ['sessionId' => $sessionId]);
            $fixture->run();
            $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'delegate it']);
            $this->until($fixture, static fn (): bool => $fixture->backend->isRunning());
            $fixture->backend->ask('c0', 'Bash', ['command' => 'rm -r own']);
            $fixture->backend->emit(new ToolStarted('call_task', 'Task', ['agent' => 'coder', 'task' => 'fix it']));
            $activity = SubAgentActivity::fromArray(['v' => SubAgentActivity::VERSION, 'op' => SubAgentActivity::OP_STARTED, 'id' => 'agent_7', 'name' => 'coder', 'task' => 'fix it', 'seq' => 1, 'tail' => '', 'parentCallId' => 'call_task']);
            self::assertNotNull($activity);
            $fixture->backend->emit($activity);
            $fixture->backend->ask('c_inner', 'Bash', ['command' => 'rm -r build']);
            $this->until($fixture, static fn (): bool => \count($client->events('permission.requested')) === 2);

            $named = ['agentId' => 'agent_7', 'agentName' => 'coder', 'parentCallId' => 'call_task'];
            [$own, $inner] = $client->events('permission.requested');
            self::assertArrayNotHasKey('origin', $own['data'], 'asked before any run was going');
            self::assertSame($named, $inner['data']['origin'] ?? null);

            $rows = $client->call('permission.pending', ['sessionId' => $sessionId])['items'];
            self::assertSame($named, $rows[1]['origin'] ?? null, 'permission.pending');
            $late = $fixture->client('late')->call('session.subscribe', ['sessionId' => $sessionId]);
            self::assertSame($named, $late['pendingAsks'][1]['origin'] ?? null, 'a snapshot');
        } finally {
            $fixture->tearDown();
        }
    }

    private function until(ProtocolFixture $fixture, \Closure $done): void
    {
        for ($i = 0; $i < 500 && !$done(); $i++) {
            $fixture->run(0.01);
        }
        self::assertTrue($done());
    }

    private static function ask(?AskOrigin $origin): PendingAsk
    {
        return new PendingAsk(
            PendingAsk::askId('c1', 'Bash', ['command' => 'rm x']),
            'c1',
            'Bash',
            ['command' => 'rm x'],
            'Bash wants to run rm x',
            'gate',
            'default',
            ['once', 'always', 'reject'],
            ['tool' => 'Bash'],
            static function (): void {
            },
            $origin,
        );
    }
}
