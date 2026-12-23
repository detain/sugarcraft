<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\MCP\McpServer;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\McpClient\McpPromptProvider;

/** `/mcp__server__prompt` in a chat calls the server, so it is judged as a call of it. */
final class ChatMcpPromptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/cmp' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/project', 0o700, true);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->dir);
    }

    #[TestWith(['deny', 'mcp__my_5Fsrv__*', ChatApproval::Named, false])]
    #[TestWith(['deny', 'mcp__my_5Fsrv__re_5Fview', ChatApproval::Open, false])]
    #[TestWith(['ask', 'mcp__my_5Fsrv__*', ChatApproval::None, false])]
    #[TestWith(['ask', 'mcp__my_5Fsrv__*', ChatApproval::Open, true])]
    #[TestWith(['allow', 'mcp__my_5Fsrv__*', ChatApproval::None, true])]
    #[TestWith(['deny', 'mcp__my_5Fsrv__*', null, true])]
    public function testTheServerIsAskedOnlyForASenderWhoMayCallIt(string $action, string $rule, ?ChatApproval $approval, bool $asked): void
    {
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule($rule, PermissionAction::from($action))]);

        $host = $this->host($gate);

        $ticket = $host->submit('/mcp__my_5Fsrv__re_5Fview deployment', SubmitOptions::new()->withApproval($approval));
        $this->settle($host);

        self::assertSame($asked, $ticket->admitted !== TurnTicket::REFUSED);
        self::assertSame($asked, is_file($this->dir . '/asked'));
        $host->release();
    }

    private function settle(SessionHost $host): void
    {
        for ($i = 0; $i < 500 && $host->isBusy(); $i++) {
            Loop::get()->addTimer(0.02, static fn () => Loop::stop());
            Loop::run();
        }
        self::assertFalse($host->isBusy());
    }

    private function host(PermissionGate $gate): SessionHost
    {
        $server = new class($this->dir . '/asked') implements McpServer, McpPromptProvider {
            public function __construct(private readonly string $log)
            {
            }

            public function start(): void
            {
            }

            public function stop(): void
            {
            }

            public function listTools(): array
            {
                return [];
            }

            /** @return array<mixed> */
            public function callTool(string $toolName, array $args): array
            {
                return [];
            }

            /** @return list<array<mixed>> */
            public function listPrompts(): array
            {
                return [['name' => 're_view', 'arguments' => [['name' => 'target']]]];
            }

            /** @return array<mixed> */
            public function prompt(string $name, array $arguments = []): array
            {
                file_put_contents($this->log, $name . ' ' . implode(' ', $arguments) . "\n", \FILE_APPEND);

                return ['messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Review it.']]]];
            }
        };
        $client = new McpClient($this->dir . '/mcp.json', unrestricted: true);
        (new \ReflectionProperty(McpClient::class, 'servers'))->setValue($client, ['my_srv' => $server]);
        $answer = static fn (): CompleteResponse => new CompleteResponse(content: 'done');

        return SessionHost::new(
            's' . bin2hex(random_bytes(3)),
            WorkspaceContext::new(
                root: $this->dir . '/project',
                sessionStore: new EnhancedSessionStore($this->dir . '/session.db'),
                backend: EngineBackend::new(new ScriptedProvider([$answer, $answer]), 'm')->withPermissionGate($gate)->withTools([]),
                permissionGate: $gate,
            ),
            customCommands: [],
            mcpProvider: static fn (): McpClient => $client,
        );
    }
}
