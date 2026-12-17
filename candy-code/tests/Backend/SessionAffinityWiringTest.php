<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\CustomProvider;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Providers\SglangProvider;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Step 0.13-a: the session-affinity header is WIRED, request-scoped.
 *
 * The chain under test, one link per test: Chat stamps its current session
 * onto the engine per dispatch; the engine puts it on the turn's App, so the
 * hook chain stops receiving `sessionId: ''`; Runtime copies it onto every
 * CompleteRequest; and the two SessionAffinity providers hash the REQUEST's
 * id into the header, ahead of any id they were constructed with.
 */
final class SessionAffinityWiringTest extends TestCase
{
    private const WIRE_BODY = '{"choices":[{"message":{"content":"ok"}}],"usage":{"total_tokens":1}}';

    private const WIRE_STREAM = 'data: {"choices":[{"delta":{"content":"ok"}}]}' . "\n"
        . 'data: {"choices":[{"delta":{},"finish_reason":"stop"}]}' . "\n"
        . 'data: [DONE]' . "\n";

    /** @var list<array<string, mixed>> */
    private array $wire = [];

    public function testTheRequestSessionWinsOverTheConstructorIdOnBothSglangCompletionSites(): void
    {
        $sglang = new SglangProvider('https://gw.example', 'MiniMax-M2.7', null, $this->recordingClient([self::WIRE_BODY, self::WIRE_STREAM, self::WIRE_BODY]), null, null, [], 'ctor-session');

        $sglang->complete($this->requestFor('req-session'));
        iterator_to_array($sglang->completeStream($this->requestFor('req-session')), false);
        $sglang->complete($this->requestFor(null));

        $this->assertSame([hash('sha256', 'req-session')], $this->wire[0]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', 'req-session')], $this->wire[1]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', 'ctor-session')], $this->wire[2]['request']->getHeader('X-CandyCode-Session'), 'a request naming no session falls back to the constructor id');
    }

    public function testTheRequestSessionWinsOnBothCustomCompletionSitesAndNoSessionSendsNoHeader(): void
    {
        $custom = new CustomProvider('custom', 'https://gw.example', 'some-model', null, $this->recordingClient([self::WIRE_BODY, self::WIRE_STREAM, self::WIRE_BODY]), true, true, null);

        $custom->complete($this->requestFor('req-session'));
        iterator_to_array($custom->completeStream($this->requestFor('req-session')), false);
        $custom->complete($this->requestFor(''));

        $this->assertSame([hash('sha256', 'req-session')], $this->wire[0]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', 'req-session')], $this->wire[1]['request']->getHeader('X-CandyCode-Session'));
        $this->assertFalse($this->wire[2]['request']->hasHeader('X-CandyCode-Session'), 'a blank session is no session');
    }

    public function testAnAffinityKeyIsHashedInsteadOfTheSessionOnBothProvidersAndBlankFallsBack(): void
    {
        $sglang = new SglangProvider('https://gw.example', 'MiniMax-M2.7', null, $this->recordingClient([self::WIRE_BODY, self::WIRE_STREAM, self::WIRE_BODY]), null, null, [], 'ctor-session');
        $keyed = new CompleteRequest(model: 'm', messages: [new UserMessage('hi')], sessionId: 'parent', affinityKey: "parent\0agent-1");

        $sglang->complete($keyed);
        iterator_to_array($sglang->completeStream($keyed), false);
        $sglang->complete(new CompleteRequest(model: 'm', messages: [new UserMessage('hi')], sessionId: 'parent', affinityKey: ''));

        $this->assertSame([hash('sha256', "parent\0agent-1")], $this->wire[0]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', "parent\0agent-1")], $this->wire[1]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', 'parent')], $this->wire[2]['request']->getHeader('X-CandyCode-Session'), 'a blank key falls back to the session');

        $custom = new CustomProvider('custom', 'https://gw.example', 'some-model', null, $this->recordingClient([self::WIRE_BODY, self::WIRE_STREAM]), true, true, null);
        $custom->complete($keyed);
        iterator_to_array($custom->completeStream($keyed), false);

        $this->assertSame([hash('sha256', "parent\0agent-1")], $this->wire[0]['request']->getHeader('X-CandyCode-Session'));
        $this->assertSame([hash('sha256', "parent\0agent-1")], $this->wire[1]['request']->getHeader('X-CandyCode-Session'));
    }

    public function testAnEngineAffinityKeyRidesEveryRequestWithoutTouchingTheSessionOrHooks(): void
    {
        $provider = $this->sessionRecordingProvider();
        $hookSessions = new \ArrayObject();
        $hooks = new HookManager(new HookRegistry());
        $hooks->register($this->sessionCapturingHook($hookSessions));

        EngineBackend::new($provider, 'm')
            ->withTools([$this->idleTool()])
            ->withHooks($hooks)
            ->withSessionId('sess-7')
            ->withAffinityKey('sess-7-child')
            ->complete([Message::user('go')]);

        $this->assertSame(['sess-7', 'sess-7'], $provider->sessions, 'the request still names the session');
        $this->assertSame(['sess-7-child', 'sess-7-child'], $provider->affinityKeys);
        $this->assertSame(['sess-7'], $hookSessions->getArrayCopy(), 'hooks still see the session, never the key');
    }

    public function testTheEngineStampsItsSessionOnEveryRequestAndEveryHookContext(): void
    {
        $provider = $this->sessionRecordingProvider();
        $hookSessions = new \ArrayObject();
        $hooks = new HookManager(new HookRegistry());
        $hooks->register($this->sessionCapturingHook($hookSessions));

        EngineBackend::new($provider, 'm')
            ->withTools([$this->idleTool()])
            ->withHooks($hooks)
            ->withSessionId('sess-7')
            ->complete([Message::user('go')]);

        $this->assertSame(['sess-7', 'sess-7'], $provider->sessions, 'both steps of the turn name the session');
        $this->assertSame([null, null], $provider->affinityKeys, 'a session\'s own turn sets no key, so the header hashes the session');
        $this->assertSame(['sess-7'], $hookSessions->getArrayCopy(), 'the engine-path hook chain sees the session, not an empty string');
    }

    public function testAnEngineWithNoSessionKeepsTheOldEmptyShape(): void
    {
        $provider = $this->sessionRecordingProvider();
        $hookSessions = new \ArrayObject();
        $hooks = new HookManager(new HookRegistry());
        $hooks->register($this->sessionCapturingHook($hookSessions));

        EngineBackend::new($provider, 'm')
            ->withTools([$this->idleTool()])
            ->withHooks($hooks)
            ->withSessionId('')
            ->complete([Message::user('go')]);

        $this->assertSame([null, null], $provider->sessions);
        $this->assertSame([''], $hookSessions->getArrayCopy());
    }

    public function testChatStampsItsCurrentSessionOnEachDispatchAndFollowsASwitch(): void
    {
        $shared = EngineBackend::new($this->sessionRecordingProvider(), 'wired');
        // C-SES-7.d: naming a fresh id on a chat that already carries history
        // re-derives the resume-cost arm — a cold, unpriced launch would HOLD
        // the Enter this test needs to observe. The guard is not this test's
        // subject; the stamping is, so disarm explicitly after each switch.
        $chat = $this->disarmResumeGuard(
            (new Chat(history: [Message::user('hello'), Message::assistant('hi')], backend: $shared))
                ->withCurrentSessionId('first-session')
        );

        $launched = $this->dispatchedEngine($this->submitDraft($chat, 'go'));
        $this->assertSame('first-session', $this->engineSession($launched));
        $this->assertNull($this->engineSession($shared), 'the shared backend is never stamped — the clone is per dispatch');

        $switched = $this->dispatchedEngine($this->submitDraft($this->disarmResumeGuard($chat->withCurrentSessionId('second-session')), 'again'));
        $this->assertSame('second-session', $this->engineSession($switched));
    }

    public function testAChatWithNoSessionDispatchesTheSharedBackendUntouched(): void
    {
        $shared = EngineBackend::new($this->sessionRecordingProvider(), 'wired');
        $chat = new Chat(history: [Message::user('hello'), Message::assistant('hi')], backend: $shared);

        $this->assertSame($shared, $this->dispatchedEngine($this->submitDraft($chat, 'go')));
    }

    private function requestFor(?string $sessionId): CompleteRequest
    {
        return new CompleteRequest(model: 'm', messages: [new UserMessage('hi')], sessionId: $sessionId);
    }

    /** @param list<string> $bodies */
    private function recordingClient(array $bodies): Client
    {
        $this->wire = [];
        $stack = HandlerStack::create(new MockHandler(array_map(static fn(string $b): Response => new Response(200, [], $b), $bodies)));
        $stack->push(Middleware::history($this->wire));

        return new Client(['base_uri' => 'https://gw.example/', 'handler' => $stack]);
    }

    /** @param \ArrayObject<int, string> $sink */
    private function sessionCapturingHook(\ArrayObject $sink): HookInterface
    {
        return new class ($sink) implements HookInterface {
            /** @param \ArrayObject<int, string> $sink */
            public function __construct(private \ArrayObject $sink) {}

            public function name(): string { return 'session-probe'; }
            public function event(): HookEvent { return HookEvent::PreToolUse; }
            public function matcher(): string { return 'Idle'; }

            public function execute(HookContext $context): HookResult
            {
                $this->sink[] = $context->sessionId;

                return HookResult::allow();
            }
        };
    }

    private function idleTool(): Tool
    {
        return new class implements Tool {
            public function name(): string { return 'Idle'; }
            public function description(): string { return 'does nothing'; }
            public function inputSchema(): array { return ['type' => 'object', 'properties' => []]; }

            public function execute(array $args): ToolResult
            {
                return new ToolResult(toolCallId: '', content: 'idle');
            }
        };
    }

    private function sessionRecordingProvider(): ProviderInterface
    {
        return new class implements ProviderInterface {
            /** @var list<?string> */
            public array $sessions = [];

            /** @var list<?string> */
            public array $affinityKeys = [];

            public function name(): string { return 'session-recorder'; }
            public function supportsStreaming(): bool { return false; }
            public function supportsFunctionCalling(): bool { return true; }
            public function supportsVision(): bool { return false; }
            public function supportsDocuments(): bool { return false; }
            public function supportsJsonSchema(): bool { return false; }
            public function contextWindow(): int { return 100_000; }
            public function costPer1kTokens(string $model, string $direction): float { return 0.0; }

            public function complete(CompleteRequest $request): CompleteResponse
            {
                $this->sessions[] = $request->sessionId;
                $this->affinityKeys[] = $request->affinityKey;

                return count($this->sessions) === 1
                    ? new CompleteResponse(content: 'working', toolCalls: [new ToolCall('call_1', 'Idle', [])])
                    : new CompleteResponse(content: 'done');
            }

            public function completeStream(CompleteRequest $request): \Generator
            {
                yield new CompleteResponse(content: '');
            }

            public function embeddings(EmbeddingsRequest $request): EmbeddingsResponse
            {
                return new EmbeddingsResponse([]);
            }
        };
    }

    /**
     * Un-arm the C-SES-7.d resume-cost guard on a clone whose session id was
     * just named (the wither re-derives the arm from the constructor shape).
     * Same reflection seam ResumeCostGuardTest drives the guard with.
     */
    private function disarmResumeGuard(Chat $chat): Chat
    {
        $method = new \ReflectionMethod(Chat::class, 'mutate');

        return $method->invoke($chat, ['resumeCostGuardArmed' => false]);
    }

    /** @return \Closure the command the submit produced */
    private function submitDraft(Chat $chat, string $draft): \Closure
    {
        foreach (mb_str_split($draft) as $char) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, $char));
        }
        [, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertInstanceOf(\Closure::class, $cmd, 'fixture: the submit must dispatch a turn');

        return $cmd;
    }

    /**
     * Walk the command's captured closures (breadth-first, reflection only —
     * nothing is invoked, so no fork and no provider call) to the
     * EngineBackend the dispatch was built around.
     */
    private function dispatchedEngine(\Closure $cmd): EngineBackend
    {
        $queue = [$cmd];
        while ($queue !== []) {
            $closure = array_shift($queue);
            foreach ((new \ReflectionFunction($closure))->getStaticVariables() as $name => $captured) {
                if ($name === 'backend' && $captured instanceof EngineBackend) {
                    return $captured;
                }
                if ($captured instanceof \Closure) {
                    $queue[] = $captured;
                } elseif (is_array($captured)) {
                    foreach ($captured as $item) {
                        if ($item instanceof \Closure) {
                            $queue[] = $item;
                        }
                    }
                }
            }
        }

        $this->fail('no EngineBackend was captured by the dispatched command');
    }

    private function engineSession(EngineBackend $engine): ?string
    {
        return (new \ReflectionProperty(EngineBackend::class, 'sessionId'))->getValue($engine);
    }
}
