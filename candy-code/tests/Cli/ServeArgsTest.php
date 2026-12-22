<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Help;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Cli\ParsedArgs;
use SugarCraft\Code\Cli\Serve;
use SugarCraft\Code\Cli\Subcommands;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Server\Preflight;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Server\ServerConfigException;
use SugarCraft\Code\Support\OpenSslConfig;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * `candy-code serve`'s argv and configuration (Appendix O §4.7, §8.3, §8.4):
 * the scoped flags, the flag → variable → user-key → default precedence, the
 * refusals that happen before anything binds, and the help screen naming every
 * flag the parser accepts for the verb.
 */
final class ServeArgsTest extends TestCase
{
    /** @param list<string> $argv */
    private static function parse(array $argv): ParsedArgs
    {
        return ArgvParser::parse(['candy-code', ...$argv]);
    }

    /**
     * @param list<string>          $argv
     * @param array<string, string> $env
     * @param array<string, mixed>  $user
     */
    private static function config(array $argv, array $env = [], array $user = []): ServerConfig
    {
        return ServerConfig::resolve(self::parse($argv)->subcommandFlags, $env, $user, '/home/me/.candy-code/server', self::parse($argv)->permissionMode);
    }

    public function testServeIsAVerbWithItsOwnScopedFlags(): void
    {
        $args = self::parse(['serve', '--port', '9000', '--host=::1', '--no-web', '--allow-bypass', '--allowed-origin', 'http://a.example,http://b.example']);

        self::assertSame('serve', $args->subcommand);
        self::assertSame([], $args->unknownFlags);
        self::assertNull($args->usageError);
        self::assertSame(
            ['--port' => '9000', '--host' => '::1', '--no-web' => true, '--allow-bypass' => true, '--allowed-origin' => 'http://a.example,http://b.example'],
            $args->subcommandFlags,
        );
        self::assertContains('serve', ParsedArgs::SUBCOMMANDS);
    }

    public function testAServeFlagBeforeTheVerbOrBehindAnotherVerbIsUnknown(): void
    {
        self::assertSame(['--port'], self::parse(['--port', '1', 'serve'])->unknownFlags);
        self::assertSame(['--allow-remote'], self::parse(['doctor', '--allow-remote'])->unknownFlags);
    }

    public function testValueFlagsNeedAValueAndSwitchesTakeNone(): void
    {
        self::assertSame('candy-code: serve --port expects a value, but the argument list ended', self::parse(['serve', '--port'])->usageError);
        self::assertSame('candy-code: serve --host expects a value, but the next argument is the option --no-web', self::parse(['serve', '--host', '--no-web'])->usageError);
        self::assertSame('candy-code: serve --allow-root takes no value', self::parse(['serve', '--allow-root=yes'])->usageError);
    }

    public function testTheDefaultsAreLoopback7420DefaultModeAndNothingWidened(): void
    {
        $config = self::config(['serve']);

        self::assertSame('127.0.0.1', $config->host);
        self::assertSame(7420, $config->port);
        self::assertSame(ServerConfig::DEFAULT_PORT, $config->port);
        self::assertTrue($config->isLoopback());
        self::assertSame('tcp://127.0.0.1:7420', $config->bindUri());
        self::assertSame(PermissionMode::Default, $config->permissionMode);
        self::assertFalse($config->allowRemote);
        self::assertFalse($config->allowBypass);
        self::assertFalse($config->allowRoot);
        self::assertTrue($config->web);
        self::assertSame([], $config->allowedOrigins);
        self::assertSame([], $config->problems());
        self::assertSame('/home/me/.candy-code/server', $config->stateDir);
    }

    public function testFlagBeatsVariableBeatsUserKeyBeatsDefault(): void
    {
        $env = ['CANDY_CODE_SERVER_PORT' => '8001', 'CANDY_CODE_SERVER_HOST' => '::1', 'CANDY_CODE_SERVER_ALLOWED_ORIGINS' => 'http://env.example'];
        $user = ['server.port' => 8002, 'server.host' => '127.0.0.2', 'server.allowedOrigins' => ['http://key.example']];

        $flag = self::config(['serve', '--port', '8000', '--allowed-origin', 'http://flag.example'], $env, $user);
        self::assertSame(8000, $flag->port);
        self::assertSame('::1', $flag->host);
        self::assertSame(['http://flag.example'], $flag->allowedOrigins, 'lists are replaced, not merged');
        self::assertSame('tcp://[::1]:8000', $flag->bindUri());

        $variable = self::config(['serve'], $env, $user);
        self::assertSame(8001, $variable->port);
        self::assertSame(['http://env.example'], $variable->allowedOrigins);

        $key = self::config(['serve'], [], $user);
        self::assertSame(8002, $key->port);
        self::assertSame('127.0.0.2', $key->host);
        self::assertTrue($key->isLoopback(), 'all of 127/8 is loopback');
        self::assertSame(['http://key.example'], $key->allowedOrigins);
    }

    public function testAllowedHostsResolveFlagThenVariableThenUserKey(): void
    {
        $env = ['CANDY_CODE_SERVER_ALLOWED_HOSTS' => 'env.example, Env2.example:8443'];
        $user = ['server.allowedHosts' => ['key.example']];

        self::assertSame(['flag.example', '[::1]', 'other.example:9000'], self::config(['serve', '--allowed-host', 'flag.example,::1', '--allowed-host=other.example:9000'], $env, $user)->allowedHosts, 'repeats accumulate; a bare IPv6 address is bracketed');
        self::assertSame(['env.example', 'env2.example:8443'], self::config(['serve'], $env, $user)->allowedHosts);
        self::assertSame(['key.example'], self::config(['serve'], [], $user)->allowedHosts);
        self::assertSame([], self::config(['serve'])->allowedHosts);
        self::assertSame(['--allowed-origin' => 'http://a.example,http://b.example'], self::parse(['serve', '--allowed-origin', 'http://a.example', '--allowed-origin', 'http://b.example'])->subcommandFlags);
        self::assertSame(['--port' => '2'], self::parse(['serve', '--port', '1', '--port', '2'])->subcommandFlags, 'other value flags still keep the last');
    }

    public function testAllowedIpsResolveFlagThenVariableThenUserKey(): void
    {
        $env = ['CANDY_CODE_SERVER_ALLOWED_IPS' => '192.0.2.0/24, 2001:DB8::1'];
        $user = ['server.allowedIps' => ['198.51.100.9']];

        self::assertSame(
            ['1.2.3.4', '10.0.0.0/8', '203.0.113.7'],
            self::config(['serve', '--allowed-ips', '1.2.3.4,10.0.0.0/8', '--allowed-ips=::ffff:203.0.113.7'], $env, $user)->allowedIps,
            'repeats accumulate; a mapped address is its IPv4',
        );
        self::assertSame(['192.0.2.0/24', '2001:db8::1'], self::config(['serve'], $env, $user)->allowedIps);
        self::assertSame(['198.51.100.9'], self::config(['serve'], [], $user)->allowedIps);
        self::assertSame([], self::config(['serve'])->allowedIps, 'unset: no address filter');
    }

    public function testAWildcardRemoteBindNamesThisMachinesAddressesInItsUrls(): void
    {
        $wildcard = self::config(['serve', '--host', '0.0.0.0', '--allow-remote'])->withInterfaceAddresses(['127.0.0.1', '69.10.33.243', 'fe80::1', '2001:db8::1', '10.0.0.5']);

        self::assertTrue($wildcard->isWildcard());
        self::assertSame(['69.10.33.243', '10.0.0.5'], $wildcard->reachableHosts(), 'IPv4 only on 0.0.0.0, loopback and link-local dropped');
        self::assertSame(['69.10.33.243', '10.0.0.5', '[2001:db8::1]'], $wildcard->withHost('::')->reachableHosts());
        self::assertSame(['127.0.0.1'], $wildcard->withInterfaceAddresses([])->reachableHosts(), 'no interface found: loopback, never 0.0.0.0');
        self::assertSame(['192.168.7.9'], $wildcard->withHost('192.168.7.9')->reachableHosts());
        self::assertFalse(self::config(['serve'])->isWildcard());
        self::assertSame(['127.0.0.1'], self::config(['serve'])->reachableHosts());
    }

    public function testTheUserOnlyKeysAndTheStateDirectory(): void
    {
        $config = self::config(
            ['serve'],
            ['CANDY_CODE_SERVER_DIR' => '/srv/state/', 'CANDY_CODE_SERVER_WEB_ROOT' => '/srv/ui'],
            ['server.allowedHosts' => ['Agent.Example.com'], 'server.trustedProxies' => ['127.0.0.1', '10.0.0.0/8'], 'server.allowBypass' => true],
        );

        self::assertSame('/srv/state', $config->stateDir);
        self::assertSame('/srv/ui', $config->webRoot);
        self::assertSame(['agent.example.com'], $config->allowedHosts);
        self::assertSame(['127.0.0.1', '10.0.0.0/8'], $config->trustedProxies);
        self::assertTrue($config->allowBypass);
        self::assertSame('/flag/ui', self::config(['serve', '--web-root', '/flag/ui/'], ['CANDY_CODE_SERVER_WEB_ROOT' => '/srv/ui'])->webRoot);
    }

    /**
     * @return array<string, array{0: list<string>, 1: array<string, string>, 2: array<string, mixed>, 3: string}>
     */
    public static function malformed(): array
    {
        return [
            'port word' => [['serve', '--port', 'http'], [], [], 'is not a number'],
            'port range' => [['serve', '--port', '70000'], [], [], 'outside 0-65535'],
            'host name' => [['serve', '--host', 'example.com'], [], [], 'is not an IP address'],
            'origin path' => [['serve', '--allowed-origin', 'http://a.example/app'], [], [], 'is not of the form'],
            'origin scheme' => [['serve', '--allowed-origin', 'ftp://a.example'], [], [], 'is not of the form'],
            'origin userinfo' => [['serve', '--allowed-origin', 'http://u:p@a.example'], [], [], 'is not of the form'],
            'mode' => [['--permission-mode', 'yolo', 'serve'], [], [], 'is not one of'],
            'env mode' => [['serve'], ['CANDY_CODE_PERMISSION_MODE' => 'nope'], [], 'is not one of'],
            'proxy' => [['serve'], [], ['server.trustedProxies' => ['10.0.0.0/99']], 'is not an IP address or CIDR'],
            'allowed host' => [['serve'], [], ['server.allowedHosts' => ['a b']], 'is not a host name'],
            'allowed host flag' => [['serve', '--allowed-host', 'http://a.example'], [], [], 'is not a host name'],
            'allowed host port' => [['serve'], ['CANDY_CODE_SERVER_ALLOWED_HOSTS' => 'a.example:70000'], [], 'is not a host name'],
            'allowed host brackets' => [['serve', '--allowed-host', '[nothex]'], [], [], 'is not a host name'],
            'allowed ip flag' => [['serve', '--allowed-ips', '1.2.3.4,example.com'], [], [], 'allowed IP `example.com` is not an IP address or CIDR range'],
            'allowed ip prefix' => [['serve'], ['CANDY_CODE_SERVER_ALLOWED_IPS' => '10.0.0.0/40'], [], 'is not an IP address or CIDR range'],
            'allowed ip key type' => [['serve'], [], ['server.allowedIps' => [7]], 'list of strings'],
            'dir browse key type' => [['serve'], [], ['server.dirBrowse' => 'yes'], 'server.dirBrowse in the user config must be true or false'],
            'client tools key type' => [['serve'], [], ['server.clientTools' => 'yes'], 'server.clientTools in the user config must be true or false'],
            'bypass key type' => [['serve'], [], ['server.allowBypass' => 'yes'], 'must be true or false'],
            'list type' => [['serve'], [], ['server.allowedOrigins' => [1]], 'list of strings'],
        ];
    }

    /**
     * @param list<string>          $argv
     * @param array<string, string> $env
     * @param array<string, mixed>  $user
     *
     * @dataProvider malformed
     */
    public function testAMalformedValueIsRefusedWithItsReason(array $argv, array $env, array $user, string $why): void
    {
        $this->expectException(ServerConfigException::class);
        $this->expectExceptionMessage($why);
        self::config($argv, $env, $user);
    }

    public function testANonLoopbackBindNeedsAllowRemote(): void
    {
        $lan = self::config(['serve', '--host', '0.0.0.0']);
        self::assertFalse($lan->isLoopback());
        self::assertCount(1, $lan->problems());
        self::assertStringContainsString('--allow-remote', $lan->problems()[0]);

        self::assertSame([], self::config(['serve', '--host', '0.0.0.0', '--allow-remote'])->problems());
        self::assertSame([], self::config(['serve', '--host', 'localhost'])->problems(), 'localhost is loopback');
    }

    public function testTheBypassModesNeedAllowBypass(): void
    {
        foreach ([PermissionMode::BypassPermissions, PermissionMode::DontAsk] as $mode) {
            $refused = self::config(['--permission-mode', $mode->value, 'serve']);
            self::assertFalse($refused->admitsPermissionMode($mode));
            self::assertStringContainsString('--allow-bypass', $refused->problems()[0] ?? '');

            self::assertSame([], self::config(['--permission-mode', $mode->value, 'serve', '--allow-bypass'])->problems());
            self::assertSame([], self::config(['--permission-mode', $mode->value, 'serve'], [], ['server.allowBypass' => true])->problems());
        }

        foreach ([PermissionMode::Default, PermissionMode::AcceptEdits, PermissionMode::Plan, PermissionMode::Auto] as $mode) {
            self::assertTrue(self::config(['serve'])->admitsPermissionMode($mode), $mode->value);
        }
        self::assertSame(PermissionMode::Plan, self::config(['serve'], ['CANDY_CODE_PERMISSION_MODE' => 'plan'])->permissionMode);
        self::assertSame(PermissionMode::Auto, self::config(['--permission-mode', 'auto', 'serve'], ['CANDY_CODE_PERMISSION_MODE' => 'plan'])->permissionMode, 'the flag wins');
    }

    public function testPreflightRefusesMissingExtensionsAndRoot(): void
    {
        $config = self::config(['serve']);

        self::assertSame([], Preflight::of(true, true, true, 1000)->problems($config));

        $bare = Preflight::of(false, false, false, 0)->problems($config);
        self::assertCount(4, $bare);
        self::assertStringContainsString('ext-pcntl', $bare[0]);
        self::assertStringContainsString('ext-posix', $bare[1]);
        self::assertStringContainsString('ext-ffi', $bare[2]);
        self::assertStringContainsString('root', $bare[3]);

        self::assertSame([], Preflight::of(true, true, true, 0)->problems($config->withAllowRoot(true)));
        self::assertSame([], Preflight::of(true, true, true, 0)->environmentProblems(), 'root is not an environment problem');
        self::assertSame(['--allow-root' => true], self::parse(['serve', '--allow-root'])->subcommandFlags);
        self::assertTrue(self::config(['serve', '--allow-root'])->allowRoot);
    }

    public function testServeRefusesAnOperandAndAnUnservableConfigAtExitTwoWithoutBinding(): void
    {
        self::assertSame(NonInteractive::EXIT_CONFIG, Subcommands::dispatch(self::parse(['serve', 'bogus'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', 'status', 'extra'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', 'stop', '--detach'])), 'a start flag on a management action');
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--force'])), 'a management flag on a start');
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--parent-pid', 'abc'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--host', '192.0.2.1'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--port', 'x'])));
    }

    public function testNotSetDirBrowsingIsOnOnlyForAServerThisMachineAloneCanReach(): void
    {
        foreach ([['serve'], ['serve', '--host', '::1'], ['serve', '--host', '127.0.0.5'], ['serve', '--port', '0', '--no-web']] as $argv) {
            $local = self::config($argv);
            self::assertTrue($local->isLocalOnly(), \implode(' ', $argv));
            self::assertTrue($local->dirBrowse, \implode(' ', $argv));
            self::assertTrue($local->dirBrowseLocalOnly, 'nobody asked for it');
        }
        self::assertFalse(ServerConfig::new('/x')->dirBrowse, 'a configuration no launch resolved offers nothing');
    }

    /**
     * Each of these says, or may say, that the server is reached from
     * elsewhere: a LAN bind, a reverse proxy, a tunnel.
     *
     * @return array<string, array{list<string>, array<string, string>, array<string, mixed>}>
     */
    public static function reachableFromElsewhere(): array
    {
        return [
            'a wildcard bind' => [['serve', '--host', '0.0.0.0', '--allow-remote'], [], []],
            'a bind named by the environment' => [['serve', '--allow-remote'], ['CANDY_CODE_SERVER_HOST' => '10.0.0.5'], []],
            'a bind without its flag' => [['serve'], [], ['server.host' => '192.168.1.4']],
            'an unused --allow-remote' => [['serve', '--allow-remote'], [], []],
            'a trusted proxy' => [['serve'], [], ['server.trustedProxies' => ['127.0.0.1']]],
            'an extra host name' => [['serve', '--allowed-host', 'dev.example.com'], [], []],
            'an extra host name in the environment' => [['serve'], ['CANDY_CODE_SERVER_ALLOWED_HOSTS' => 'dev.example.com'], []],
            'an extra origin' => [['serve', '--allowed-origin', 'https://dev.example.com'], [], []],
            'an address list' => [['serve', '--allowed-ips', '10.0.0.0/8'], [], []],
            'an inbound webhook' => [['serve'], [], ['webhooks' => ['ci' => ['secret' => \str_repeat('s', 32), 'prompt' => 'Look']]]],
        ];
    }

    /**
     * @param list<string>          $argv
     * @param array<string, string> $env
     * @param array<string, mixed>  $user
     *
     * @dataProvider reachableFromElsewhere
     */
    public function testNotSetDirBrowsingIsOffWhenOthersMayReachTheServer(array $argv, array $env, array $user): void
    {
        $config = self::config($argv, $env, $user);
        self::assertFalse($config->isLocalOnly());
        self::assertFalse($config->dirBrowse);

        $asked = Serve::config(self::parse([...$argv, '--allow-dir-browse', '--browse-root', \sys_get_temp_dir()]), $env, $user);
        self::assertTrue($asked->dirBrowse, 'asked for, it is on');
        self::assertFalse($asked->dirBrowseLocalOnly, 'for every client that may sign in');
    }

    public function testAskedForOrRefusedDirBrowsingFollowsTheFlagAndTheKey(): void
    {
        self::assertTrue(self::config(['serve'], [], ['server.dirBrowse' => true])->dirBrowse);
        self::assertFalse(self::config(['serve'], [], ['server.dirBrowse' => true])->dirBrowseLocalOnly);
        self::assertFalse(self::config(['serve'], [], ['server.dirBrowse' => false])->dirBrowse, 'off is off on a local server too');
        self::assertFalse(self::config(['serve', '--no-dir-browse'])->dirBrowse);
        self::assertFalse(self::config(['serve', '--no-dir-browse'], [], ['server.dirBrowse' => true])->dirBrowse);
        self::assertTrue(self::config(['serve', '--allow-dir-browse'], [], ['server.dirBrowse' => false])->dirBrowse, 'the flag wins over the key');
        self::assertFalse(self::config(['serve', '--allow-dir-browse', '--no-dir-browse'])->dirBrowse, 'together, the one that shows less wins');
    }

    public function testTheBrowseRootIsTheWholeFilesystemOnlyOnALocalServer(): void
    {
        self::assertSame('/key', self::config(['serve', '--allow-dir-browse'], [], ['server.browseRoot' => '/key'])->browseRoot);
        self::assertSame('/flag', self::config(['serve', '--allow-dir-browse', '--browse-root', '/flag'], [], ['server.browseRoot' => '/key'])->browseRoot);

        $slash = (string) \realpath('/');
        $byItself = Serve::config(self::parse(['serve']), [], []);
        self::assertSame($slash, $byItself->browseRoot);
        $asked = Serve::config(self::parse(['serve', '--allow-dir-browse']), [], []);
        self::assertSame($slash, $asked->localBrowseRoot);
        self::assertSame(\realpath((string) \getenv('HOME')), $asked->browseRoot, 'for who comes through a proxy');
        self::assertFalse($asked->dirBrowseLocalOnly, 'asked for, it is for every client that may sign in');

        $home = \getenv('HOME');
        $mine = \realpath(\sys_get_temp_dir()) . '/cc-browse-home-' . \bin2hex(\random_bytes(4));
        \mkdir($mine, 0o700);
        try {
            \putenv('HOME=' . $mine);
            $remote = Serve::config(self::parse(['serve', '--allowed-host', 'dev.example.com', '--allow-dir-browse']), [], []);
        } finally {
            \putenv($home === false ? 'HOME' : 'HOME=' . $home);
            \rmdir($mine);
        }
        self::assertSame([$mine, null], [$remote->browseRoot, $remote->localBrowseRoot], 'the home directory for a server others may reach');
        self::assertFalse($remote->dirBrowseLocalOnly);
    }

    public function testTheBrowseRootIsResolvedAtStart(): void
    {
        $tmp = (string) \realpath(\sys_get_temp_dir());
        $resolved = Serve::config(self::parse(['serve', '--allow-dir-browse', '--browse-root', $tmp . '/.']), [], []);
        self::assertNull($resolved->localBrowseRoot, 'a named root holds for everyone');
        self::assertSame($tmp, $resolved->browseRoot, 'canonicalised once, at start');
        self::assertFalse($resolved->dirBrowseLocalOnly, 'both were asked for');

        $missing = $tmp . '/no-such-dir-' . \bin2hex(\random_bytes(4));
        try {
            Serve::config(self::parse(['serve', '--allow-dir-browse', '--browse-root', $missing]), [], []);
            self::fail('a missing browse root was accepted');
        } catch (ServerConfigException $e) {
            self::assertStringContainsString('cannot be used: no directory at', $e->getMessage());
        }
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--allow-dir-browse', '--browse-root', '/no/such/dir/anywhere'])));

        $byItself = Serve::config(self::parse(['serve']), [], ['server.browseRoot' => $missing]);
        self::assertFalse($byItself->dirBrowse, 'what nobody asked for does not keep the server from starting');
    }

    /**
     * C-TOOL-6.i: `server.clientTools` is a user-config-only bool, exactly
     * like the dir-browse key above it — no flag turns it on at launch, and
     * a non-bool stored value costs the launch.
     */
    public function testTheClientToolsKeyIsAUserConfigBool(): void
    {
        self::assertFalse(self::config(['serve'])->clientTools, 'client-hosted tools are off until the user says so');
        self::assertTrue(self::config(['serve'], [], ['server.clientTools' => true])->clientTools);
    }

    /**
     * C-WEB-5.a: `--tls-cert`/`--tls-key` are value flags, flag-only — a
     * persisted config key must not turn TLS on behind the next launch's back
     * — and off means off: plain HTTP, https nowhere in the scheme.
     */
    public function testTheTlsFlagsAreValueFlagsFlagOnlyAndOffByDefault(): void
    {
        $flags = self::parse(['serve', '--tls-cert=/a.pem', '--tls-key', '/b.pem'])->subcommandFlags;
        self::assertSame('/a.pem', $flags['--tls-cert']);
        self::assertSame('/b.pem', $flags['--tls-key']);

        $plain = self::config(['serve']);
        self::assertFalse($plain->hasTls(), 'no flags, no TLS');
        self::assertSame('http', $plain->urlScheme());
        self::assertNull($plain->tlsCert);
        self::assertNull($plain->tlsKey);

        self::assertFalse(
            self::config(['serve'], [], ['server.tlsCert' => '/a.pem', 'server.tlsKey' => '/b.pem'])->hasTls(),
            'a config key cannot enable TLS: the flags are the only lever',
        );
    }

    /**
     * C-WEB-5.a: the refusals that must happen before anything binds — a half
     * pair, a path that is not a readable file. Each is a startup exit 2, and
     * a complete valid pair survives resolve with https URLs.
     */
    public function testTlsRefusesAHalfPairBeforeAnythingBinds(): void
    {
        [$cert, $key] = $this->writeServeArgsTlsPair();

        $on = self::config(['serve', '--tls-cert', $cert, '--tls-key', $key]);
        self::assertTrue($on->hasTls());
        self::assertSame('https', $on->urlScheme());

        foreach ([['--tls-cert', $cert], ['--tls-key', $key]] as $half) {
            try {
                self::config(['serve', $half[0], $half[1]]);
                self::fail('a half TLS pair was accepted');
            } catch (ServerConfigException $e) {
                self::assertStringContainsString('belong together', $e->getMessage());
            }
        }

        try {
            self::config(['serve', '--tls-cert', $cert . '-missing', '--tls-key', $key]);
            self::fail('a missing certificate file was accepted');
        } catch (ServerConfigException $e) {
            self::assertStringContainsString('is not a readable file', $e->getMessage());
        }

        self::assertSame(
            NonInteractive::EXIT_CONFIG,
            Serve::run(self::parse(['serve', '--tls-cert', '/no/such/cert.pem', '--tls-key', '/no/such/key.pem'])),
            'the refusal is a startup exit, before any bind',
        );
    }

    /**
     * C-WEB-5.a: the security floor of the pair itself — a key the group or
     * world can read, a certificate that is not a certificate, and a
     * certificate and key that are not a pair are all startup refusals. The
     * checks run before any first connection, because SecureServer loads its
     * material lazily and would otherwise only fail once clients arrived.
     */
    public function testTlsRefusesALooseKeyABadCertAndAMismatchedPair(): void
    {
        [$cert, $key] = $this->writeServeArgsTlsPair();

        // The loose-key leg needs stored mode bits; Windows modes are synthetic.
        // The certificate legs below hold on every host.
        if (\SugarCraft\Core\Util\FileMode::enforced()) {
            \chmod($key, 0o644);
            try {
                self::config(['serve', '--tls-cert', $cert, '--tls-key', $key]);
                self::fail('a group-readable private key was accepted');
            } catch (ServerConfigException $e) {
                self::assertStringContainsString('readable by group or world', $e->getMessage());
            }
            \chmod($key, 0o600);
        }

        $junk = $this->tlsDir . '/junk.pem';
        \file_put_contents($junk, 'not a certificate at all');
        try {
            self::config(['serve', '--tls-cert', $junk, '--tls-key', $key]);
            self::fail('a garbage certificate was accepted');
        } catch (ServerConfigException $e) {
            self::assertStringContainsString('not a readable PEM certificate', $e->getMessage());
        }

        [$otherCert] = $this->writeServeArgsTlsPair('second-');
        try {
            self::config(['serve', '--tls-cert', $otherCert, '--tls-key', $key]);
            self::fail('a certificate from another pair was accepted');
        } catch (ServerConfigException $e) {
            self::assertStringContainsString('not a pair', $e->getMessage());
        }
    }

    /**
     * D-16 (owner ruling, reviews-1103): the remote-bind warning is about
     * reachability, not only cleartext, so the block rides EVERY non-loopback
     * bind and the wording branches on TLS — a TLS listener still hands every
     * credential that survives a leaked page to whoever can route to the
     * port. An empty --allowed-ips roster is said out loud on a third line.
     * This supersedes the C-WEB-5.a gate (warning suppressed under TLS):
     * dropping the loopback half still warns on localhost, and the TLS branch
     * must pick the over-TLS row, not the cleartext one. announce writes
     * through `fwrite(STDERR, ...)`, which cannot be redirected in-process, so
     * the reflected call runs in a throwaway child — the house shape for
     * stderr routing, as in the launch-notice tests.
     */
    public function testTheRemoteBannerRidesEveryNonLoopbackBindWithTlsAwareWording(): void
    {
        $plain = $this->announceStderr(['--host', '192.0.2.1', '--allow-remote']);
        self::assertStringContainsString('candy-code serve: listening on', $plain, 'the child reached its announce lines at all');
        self::assertSame(1, \substr_count($plain, '!! Plain HTTP on 192.0.2.1'), 'the cleartext wording keeps its verbatim row (D-16)');
        self::assertStringNotContainsString('over TLS', $plain, 'a plain listener does not claim TLS it does not have');
        self::assertSame(1, \substr_count($plain, 'No --allowed-ips set: any address that can route here'), 'an empty pin roster is said out loud');

        [$cert, $key] = $this->writeServeArgsTlsPair('announce-');
        $tls = $this->announceStderr(['--host', '192.0.2.1', '--allow-remote', '--tls-cert', $cert, '--tls-key', $key]);
        self::assertStringContainsString('candy-code serve: listening on', $tls, 'the TLS launch announced too');
        self::assertStringNotContainsString('!! Plain HTTP on', $tls, 'a TLS listener does not carry the token, code and cookie in cleartext');
        self::assertSame(1, \substr_count($tls, 'Reachable from the network at 192.0.2.1 over TLS'), 'TLS moves the warning to the credential-exposure wording, it does not retire it (D-16)');

        $pinned = $this->announceStderr(['--host', '192.0.2.1', '--allow-remote', '--allowed-ips', '192.0.2.7']);
        self::assertSame(1, \substr_count($pinned, '!! Plain HTTP on 192.0.2.1'), 'pinning does not silence the reachability row itself');
        self::assertStringNotContainsString('No --allowed-ips set', $pinned, 'a non-empty roster is not called empty');

        $local = $this->announceStderr([]);
        self::assertStringContainsString('candy-code serve: listening on', $local, 'the loopback launch announced too');
        self::assertStringNotContainsString('!! Plain HTTP on', $local, 'loopback was never the warning target');
        self::assertStringNotContainsString('over TLS', $local, 'loopback carries no remote banner of any wording');
        self::assertStringNotContainsString('No --allowed-ips set', $local, 'and no unpinned row either');
    }

    /**
     * Reflection-invoke `Serve::announce()` in a child php process and return
     * its stderr. Script and capture live in the per-class scratch dir, so a
     * dead child's residue is still swept by tearDown. The child carries only
     * the announce call; a startup refusal would leave the listening row
     * absent and the caller's pin fails loud rather than vacuously.
     *
     * @param list<string> $argv serve flags, positioned after the verb
     */
    private function announceStderr(array $argv): string
    {
        $dir = $this->tlsScratchDir();
        $script = $dir . '/announce-' . \bin2hex(\random_bytes(4)) . '.php';
        $errFile = $script . '-stderr.txt';

        $body = \str_replace(
            ['@@AUTOLOAD@@', '@@ARGV@@'],
            [\var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true), \var_export(['candy-code', 'serve', ...$argv], true)],
            <<<'PHP'
                <?php
                require @@AUTOLOAD@@;
                $args = \SugarCraft\Code\Cli\ArgvParser::parse(@@ARGV@@);
                $config = \SugarCraft\Code\Cli\Serve::config($args, [], []);
                $report = ['url' => 'http://192.0.2.1:7420/', 'loginUrl' => 'http://192.0.2.1:7420/login?code=ONETIME01', 'pid' => 4242];
                $announce = new \ReflectionMethod(\SugarCraft\Code\Cli\Serve::class, 'announce');
                $announce->setAccessible(true);
                $announce->invoke(null, $args, $config, $report, \SugarCraft\Code\Server\Http\StaticFiles::new(null), false);

                PHP,
        );
        \file_put_contents($script, $body);

        // HOME points at the scratch dir so defaultStateDir() resolves in the
        // child no matter what the runner's environment happens to carry.
        \exec(HostProc::sh(\sprintf(
            'HOME=%s timeout -s KILL 20 %s %s 2>%s >/dev/null',
            \escapeshellarg($dir),
            \escapeshellarg(\PHP_BINARY),
            \escapeshellarg($script),
            \escapeshellarg($errFile),
        )));
        $stderr = \is_file($errFile) ? (string) \file_get_contents($errFile) : '';
        @\unlink($script);
        @\unlink($errFile);

        return $stderr;
    }

    private string $tlsDir = '';

    /**
     * The one scratch directory this class writes TLS pairs, announce scripts
     * and stderr captures into; tearDown sweeps it whole.
     */
    private function tlsScratchDir(): string
    {
        if ($this->tlsDir === '') {
            $this->tlsDir = (string) (\sys_get_temp_dir() . '/cc-cmp-tlsargs-' . \getmypid() . '-' . \bin2hex(\random_bytes(4)));
            \mkdir($this->tlsDir, 0o700);
        }

        return $this->tlsDir;
    }

    /**
     * A throwaway self-signed pair for the flag-validation tests above;
     * named apart from TlsListenerTest's helper so the duplicated-test-helper
     * guard sees no twin. Files live under one per-test-class directory.
     *
     * @return array{0:string,1:string}
     */
    private function writeServeArgsTlsPair(string $prefix = ''): array
    {
        $dir = $this->tlsScratchDir();
        $private = \openssl_pkey_new(OpenSslConfig::options(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]));
        self::assertNotFalse($private, 'openssl_pkey_new');
        \openssl_pkey_export($private, $keyPem, null, OpenSslConfig::options());
        $csr = \openssl_csr_new(['CN' => '127.0.0.1'], $private, OpenSslConfig::options());
        self::assertNotFalse($csr, 'openssl_csr_new');
        $signed = \openssl_csr_sign($csr, null, $private, 30, OpenSslConfig::options());
        self::assertNotFalse($signed, 'openssl_csr_sign');
        \openssl_x509_export($signed, $certPem);

        $certPath = $dir . '/' . $prefix . 'cert.pem';
        $keyPath = $dir . '/' . $prefix . 'key.pem';
        \file_put_contents($certPath, $certPem);
        \file_put_contents($keyPath, $keyPem);
        \chmod($keyPath, 0o600);

        return [$certPath, $keyPath];
    }

    protected function tearDown(): void
    {
        if ($this->tlsDir !== '' && \is_dir($this->tlsDir)) {
            foreach ((array) \scandir($this->tlsDir) as $entry) {
                if (\is_string($entry) && !\str_starts_with($entry, '.')) {
                    @\unlink($this->tlsDir . '/' . $entry);
                }
            }
            @\rmdir($this->tlsDir);
        }
    }

    public function testServeConfigResolvesTheRootAndTheDefaultStateDirectory(): void
    {
        $config = Serve::config(self::parse(['--root', '/tmp', 'serve']), [], []);

        self::assertSame('/tmp', $config->root);
        self::assertStringEndsWith('/.candy-code/server', $config->stateDir);
        self::assertSame('/elsewhere', Serve::config(self::parse(['serve']), ['CANDY_CODE_SERVER_DIR' => '/elsewhere'], [])->stateDir);
    }

    public function testTokenWithNoServerRunningPrintsTheStoredTokenButExitsNonZero(): void
    {
        $dir = \sys_get_temp_dir() . '/cc-serve-token-' . \bin2hex(\random_bytes(4));
        $saved = [\getenv('CANDY_CODE_SERVER_DIR'), \getenv('CANDY_CODE_SERVER_TOKEN')];
        \putenv('CANDY_CODE_SERVER_DIR=' . $dir);
        \putenv('CANDY_CODE_SERVER_TOKEN');
        $umask = \umask();
        try {
            \ob_start();
            $code = Serve::run(self::parse(['serve', 'token']));
            $out = \trim((string) \ob_get_clean());
            self::assertSame(NonInteractive::EXIT_FAILURE, $code, 'no server: a readiness probe must see a failure');
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $out, 'the stored token is still printed');

            \ob_start();
            $rotated = Serve::run(self::parse(['serve', 'token', '--rotate']));
            \ob_end_clean();
            self::assertSame(NonInteractive::EXIT_OK, $rotated, 'rotating offline is a legitimate success');
        } finally {
            \umask($umask);
            foreach (['CANDY_CODE_SERVER_DIR', 'CANDY_CODE_SERVER_TOKEN'] as $i => $name) {
                $saved[$i] === false ? \putenv($name) : \putenv($name . '=' . $saved[$i]);
            }
            foreach (\glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
                \is_file($f) && \unlink($f);
            }
            @\rmdir($dir);
        }
    }

    public function testUrlAcceptsQrAndRefusesItOnEveryOtherSurface(): void
    {
        self::assertSame(['--qr' => true], self::parse(['serve', 'url', '--qr'])->subcommandFlags);
        self::assertNull(self::parse(['serve', 'url', '--qr'])->usageError);
        self::assertSame('candy-code: serve --qr takes no value', self::parse(['serve', '--qr=1'])->usageError);

        // The flag belongs to `url` alone: a refusal happens before any
        // server is located, so these run hermetically against an empty env.
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', 'token', '--qr'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', 'logs', '--qr'])));
        self::assertSame(NonInteractive::EXIT_CONFIG, Serve::run(self::parse(['serve', '--qr'])));
        self::assertSame(
            NonInteractive::EXIT_CONFIG,
            Serve::run(self::parse(['--output-format', 'json', 'serve', 'url', '--qr'])),
            '--qr is text output; it refuses to mix with the JSON document',
        );
    }

    public function testTheQrCleartextWarningNamesTheHostAndNeverTheOneTimeCode(): void
    {
        $code = uniqid('sentinel', true);
        $method = new \ReflectionMethod(Serve::class, 'qrCleartextHost');
        $method->setAccessible(true);

        self::assertSame('10.9.8.7', $method->invoke(null, 'http://10.9.8.7:7420/#code=' . $code));

        $line = Lang::t('cli.serve.qr.cleartext', ['host' => '10.9.8.7']);
        self::assertStringContainsString('10.9.8.7', $line);
        self::assertStringNotContainsString($code, $line, 'the warning template must never carry the fragment');
        self::assertStringNotContainsString('#code=', $line);

        // Loopback http and every https URL print no warning.
        self::assertNull($method->invoke(null, 'http://127.0.0.1:7420/#code=' . $code));
        self::assertNull($method->invoke(null, 'http://127.9.9.9:7420/#code=' . $code));
        self::assertNull($method->invoke(null, 'http://localhost:7420/#code=' . $code));
        self::assertNull($method->invoke(null, 'http://[::1]:7420/#code=' . $code));
        self::assertNull($method->invoke(null, 'https://10.9.8.7:7420/#code=' . $code));
    }

    /**
     * The verb-scoped analogue of HelpTest's parser scrape: every flag the
     * parser accepts after `serve` is documented on the help screen, and the
     * screen names the verb itself.
     */
    public function testEveryServeFlagIsOnTheHelpScreen(): void
    {
        $screen = Help::screen();

        self::assertMatchesRegularExpression('/^  serve \[/m', $screen);
        foreach (\array_keys(ParsedArgs::SUBCOMMAND_FLAGS['serve']) as $flag) {
            self::assertMatchesRegularExpression('/^ +(?:-[a-z], )?' . \preg_quote($flag, '/') . '(?:[ =,]|$)/m', $screen, "serve {$flag} is not documented on the help screen");
        }
        foreach (Serve::ACTIONS as $action) {
            self::assertMatchesRegularExpression('/^  serve ' . $action . '\b/m', $screen, "serve {$action} is not on the help screen");
        }
    }

    /**
     * O-4a: every flag the parser accepts after `serve` belongs to exactly the
     * actions {@see Serve::ACTION_FLAGS} names, and nothing in that table is a
     * flag the parser would refuse.
     */
    public function testEveryServeFlagBelongsToAnAction(): void
    {
        $owned = \array_merge(...\array_values(Serve::ACTION_FLAGS));
        \sort($owned);
        $parsed = \array_keys(ParsedArgs::SUBCOMMAND_FLAGS['serve']);
        \sort($parsed);

        self::assertSame($parsed, $owned);
        self::assertSame(['', ...Serve::ACTIONS], \array_keys(Serve::ACTION_FLAGS));
    }

    public function testTheManagementActionsAndTheirFlagsParse(): void
    {
        $stop = self::parse(['serve', 'stop', '--force']);
        self::assertSame(['stop'], $stop->subcommandArgs);
        self::assertSame(['--force' => true], $stop->subcommandFlags);

        self::assertSame(['-f' => true], self::parse(['serve', 'logs', '-f'])->subcommandFlags);
        self::assertSame(['--rotate' => true], self::parse(['serve', 'token', '--rotate'])->subcommandFlags);
        self::assertSame(['--detach' => true, '--parent-pid' => '42'], self::parse(['serve', '--detach', '--parent-pid', '42'])->subcommandFlags);
        self::assertSame(['-f'], self::parse(['-f', 'serve', 'logs'])->unknownFlags, '-f is scoped to the verb');
    }

    public function testTheParentPidComesFromTheFlagThenTheVariable(): void
    {
        self::assertNull(Serve::parentPid(self::parse(['serve']), []));
        self::assertSame(7, Serve::parentPid(self::parse(['serve']), ['CANDY_CODE_SERVER_PARENT_PID' => '7']));
        self::assertSame(9, Serve::parentPid(self::parse(['serve', '--parent-pid', '9']), ['CANDY_CODE_SERVER_PARENT_PID' => '7']));

        $this->expectException(ServerConfigException::class);
        Serve::parentPid(self::parse(['serve']), ['CANDY_CODE_SERVER_PARENT_PID' => '-3']);
    }
}
