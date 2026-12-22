<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * The command catalogue is the web page's only list of commands, so it says
 * for each what the page does: run it on the server, do it itself, or tell the
 * reader what to do instead.
 */
final class CommandWebActionsTest extends TestCase
{
    use HomeSandboxTrait;

    private string $sandbox = '';

    private WireClient $client;

    private ?Dispatcher $dispatcher = null;

    protected function setUp(): void
    {
        $this->sandbox = \sys_get_temp_dir() . '/crush-cmdweb-' . \bin2hex(\random_bytes(6));
        \mkdir($this->sandbox . '/project', 0o700, true);
        $this->useHomeSandbox($this->sandbox . '/home');
        $store = new EnhancedSessionStore($this->sandbox . '/session.db');
        $store->createSession('s', 'p', 'm');
        $hub = SessionHub::new(WorkspaceContext::new(root: $this->sandbox . '/project', sessionStore: $store, backend: new EchoBackend()));
        $context = ServerContext::new($hub, ServerConfig::new($this->sandbox)->withRoot($this->sandbox . '/project'), 'cmd-web', Loop::get());
        $this->client = WireClient::open($this->dispatcher = Dispatcher::new($context), 'cmd-web-client');
        $this->client->hello();
    }

    protected function tearDown(): void
    {
        // Its timers are on the shared loop.
        $this->dispatcher?->stop('test over');
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->sandbox);
    }

    public function testARowSaysWhatThePageDoes(): void
    {
        $rows = $this->rows();

        self::assertSame('change-theme', $rows['theme']['action']);
        self::assertSame('read', $rows['theme']['scope'], 'a viewer may change how the page looks');
        self::assertSame('pick-model', $rows['model']['action'], 'the bare command; `/model <name>` runs on the server');
        self::assertSame('write', $rows['model']['scope']);
        self::assertStringContainsString('close this page', $rows['exit']['instead']);
        self::assertSame(['quit'], $rows['exit']['aliases']);
        self::assertSame('Switch theme', $rows['theme']['label']);
        self::assertArrayNotHasKey('action', $rows['status']);
        self::assertArrayNotHasKey('slash', $rows['theme']);
    }

    public function testAPaletteOnlyRowIsListedOnlyWhenThePageCanDoIt(): void
    {
        $rows = $this->rows();

        self::assertFalse($rows['close-other-tabs']['slash']);
        self::assertArrayNotHasKey('pane-dock-left', $rows);
    }

    public function testAnAliasRunsItsCommand(): void
    {
        self::assertNotSame([], $this->exec('tokens')['result']['rows']);
    }

    public function testACommandThatNeedsAScreenIsHandedBackWithWhatToDo(): void
    {
        $theme = $this->exec('theme', 'dracula')['error'];
        self::assertSame(['kind' => 'ui_only', 'command' => 'theme', 'action' => 'change-theme'], $theme['data']);

        $quit = $this->exec('quit')['error'];
        self::assertSame('exit', $quit['data']['command']);
        self::assertStringContainsString('close this page', $quit['data']['instead']);
    }

    public function testABareCommandWhoseAnswerIsAFormIsHandedBackToo(): void
    {
        self::assertSame('generate', $this->exec('generate')['error']['data']['action']);
    }

    /** `/exit now` is a message in the terminal; the server says so rather than the page repeating the rule. */
    public function testALineTheCommandDoesNotTakeIsNamedAsAPrompt(): void
    {
        foreach ([['exit', 'now'], ['keys', 'are missing on my keyboard']] as [$name, $args]) {
            self::assertSame('not_a_command', $this->exec($name, $args)['error']['data']['kind'], "/$name $args");
        }
        self::assertSame('ui_only', $this->exec('keys', 'reload')['error']['data']['kind']);
    }

    public function testAMistypedCommandIsRefusedWithTheNearestOne(): void
    {
        $refused = $this->client->request('session.send', ['sessionId' => 's', 'text' => '/modle gpt'])['error'];

        self::assertSame('refused', $refused['data']['kind']);
        self::assertStringContainsString('/model', $refused['message']);
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        return \array_column($this->client->call('command.list', ['sessionId' => 's'])['items'], null, 'name');
    }

    /** @return array<string, mixed> */
    private function exec(string $name, string $args = ''): array
    {
        return $this->client->request('command.exec', ['sessionId' => 's', 'name' => $name] + ($args === '' ? [] : ['args' => $args]));
    }
}
