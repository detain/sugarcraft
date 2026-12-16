<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\ChildChannel;
use SugarCraft\Code\Backend\CompositeTurnInbox;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\Backend\TurnInbox;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Backend\Support\InteractiveTurnHarness;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * Roadmap 1.C-3: a message the user sends while a turn runs reaches the
 * model at the turn's NEXT step boundary — after the step's tools settle,
 * before its next provider call — and the child acknowledges where it landed.
 */
final class SteerAtStepBoundaryTest extends TestCase
{
    private const STEER = 'use the fixtures under tests/';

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

    public function testASteerCrossesTheForkAndLandsAtTheNextStep(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_waitpid')) {
            self::markTestSkipped('steer frames cross completeAsync()\'s fork, which needs ext-pcntl.');
        }

        $token = new CancellationSource();
        $steerId = null;

        $state = InteractiveTurnHarness::settle(
            self::backend()->completeAsync(
                [Message::user('go')],
                cancellation: $token,
                onStep: static function (StepStarted|UsageUpdated $e) use ($token, &$steerId): void {
                    if ($e instanceof StepStarted && $e->step === 1) {
                        // Sent while step 1's slow tool is still to run.
                        $steerId = $token->steer(self::STEER);
                    }
                },
            ),
            Loop::get(),
        );

        self::assertTrue($state['settled'], 'the turn never settled');
        self::assertNull($state['error']);
        self::assertIsString($steerId);
        self::assertSame('heard: ' . self::STEER, $state['value']->content, 'step 2\'s request carried the steer');
        self::assertSame([$steerId => 2], $token->acknowledgedSteers(), 'acknowledged at the step it was delivered at');

        $steerRows = array_values(array_filter(
            $state['value']->turnTranscript,
            static fn (Message $m): bool => $m->content === SocketSteerInbox::content(self::STEER),
        ));
        self::assertCount(1, $steerRows, 'the steer comes back in the transcript, for the next turn to replay');
        self::assertFalse($steerRows[0]->userVisible, 'as the model\'s record; Chat shows its own notice');
    }

    public function testTheStepLoopAppendsTheMessageAfterTheStepsToolResults(): void
    {
        $inbox = new class () implements TurnInbox {
            /** @var list<int> */
            public array $steps = [];

            public function drain(int $step): array
            {
                $this->steps[] = $step;

                return $step === 2 ? [new UserMessage(SocketSteerInbox::content(SteerAtStepBoundaryTest::message()))] : [];
            }

            public function interrupting(): bool
            {
                return false;
            }
        };
        $provider = self::provider();
        $backend = EngineBackend::new($provider, 'm')->withoutHooks()->withTools([self::slowTool(0.0)])->withMaxSteps(5);

        $transcript = [];
        $run = new \ReflectionMethod(EngineBackend::class, 'runTurn');
        $reply = $run->invokeArgs($backend, [[new UserMessage('go')], null, null, null, null, &$transcript, null, null, $inbox]);

        self::assertSame('heard: ' . self::STEER, $reply->content);
        self::assertSame([1, 2], $inbox->steps, 'drained at the top of every step, numbered from 1');

        $rows = array_values(array_filter(
            $provider->requests[1]->messages,
            static fn (TypedMessage $m): bool => !\SugarCraft\Code\Context\TurnContextBlock::isTurnContext($m),
        ));
        $last = $rows[array_key_last($rows)];
        self::assertSame(SocketSteerInbox::content(self::STEER), $last->content());
        self::assertInstanceOf(ToolResultMessage::class, $rows[\count($rows) - 2], 'after the step\'s tool result, so the model reads both');
    }

    /**
     * A plain steer never makes the probe true: the step's calls all run and
     * the message waits for the boundary. Only a steer sent with `interrupt`
     * (queueMode `interrupt`) asks for the step's unstarted calls to be
     * skipped. Either way the probe hands nothing out and acknowledges
     * nothing; the drain delivers and acknowledges.
     */
    public function testTheSocketInboxProbesWithoutConsumingAndAcknowledgesWhatItDelivers(): void
    {
        [$parent, $inbox, $written] = $this->socketInbox();

        self::assertFalse($inbox->interrupting());
        self::sendSteer($parent, ['steerId' => 'st_1', 'text' => self::STEER, 'interrupt' => false]);
        self::sendSteer($parent, ['steerId' => 'st_2', 'text' => "  \n", 'interrupt' => true]);

        self::assertFalse($inbox->interrupting(), 'a plain steer skips nothing, and a blank one is not a message');
        self::assertSame([], $written->getArrayCopy(), 'the probe acknowledges nothing');

        $delivered = $inbox->drain(3);
        self::assertSame([SocketSteerInbox::content(self::STEER)], array_map(static fn (TypedMessage $m): string => $m->content(), $delivered), 'a blank steer is not a message');
        self::assertSame([['kind' => ChildChannel::STEER_ACK, 'steerId' => 'st_1', 'step' => 3]], $written->getArrayCopy());
        self::assertSame([], $inbox->drain(4), 'each steer once');

        self::sendSteer($parent, ['steerId' => 'st_3', 'text' => 'stop, do this first', 'interrupt' => true]);
        self::assertTrue($inbox->interrupting(), 'an interrupt steer asks for the unstarted calls to be skipped');
        self::assertTrue($inbox->interrupting(), 'a probe hands nothing out');
        self::assertSame(['[steering] stop, do this first'], array_map(static fn (TypedMessage $m): string => $m->content(), $inbox->drain(5)));
        self::assertFalse($inbox->interrupting());
    }

    /**
     * The owner's report: a message typed while a step of `Task` launches and
     * writes runs must not turn the step's later calls into "Skipped to
     * process an incoming message." errors. Through the real socket inbox,
     * with the steer already waiting before the step's calls start, every
     * call runs and the message lands after all of the step's results.
     */
    public function testAPlainSteerLetsEveryCallOfTheStepRunAndLandsAfterTheirResults(): void
    {
        [$parent, $socketInbox] = $this->socketInbox();
        $inbox = CompositeTurnInbox::of($socketInbox, new \SugarCraft\Code\Backend\McpBackgroundInbox());
        self::assertNotNull($inbox);

        $ran = 0;
        $provider = new ScriptedProvider([
            static function (CompleteRequest $request) use ($parent): CompleteResponse {
                foreach ($request->messages as $m) {
                    if ($m instanceof UserMessage && str_starts_with($m->content(), SocketSteerInbox::PREFIX)) {
                        return new CompleteResponse(content: 'heard: ' . substr($m->content(), \strlen(SocketSteerInbox::PREFIX)));
                    }
                }
                // Step 1 has been drained; the user presses Enter now, so the
                // steer is waiting before any of this step's calls starts.
                self::sendSteer($parent, ['steerId' => 'st_1', 'text' => self::STEER, 'interrupt' => false]);

                return new CompleteResponse(content: 'three calls', toolCalls: [
                    new ToolCall('a', 'counted', []),
                    new ToolCall('b', 'counted', []),
                    new ToolCall('c', 'counted', []),
                ]);
            },
        ]);
        $backend = EngineBackend::new($provider, 'm')->withoutHooks()->withTools([self::countingTool($ran)])->withMaxSteps(5);

        $transcript = [];
        $run = new \ReflectionMethod(EngineBackend::class, 'runTurn');
        $reply = $run->invokeArgs($backend, [[new UserMessage('go')], null, null, null, null, &$transcript, null, null, $inbox]);

        self::assertSame('heard: ' . self::STEER, $reply->content, 'the model read the steer at step 2');
        self::assertSame(3, $ran, 'every call of the step ran; none was skipped');

        $rows = array_values(array_filter(
            $provider->requests[1]->messages,
            static fn (TypedMessage $m): bool => !\SugarCraft\Code\Context\TurnContextBlock::isTurnContext($m),
        ));
        $last = $rows[array_key_last($rows)];
        self::assertSame(SocketSteerInbox::content(self::STEER), $last->content(), 'the steer is the newest row of step 2');
        $results = array_values(array_filter($rows, static fn (TypedMessage $m): bool => $m instanceof ToolResultMessage));
        self::assertCount(3, $results, 'after all three of step 1\'s results');
        foreach ($results as $result) {
            self::assertStringNotContainsString(TurnInbox::SKIPPED, $result->content(), 'no call reads as skipped');
        }
    }

    public function testTheCompositeReadsEveryMemberInOrder(): void
    {
        $one = self::fixed('one');
        $two = self::fixed('two');

        self::assertNull(CompositeTurnInbox::of(null, null));
        self::assertSame($one, CompositeTurnInbox::of(null, $one), 'one member is itself');

        $both = CompositeTurnInbox::of($one, null, $two);
        self::assertInstanceOf(CompositeTurnInbox::class, $both);
        self::assertTrue($both->interrupting());
        self::assertSame(['one', 'two'], array_map(static fn (TypedMessage $m): string => $m->content(), $both->drain(1)));
    }

    public function testTheTokenRefusesASteerOnceTheTurnIsStopping(): void
    {
        $token = new CancellationSource();
        self::assertNull($token->steer('   '), 'nothing to say');

        $id = $token->steer('a');
        self::assertIsString($id);
        self::assertSame([['steerId' => $id, 'text' => 'a', 'interrupt' => false]], $token->takeSteers());
        self::assertSame([], $token->takeSteers(), 'each handed out once');

        $token->cancelSoft();
        self::assertNull($token->steer('b'), 'a stopping turn has no next step to deliver at');
    }

    /**
     * A socket-backed {@see SocketSteerInbox}: the parent end to write steer
     * frames into, the inbox, and the frames the child wrote back.
     *
     * @return array{0: resource, 1: SocketSteerInbox, 2: \ArrayObject<int, array<string, mixed>>}
     */
    private function socketInbox(): array
    {
        $pair = \stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        \array_push($this->open, ...$pair);
        [$parent, $child] = $pair;
        /** @var \ArrayObject<int, array<string, mixed>> $written */
        $written = new \ArrayObject();
        $channel = ChildChannel::new(
            $child,
            static function (array $frame) use ($written): void {
                $written[] = $frame;
            },
            ForkChannelEofIsUnansweredTest::drain(),
        );

        return [$parent, SocketSteerInbox::new($channel), $written];
    }

    /**
     * @param resource             $parent
     * @param array<string, mixed> $steer
     */
    private static function sendSteer($parent, array $steer): void
    {
        $body = \serialize(['kind' => ChildChannel::STEER] + $steer);
        \fwrite($parent, \pack('N', \strlen($body)) . $body);
    }

    private static function countingTool(int &$ran): Tool
    {
        return new class ($ran) implements Tool {
            private int $ran;

            public function __construct(int &$ran)
            {
                $this->ran = &$ran;
            }

            public function name(): string
            {
                return 'counted';
            }

            public function description(): string
            {
                return 'counts its runs';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                $this->ran++;

                return new ToolResult(toolCallId: '', content: 'counted ok');
            }
        };
    }

    public static function message(): string
    {
        return self::STEER;
    }

    private static function fixed(string $text): TurnInbox
    {
        return new class ($text) implements TurnInbox {
            public function __construct(private readonly string $text)
            {
            }

            public function drain(int $step): array
            {
                return [new UserMessage($this->text)];
            }

            public function interrupting(): bool
            {
                return true;
            }
        };
    }

    /**
     * Calls the slow tool until a steering row reaches it, then answers what
     * it heard.
     */
    private static function provider(): ScriptedProvider
    {
        $step = 0;

        return new ScriptedProvider([
            static function (CompleteRequest $request) use (&$step): CompleteResponse {
                foreach ($request->messages as $m) {
                    if ($m instanceof UserMessage && str_starts_with($m->content(), SocketSteerInbox::PREFIX)) {
                        return new CompleteResponse(content: 'heard: ' . substr($m->content(), \strlen(SocketSteerInbox::PREFIX)));
                    }
                }
                $step++;

                return new CompleteResponse(content: "step {$step}", toolCalls: [new ToolCall("c{$step}", 'slow', ['n' => $step])]);
            },
        ]);
    }

    private static function backend(): EngineBackend
    {
        return EngineBackend::new(self::provider(), 'm')->withoutHooks()->withTools([self::slowTool(0.6)])->withMaxSteps(5);
    }

    private static function slowTool(float $seconds): Tool
    {
        return new class ($seconds) implements Tool {
            public function __construct(private float $seconds)
            {
            }

            public function name(): string
            {
                return 'slow';
            }

            public function description(): string
            {
                return 'takes a while';
            }

            public function inputSchema(): array
            {
                return ['type' => 'object', 'properties' => []];
            }

            public function execute(array $args): ToolResult
            {
                \usleep((int) ($this->seconds * 1_000_000));

                return new ToolResult(toolCallId: '', content: 'slow ok');
            }
        };
    }
}
