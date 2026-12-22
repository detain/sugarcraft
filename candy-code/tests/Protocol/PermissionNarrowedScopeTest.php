<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * `permission.respond` with a `pattern`: an `always` for less than was
 * offered. What the server grants is that or nothing, never the offer.
 */
final class PermissionNarrowedScopeTest extends TestCase
{
    private ProtocolFixture $fixture;

    private WireClient $client;

    private string $sessionId = '';

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
        $this->client = $this->fixture->client('a');
        $this->sessionId = $this->fixture->session($this->client);
        $this->client->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->fixture->run();
        $this->client->call('session.send', ['sessionId' => $this->sessionId, 'text' => 'ship it']);
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testANarrowedAlwaysGrantsThatAndNothingWider(): void
    {
        $askId = $this->put('c1', 'git push origin main');
        $forced = $this->put('c2', 'git push --force origin main');
        self::assertSame('git push *', $this->client->call('permission.pending', ['sessionId' => $this->sessionId])['items'][0]['alwaysScope']['edit'] ?? null, 'the question says that it can be narrowed');

        $answer = $this->answer($askId, ['reply' => 'always', 'pattern' => 'git push origin main']);

        self::assertSame('always', $answer['result']['reply']);
        self::assertSame('Bash(git push origin main)', $answer['result']['granted']);
        self::assertSame([], $answer['result']['cascaded'], 'the forced push that waits is not answered by it');
        self::assertSame(['Bash(git push origin main)'], $this->host()->grants()->patterns());
        self::assertSame('git push origin main', $this->fixture->backend->settled[0]->pattern, 'the running turn is told the same scope');

        $again = $this->fixture->backend->ask('c3', 'Bash', ['command' => 'git push origin main']);
        $later = $this->fixture->backend->ask('c4', 'Bash', ['command' => 'git push -f']);
        $this->fixture->run(0.05);
        self::assertTrue($again->isSettled());
        self::assertFalse($later->isSettled(), 'a forced push is asked about');
        self::assertSame([$forced, $later->askId], \array_column($this->client->call('permission.pending', ['sessionId' => $this->sessionId])['items'], 'askId'));

        // Whoever comes later is told what was really granted.
        $late = $this->answer($askId, ['reply' => 'once']);
        self::assertSame('already_resolved', $late['error']['data']['kind']);
        self::assertSame('git push origin main', $late['error']['data']['resolved']['pattern'] ?? null);
        self::assertSame('git push origin main', $this->client->events('permission.resolved')[0]['data']['pattern'] ?? null);
    }

    public function testAWiderOrBrokenScopeIsRefusedWithAReasonAndGrantsNothing(): void
    {
        $askId = $this->put('c1', 'git push origin main');
        foreach ([
            'That allows more than was offered (Bash(git push *))' => ['reply' => 'always', 'pattern' => 'git *'],
            'Not a pattern' => ['reply' => 'always', 'pattern' => ' '],
            'That pattern does not cover this call' => ['reply' => 'always', 'pattern' => 'git push origin dev'],
            'a pattern goes with an `always`' => ['reply' => 'once', 'pattern' => 'git push origin main'],
        ] as $reason => $params) {
            $refused = $this->answer($askId, $params);
            self::assertSame('scope_refused', $refused['error']['data']['kind'] ?? null, $reason);
            self::assertStringContainsString($reason, $refused['error']['message']);
        }
        self::assertSame([], $this->host()->grants()->patterns());
        self::assertSame([], $this->fixture->backend->settled);
        self::assertCount(1, $this->host()->pendingAsks(), 'the question stays open');

        self::assertSame('Bash(git push *)', $this->answer($askId, ['reply' => 'always', 'pattern' => 'git push *'])['result']['granted'], 'the offer sent back is the offer');
        self::assertSame('', $this->fixture->backend->settled[0]->pattern);
    }

    /** `remember: "user"` saves what was granted, not what was offered. */
    public function testSavingANarrowedScopeWritesThatScope(): void
    {
        $answer = $this->answer($this->put('c1', 'git push origin main'), ['reply' => 'always', 'remember' => 'user', 'pattern' => 'git push origin *']);

        self::assertStringContainsString('saved to', (string) $answer['result']['saved']);
        $config = (array) \json_decode((string) \file_get_contents($this->fixture->dir . '/config.json'), true);
        self::assertSame(['Bash(git push origin)', 'Bash(git push origin *)'], \array_column($config['permissionRules'] ?? [], 'pattern'));
    }

    /** A protect-files question is answered for the paths it named, and has no pattern. */
    public function testAPolicyQuestionTakesOnlyWhatItOffers(): void
    {
        $scope = ['files' => ['/p/AGENTS.md'], 'dirs' => [], 'globs' => []];
        $ask = $this->fixture->backend->policyAsk('c1', 'Edit', ['file_path' => '/p/AGENTS.md'], $scope);
        $this->fixture->run(0.08);

        foreach (['scope' => 'dir', 'pattern' => '/p/*'] as $field => $value) {
            self::assertSame('scope_refused', $this->answer($ask->askId, ['reply' => 'always', $field => $value])['error']['data']['kind'] ?? null, $field);
        }
        self::assertFalse($ask->isSettled());
        self::assertSame('/p/AGENTS.md', $this->answer($ask->askId, ['reply' => 'always', 'scope' => 'file'])['result']['granted']);
    }

    /** The scope of an answer is part of the call, which a client that may not approve does not read. */
    public function testAReaderIsNotToldTheScope(): void
    {
        $reader = WireClient::open($this->fixture->dispatcher, 'reader', 'viewer', ['read'], 'tok');
        $reader->hello();
        $reader->call('session.subscribe', ['sessionId' => $this->sessionId]);
        $this->answer($this->put('c1', 'git push origin main'), ['reply' => 'always', 'pattern' => 'git push origin main']);
        $this->fixture->run(0.05);

        self::assertSame('always', $reader->events('permission.resolved')[0]['data']['reply'] ?? null);
        self::assertArrayNotHasKey('pattern', $reader->events('permission.resolved')[0]['data']);
        self::assertStringNotContainsString('origin main', (string) \json_encode([$reader->events('permission.resolved'), $reader->events(EventType::PERMISSION_SETTLED)]));
    }

    private function put(string $id, string $command): string
    {
        $ask = $this->fixture->backend->ask($id, 'Bash', ['command' => $command]);
        $this->fixture->run(0.08);

        return $ask->askId;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> the whole reply
     */
    private function answer(string $askId, array $params): array
    {
        return $this->client->request('permission.respond', ['sessionId' => $this->sessionId, 'askId' => $askId] + $params);
    }

    private function host(): SessionHost
    {
        $host = $this->fixture->hub->get($this->sessionId);
        self::assertNotNull($host);

        return $host;
    }
}
