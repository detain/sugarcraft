<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Commands;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\McpAuthCommand;
use SugarCraft\Code\MCP\McpAuthStore;
use SugarCraft\McpClient\OAuthClientRegistration;

// OAuthClientRegistration carries AuthEntry in the same file (project law).
require_once __DIR__ . '/../../../sugar-mcp-client/src/OAuthClientRegistration.php';

/**
 * E701: the in-chat `/mcp auth login` arm GUIDES and never runs. The loopback
 * flow needs the terminal for itself — printing a URL, waiting on a browser,
 * answering a local callback — and the TUI owns that terminal, so the chat
 * arm must reduce to "here is the shell command" and return immediately.
 *
 * These pins assert the door stays closed: no socket is bound, no HTTP is
 * asked for, nothing is stored. The MockHandler is deliberately EMPTY — any
 * wire call the arm dared to make would surface as a "queue is empty" error,
 * which is exactly the guarantee.
 *
 * @see \SugarCraft\McpClient\OAuthLoopbackFlow (where the flow actually lives)
 */
final class McpAuthLoginGuidanceTest extends TestCase
{
    private string $tempDir;
    private string $authFilePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/mcp_guidance_test_' . uniqid((string) getmypid(), true);
        mkdir($this->tempDir, 0700, true);
        $this->authFilePath = $this->tempDir . '/auth.json';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->tempDir)) {
            foreach ((array) glob($this->tempDir . '/*') as $file) {
                unlink((string) $file);
            }
            rmdir($this->tempDir);
        }
    }

    public function testLoginPrintsTheShellCommandAndReturnsZero(): void
    {
        ob_start();
        $rc = (new McpAuthCommand($this->store()))->execute(new Chat([]), ['login']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $rc, $output);
        self::assertStringContainsString('candy-code mcp auth login <server>', $output, 'the guidance names the exact shell form');
        self::assertStringContainsString('not a chat turn', $output, 'and says why in one breath');
        self::assertStringNotContainsString('http://127.0.0.1', $output, 'no flow ran — no loopback URL appears');
        // Byte-exact in English: the block is one catalogue paragraph since
        // audit 15b-14, and its margins are applied by TranscriptTable::indented().
        self::assertSame(
            "\n  Interactive login is a shell command, not a chat turn:\n\n"
            . "    candy-code mcp auth login <server> [token-url] [authorize-url] [registration-url]\n\n"
            . "  It runs the OAuth authorization-code flow with PKCE: your browser\n"
            . "  returns the code to a loopback listener in the shell, and the stored\n"
            . "  tokens are attached to matching http servers from the next launch.\n\n",
            $output,
        );
    }

    public function testLoginBindsNoSocketAndAsksForNoWireAndStoresNothing(): void
    {
        // parseMcpArgs strips the `auth` noun before execute() ever sees it,
        // so every chat routing — `/mcp login`, `/mcp auth login` — arrives
        // as exactly ['login']. The store is built on an EMPTY MockHandler:
        // any wire call the arm dared to make would throw "queue is empty"
        // before the assertion below is ever reached.
        ob_start();
        $rc = (new McpAuthCommand($this->store()))->execute(new Chat([]), ['login']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $rc);
        self::assertStringContainsString('candy-code mcp auth login', $output);
        self::assertFileDoesNotExist($this->authFilePath, 'guidance stores nothing');
    }

    public function testUnknownSubCommandStillRefusesAndListsTheRoster(): void
    {
        ob_start();
        $rc = (new McpAuthCommand($this->store()))->execute(new Chat([]), ['bogus']);
        $output = (string) ob_get_clean();

        self::assertSame(1, $rc, $output);
        self::assertStringContainsString("Unknown sub-command 'bogus'", $output);
        self::assertStringContainsString('Use: list, add, remove, login, reconnect', $output, 'the roster the error offers is the roster the match arms have');
        self::assertSame(
            "\n  ✗ Unknown sub-command 'bogus'. Use: list, add, remove, login, reconnect, enable, disable\n\n  Usage:\n"
            . "    mcp auth list                    — list registered servers\n"
            . "    mcp auth add <server> [reg-url] [token-url]  — store OAuth credentials for a server\n"
            . "    mcp auth remove <server>         — remove a server's credentials\n"
            . "    mcp auth login <server>          — print the shell command for interactive login\n"
            . "    /mcp reconnect                   — restart the declared servers, only while .mcp.json still matches launch\n"
            . "    /mcp enable <server> [--persist]   — lift this session's refusal of a declared server\n"
            . "    /mcp disable <server> [--persist]  — refuse a declared server's calls for this session\n\n",
            $output,
            'the English usage block, byte for byte (audit 15b-14 moved it into the catalogue; VIS-3b grew the fifth line; C-MCP-4.b grew the routing sixth and seventh)',
        );
    }

    private function store(): McpAuthStore
    {
        return new McpAuthStore(
            new OAuthClientRegistration(
                new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
                $this->authFilePath,
            ),
        );
    }
}
