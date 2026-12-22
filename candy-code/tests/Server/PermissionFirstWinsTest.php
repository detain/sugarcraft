<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;

/**
 * Roadmap O-3b, Appendix O §6.7: a permission question is a durable event
 * every client sees, and an answer is a request any of them may send — the
 * first valid one wins, a late one is told who won, the answer reaches only
 * the call that was asked about, `always` is remembered for the session, a
 * cascading reject stops the turn, open questions survive a reconnect, and a
 * question nobody can answer any more is settled `cancelled`.
 */
final class PermissionFirstWinsTest extends TestCase
{
    private ProtocolFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testTheFirstAnswerWinsAndALateOneIsToldWhoWon(): void
    {
        [$a, $b, $sessionId] = $this->twoClientsOnARunningTurn();
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'rm build.log']);
        $this->runUntil(static fn (): bool => $a->events('permission.requested') !== [] && $b->events('permission.requested') !== []);

        foreach ([$a, $b] as $client) {
            $requested = $client->events('permission.requested');
            self::assertCount(1, $requested);
            self::assertSame($ask->askId, $requested[0]['data']['askId']);
            self::assertSame(['command' => 'rm build.log'], $requested[0]['data']['arguments']);
            self::assertTrue($requested[0]['durable']);
        }

        $won = $b->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $ask->askId, 'reply' => 'once']);
        self::assertTrue($won['applied']);

        $late = $a->request('permission.respond', ['sessionId' => $sessionId, 'askId' => $ask->askId, 'reply' => 'reject']);
        self::assertSame(ErrorCode::Conflict->value, $late['error']['code']);
        self::assertSame('already_resolved', $late['error']['data']['kind']);
        self::assertSame('once', $late['error']['data']['resolved']['reply']);

        self::assertCount(1, $this->fixture->backend->settled, 'the child heard exactly one answer');
        self::assertSame(PermissionReply::Once, $this->fixture->backend->settled[0]->reply);

        $this->runUntil(static function () use ($a, $b): bool {
            foreach ([$a, $b] as $client) {
                if ($client->events('permission.resolved') === [] || \count($client->events('session.status')) < 3) {
                    return false;
                }
            }

            return true;
        });
        foreach ([$a, $b] as $client) {
            self::assertSame('once', $client->events('permission.resolved')[0]['data']['reply'] ?? null);
            self::assertSame(['busy', 'waiting_permission', 'busy'], \array_column(\array_column($client->events('session.status'), 'data'), 'status'));
        }
    }

    public function testAnAnswerNamesOneQuestionAndAnUnknownOneIsNotFound(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();

        self::assertSame('ask_not_found', $a->request('permission.respond', ['sessionId' => $sessionId, 'askId' => '0123456789abcdef', 'reply' => 'once'])['error']['data']['kind']);
        self::assertSame(-32602, $a->request('permission.respond', ['sessionId' => $sessionId, 'askId' => '0123456789abcdef', 'reply' => 'maybe'])['error']['code']);
    }

    public function testAlwaysIsRememberedForTheSessionAndCoversTheOpenQuestionsItsGrantCovers(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $first = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'git status']);
        $second = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'git status --short']);
        $push = $this->fixture->backend->ask('c3', 'Bash', ['command' => 'git push']);
        $other = $this->fixture->backend->ask('c4', 'Write', ['file_path' => 'a.txt']);
        $this->fixture->run(0.08);

        $answer = $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $first->askId, 'reply' => 'always']);

        self::assertSame([$second->askId], $answer['cascaded'], 'Bash(git status *) covers `git status --short`');
        self::assertFalse($push->isSettled(), '`always` on `git status` is not `always` on Bash');
        self::assertFalse($other->isSettled(), 'another tool still asks');
        self::assertNotSame([], $this->fixture->hub->get($sessionId)?->grants()->patterns(), 'every later turn of the session is told');
        self::assertSame([$push->askId, $other->askId], \array_column($a->call('permission.pending', ['sessionId' => $sessionId])['items'], 'askId'));
    }

    /**
     * The running turn's gate was built before the grant, so a later question
     * of the SAME turn reaches the host: one the session's grants cover — the
     * pattern, or the identical chain under a new caption — is answered there,
     * never put to the clients as an open question.
     */
    public function testALaterQuestionTheGrantCoversIsAnsweredWithoutBeingPut(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $simple = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'git status', 'description' => 'Status']);
        $chain = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'cd sub && ls', 'description' => 'List sub']);
        $this->fixture->run(0.08);
        $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $simple->askId, 'reply' => 'always']);
        $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $chain->askId, 'reply' => 'always']);

        $pattern = $this->fixture->backend->ask('c3', 'Bash', ['command' => 'git status --short', 'description' => 'Short status']);
        $rerun = $this->fixture->backend->ask('c4', 'Bash', ['command' => 'cd sub && ls', 'description' => 'List sub again', 'timeout' => 5000]);
        $other = $this->fixture->backend->ask('c5', 'Bash', ['command' => 'cd sub && rm x', 'description' => 'List sub']);
        $this->fixture->run(0.08);

        self::assertSame(PermissionReply::Once, $pattern->resolution()?->reply);
        self::assertSame(PermissionReply::Once, $rerun->resolution()?->reply);
        self::assertFalse($other->isSettled(), 'a different command is still put to the clients');
        self::assertSame([$other->askId], \array_column($a->call('permission.pending', ['sessionId' => $sessionId])['items'], 'askId'));
    }

    /**
     * A leading `cd <dir inside the workspace root> &&` is a no-op for the
     * session's grants on the server path too — in what `always` remembers,
     * in its cascade, and in the host's answer to a later question.
     */
    public function testAnInProjectLeadingCdIsANoOpForTheSessionsGrants(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $root = (string) \realpath($this->fixture->root);
        $first = $this->fixture->backend->ask('c1', 'Bash', ['command' => "cd {$this->shPath($root)} && git status --short", 'description' => 'Status']);
        $open = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'git status', 'description' => 'Status']);
        $this->fixture->run(0.08);

        $answer = $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $first->askId, 'reply' => 'always']);
        self::assertSame([$open->askId], $answer['cascaded'], 'the cascade covers the remainder\'s pattern');
        self::assertSame(['Bash(git status)', 'Bash(git status *)'], $this->fixture->hub->get($sessionId)?->grants()->patterns());

        $later = $this->fixture->backend->ask('c3', 'Bash', ['command' => "cd {$this->shPath($root)} && git status", 'description' => 'Again']);
        $outside = $this->fixture->backend->ask('c4', 'Bash', ['command' => 'cd /etc && git status', 'description' => 'Outside']);
        $this->fixture->run(0.08);

        self::assertSame(PermissionReply::Once, $later->resolution()?->reply);
        self::assertFalse($outside->isSettled(), 'a cd out of the project is still put to the clients');
    }

    public function testARejectThatCascadesRejectsTheRestAndStopsTheTurn(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $first = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'make deploy']);
        $second = $this->fixture->backend->ask('c2', 'Write', ['file_path' => 'prod.env']);
        $this->fixture->run(0.08);

        $answer = $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $first->askId, 'reply' => 'reject', 'note' => 'not today', 'cascade' => true]);

        self::assertSame([$second->askId], $answer['cascaded']);
        self::assertSame(PermissionReply::Reject, $second->resolution()?->reply);
        self::assertSame('not today', $first->resolution()?->note);
        self::assertTrue($this->fixture->backend->cancellation()?->isSoftCancelled());
    }

    /**
     * The model is told "the user rejected this call" only when the client
     * said that a person did: a bridge refuses on its own too, and an older
     * client says nothing about it.
     */
    public function testOnlyAClientThatSaysSoRefusesAsAPerson(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $person = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'make deploy']);
        $silent = $this->fixture->backend->ask('c2', 'Bash', ['command' => 'make clean']);
        $cascaded = $this->fixture->backend->ask('c3', 'Write', ['file_path' => 'prod.env']);
        $this->fixture->run(0.08);

        $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $silent->askId, 'reply' => 'reject', 'note' => 'refused: bob is not an approver']);
        $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $person->askId, 'reply' => 'reject', 'byUser' => true, 'cascade' => true]);
        $this->fixture->run(0.08);

        self::assertFalse($silent->resolution()?->byUser);
        self::assertTrue($person->resolution()?->byUser);
        self::assertFalse($cascaded->resolution()?->byUser, 'the server wrote that refusal and its reason');
        $byUser = [];
        foreach ($a->events('permission.resolved') as $event) {
            $byUser[$event['data']['askId']] = $event['data']['byUser'] ?? null;
        }
        self::assertSame([$silent->askId => null, $person->askId => true, $cascaded->askId => null], $byUser);
    }

    /**
     * `remember: "project"` stays refused (permission rules are user-tier
     * only) and leaves the question open. Since C-SEC-6.c `remember: "user"`
     * is NOT refused here any more — a hosted answer can save now — so that
     * leg lives in `Tests\Protocol\PermissionSavedRulesMethodsTest`, with the
     * relayed-question refusal beside it. What stays pinned here is the
     * session coercion: a `once` sent with `remember: "session"` answers at
     * `always` strength.
     */
    public function testRememberingTheProjectTierIsRefused(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'ls']);
        $this->fixture->run(0.08);

        self::assertSame('remember_refused', $a->request('permission.respond', ['sessionId' => $sessionId, 'askId' => $ask->askId, 'reply' => 'always', 'remember' => 'project'])['error']['data']['kind']);
        self::assertFalse($ask->isSettled());
        self::assertSame('always', $a->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $ask->askId, 'reply' => 'once', 'remember' => 'session'])['reply']);
    }

    public function testAnOpenQuestionIsHandedToAClientThatReconnects(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $ask = $this->fixture->backend->ask('c1', 'Edit', ['file_path' => 'src/a.php']);
        $this->runUntil(static fn (): bool => $a->events('permission.requested') !== []);
        $cursor = \max(\array_column($a->events(), 'seq'));
        $a->close();

        $back = WireClient::open($this->fixture->dispatcher, 'a2');
        $hello = $back->hello(['resume' => [$sessionId => $cursor]]);

        $resumed = $hello['resumed'][$sessionId];
        self::assertSame($cursor + 1, $resumed['fromSeq']);
        self::assertSame([$ask->askId], \array_column($resumed['pendingAsks'], 'askId'), 'whatever the cursor, the open question rides along');
        self::assertSame([$ask->askId], \array_column($back->call('permission.pending')['items'], 'askId'));
        self::assertTrue($back->call('permission.respond', ['sessionId' => $sessionId, 'askId' => $ask->askId, 'reply' => 'once'])['applied']);
    }

    public function testCancellingTheTurnSettlesItsOpenQuestionsAsCancelled(): void
    {
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'sleep 99']);
        $this->fixture->run(0.08);

        $a->call('session.cancel', ['sessionId' => $sessionId]);
        $this->runUntil(static fn (): bool => $a->events('permission.resolved') !== []);

        self::assertTrue($ask->resolution()?->cancelled);
        $resolved = $a->events('permission.resolved');
        self::assertCount(1, $resolved);
        self::assertTrue($resolved[0]['data']['cancelled']);
        self::assertSame([], $a->call('permission.pending')['items']);
    }

    public function testAnUnansweredQuestionTimesOutWhenTheServerSaysSo(): void
    {
        $this->fixture->tearDown();
        $this->fixture = ProtocolFixture::new(ServerConfig::new('/nonexistent')->withAskTimeoutSeconds(0.05));
        [$a, , $sessionId] = $this->twoClientsOnARunningTurn();
        $ask = $this->fixture->backend->ask('c1', 'Bash', ['command' => 'ls']);

        // Run until the timeout settles the ask, bounded, rather than for one
        // fixed window: under a loaded parallel run a single starved gap can
        // make the dispatcher's pump tick (which arms the 0.05 s timer) and a
        // fixed stop timer fall due in the same loop tick, stopping the loop
        // before the armed timeout can fire. The note below still proves the
        // timeout, not some other path, is what answered.
        // Settling the ask and delivering permission.resolved to the client are
        // two hops: the event waits for the dispatcher's next pump tick and
        // then crosses the client's socket, so wait for both under one bound.
        $this->runUntil(static fn (): bool => $ask->isSettled() && $a->events('permission.resolved') !== []);

        self::assertSame(PermissionReply::Reject, $ask->resolution()?->reply);
        self::assertSame('timed out after 0.05 s', $ask->resolution()?->note);
        self::assertFalse($ask->resolution()?->byUser, 'a timer refused, not a person');
        self::assertSame('reject', $a->events('permission.resolved')[0]['data']['reply'] ?? null);
    }

    /**
     * Runs the loop in short slices until $done holds or $timeout passes,
     * then one more settle window. Events reach a client only on the
     * dispatcher's next pump tick, so one fixed window can end before they
     * arrive under a loaded parallel run. The settle window keeps the
     * exactly-one and exact-sequence checks honest: a duplicate or extra
     * event that lands a tick after the awaited one is still collected and
     * still fails them. When the deadline passes the caller's assertions
     * fail as before.
     *
     * @param \Closure(): bool $done
     */
    private function runUntil(\Closure $done, float $timeout = 5.0): void
    {
        $deadline = \microtime(true) + $timeout;
        while (!$done() && \microtime(true) < $deadline) {
            $this->fixture->run(0.05);
        }
        $this->fixture->run(0.08);
    }

    /**
     * Two clients following one session whose turn is running.
     *
     * @return array{0: WireClient, 1: WireClient, 2: string}
     */
    private function twoClientsOnARunningTurn(): array
    {
        $a = $this->fixture->client('a');
        $b = $this->fixture->client('b');
        $sessionId = $this->fixture->session($a);
        $a->call('session.subscribe', ['sessionId' => $sessionId]);
        $b->call('session.subscribe', ['sessionId' => $sessionId]);
        $this->fixture->run();
        $a->call('session.send', ['sessionId' => $sessionId, 'text' => 'tidy up']);

        return [$a, $b, $sessionId];
    }

    /**
     * The path as a sh command line must spell it: Git Bash, the Windows
     * shell, reads a bare `\` as an escape, so a `C:\x` root becomes `C:/x`.
     * The identity off Windows.
     */
    private function shPath(string $path): string
    {
        return \DIRECTORY_SEPARATOR === '\\' ? \strtr($path, '\\', '/') : $path;
    }
}
