<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\StdioMcpServer;

/**
 * callTool()'s OPT-IN deadline. Unbounded stays the default (the no-blanket-timeout law); a
 * positive `$timeoutSeconds` abandons the wait, tells the server with
 * `notifications/cancelled`, and leaves the connection usable — the late
 * reply is skipped by the strict id match.
 */
final class CallToolDeadlineTest extends TestCase
{
    /** @var list<StdioMcpServer> */
    private array $live = [];

    private ?string $log = null;

    protected function tearDown(): void
    {
        foreach ($this->live as $server) {
            $server->stop();
        }

        $this->live = [];

        if ($this->log !== null) {
            @unlink($this->log);
        }
    }

    private function slowServer(): StdioMcpServer
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'mcp-deadline-');
        $server = new StdioMcpServer('slow', PHP_BINARY, [__DIR__ . '/Fixtures/slow_server.php', $this->log], startTimeoutSeconds: 10.0);
        $this->live[] = $server;
        $server->start();

        return $server;
    }

    public function testAnExpiredCallIsAbandonedCancelledAndTheConnectionStaysUsable(): void
    {
        $server = $this->slowServer();

        $started = microtime(true);
        $result = $server->callTool('sleep', ['seconds' => 2.0], null, 0.5);
        $elapsed = microtime(true) - $started;

        self::assertLessThan(1.8, $elapsed, 'the call must end at its deadline, not when the server answers');
        self::assertStringContainsString('timed out after 0.5s', (string) ($result['error'] ?? ''));

        // The next call queues behind the sleeping server, then must get ITS
        // answer — not the abandoned call's late "slept 2".
        $next = $server->callTool('sleep', ['seconds' => 0.1]);
        self::assertSame('slept 0.1', $next['content'][0]['text'] ?? null);

        $call = null;
        $cancel = null;
        foreach (file((string) $this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $message = json_decode($line, true);
            if (($message['method'] ?? null) === 'tools/call' && $call === null) {
                $call = $message;
            }
            if (($message['method'] ?? null) === 'notifications/cancelled') {
                $cancel = $message;
            }
        }

        self::assertNotNull($call, 'fixture: the call reached the server');
        self::assertNotNull($cancel, 'the server was never told the call was abandoned');
        self::assertArrayNotHasKey('id', $cancel, 'a cancellation is a notification');
        self::assertSame($call['id'], $cancel['params']['requestId'] ?? null, 'the notice must name the abandoned request');
    }

    public function testACallThatBeatsItsDeadlineAnswersNormally(): void
    {
        $result = $this->slowServer()->callTool('sleep', ['seconds' => 0.2], null, 5.0);

        self::assertSame('slept 0.2', $result['content'][0]['text'] ?? null);
    }

    /** @return iterable<string, array{?float}> */
    public static function unbounded(): iterable
    {
        yield 'null' => [null];
        yield 'infinite' => [INF];
        yield 'NaN' => [NAN];
    }

    /** @dataProvider unbounded */
    public function testAnythingButAPositiveFiniteNumberLeavesTheCallUnbounded(?float $timeout): void
    {
        $result = $this->slowServer()->callTool('sleep', ['seconds' => 0.3], null, $timeout);

        self::assertSame('slept 0.3', $result['content'][0]['text'] ?? null);
    }

    public static function refusedBounds(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-3.0];
    }

    /**
     * Finding 010: the class read the SAME input two diametric ways — the
     * constructor folds 0 into a 60 s default, the call door folded 0 into
     * "never". The door now refuses non-positive bounds outright; "no bound"
     * is spelled null. The README sentence carrying the law is pinned so a
     * doc drift re-opens the guessing game.
     *
     * @dataProvider refusedBounds
     */
    public function testAZeroOrNegativeBoundIsRefusedAtTheDoor(?float $timeout): void
    {
        $server = $this->slowServer();

        $refusal = null;
        try {
            $server->callTool('sleep', ['seconds' => 0.1], null, $timeout);
        } catch (\InvalidArgumentException $e) {
            $refusal = $e->getMessage();
        }
        // Capture, exit the try, assert after — harness law.
        self::assertIsString($refusal, 'a non-positive bound folded into a silently unbounded call');
        self::assertStringContainsString('positive', $refusal);

        // Refused at the door before any write: the session stays usable.
        self::assertSame('slept 0.1', $server->callTool('sleep', ['seconds' => 0.1])['content'][0]['text'] ?? null);

        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        self::assertStringContainsString('or non-finite value leaves the call unbounded', $readme);
        self::assertStringContainsString('and a negative are refused at the door', $readme);
    }

    /**
     * Posture pin (finding sugar-mcp-client-015, reviewed 2026-12-16, kept
     * WONT-FIX by design): callTool() carries NO wall-clock default while the
     * HTTP/SSE arms default to DEFAULT_TOOL_TIMEOUT_SECONDS. The divergence is
     * deliberate — a tool call is somebody's real work, bounded by child
     * liveness, and the bound is opt-in per call. Introducing an implicit
     * default timeout at the door (or quietly dropping the dated README
     * sentence that settles the question) turns this red.
     */
    public function testCallToolCarriesNoImplicitDefaultTimeout(): void
    {
        $parameters = (new \ReflectionMethod(StdioMcpServer::class, 'callTool'))->getParameters();

        self::assertSame('timeoutSeconds', $parameters[3]->getName(), 'the opt-in bound must stay the fourth parameter');
        self::assertTrue($parameters[3]->isDefaultValueAvailable());
        self::assertNull(
            $parameters[3]->getDefaultValue(),
            'callTool() gained an implicit default timeout — the no-wall-clock-kill posture is deliberate (README, 2026-12-16)',
        );

        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        self::assertStringContainsString('WONT-FIX (design posture)', $readme, 'the dated posture verdict must stay published');
        self::assertStringContainsString('reviewed 2026-12-16', $readme);
    }

    public function testTheDeadlineAndTheWaitBeatCompose(): void
    {
        $beats = 0;
        $result = $this->slowServer()->callTool('sleep', ['seconds' => 3.0], static function () use (&$beats): void {
            $beats++;
        }, 1.2);

        self::assertArrayHasKey('error', $result);
        self::assertGreaterThan(0, $beats);
    }
}
