<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\AnswersServerRequests;
use SugarCraft\McpClient\AuthEntry;
use SugarCraft\McpClient\HttpMcpServer;
use SugarCraft\McpClient\McpTool;
use SugarCraft\McpClient\ServerRequestDesk;
use SugarCraft\McpClient\SseMcpServer;

/**
 * P3-7 S5 seam pins: the neutral desk, the bearer resolver, the advertised
 * capabilities default, the two-gate tool law, and the list_changed cache
 * drop — each the public behavior the moved transports owe their consumers,
 * pinned LIB-SIDE so the library ships its own contract proof.
 */
final class TransportSeamPinsTest extends TestCase
{
    private const SESSION = 's5-pins-session';

    /** @param array<array-key,mixed> $frames */
    private static function streamOf(array $frames): Response
    {
        $body = '';
        foreach ($frames as $frame) {
            $body .= 'data: ' . json_encode($frame, \JSON_THROW_ON_ERROR) . "\n\n";
        }

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    private static function initReply(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => self::SESSION], (string) json_encode([
            'jsonrpc' => '2.0', 'id' => 0,
            'result' => ['protocolVersion' => '2024-11-05', 'capabilities' => []],
        ]));
    }

    private static function toolsReply(int $id, string $toolName = 'echo'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'jsonrpc' => '2.0', 'id' => $id,
            'result' => ['tools' => [['name' => $toolName, 'inputSchema' => ['type' => 'object']]]],
        ]));
    }

    /** @param array<int,Response> $queue @param array<string,mixed> $history */
    private static function http(array $queue, array &$history, ?\Closure $bearerResolver = null, ?array $clientCapabilities = null): HttpMcpServer
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new HttpMcpServer(
            name: 's5-pins',
            url: 'https://example.invalid/mcp',
            headers: [],
            httpClient: new Client(['handler' => $stack]),
            bearerResolver: $bearerResolver,
            clientCapabilities: $clientCapabilities,
        );
    }

    public function testAToolsListChangedFrameDropsTheCachedRosterOverHttp(): void
    {
        $history = [];
        $server = self::http([
            self::initReply(),
            new Response(202),
            self::toolsReply(1),
            self::streamOf([
                ['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed'],
                ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => []]],
            ]),
        ], $history);
        $server->start();

        self::assertCount(1, $server->listTools(), 'the launch-frozen roster is cached before the server says it changed');

        $result = $server->callToolAnsweringRequests('echo', []);
        self::assertSame(['content' => []], $result);
        self::assertSame([], $server->listTools(), 'the announcement was swallowed — a server that says the roster changed must not leave the old cache answering schema lookups');
    }

    public function testAToolsListChangedFrameDropsTheCachedRosterOverSse(): void
    {
        $stack = HandlerStack::create(new MockHandler([]));
        $server = new SseMcpServer(
            name: 's5-sse-pins',
            url: 'https://example.invalid/sse',
            headers: [],
            httpClient: new Client(['handler' => $stack]),
        );

        $tools = new \ReflectionProperty(SseMcpServer::class, 'tools');
        $tool = McpTool::tryFromWireDefinition(['name' => 'echo', 'inputSchema' => ['type' => 'object']], 's5-sse-pins');
        self::assertNotNull($tool);
        $tools->setValue($server, [$tool]);

        $leg = new \ReflectionMethod(SseMcpServer::class, 'onInboundFrames');
        $leg->invoke($server, [['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']]);

        self::assertSame([], $server->listTools(), 'the SSE arm lost its twin of the tools-list_changed cache drop');
    }

    public function testTheBearerResolverSuppliesTheAuthorizationHeaderPerRequest(): void
    {
        $history = [];
        $server = self::http(
            [self::initReply(), new Response(202), self::toolsReply(1)],
            $history,
            static fn (string $url): ?AuthEntry => new AuthEntry(
                clientId: '', clientSecret: '', registrationAccessToken: '',
                accessToken: 's5-bearer-sentinel', refreshToken: '', expiresAt: null,
            ),
        );
        $server->start();

        $authorizations = [];
        foreach ($history as $exchange) {
            $authorizations[] = $exchange['request']->getHeaderLine('Authorization');
        }
        self::assertSame(
            ['Bearer s5-bearer-sentinel', 'Bearer s5-bearer-sentinel', 'Bearer s5-bearer-sentinel'],
            $authorizations,
            'the injected resolver no longer feeds the per-request bearer attach',
        );
    }

    public function testAnEmptyResolverAndTheDefaultCapabilitiesRideTheHandshake(): void
    {
        $history = [];
        $server = self::http([self::initReply(), new Response(202), self::toolsReply(1)], $history);
        $server->start();

        $initialize = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertFalse(
            $history[0]['request']->hasHeader('Authorization'),
            'without a resolver no bearer may ever be minted',
        );
        self::assertSame(
            ['roots' => ['listChanged' => false], 'elicitation' => []],
            $initialize['params']['capabilities'],
            'the default advertised capabilities drifted — the desk answers exactly these, and only these, by construction',
        );
        self::assertStringContainsString(
            '"elicitation":{}',
            (string) $history[0]['request']->getBody(),
            'the empty-object wire form is the SDK contract — a decoded [] proves nothing unless it was ENCODED as {}',
        );

        $customHistory = [];
        $custom = self::http(
            [self::initReply(), new Response(202), self::toolsReply(1)],
            $customHistory,
            clientCapabilities: ['sampling' => new \stdClass()],
        );
        $custom->start();
        $customInit = json_decode((string) $customHistory[0]['request']->getBody(), true);
        self::assertSame(
            ['sampling' => []],
            $customInit['params']['capabilities'],
            'an embedder-supplied capability map must ride verbatim — the default no longer applies once one is passed',
        );
    }

    public function testANeutralDeskAnswersAnElicitationRequestThroughTheTransport(): void
    {
        $desk = new class implements ServerRequestDesk {
            public function handler(): \Closure
            {
                return static fn (string $method, ?array $params, bool $isNotification): ?array => $isNotification
                    ? null
                    : ['result' => ['answered-by' => 'neutral-desk']];
            }
        };

        $history = [];
        $server = self::http([
            self::initReply(),
            new Response(202),
            self::toolsReply(1),
            self::streamOf([
                ['jsonrpc' => '2.0', 'id' => 'elicit-s5', 'method' => 'elicitation/create', 'params' => []],
                ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['content' => []]],
            ]),
            new Response(202),
        ], $history);
        $server->start();

        $result = $server->callToolAnsweringRequests('echo', [], null, $desk);
        self::assertSame(['content' => []], $result);

        $answer = json_decode((string) $history[4]['request']->getBody(), true);
        self::assertSame('elicit-s5', $answer['id'], 'the desk answer must go back under the server request id');
        self::assertSame(['answered-by' => 'neutral-desk'], $answer['result'], 'a desk that is not the product class stopped being answerable — the transports must speak ServerRequestDesk, not a host type');
    }

    public function testTheStreamableGateKeepsSchemalessRowsWhileTheStdioGateRefusesThem(): void
    {
        $lenient = McpTool::tryFromWireDefinition(['name' => 'get-sum'], 's5-family');
        self::assertNotNull($lenient, 'the streamable transports historically surface schema-less tools with an empty schema — the move kept that pinned shape');
        self::assertSame([], $lenient->inputSchema);

        self::assertNull(
            McpTool::tryFromArray(['name' => 'get-sum'], 's5-family'),
            'the stdio gate still refuses what it cannot call correctly — two gates, two families (see the McpTool docblock)',
        );

        self::assertNull(
            McpTool::tryFromWireDefinition(['name' => 'ok', 'inputSchema' => 'wrong'], 's5-family'),
            'the lenient gate is lenient about ABSENT members only — a present-but-wrong type was always refused',
        );
    }

    public function testTheProgressMethodConstantIsSharedByDeskAndTransport(): void
    {
        self::assertSame(
            'notifications/progress',
            AnswersServerRequests::PROGRESS_METHOD,
            'the wrapper and the desk bind to one literal — a drift here silently dead-ends every progress sink',
        );
        self::assertSame(-32601, AnswersServerRequests::METHOD_NOT_FOUND, 'the refusal code moved with the transports unchanged');
    }
}
