<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Protocol\Methods\SessionTreeMethods;
use SugarCraft\Code\Protocol\Schema\MethodSchemas;
use SugarCraft\Code\Protocol\Schema\ProtocolSchema;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\Workspace\Gateway;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * `session.children` over the wire, and what `session.list` says about the
 * runs of a session: neither opens it.
 */
final class SessionChildrenTest extends TestCase
{
    private ProtocolFixture $fixture;

    private ?string $transcripts;

    protected function setUp(): void
    {
        $this->transcripts = SubAgentTranscriptLog::defaultRoot();
        $this->fixture = ProtocolFixture::new();
        // The mailboxes, where the cards are, stand beside it.
        SubAgentTranscriptLog::pinDefaultRoot($this->fixture->dir . '/subagents');
        $this->fixture->store->createSession('s1', 'p', 'm', name: 'Refactor the parser', cwd: $this->fixture->root);
    }

    protected function tearDown(): void
    {
        SubAgentTranscriptLog::pinDefaultRoot($this->transcripts);
        $this->fixture->tearDown();
    }

    public function testItAnswersForASessionATerminalHasOpen(): void
    {
        $this->card('r1');
        $this->card('r2', ['parent' => 'r1']);
        $terminal = new EnhancedSessionStore($this->fixture->dir . '/session.db');
        $lock = $terminal->lockSession('s1');
        self::assertNotNull($lock);
        $client = $this->fixture->client();

        try {
            self::assertSame('session_locked', $client->request('agents.message', ['sessionId' => 's1', 'agentId' => 'r1', 'text' => 'x'])['error']['data']['kind'] ?? null, 'the session is really taken');
            $page = $client->call('session.children', ['sessionId' => 's1']);
            $inner = $client->call('session.children', ['sessionId' => 's1', 'parentRunId' => 'r1']);
        } finally {
            $lock->release();
        }

        self::assertSame(['r1' => 1], \array_column($page['items'], 'children', 'runId'));
        self::assertSame(['r2'], \array_column($inner['items'], 'runId'));
        self::assertSame(['r2'], \array_column($client->call('session.children', ['sessionId' => 's1', 'runId' => 'r2'])['items'], 'runId'));
        self::assertFalse($this->fixture->hub->isOpen('s1'));
        $schema = MethodSchemas::result('session.children');
        self::assertNotNull($schema);
        self::assertSame([], ProtocolSchema::errors($page, $schema, 'session.children'));
    }

    public function testItIsPagedAndRefusesWhatIsNotThere(): void
    {
        foreach ([1, 2, 3] as $i) {
            $this->card('r' . $i, ['startedAt' => $i]);
        }
        $client = $this->fixture->client();

        $first = $client->call('session.children', ['sessionId' => 's1', 'limit' => 2]);
        self::assertSame(['r3', 'r2'], \array_column($first['items'], 'runId'));
        self::assertSame([3, '1:2:r2'], [$first['total'], $first['nextCursor']]);
        $second = $client->call('session.children', ['sessionId' => 's1', 'limit' => 2, 'cursor' => $first['nextCursor']]);
        self::assertSame([['r1'], null], [\array_column($second['items'], 'runId'), $second['nextCursor']]);

        self::assertSame('session_not_found', $client->request('session.children', ['sessionId' => 'nobody'])['error']['data']['kind'] ?? null);
        foreach ([[], ['sessionId' => '../s1'], ['sessionId' => 's1', 'limit' => SessionTreeMethods::MAX_LIMIT + 1]] as $params) {
            self::assertSame(-32602, $client->request('session.children', $params)['error']['code'] ?? null);
        }
    }

    public function testAViewerOfOneSessionSeesItsRunsAndNoOthers(): void
    {
        $this->fixture->store->createSession('s2', 'p', 'm');
        $this->card('r1');
        $gateway = Gateway::new($this->fixture->dispatcher, ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root), 'test', Loop::get(), $this->fixture->dir . '/run');
        try {
            $viewer = WireClient::open($gateway, 'v1', 'viewer', ['read'], 'tok', ['s1']);
            $viewer->hello();

            self::assertSame(['r1'], \array_column($viewer->call('session.children', ['sessionId' => 's1'])['items'], 'runId'));
            self::assertSame('viewer_session_denied', $viewer->request('session.children', ['sessionId' => 's2'])['error']['data']['kind'] ?? null);
        } finally {
            $gateway->stop('test over');
        }
    }

    public function testAnotherDirectorysSessionStartsNoHost(): void
    {
        \mkdir($other = $this->fixture->dir . '/other');
        $this->fixture->store->createSession('far', 'p', 'm', cwd: (string) \realpath($other));
        $this->card('r1', scope: 'far');
        $gateway = Gateway::new($this->fixture->dispatcher, ServerConfig::new($this->fixture->dir)->withRoot($this->fixture->root), 'test', Loop::get(), $this->fixture->dir . '/run');
        try {
            $client = WireClient::open($gateway, 'c1');
            $client->hello();

            self::assertSame(['r1'], \array_column($client->call('session.children', ['sessionId' => 'far'])['items'], 'runId'));
            self::assertSame([], $gateway->hostRoots());
        } finally {
            $gateway->stop('test over');
        }
    }

    public function testTheListCountsRunsAndASearchFindsSubAgentsOnlyWhenAsked(): void
    {
        $this->card('r1');
        $this->card('r2', ['status' => 'complete']);
        $child = $this->fixture->store->createChildSession('s1', SessionKind::Subagent, 'explore', null, 'p', 'm', 'Find the tokenizer (@explore)');
        $client = $this->fixture->client();

        self::assertArrayNotHasKey('children', $client->call('session.list')['items'][0], 'nobody asked for the counts');
        $answer = $client->call('session.list', ['runs' => true]);
        self::assertSame(['s1' => ['total' => 2, 'running' => 1]], \array_column($answer['items'], 'children', 'id'));
        $schema = MethodSchemas::result('session.list');
        self::assertNotNull($schema);
        self::assertSame([], ProtocolSchema::errors($answer, $schema, 'session.list'));

        self::assertSame([], $client->call('session.list', ['search' => 'tokenizer'])['items']);
        $found = $client->call('session.list', ['search' => 'tokenizer', 'nested' => true])['items'];
        self::assertSame([$child => 'Refactor the parser'], \array_column($found, 'parentName', 'id'));
        self::assertSame(['s1'], \array_column($client->call('session.list', ['search' => 'parser', 'nested' => true])['items'], 'id'));
        self::assertSame(['s1'], \array_column($client->call('session.list', ['nested' => true])['items'], 'id'), 'the whole list never carries them');
    }

    /** @param array<string, mixed> $with */
    private function card(string $run, array $with = [], string $scope = 's1'): void
    {
        self::assertTrue(AgentRunCards::recordRun($scope, $with + ['runId' => $run, 'agent' => 'coder', 'parent' => AgentRunCards::MAIN, 'inboxSession' => $scope, 'startedAt' => 1, 'pid' => \getmypid()]));
    }
}
