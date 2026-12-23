<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Protocol\Methods\AuthorizationMethods;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/**
 * Every method that takes a `sessionId`, asked about a session there is no row
 * for: one another client has deleted since, or one that never was. Which
 * project it belonged to is not known any more, so the answer is that it is not
 * there, and never the server's own project.
 */
final class UnknownSessionTest extends TestCase
{
    /** Methods that answer something else, and why that is right. */
    private const OTHERWISE = [
        // The id may be a background session's, which has no row; an unknown one
        // is refused all the same.
        'permission.respond' => 'ask_not_found',
        // No client on the wire is a chat plugin, whatever session it names.
        AuthorizationMethods::METHOD => 'plugin_only',
        // Letting go of what is not there: nothing was closed, nothing is told.
        'session.close' => ['closed' => false],
        'session.unsubscribe' => ['unsubscribed' => false],
    ];

    /** A value for each parameter a method requires beside its session. */
    private const VALUES = [
        'action' => 'delete',
        'agentId' => 'a', 'askId' => 'a', 'audioBase64' => 'AAAA', 'bgId' => 'b', 'callId' => 'c', 'content' => 'lost',
        'decision' => 'grant', 'entry' => 'e', 'id' => 'i', 'keys' => ['k'], 'jobId' => '0123456789abcdef', 'messageId' => 'm', 'mime' => 'audio/webm',
        'name' => 'help', 'path' => 'here.txt', 'permissionMode' => 'default', 'pinned' => true, 'policy' => ['tools' => [], 'deny' => [], 'modeCeiling' => 'plan', 'commands' => [], 'approve' => 'none'],
        'principal' => ['platform' => 'p', 'id' => 'i', 'account' => 'a', 'label' => 'Jane'], 'prompt' => 'p', 'query' => 'here', 'queueId' => 'q',
        'registrationId' => 'r', 'reply' => 'once', 'runId' => 'r', 'scope' => 'session', 'shellId' => 's', 'stepId' => 's', 'task' => 't',
        'text' => 't', 'toolCallId' => 't', 'tools' => [], 'verb' => 'pause', 'workflowId' => 'w',
    ];

    private ProtocolFixture $fixture;

    private string $memory = '';

    protected function setUp(): void
    {
        $this->memory = \sys_get_temp_dir() . '/unknown-session-' . \bin2hex(\random_bytes(6));
        \mkdir($this->memory, 0o700, true);
        $this->fixture = ProtocolFixture::new(memoryStore: new MemoryStore($this->memory));
        \file_put_contents($this->fixture->root . '/here.txt', "here\n");
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
        ProtocolFixture::removeTree($this->memory);
    }

    public function testNoMethodAnswersForASessionThereIsNoRowFor(): void
    {
        $this->fixture->store->createSession('deleted', 'p', 'm', cwd: $this->fixture->root);
        $this->fixture->store->deleteSession('deleted');
        $client = $this->fixture->client();

        $asked = [];
        foreach ($this->methods() as $method => $params) {
            foreach (['deleted', 'never-was'] as $sessionId) {
                $answer = $client->request($method, ['sessionId' => $sessionId, ...$params]);
                $asked[$method] = $answer['error']['data']['kind'] ?? $answer['result'] ?? null;
                self::assertSame(self::OTHERWISE[$method] ?? 'session_not_found', $asked[$method], $method . ' ' . $sessionId);
            }
        }

        self::assertGreaterThan(50, \count($asked), 'the walk covers the protocol');
        self::assertSame([], \array_diff_key(self::OTHERWISE, $asked), 'an exception names a method that is there');
        self::assertDirectoryDoesNotExist($this->fixture->root . '/.candy-code', 'no note was written into the server\'s own project');
    }

    public function testAnOpenSessionWithoutARowAndARequestThatNamesNoneAreAnswered(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        self::assertSame(['here.txt'], $client->call('fs.search', ['sessionId' => $sessionId])['matches']);
        self::assertSame(['here.txt'], $client->call('fs.search')['matches']);

        // Deleted by another process while it is open here: this process still
        // knows which project it is.
        $this->fixture->store->deleteSession($sessionId);
        self::assertSame(['here.txt'], $client->call('fs.search', ['sessionId' => $sessionId])['matches']);
    }

    public function testWhatIsStoredAboutASessionOutlivesItsDirectoryAndItsRulesDoNot(): void
    {
        $this->fixture->store->createSession('orphan', 'p', 'm', cwd: $this->fixture->dir . '/gone');
        $client = $this->fixture->client();
        self::assertSame([], $client->call('usage.rollup', ['sessionId' => 'orphan', 'scope' => 'session'])['days']);
        self::assertSame([], $client->call('permission.audit', ['sessionId' => 'orphan'])['rows']);
        self::assertSame([], $client->call('shells.list', ['sessionId' => 'orphan'])['items']);

        $rules = $client->request('permission.rules', ['sessionId' => 'orphan']);
        self::assertSame('session_root_missing', $rules['error']['data']['kind'] ?? null, 'the server\'s own rules are not that session\'s');
    }

    /** @return array<string, array<string, mixed>> method => the parameters it requires beside its session */
    private function methods(): array
    {
        $schema = \json_decode((string) \file_get_contents(\dirname(__DIR__, 2) . '/docs/protocol/candy-code.v1.schema.json'), true, flags: \JSON_THROW_ON_ERROR);
        $methods = [];
        foreach ($schema['methods'] as $method => $spec) {
            if (!isset($spec['params']['properties']['sessionId'])) {
                continue;
            }
            $methods[$method] = [];
            foreach ($spec['params']['required'] ?? [] as $name) {
                if ($name !== 'sessionId') {
                    self::assertArrayHasKey($name, self::VALUES, $method . ' requires a parameter this walk has no value for');
                    $methods[$method][$name] = self::VALUES[$name];
                }
            }
        }

        return $methods;
    }
}
