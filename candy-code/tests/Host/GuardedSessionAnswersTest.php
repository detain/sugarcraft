<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\PlanExitTool;
use SugarCraft\Plugins\Authorization\ApproveLevel;

/** Who answers the questions of a guarded session, and how far an answer reaches. */
final class GuardedSessionAnswersTest extends TestCase
{
    private ?GuardedSession $chat = null;

    protected function tearDown(): void
    {
        $this->chat?->close();
    }

    private function chat(): GuardedSession
    {
        return $this->chat ??= GuardedSession::open(static fn (string $root): array => [new Bash($root)], PermissionMode::Default);
    }

    private function person(string $name, ApproveLevel $approve): string
    {
        return $this->chat()->authorize($name, GuardedSession::policy(['*'], approve: $approve));
    }

    private static function touch(string $file): string
    {
        return 'CALL Bash {"command":"touch ' . $file . '"}';
    }

    /** What $text of $as is asked. */
    private function asked(string $text, string $as): PendingAsk
    {
        $this->chat()->send($text, $as);

        return $this->open();
    }

    private function open(): PendingAsk
    {
        $this->chat()->until(fn (): bool => $this->chat()->session()->pendingAsks() !== []);

        return $this->chat()->session()->pendingAsks()[0];
    }

    private function refused(string $why, mixed $answer): void
    {
        self::assertInstanceOf(RpcError::class, $answer);
        self::assertStringContainsString(Lang::t($why), $answer->getMessage());
        self::assertCount(1, $this->chat()->session()->pendingAsks(), 'the question is open for whoever may answer it');
    }

    /** @return iterable<string, array{ApproveLevel, bool, string, ?string}> */
    public static function answers(): iterable
    {
        foreach (['once', 'reject', 'always'] as $reply) {
            yield $reply . ' of nobody\'s to answer, their own turn' => [ApproveLevel::None, true, $reply, 'host.access.answer_none'];
            yield $reply . ' of nobody\'s to answer' => [ApproveLevel::None, false, $reply, 'host.access.answer_none'];
            yield $reply . ' to another\'s question' => [ApproveLevel::Own, false, $reply, 'host.access.answer_own'];
            yield $reply . ' of who answers for all' => [ApproveLevel::Any, false, $reply, null];
            yield $reply . ' to their own question' => [ApproveLevel::Own, true, $reply, $reply === 'always' ? 'host.access.answer_always' : null];
        }
    }

    #[DataProvider('answers')]
    public function testAQuestionIsAnsweredByWhoMayAnswerIt(ApproveLevel $approve, bool $own, string $reply, ?string $refusal): void
    {
        $jane = $this->person('Jane', $approve);
        $ask = $this->asked(self::touch('made'), $own ? $jane : $this->person('John', ApproveLevel::Any));
        $answer = $this->chat()->respond($ask->askId, $reply, $jane);
        if ($refusal !== null) {
            $this->refused($refusal, $answer);

            return;
        }
        self::assertIsArray($answer);
        $this->chat()->settle();

        self::assertSame($reply !== 'reject', $this->chat()->has('made'));
    }

    public function testAQuestionSaysInWhoseTurnItCameUp(): void
    {
        $this->asked(self::touch('made'), $this->person('John', ApproveLevel::None));

        self::assertSame('user-john', $this->chat()->events(SessionEvent::PERMISSION_REQUESTED)[0]['principalId'] ?? null);
        self::assertSame('user-john', $this->chat()->call($this->chat()->host->pendingPermissions())['items'][0]['principalId'] ?? null);
    }

    /** Two calls of one step ask at once, so an answer meets a question that is already on its way. */
    public function testAQuestionOnItsWayIsAnsweredByWhatWasAllowedInItsOwnTurns(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $john = $this->person('John', ApproveLevel::None);
        $session = $this->chat()->session();
        $first = $this->raised('a', $john);
        self::assertFalse($session->isGranted($first));
        $session->keepGrant($first);

        self::assertTrue($session->isGranted($this->raised('b', $john)));
        self::assertFalse($session->isGranted($this->raised('c', $jane)));
        self::assertFalse($session->isGranted($this->raised('d', null)), 'nobody\'s question');

        $policy = $this->raised('f', $john, ['files' => ['/srv/a'], 'dirs' => [], 'globs' => []]);
        $session->keepGrant($policy);
        self::assertTrue($session->isGranted($this->raised('g', $john, ['files' => ['/srv/a'], 'dirs' => [], 'globs' => []])));
        self::assertFalse($session->isGranted($this->raised('h', $jane, ['files' => ['/srv/a'], 'dirs' => [], 'globs' => []])));
    }

    /** @param array{files: list<string>, dirs: list<string>, globs: list<string>}|null $files */
    private function raised(string $id, ?string $for, ?array $files = null): PendingAsk
    {
        $ask = new PendingAsk($id, $id, 'Bash', ['command' => 'make'], '', $files === null ? PendingAsk::GATE_SOURCE : 'hook:protect-files', 'default', ['once', 'always', 'reject'], ['tool' => 'Bash'], static function (): void {}, policyScope: $files);
        $turn = new CancellationSource();
        $this->chat()->session()->access()->hold($turn, $for);
        $this->chat()->session()->access()->raise($ask, $turn);

        return $ask;
    }

    public function testNoPersonIsNamedWhereNobodyIsAuthorized(): void
    {
        $ask = $this->chat()->send(self::touch('made'), null, 'named');
        self::assertIsArray($ask);
        $this->open();

        self::assertArrayNotHasKey('principalId', $this->chat()->events(SessionEvent::PERMISSION_REQUESTED)[0]);
        self::assertIsArray($this->chat()->respond($this->open()->askId, 'always', null));
        $this->chat()->settle();
        self::assertNotSame([], $this->chat()->session()->grants()->grants(), 'and "always" is the session\'s, as it was');
    }

    public function testAnAnswerForGoodHoldsForThePersonItWasGivenFor(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $john = $this->person('John', ApproveLevel::None);
        $this->chat()->respond($this->asked(self::touch('first'), $john)->askId, 'always', $jane);
        $this->chat()->settle();

        unlink($this->chat()->path('first'));
        $this->chat()->send(self::touch('first'), $john);
        $this->chat()->settle();
        self::assertTrue($this->chat()->has('first'), 'John is not asked again');

        unlink($this->chat()->path('first'));
        $ask = $this->asked(self::touch('first'), $jane);
        self::assertFalse($this->chat()->has('first'), 'Jane is, who gave the answer but not for herself');
        $this->chat()->respond($ask->askId, 'reject', $jane);
        $this->chat()->settle();

        self::assertSame([], $this->chat()->session()->grants()->grants());
        $this->chat()->authorize('John', GuardedSession::policy(['Bash']));
        $this->asked(self::touch('first'), $john);
        self::assertFalse($this->chat()->has('first'), 'and with John\'s policy goes what was answered under it');
    }

    public function testARefusalThatStopsTheTurnDropsWhatItsPersonHasWaitingAndNobodyElses(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $john = $this->person('John', ApproveLevel::None);
        $ask = $this->asked(self::touch('first'), $jane);
        $this->chat()->send('of Jane', $jane);
        $this->chat()->send('of John', $john);

        self::assertNotNull($this->chat()->session()->rejectAndStop($ask->askId, byUser: true, authorizationId: $jane));
        $this->chat()->settle();

        self::assertSame([], preg_grep('/of Jane/', $this->chat()->read()));
        self::assertNotSame([], preg_grep('/of John/', $this->chat()->read()));
        self::assertContains(Lang::t('host.access.dropped', ['name' => 'Jane', 'count' => 1]), $this->chat()->transcript());
    }

    public function testNothingIsKeptOverARestart(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $this->chat()->respond($this->asked(self::touch('first'), $jane)->askId, 'always', $jane);
        $this->chat()->settle();
        unlink($this->chat()->path('first'));
        $this->chat()->forget();

        $this->asked(self::touch('first'), $this->person('Jane', ApproveLevel::Any));
        self::assertFalse($this->chat()->has('first'));
    }

    /** What the owner allowed for good before the chat was let in was allowed to the owner. */
    public function testTheOwnersAnswersAreNobodysInTheChat(): void
    {
        $this->chat()->send(self::touch('first'), null, 'named');
        $this->chat()->respond($this->open()->askId, 'always', null);
        $this->chat()->settle();
        unlink($this->chat()->path('first'));

        $this->asked(self::touch('first'), $this->person('Jane', ApproveLevel::Any));
        self::assertFalse($this->chat()->has('first'));
    }

    public function testNoAnswerFromTheChatIsSavedAsARule(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $ask = $this->asked(self::touch('made'), $jane);

        $this->refused('host.access.answer_saved', $this->raw($ask, ['reply' => 'always', 'remember' => 'user', 'authorizationId' => $jane]));
    }

    public function testRejectingAnothersQuestionEndsTheirTurnOnlyForWhoMayStopIt(): void
    {
        $jane = $this->person('Jane', ApproveLevel::Any);
        $ask = $this->asked(self::touch('made'), $this->person('John', ApproveLevel::Any));

        $this->refused('host.access.stop', $this->raw($ask, ['reply' => 'reject', 'cascade' => true, 'authorizationId' => $jane]));
        $this->chat()->authorize('Jane', GuardedSession::policy(['*'], commands: ['stop'], approve: ApproveLevel::Any));
        self::assertIsArray($this->raw($ask, ['reply' => 'reject', 'cascade' => true, 'authorizationId' => $jane]));
    }

    public function testLeavingPlanModeIsForEverybodySoItTakesWhoAnswersForAll(): void
    {
        $this->chat = GuardedSession::open(static fn (string $root): array => [PlanExitTool::new($root)], PermissionMode::Plan, files: ['.candy-code/plans/plan.md' => "# Plan\n\nDo it.\n"]);
        $john = $this->person('John', ApproveLevel::Own);
        $ask = $this->asked('CALL PlanExit {"plan_path":".candy-code/plans/plan.md"}', $john);
        self::assertSame(PlanExitTool::NAME, $ask->tool);

        $this->refused('host.access.answer_always', $this->chat()->respond($ask->askId, 'once', $john));
        self::assertIsArray($this->chat()->respond($ask->askId, 'once', $this->person('Jane', ApproveLevel::Any)));
    }

    /**
     * An answer with what the host's own plugin calls never carry.
     *
     * @param array<string, mixed> $params
     */
    private function raw(PendingAsk $ask, array $params): mixed
    {
        $call = new \ReflectionMethod($this->chat()->host, 'bySession');

        try {
            return $call->invoke($this->chat()->host, 'permission.respond', $this->chat()->id, ['sessionId' => $this->chat()->id, 'askId' => $ask->askId, ...$params]);
        } catch (RpcError $refusal) {
            return $refusal;
        }
    }
}
