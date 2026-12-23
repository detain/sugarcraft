<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeamsChannel;
use CandyCode\Bundles\MsTeams\Support\CredentialStore;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeGuardedHost;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeServe;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeTeamsApi;
use CandyCode\Bundles\MsTeams\Tests\Fixture\Members;
use CandyCode\Bundles\MsTeams\Tests\Support\FileCredentialWriter;
use CandyCode\Bundles\MsTeams\Tests\Support\Settle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Bridge\PeopleServeClient;
use SugarCraft\Plugins\Host\HostServices;
use SugarCraft\Plugins\PluginContext;

/** What has to be right before a bot with access control on starts, and that it starts nothing otherwise. */
final class AccessStartTest extends TestCase
{
    private const ON = [
        'enabled' => true,
        'authorizer' => ['type' => 'static', 'people' => []],
        'profiles' => ['reader' => ['tools' => ['Read']]],
        'assign' => [['grant' => 'role:reader', 'profile' => 'reader']],
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/access-start-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0o700, true);
        (new CredentialStore($this->dir . '/channels.json', new FileCredentialWriter($this->dir . '/channels.json')))
            ->writeMsteamsPairing('default', [], [], ['appId' => 'app-1', 'appPassword' => 'pw', 'tenantId' => Members::TENANT]);
    }

    protected function tearDown(): void
    {
        foreach ([...(\glob($this->dir . '/msteams/*') ?: []), $this->dir . '/channels.json'] as $file) {
            @\unlink($file);
        }
        @\rmdir($this->dir . '/msteams');
        @\rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $settings
     *
     * @return array{started: bool, log: string, guarded: bool}
     */
    private function start(array $settings, HostServices $host = new FakeGuardedHost()): array
    {
        $log = '';
        $channel = new MsTeamsChannel();
        $channel->start(PluginContext::for('candy-msteams', 'msteams', $this->dir, Loop::get(), static function (string $line) use (&$log): void {
            $log .= $line . "\n";
        }, $settings + ['enabled' => true], $this->dir, $host));
        $started = [
            'started' => $channel->faceNames() !== [],
            'guarded' => (new \ReflectionProperty($channel, 'serve'))->getValue($channel) instanceof PeopleServeClient,
        ];
        $channel->dispose();

        return $started + ['log' => $log];
    }

    public function testAWorkingSectionStartsTheBotWithEverythingGuarded(): void
    {
        $result = $this->start(['authorization' => self::ON]);

        self::assertTrue($result['started'], $result['log']);
        self::assertTrue($result['guarded']);
        self::assertFileExists($this->dir . '/msteams/account-pins.db');
        self::assertStringNotContainsString('unknown_setting', $result['log']);
        self::assertStringNotContainsString('approvals_open_roster', $result['log'], 'no roster decides any more');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function off(): iterable
    {
        yield 'no section' => [[]];
        yield 'a section that is off' => [['authorization' => ['enabled' => false] + self::ON]];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('off')]
    public function testWithoutItNothingIsGuardedAndNoPinsAreMade(array $settings): void
    {
        $result = $this->start($settings, new FakeServe(Loop::get()));

        self::assertTrue($result['started'], $result['log']);
        self::assertFalse($result['guarded']);
        self::assertFileDoesNotExist($this->dir . '/msteams/account-pins.db');
        self::assertStringContainsString('approvals_open_roster', $result['log']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> settings, and what the log names */
    public static function mistakes(): iterable
    {
        yield 'an unknown key' => [['authorization' => self::ON + ['cacheSecond' => 5]], 'cacheSecond'];
        yield 'a wrong value in a section that is off' => [['authorization' => ['enabled' => false, 'cacheSeconds' => 'long']], 'cacheSeconds'];
        yield 'a section that is no object' => [['authorization' => 'on'], 'access control'];
        yield 'an authorizer nobody has' => [['authorization' => ['authorizer' => ['type' => 'nonsense']] + self::ON], 'authorizer'];
        yield 'one session for all direct messages' => [['authorization' => self::ON, 'access' => ['dmScope' => 'main']], 'dmScope'];
        yield 'the same for one account' => [['authorization' => self::ON, 'accounts' => ['default' => ['dmScope' => 'main']]], 'dmScope'];
        yield 'a section for one account' => [['accounts' => ['second' => ['authorization' => self::ON]]], 'accounts.second.authorization'];
        yield 'a section among the rules for direct messages' => [['access' => ['authorization' => self::ON]], 'access.authorization'];
        yield 'a section under another name' => [['permissions' => self::ON], 'permissions'];
        yield 'only its profiles, under another name' => [['people' => ['profiles' => []]], 'people'];
        yield 'British spelling' => [['authorisation' => ['enabled' => true]], 'authorisation'];
        yield 'one letter too many' => [['authorizations' => false], 'authorizations'];
        yield 'one letter missing' => [['authorizaton' => null], 'authorizaton'];
        yield 'two letters swapped' => [['authorizaiton' => []], 'authorizaiton'];
        yield 'a capital' => [['Authorization' => self::ON], 'Authorization'];
        yield 'a slip beside a section that is right' => [['authorization' => self::ON, 'authorisation' => []], 'authorisation'];
        yield 'a section without a value' => [['authorization' => null], 'authorization.enabled'];
        yield 'one for one account that is off' => [['accounts' => ['second' => ['authorization' => ['enabled' => false]]]], 'accounts.second.authorization'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('mistakes')]
    public function testAMistakeStartsNothing(array $settings, string $named): void
    {
        $result = $this->start($settings);

        self::assertFalse($result['started']);
        self::assertStringContainsString('refusing to start', $result['log']);
        self::assertStringContainsString($named, $result['log']);
    }

    public function testStoppingTakesEverybodysRightsBack(): void
    {
        $api = new FakeTeamsApi(Loop::get());
        $api->listen();
        $api->setMember(Members::teamsId(Members::ALICE), Members::answer());
        $url = 'http://127.0.0.1:' . $api->port;
        $host = new FakeGuardedHost();
        $channel = new MsTeamsChannel();
        $channel->start(PluginContext::for('candy-msteams', 'msteams', $this->dir, Loop::get(), static function (): void {
        }, [
            'enabled' => true,
            'transport' => ['authBaseUrl' => $url, 'insecureLoopbackProxy' => true],
            'access' => ['dmPolicy' => 'directory'],
            'authorization' => ['authorizer' => ['type' => 'static', 'people' => [
                ['email' => 'alice@example.com', 'account' => '1', 'label' => 'Alice', 'grants' => ['role:reader']],
            ]]] + self::ON,
        ], $this->dir, $host));
        try {
            [$face] = (new \ReflectionProperty($channel, 'faces'))->getValue($channel);
            $face->handleActivity(Members::activity(Members::ALICE, $url, ['text' => 'hello']));
            self::assertTrue(Settle::await(Loop::get(), 5000, static fn (): bool => \count($host->calls) >= 3), \implode("\n", $host->calls));
            self::assertContains('authorize s1 1 Read', $host->calls);
        } finally {
            $channel->dispose();
            $api->stop();
        }

        self::assertContains('authorize s1 1 nothing', $host->calls);
    }

    public function testAHostThatCannotGuardSessionsStartsNothing(): void
    {
        $result = $this->start(['authorization' => self::ON], new FakeServe(Loop::get()));

        self::assertFalse($result['started']);
        self::assertStringContainsString('refusing to start', $result['log']);
    }

    public function testPinsThatCannotBeTrustedStartNothing(): void
    {
        \mkdir($this->dir . '/msteams', 0o700);
        \file_put_contents($this->dir . '/msteams/account-pins.db', '');
        \chmod($this->dir . '/msteams/account-pins.db', 0o666);
        $result = $this->start(['authorization' => self::ON]);

        self::assertFalse($result['started']);
        self::assertStringContainsString('refusing to start', $result['log']);
    }

    public function testWhatHasNoEffectIsSaid(): void
    {
        self::assertStringContainsString('approvers_not_used', $this->start(['authorization' => self::ON, 'approvals' => ['approvers' => ['x']]])['log']);
        self::assertStringContainsString('dm_policy_directory_without_access_control', $this->start(['access' => ['dmPolicy' => 'directory']])['log']);
        self::assertStringNotContainsString('dm_policy_', $this->start(['authorization' => self::ON, 'access' => ['dmPolicy' => 'directory']])['log']);
    }
}
