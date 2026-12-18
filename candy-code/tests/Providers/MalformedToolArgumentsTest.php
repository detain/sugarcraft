<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\CustomProvider;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Providers\SglangProvider;
use SugarCraft\Code\Providers\ToolCallParser\OpenAiArrayToolCallParser;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Audit 15a A11: a tool call whose `function.arguments` did not decode was
 * emitted with `[]` and nothing on it said so - CustomProvider silently
 * (`json_decode(...) ?? []`), SglangProvider with a UI warning only - so
 * Runtime ran the tool with no arguments and the model read a misleading
 * "missing parameter" error. Every provider path that EMITS such a call now
 * stamps {@see ToolCall::argumentsError()} on it; Runtime's refusal of it is
 * pinned in {@see \SugarCraft\Code\Tests\RuntimeMalformedToolArgumentsTest}.
 *
 * The §Q7/A4 flush still DROPS undecodable calls on an undeclared end; that
 * is not this file's subject and stays pinned in StreamedToolCallFlushTest.
 */
final class MalformedToolArgumentsTest extends TestCase
{
    /** The audit's payload: a JSON object cut off mid-string. */
    private const TRUNCATED = '{"path": "a';

    private string $logFile = '';

    /** @var string|false */
    private $previousErrorLog = false;

    protected function setUp(): void
    {
        // SglangProvider's RuntimeNoticeSink warnings land in error_log();
        // keep them out of the runner's stderr and readable here.
        $this->logFile = sys_get_temp_dir() . '/a11-malformed-' . uniqid('', true) . '.log';
        $this->previousErrorLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        @unlink($this->logFile);
    }

    /** @return array<string, array{string}> */
    public static function providers(): array
    {
        return ['sglang' => ['sglang'], 'custom' => ['custom']];
    }

    #[DataProvider('providers')]
    public function testAStreamedCallWithTruncatedArgumentsCarriesTheJsonError(string $kind): void
    {
        $body = self::frame(['tool_calls' => [[
            'index' => 0,
            'id' => 'c1',
            'type' => 'function',
            'function' => ['name' => 'Read', 'arguments' => self::TRUNCATED],
        ]]]) . self::frame([], 'tool_calls') . "data: [DONE]\n\n";

        $call = self::onlyCall($this->streamed($this->provider($kind, $body)));

        $this->assertSame('Read', $call->name());
        $this->assertSame([], $call->arguments());
        $this->assertNotNull($call->argumentsError(), 'the decode failure must ride on the call');
        $this->assertStringContainsString('not valid JSON', (string) $call->argumentsError());
        $this->assertStringContainsString(self::TRUNCATED, (string) $call->argumentsError());
    }

    #[DataProvider('providers')]
    public function testABatchCallWithTruncatedArgumentsCarriesTheJsonError(string $kind): void
    {
        $call = self::onlyCall([$this->provider($kind, self::batchBody(self::TRUNCATED))->complete(self::request())]);

        $this->assertSame([], $call->arguments());
        $this->assertStringContainsString('not valid JSON', (string) $call->argumentsError());
        $this->assertStringContainsString(self::TRUNCATED, (string) $call->argumentsError());
    }

    #[DataProvider('providers')]
    public function testABatchCallWithScalarArgumentsCarriesAnErrorInsteadOfRunningWithNone(string $kind): void
    {
        // Before A11 CustomProvider passed the decoded `12` straight into
        // ToolCall's `array` argument and threw a TypeError.
        $call = self::onlyCall([$this->provider($kind, self::batchBody('12'))->complete(self::request())]);

        $this->assertSame([], $call->arguments());
        $this->assertStringContainsString('decoded to int, not a JSON object', (string) $call->argumentsError());
    }

    /**
     * Two whole argument objects back to back — the sglang session's two
     * Memory saves run together — are two calls of that tool, batch and
     * streamed alike, not one call refused as broken JSON.
     */
    public function testSglangSplitsConcatenatedArgumentObjectsIntoOneCallEach(): void
    {
        $raw = '{"action":"save","content":"one"}{"action":"save","content":"two"}';
        $streamedBody = self::frame(['tool_calls' => [[
            'index' => 0,
            'id' => 'c1',
            'type' => 'function',
            'function' => ['name' => 'Memory', 'arguments' => $raw],
        ]]]) . self::frame([], 'tool_calls') . "data: [DONE]\n\n";

        // A stream that ends `stop` without declaring its calls complete
        // reaches the flush path, which splits the same way.
        $stoppedBody = self::frame(['tool_calls' => [[
            'index' => 0,
            'id' => 'c1',
            'type' => 'function',
            'function' => ['name' => 'Memory', 'arguments' => $raw],
        ]]]) . self::frame([], 'stop') . "data: [DONE]\n\n";

        foreach ([
            'batch' => [$this->provider('sglang', self::batchBody($raw, 'Memory'))->complete(self::request())],
            'streamed' => $this->streamed($this->provider('sglang', $streamedBody)),
            'streamed, stop end' => $this->streamed($this->provider('sglang', $stoppedBody)),
        ] as $path => $responses) {
            $calls = [];
            foreach ($responses as $response) {
                array_push($calls, ...($response->toolCalls ?? []));
            }

            $this->assertCount(2, $calls, $path);
            $this->assertSame(['c1', 'c1-2'], [$calls[0]->id(), $calls[1]->id()], $path);
            $this->assertSame(['Memory', 'Memory'], [$calls[0]->name(), $calls[1]->name()], $path);
            $this->assertSame(['action' => 'save', 'content' => 'two'], $calls[1]->arguments(), $path);
            $this->assertNull($calls[0]->argumentsError(), $path);
            $this->assertNull($calls[1]->argumentsError(), $path);
        }

        $this->assertNull(ToolCall::concatenatedObjects('{"a":1}'), 'one object is one call');
        $this->assertNull(ToolCall::concatenatedObjects('{"a":1} junk {"b":2}'), 'text between objects is not a split');
        $this->assertNull(ToolCall::concatenatedObjects('{"a":"}{"'), 'braces inside a string do not split');
        $this->assertSame([['a' => '}{'], ['b' => 2]], ToolCall::concatenatedObjects('{"a":"}{"} {"b":2}'));
        $this->assertSame(
            [['a' => ['x' => '"}']], ['b' => 1]],
            ToolCall::concatenatedObjects('{"a":{"x":"\\"}"}}{"b":1}'),
            'a nested object and an escaped quote before a brace stay inside the first call',
        );
        $this->assertNull(ToolCall::concatenatedObjects('{"a":1}{"b":'), 'a cut second object is no split');
        $this->assertNull(ToolCall::concatenatedObjects('{"a":1}[1]'), 'every piece must be an object');
    }

    /**
     * A run-together call that arrived with no id still splits into calls
     * that each have one of their own, so every result pairs with exactly one
     * call; the ids are derived from the arguments, so a replay agrees.
     */
    public function testASplitOfACallWithNoIdGivesEachPieceItsOwnId(): void
    {
        $raw = '{"action":"save"}{"action":"recall"}{"action":"save"}';
        $calls = ToolCall::fromWire(['id' => '', 'name' => 'Memory', 'rawArguments' => $raw]);
        $ids = array_map(static fn (ToolCall $call): string => $call->id(), $calls);

        $this->assertCount(3, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)), 'no two pieces share an id');
        $this->assertNotContains('', $ids);
        $this->assertSame($ids, array_map(static fn (ToolCall $call): string => $call->id(), ToolCall::fromWire(['id' => '', 'name' => 'Memory', 'rawArguments' => $raw])), 'a replay derives the same ids');
        $this->assertNotSame($ids[0], ToolCall::fromWire(['id' => '', 'name' => 'Memory', 'rawArguments' => '{"a":1}{"b":2}'])[0]->id(), 'another call\'s pieces do not collide');
    }

    /** A name carrying tool-call markup is flagged, so a reply of only such calls is re-asked. */
    public function testANameCarryingToolCallMarkupCarriesAnArgumentsError(): void
    {
        $call = self::onlyCall([$this->provider('sglang', self::batchBody('{}', "B\n\n<tool_call"))->complete(self::request())]);

        $this->assertStringContainsString('carries tool-call markup', (string) $call->argumentsError());
        $this->assertNull(ToolCall::nameErrorFor('mcp__git__status'));
    }

    #[DataProvider('providers')]
    public function testWellFormedAndZeroArgumentCallsCarryNoError(string $kind): void
    {
        foreach (['{"path":"a.php"}' => ['path' => 'a.php'], '' => [], '{}' => []] as $raw => $expected) {
            $call = self::onlyCall([$this->provider($kind, self::batchBody((string) $raw))->complete(self::request())]);

            $this->assertSame($expected, $call->arguments(), "payload '{$raw}'");
            $this->assertNull($call->argumentsError(), "payload '{$raw}' is a usable call");
        }
    }

    public function testSglangsWarningNoLongerSaysTheCallRunsWithNoArguments(): void
    {
        $this->provider('sglang', self::batchBody(self::TRUNCATED))->complete(self::request());

        $log = is_file($this->logFile) ? (string) file_get_contents($this->logFile) : '';
        $this->assertStringContainsString('the call is NOT executed', $log);
        $this->assertStringNotContainsString('executed with no arguments', $log);
    }

    public function testTheStandaloneOpenAiParserMarksTheCallWithOrWithoutAnInjectedDecoder(): void
    {
        $message = ['tool_calls' => [[
            'id' => 'c1',
            'function' => ['name' => 'Read', 'arguments' => self::TRUNCATED],
        ]]];

        foreach ([OpenAiArrayToolCallParser::new(), OpenAiArrayToolCallParser::new(SglangProvider::argumentDecoder())] as $parser) {
            $calls = $parser->parse($message);
            $this->assertNotNull($calls);
            $this->assertStringContainsString('not valid JSON', (string) $calls[0]->argumentsError());
        }
    }

    private static function frame(mixed $delta, ?string $finishReason = null): string
    {
        return 'data: ' . json_encode([
            'model' => 'some-model',
            'choices' => [['index' => 0, 'delta' => $delta, 'finish_reason' => $finishReason]],
        ]) . "\n\n";
    }

    private static function batchBody(string $arguments, string $name = 'Read'): string
    {
        return (string) json_encode([
            'choices' => [[
                'message' => [
                    'content' => '',
                    'tool_calls' => [[
                        'id' => 'c1',
                        'type' => 'function',
                        'function' => ['name' => $name, 'arguments' => $arguments],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['total_tokens' => 7],
        ]);
    }

    /**
     * StreamedToolCallFlushTest's helper, kept token-identical (the `$parser`
     * slot included) so the two copies cannot drift unseen.
     */
    private function provider(string $kind, string $body, mixed $parser = null): ProviderInterface
    {
        $client = $this->createMock(Client::class);
        $client->method('post')->willReturn(new Response(200, [], $body));

        return $kind === 'sglang'
            ? new SglangProvider('https://api.example.com', 'some-model', null, $client, $parser)
            : new CustomProvider('custom', 'https://api.example.com', 'some-model', null, $client, true, true);
    }

    private static function request(): CompleteRequest
    {
        return new CompleteRequest(model: 'some-model', messages: [new UserMessage('read a')]);
    }

    /**
     * @return list<CompleteResponse>
     */
    private function streamed(ProviderInterface $provider): array
    {
        return iterator_to_array($provider->completeStream(self::request()), false);
    }

    /**
     * @param list<CompleteResponse> $responses
     */
    private static function onlyCall(array $responses): ToolCall
    {
        $calls = [];
        foreach ($responses as $response) {
            foreach ($response->toolCalls ?? [] as $call) {
                $calls[] = $call;
            }
        }

        self::assertCount(1, $calls, 'exactly one call is emitted - A11 refuses it later, it is never dropped here');
        self::assertInstanceOf(ToolCall::class, $calls[0]);

        return $calls[0];
    }
}
