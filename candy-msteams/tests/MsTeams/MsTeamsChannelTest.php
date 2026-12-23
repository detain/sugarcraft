<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\Tests\Support\FileCredentialWriter;
use SugarCraft\Plugins\PluginContext;
use CandyCode\Bundles\MsTeams\MsTeams\Jwk;
use CandyCode\Bundles\MsTeams\MsTeamsChannel;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeGuardedHost;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeServe;
use CandyCode\Bundles\MsTeams\Support\CredentialStore;
use CandyCode\Bundles\MsTeams\Support\KnownSettings;
use CandyCode\Bundles\MsTeams\Support\RateLimiter;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use SugarCraft\Plugins\Bridge\HostServicesServeClient;
use SugarCraft\Plugins\Host\HostServices;

/**
 * Policy-door pins for the channel root, bundle-local (the marketplace
 * trust walk lives in candy-code's MsTeamsBundleWeldTest). The HOME
 * sandbox is the law here — every reader resolves through
 * $this->configDir() into the temp tree, so a developer's
 * real ~/.candy-code can neither turn these windows red nor receive
 * bundle state. Everything that must refuse BEFORE any crypto or platform
 * byte exists is owned by this file; the trust-door legs behind a verified
 * token (the activity parse door and the served-account door) ride here
 * too, on the local JWK fixture dance.
 */
final class MsTeamsChannelTest extends TestCase
{
    private string $homeRoot;

    private string $previousHome;

    private LoopInterface $loop;

    protected function setUp(): void
    {
        $this->previousHome = (string) (getenv('HOME') ?: '');
        // The sandbox HOME is the whole hermeticity story only if the
        // explicit server-dir override is dark too.
        putenv('CANDY_CODE_SERVER_DIR');
        $this->homeRoot = sys_get_temp_dir() . '/p3-chan-' . getmypid() . '-' . uniqid('', true);
        mkdir($this->homeRoot . '/.candy-code', 0o700, true);
        putenv('HOME=' . $this->homeRoot);
        $_SERVER['HOME'] = $this->homeRoot;
        $this->loop = Loop::get();
    }

    protected function tearDown(): void
    {
        putenv('HOME=' . $this->previousHome);
        $_SERVER['HOME'] = $this->previousHome;
        @unlink($this->homeRoot . '/.candy-code/config.json');
        @unlink($this->homeRoot . '/.candy-code/channels.json');
        @rmdir($this->homeRoot . '/.candy-code');
        @rmdir($this->homeRoot);
    }

    public function testADarkTreeStartsNothingAndTouchesNothing(): void
    {
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        self::assertSame(['channels.msteams: disabled posture, nothing started'], $lines);
        self::assertSame([], $channel->faceNames());
        self::assertDirectoryDoesNotExist($this->configDir() . '/msteams');

        $channel->dispose();
        $channel->dispose(); // idempotent by contract
        self::assertSame([], $channel->faceNames());
    }

    public function testAMultiTenantAuthorityNameRefusesToStartLoudly(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-common', 'appPassword' => 'common-secret', 'tenantId' => 'common',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        self::assertSame([], $channel->faceNames(), 'a non-GUID tenant boots no face');
        self::assertStringContainsString('refusing to start', \implode("\n", $lines));
        self::assertStringNotContainsString('common-secret', \implode("\n", $lines), 'the secret never reaches the log');
    }

    public function testAnUnusableAuthorityRefusesToStartLoudly(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-auth', 'appPassword' => 'auth-secret',
            'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'authTenant' => 'common',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $joined = \implode("\n", $lines);

        self::assertSame([], $channel->faceNames(), 'a bad authority boots no face');
        self::assertStringContainsString('authTenant', $joined);
        self::assertStringContainsString('refusing to start', $joined);
        self::assertStringNotContainsString('auth-secret', $joined, 'the secret never reaches the log');
    }

    public function testTheBotFrameworkAuthorityBootsAFaceAndKeepsTheTenantFloor(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-multi', 'appPassword' => 'multi-secret',
            'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'authTenant' => 'botframework.com',
        ]);

        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }));
        try {
            self::assertSame(['default'], $channel->faceNames(), 'a multi-tenant registration is a usable account');
            $faces = (new \ReflectionObject($channel))->getProperty('faces')->getValue($channel);
            $floor = (new \ReflectionObject($faces[0]))->getProperty('tenantId')->getValue($faces[0]);
            self::assertSame('0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', $floor, 'the floor stays the directory, never the authority');
        } finally {
            $channel->dispose();
        }
    }

    public function testAnEmptyTenantBootsNoFace(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-empty', 'appPassword' => 'empty-secret', 'tenantId' => '',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        self::assertSame([], $channel->faceNames());
        self::assertStringContainsString('no_usable_accounts', \implode("\n", $lines));
    }

    public function testABogusTransportOverrideRefusesToStartLoudly(): void
    {
        $this->writeUserConfig(['channels.msteams' => [
            'enabled' => true,
            'transport' => ['authBaseUrl' => 'http://evil.example'],
        ]]);

        $channel = new MsTeamsChannel();
        try {
            $channel->start($this->context(static function (string $line): void {
            }));
            self::fail('a plain-HTTP remote endpoint must refuse the start');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('must be https', $error->getMessage());
        }

        $channel->dispose();
        self::assertDirectoryDoesNotExist(
            $this->configDir() . '/msteams',
            'the endpoint parse precedes any state-directory creation',
        );
    }

    public function testTheWebhookDoorIsShutBeforeStart(): void
    {
        $channel = new MsTeamsChannel();
        $response = $channel->handleRequest(new ServerRequest('POST', 'https://h.test/channels/msteams/api/messages'));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString('channel_not_started', (string) $response->getBody());
    }

    public function testAnEnabledApprovalsDoorWithAnEmptyRosterAnnouncesItselfOnceAtBoot(): void
    {
        // msteams-08 CODE half: approvals default ON, roster default EMPTY
        // means any paired user in the ask's target conversation can answer.
        // The shipped default is the footgun; boot must say so once, loud,
        // content-free (account label only — never ids, never secrets).
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-open', 'appPassword' => 'open-roster-secret', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $joined = \implode("\n", $lines);

        self::assertSame(['default'], $channel->faceNames(), 'the sanity leg: the face booted');
        self::assertSame(1, \substr_count($joined, 'channels.msteams.approvals_open_roster'), 'exactly once per boot');
        self::assertStringNotContainsString('open-roster-secret', $joined, 'content-free');
        $channel->dispose();
    }

    /** They used to work inside an account's row only, and nothing said so. */
    public function testAmbientAndThreadContextWorkAtTheTopLevelAndPerAccount(): void
    {
        $faces = $this->bootTwoAccounts([
            'ambient' => ['enabled' => true, 'maxMessages' => 3],
            'threadContext' => ['enabled' => true],
            'accounts' => ['second' => ['ambient' => ['enabled' => false]]],
        ], $lines);

        self::assertSame(['enabled' => true, 'maxMessages' => 3], $faces['default']['ambient']);
        self::assertSame(['enabled' => true], $faces['default']['threadContext']);
        self::assertSame(['enabled' => false], $faces['second']['ambient'], 'an account still has the last word');
        self::assertSame(['enabled' => true], $faces['second']['threadContext']);
        self::assertStringNotContainsString('unknown_setting', $lines);
        self::assertSame(
            ['accounts.*.approvals.approvers', 'accounts.*.approvalRoster'],
            KnownSettings::unknownIn(['accounts' => ['work' => $faces['default']]]),
            'an account may set all a face is built from but who approves',
        );
    }

    /** Read per account, it would admit a person to pairing whom no answer to a tool ask is accepted from. */
    public function testAnAccountCannotChangeWhoApproves(): void
    {
        $row = ['approvalRoster' => ['value-one'], 'approvals' => ['approvers' => ['value-two'], 'enabled' => false, 'ttlMinutes' => 5]];
        $faces = $this->bootTwoAccounts(['approvals' => ['approvers' => ['jane']], 'accounts' => ['default' => $row, 'second' => $row]], $lines);

        foreach ($faces as $face) {
            self::assertSame(['jane'], $face['approvalRoster']);
            self::assertSame(['jane'], $face['approvals']['approvers']);
            self::assertSame(5, $face['approvals']['ttlMinutes'], 'the rest of the row still counts');
        }
        foreach (['approvalRoster', 'approvals.approvers', 'approvals.enabled'] as $name) {
            self::assertSame(1, \substr_count($lines, '"setting":"accounts.*.' . $name . '"'), $name);
        }
        self::assertStringNotContainsString('value-', $lines);

        $faces = $this->bootTwoAccounts(['accounts' => ['second' => $row]], $lines);
        self::assertSame([], $faces['second']['approvalRoster']);
        self::assertSame(2, \substr_count($lines, 'channels.msteams.approvals_open_roster'), 'the roster is open for both, whatever the row says');
    }

    public function testASettingNothingReadsIsNamedOnceAtStart(): void
    {
        $this->bootTwoAccounts([
            'ambiant' => ['enabled' => 'value-one'],
            'access' => ['allowForm' => ['value-two']],
            'accounts' => ['second' => ['groupPolicey' => 'value-three']],
        ], $lines);

        foreach (['ambiant', 'access.allowForm', 'accounts.*.groupPolicey'] as $name) {
            self::assertSame(1, \substr_count($lines, '"setting":"' . $name . '"'), $name);
        }
        self::assertSame(3, \substr_count($lines, 'channels.msteams.unknown_setting'));
        self::assertStringNotContainsString('value-', $lines, 'what it was set to stays out of the log');
    }

    /**
     * Boot the accounts `default` and `second` over $settings.
     *
     * @param array<string,mixed> $settings
     * @return array<string, array<string,mixed>> account → what its face was built from
     */
    private function bootTwoAccounts(array $settings, ?string &$lines): array
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true] + $settings]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        foreach (['default', 'second'] as $account) {
            $store->writeMsteamsPairing($account, [], [], [
                'appId' => 'app-' . $account, 'appPassword' => 'secret-' . $account, 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
            ]);
        }
        $lines = '';
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines .= $line . "\n";
        }));
        $built = [];
        foreach ((new \ReflectionProperty($channel, 'faces'))->getValue($channel) as $face) {
            $built[$face->accountName()] = (new \ReflectionProperty($face, 'cfg'))->getValue($face);
        }
        $channel->dispose();
        self::assertSame(['default', 'second'], \array_keys($built));

        return $built;
    }

    public function testANamedApproverRosterAndTheDisabledDoorBothBootQuietly(): void
    {
        foreach ([['approvers' => ['u1']], ['enabled' => false]] as $arm => $approvals) {
            $this->writeUserConfig(['channels.msteams' => ['enabled' => true, 'approvals' => $approvals]]);
            $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
            $store->writeMsteamsPairing('default', [], [], [
                'appId' => 'app-quiet-' . $arm, 'appPassword' => 'quiet-secret', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
            ]);

            $lines = [];
            $channel = new MsTeamsChannel();
            $channel->start($this->context(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }));
            $channel->dispose();

            self::assertSame(
                0,
                \substr_count(\implode("\n", $lines), 'approvals_open_roster'),
                'arm ' . $arm . ': roster named or door closed, nothing to warn',
            );
        }
    }

    /**
     * The four spellings the dmPolicy ladder compares, plus the shapes that
     * are not one of them. `permission` is the archetype of the bug
     * (candy-msteams-030): a word that READS like a policy, is not one, and
     * used to fall silently into the ladder's `!== 'pairing'` arm and be
     * honoured as `allowlist` — the operator's intent lost without a word.
     *
     * @return array<string, array{0: string, 1: string, 2: int}>
     */
    public static function dmPolicySpellings(): array
    {
        return [
            'pairing' => ['pairing', 'pairing', 0],
            'allowlist' => ['allowlist', 'allowlist', 0],
            'open' => ['open', 'open', 0],
            'disabled' => ['disabled', 'disabled', 0],
            'padded open' => [' open ', 'open', 0],
            'a typo' => ['permision', 'pairing', 1],
            'a word from another ladder' => ['permission', 'pairing', 1],
            'empty' => ['', 'pairing', 1],
        ];
    }

    #[DataProvider('dmPolicySpellings')]
    public function testTheDmPolicyIsCastOnceAtBootAndAnUnknownSpellingLouds(string $configured, string $effective, int $notes): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true, 'access' => ['dmPolicy' => $configured]]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-dmp-' . \substr(\md5($configured), 0, 8), 'appPassword' => 'dmp-secret',
            'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        try {
            self::assertSame(['default'], $channel->faceNames(), 'the sanity leg: the face booted');
            $faces = (new \ReflectionObject($channel))->getProperty('faces')->getValue($channel);
            $cfg = (new \ReflectionObject($faces[0]))->getProperty('cfg')->getValue($faces[0]);
            $joined = \implode("\n", $lines);

            self::assertSame(
                $effective,
                $cfg['dmPolicy'],
                \sprintf('"%s" must reach the ladder as "%s" — the comparison sites read the folded value', $configured, $effective),
            );
            self::assertSame(
                $notes,
                \substr_count($joined, 'channels.msteams.dm_policy_unknown'),
                \sprintf('"%s": an unreadable spelling says so exactly once, a good one says nothing', $configured),
            );
            self::assertStringNotContainsString('dmp-secret', $joined, 'the note is content-free but for the operator\'s own word');
        } finally {
            $channel->dispose();
        }
    }

    public function testAnAccountRowCannotSmuggleAnUnreadableDmPolicyPastTheFold(): void
    {
        // accounts.<id> rows override EVERYTHING the top-level access block
        // set, so a fold that ran before the override would leave this door
        // open: a good top-level `open` replaced by a word that is not a
        // policy at all.
        $this->writeUserConfig(['channels.msteams' => [
            'enabled' => true,
            'access' => ['dmPolicy' => 'open'],
            'accounts' => ['default' => ['dmPolicy' => 'everyone']],
        ]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-dmp-row', 'appPassword' => 'row-secret',
            'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        try {
            $faces = (new \ReflectionObject($channel))->getProperty('faces')->getValue($channel);
            $cfg = (new \ReflectionObject($faces[0]))->getProperty('cfg')->getValue($faces[0]);

            self::assertSame('pairing', $cfg['dmPolicy'], 'the row value is folded too');
            self::assertSame(1, \substr_count(\implode("\n", $lines), 'channels.msteams.dm_policy_unknown'), 'and the fold says so once');
        } finally {
            $channel->dispose();
        }
    }

    public function testAReadOnlyConfigTreeRefusesToBootWithOneCleanLine(): void
    {
        // msteams-20 leg 030: the boot-time state mkdir ran unguarded — a
        // read-only config tree emitted a raw PHP warning INTO the TUI frame
        // and died at the SQLite open. The cure: one clean refusal line and a
        // stopped boot. Skipped as root: mode bits do not bind the superuser.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores 0500 mode bits — the refusal cannot be provoked');
        }
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-fs', 'appPassword' => 'fs-secret', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);
        $configDir = $this->homeRoot . '/.candy-code';
        chmod($configDir, 0o500);

        $lines = [];
        try {
            $channel = new MsTeamsChannel();
            $channel->start($this->context(static function (string $line) use (&$lines): void {
                $lines[] = $line;
            }));
            $channel->dispose();
        } finally {
            chmod($configDir, 0o700);
        }
        $joined = \implode("\n", $lines);

        self::assertSame(1, \substr_count($joined, 'cannot create the state directory'), 'exactly one clean refusal line');
        self::assertStringNotContainsString('PHP Warning', $joined);
        self::assertSame([], $channel->faceNames(), 'a boot that cannot create state must stand up no face');
        self::assertFileDoesNotExist($configDir . '/msteams/sessions.db');
    }

    public function testADuplicateAppIdRefusesTheLaterTripleAndTheFirstKeepsItsValidator(): void
    {
        // msteams-20 leg 032: two accounts claiming one appId used to SILENTLY
        // overwrite the validator map — LAST-wins routing meant the earlier
        // account's face verified against the other account's Jwt. Fail loud
        // at boot: the duplicate is named once, gets no face, and the first
        // validator entry survives.
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-dup', 'appPassword' => 'dup-secret-first', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);
        $store->writeMsteamsPairing('second', [], [], [
            'appId' => 'app-dup', 'appPassword' => 'dup-secret-second', 'tenantId' => '1a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4e',
        ]);

        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));
        $joined = \implode("\n", $lines);

        self::assertSame(1, \substr_count($joined, 'channels.msteams.duplicate_appid_refused'), 'the clash names the refused account once at boot');
        self::assertStringContainsString('second', $joined, 'the LATER triple is the one refused');
        self::assertSame(['default'], $channel->faceNames(), 'only the first account stands up a face');

        $validators = (new \ReflectionObject($channel))->getProperty('validators')->getValue($channel);
        self::assertSame(['app-dup'], array_keys($validators), 'one validator for a shared appId');
        self::assertSame('default', $validators['app-dup']['account'], 'first-wins: the duplicate never rides over the established validator');
        $channel->dispose();
    }

    public function testEveryRefusalBeforeCryptoCostsTheLoudCodeNotTheQuietOne(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-chan', 'appPassword' => 'chan-secret', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);

        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }));
        self::assertSame(['default'], $channel->faceNames(), 'the store triple booted one face');

        $url = 'https://h.test/channels/msteams/api/messages';
        $wrongPath = $channel->handleRequest(new ServerRequest('POST', 'https://h.test/channels/msteams/some/other/path'));
        self::assertSame(404, $wrongPath->getStatusCode());
        self::assertStringContainsString('not_found', (string) $wrongPath->getBody());

        $getOnMount = $channel->handleRequest(new ServerRequest('GET', $url));
        self::assertSame(405, $getOnMount->getStatusCode(), 'the webhook answers POST only');

        $huge = new ServerRequest('POST', $url);
        $huge = $huge->withBody(\GuzzleHttp\Psr7\Utils::streamFor(str_repeat('x', 1_048_577)));
        $overCap = $channel->handleRequest($huge);
        self::assertSame(413, $overCap->getStatusCode(), 'the size cap is checked before any parse or compare');

        $noBearer = $channel->handleRequest(new ServerRequest('POST', $url));
        self::assertSame(401, $noBearer->getStatusCode());

        $garbageBearer = (new ServerRequest('POST', $url))
            ->withHeader('Authorization', 'Bearer not.a.token');
        $refused = $channel->handleRequest($garbageBearer);
        self::assertSame(401, $refused->getStatusCode());
        self::assertStringContainsString('unauthorized', (string) $refused->getBody());

        $channel->dispose();
        self::assertSame([], $channel->faceNames());
        // A started channel created its state dir; dispose must not delete
        // durable state (the bindings outlive the dial, docs/SPEC.md §9.1) — pin it.
        self::assertDirectoryExists($this->configDir() . '/msteams');
    }

    /**
     * MINOR-1 (p3msteams-r1): the activity parse door BEHIND a trusted
     * token. A body that decodes to anything short of a well-formed
     * Activity must cost a loud 400 before any face touches it — and the
     * polarity leg (a well-formed invoke under the SAME token) proves the
     * door refuses on body SHAPE, not on token presence.
     */
    public function testTheWebhookDoorShedsAFloodBeforeAnyRosterDial(): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile);
        try {
            $bearer = 'Bearer ' . self::signedToken(self::$fixturePem, 'app-p4b');
            $statuses = [];
            $shed = null;
            for ($i = 0; $i < 31; $i++) {
                $response = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
                $statuses[] = $response->getStatusCode();
                if ($i === 30) {
                    $shed = $response;
                }
            }

            self::assertSame(200, $statuses[0]);
            self::assertSame(429, $statuses[30], 'the 31st request inside the window is shed with 429');
            // The shed request's Retry-After rides the derivation, not a
            // literal: a bucket drained the instant before owes the full 2
            // seconds one token needs at 0.5/s (candy-msteams-019). The
            // slower-limiter leg below is where derivation discriminates
            // from a stamped constant.
            self::assertNotNull($shed);
            self::assertSame('2', $shed->getHeaderLine('Retry-After'));
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    /**
     * candy-msteams-019: the 429's Retry-After follows the bucket's own debt.
     * Under an injected slow limiter (capacity 2, refill 0.25/s) the shed
     * third request is one token short of a quarter-token-per-second refill —
     * an honest 4 seconds. A stamped '2' fails this pin.
     */
    public function testTheShedRequestAdvertisesTheBucketsOwnDebt(): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile);
        try {
            $bearer = 'Bearer ' . self::signedToken(self::$fixturePem, 'app-p4b');
            $limit = new \ReflectionProperty(MsTeamsChannel::class, 'webhookLimit');
            $limit->setAccessible(true);
            $limit->setValue($channel, new RateLimiter(2.0, 0.25));

            $first = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
            $second = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
            $third = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));

            self::assertSame(200, $first->getStatusCode());
            self::assertSame(200, $second->getStatusCode());
            self::assertSame(429, $third->getStatusCode());
            self::assertSame('4', $third->getHeaderLine('Retry-After'), 'one token short at 0.25/s waits 4 seconds, never a stamped 2');
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    public function testTheActivityParseDoorRefusesMalformedBodiesBehindATrustedToken(): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile);
        try {
            $bearer = 'Bearer ' . self::signedToken(self::$fixturePem, 'app-p4b');
            foreach (['not json at all', '[]', '{"from":{"id":"u-1"}}', '{"type":""}'] as $body) {
                $response = $channel->handleRequest(self::webhook($body, $bearer));
                self::assertSame(400, $response->getStatusCode(), $body);
                self::assertStringContainsString('bad_activity', (string) $response->getBody());
            }

            $accepted = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
            self::assertSame(200, $accepted->getStatusCode(), 'a well-formed activity is not refused by the parse door');
            self::assertStringNotContainsString('bad_activity', (string) $accepted->getBody());
            self::assertStringContainsString('"status":200', (string) $accepted->getBody());
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    /**
     * MINOR-1 (p3msteams-r1): the served-account door. The credential walk
     * can only match an account whose face is absent when validators and
     * faces drift (defense-in-depth guard) — the reflection swap below is
     * the deliberate drift. The pin: that request costs a loud 404, never
     * a silent drop or a 500 storm; the polarity leg restores the roster
     * and the SAME token+body pair walks through to its fast-ack.
     */
    public function testTheServedAccountDoorRefusesWhenTheMatchedCredentialHasNoFace(): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile);
        try {
            $faces = new \ReflectionProperty(MsTeamsChannel::class, 'faces');
            $faces->setAccessible(true);
            self::assertCount(1, $faces->getValue($channel), 'the store triple booted exactly one face');

            $served = $faces->getValue($channel);
            $faces->setValue($channel, []);
            $bearer = 'Bearer ' . self::signedToken(self::$fixturePem, 'app-p4b');
            $refused = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
            self::assertSame(404, $refused->getStatusCode());
            self::assertStringContainsString('account_not_served', (string) $refused->getBody());

            $faces->setValue($channel, $served);
            $accepted = $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer));
            self::assertSame(200, $accepted->getStatusCode(), 'the door is about the face roster, not the request');
            self::assertStringNotContainsString('account_not_served', (string) $accepted->getBody());
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    /**
     * The tenant id names the OAuth authority URL that react/http
     * failure prose embeds, and that prose travels through the safety
     * fence and the outbound deliver path — so it must ride the redaction
     * roster beside the app password. The pin reads the roster the LIVE
     * channel built (no hand-constructed TextSafety) and pushes a
     * token-failure-shaped line through it.
     */
    public function testTheTenantIdRidesTheRedactionRosterBesideTheAppPassword(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-p4b', 'appPassword' => 'p4b-secret', 'tenantId' => '1d2c3b4a-5f6e-4d7c-8b9a-0f1e2d3c4b5a',
        ]);

        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }));
        try {
            $safety = new \ReflectionProperty(MsTeamsChannel::class, 'safety');
            $safety->setAccessible(true);
            $roster = $safety->getValue($channel);
            self::assertInstanceOf(TextSafety::class, $roster, 'the started channel owns the live roster');

            $tokenFailure = 'msteams token exchange failed: POST https://login.microsoftonline.com/'
                . '1d2c3b4a-5f6e-4d7c-8b9a-0f1e2d3c4b5a/oauth2/v2/token returned 400 Bad Request (client_secret p4b-secret)';
            $red = $roster->outbound($tokenFailure);

            self::assertStringNotContainsString('1d2c3b4a-5f6e-4d7c-8b9a-0f1e2d3c4b5a', $red, 'the tenant id is a roster secret');
            self::assertStringNotContainsString('p4b-secret', $red, 'the app password already was');
            self::assertStringContainsString('[redacted]', $red);
        } finally {
            $channel->dispose();
        }
    }

    /**
     * PL-5d: the channel calls the serve through the host it is given, in process. Start
     * connects that host once and routes through a client over it. No discovery record is read.
     */
    public function testTheChannelConnectsTheInjectedHostOnceAndRoutesThroughIt(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-host', 'appPassword' => 'host-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $host = new FakeServe($this->loop);
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }, $host));

        try {
            $this->pump(50);
            self::assertSame(1, $host->helloSeen, 'the channel connects its host exactly once');

            $serve = new \ReflectionProperty(MsTeamsChannel::class, 'serve');
            $serve->setAccessible(true);
            self::assertInstanceOf(HostServicesServeClient::class, $serve->getValue($channel));
            $router = new \ReflectionProperty(MsTeamsChannel::class, 'router');
            $router->setAccessible(true);
            self::assertNotNull($router->getValue($channel));
        } finally {
            $channel->dispose();
        }
    }

    /**
     * A hello refused at boot is dialled again on the retry ladder, so the channel is not dead
     * until a serve restart (the pre-5d ServeBridge kept that ladder). The refusal lifts after the
     * first attempt; the second hello, 0.25 s later, lands and the channel says so.
     */
    public function testARefusedBootHelloIsRetriedUntilTheServeAnswers(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-retry', 'appPassword' => 'retry-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $host = new FakeServe($this->loop);
        $host->refuseHello = true;
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $host));

        try {
            $this->loop->addTimer(0.1, static function () use ($host): void {
                $host->refuseHello = false;
            });
            $this->pump(1500);

            self::assertGreaterThanOrEqual(2, $host->helloSeen, 'the refused hello is dialled again');
            $connected = false;
            $host->isConnected()->then(static function (bool $answer) use (&$connected): void {
                $connected = $answer;
            });
            self::assertTrue($connected, 'the retried hello lands');
            $log = implode("\n", $lines);
            self::assertStringContainsString('channels.msteams.serve_dial_failed', $log);
            self::assertStringContainsString('channels.msteams.serve_connected', $log);
            self::assertStringNotContainsString('channels.msteams.serve_giveup', $log);
        } finally {
            $channel->dispose();
        }
    }

    /**
     * STEP-15's second demanded pin — "reconnect retries bounded at 60". The give-up
     * arm in dialServe() is the one leg that stops the ladder, and README:477's
     * operator claim ("60 hellos in a row were refused, so the bundle stopped
     * redialling") rides on it; until now the marker appeared in tests only as the
     * negative assertion in the retry-until-answered test. Running the real ladder to
     * rung 60 would burn ~25 minutes of wall clock (the backoff caps at 30 s), so the
     * test walks the attempt counter to bound-1, cancels the armed retry and dials the
     * last rung directly: the assertions pin the arm's own behavior — the marker fires
     * once carrying the count, the counter stops at the bound, no timer outlives it,
     * and no further hello is attempted.
     */
    public function testTheDialLadderGivesUpAtSixtyRefusedHellos(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-giveup', 'appPassword' => 'giveup-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $host = new FakeServe($this->loop);
        $host->refuseHello = true; // nothing but the bound can end this ladder
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $host));
        $this->pump(50); // the boot hello is refused; the ladder arms its retry

        try {
            $bound = (new \ReflectionClass(MsTeamsChannel::class))->getConstant('DIAL_MAX_ATTEMPTS');
            self::assertSame(60, $bound, 'the README\'s 60-hellos claim is the bound the code carries');

            $attempts = new \ReflectionProperty(MsTeamsChannel::class, 'dialAttempts');
            $attempts->setAccessible(true);
            $attempts->setValue($channel, $bound - 1);
            $dialTimer = new \ReflectionProperty(MsTeamsChannel::class, 'dialTimer');
            $dialTimer->setAccessible(true);
            $armed = $dialTimer->getValue($channel);
            if ($armed !== null) {
                $this->loop->cancelTimer($armed);
                $dialTimer->setValue($channel, null);
            }

            $dial = new \ReflectionMethod(MsTeamsChannel::class, 'dialServe');
            $dial->setAccessible(true);
            $dial->invoke($channel); // rung 60: refused, so the give-up arm must take it
            $this->pump(50);

            $log = \implode("\n", $lines);
            self::assertSame(1, \substr_count($log, 'channels.msteams.serve_giveup'), 'the give-up fires exactly once');
            self::assertStringContainsString('"attempts":60', $log, 'the give-up names the bound it reached');
            self::assertSame($bound, $attempts->getValue($channel), 'the ladder stopped counting at the bound');
            self::assertNull($dialTimer->getValue($channel), 'no retry timer outlives the give-up');

            $hellos = $host->helloSeen;
            $this->pump(400);
            self::assertSame($hellos, $host->helloSeen, 'the give-up redials no more');
        } finally {
            $channel->dispose();
        }
    }
    /** STEP-15: a landed hello opens an episode that closes with exactly one serve_lost. */
    public function testADisposeAfterALandedHelloLogsOneServeLost(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-lostpair', 'appPassword' => 'lost-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $host = new FakeServe($this->loop);
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $host));
        $this->pump(50);

        try {
            self::assertStringContainsString('channels.msteams.serve_connected', implode("\n", $lines));
            $channel->dispose();

            self::assertSame(1, \substr_count(implode("\n", $lines), 'channels.msteams.serve_lost'));
            // STEP-15 r1 NIT-2: the single marker must name its cause, not just count it.
            self::assertStringContainsString('"reason":"disposed"', implode("\n", $lines));
            // A second dispose must not reprint the marker: the episode already closed.
            $channel->dispose();

            self::assertSame(1, \substr_count(implode("\n", $lines), 'channels.msteams.serve_lost'));
        } finally {
            $channel->dispose();
        }
    }

    /** STEP-15: an episode that never landed a hello closes with no serve_lost. */
    public function testADisposeBeforeTheHelloLandsLogsNoServeLost(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-nolost', 'appPassword' => 'nolost-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $host = new FakeServe($this->loop);
        $host->refuseHello = true;
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $host));
        $this->pump(50);

        try {
            $channel->dispose();
            $log = implode("\n", $lines);

            self::assertStringNotContainsString('channels.msteams.serve_lost', $log);
            self::assertStringNotContainsString('channels.msteams.serve_connected', $log);
        } finally {
            $channel->dispose();
        }
    }

    /**
     * STEP-15 r1 MINOR-1: dispose() landing while the boot hello is still in flight must not
     * print serve_connected when that hello settles afterwards. The channel is dead, the
     * episode never opened, and the marker would be unpaired — so the success arm carries the
     * same guard the refusal arm has. The held-dial host below makes the race observable.
     */
    public function testADisposeWhileTheHelloIsInFlightPrintsNoServeConnected(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-inflight', 'appPassword' => 'inflight-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $inner = new FakeServe($this->loop);
        // A host whose connect() hangs in the air: it settles only when the test says so, so
        // dispose() lands between the dial and the hello — the race the guard closes.
        $host = new class ($inner) implements HostServices {
            private \React\Promise\Deferred $pendingDial;

            public function __construct(private readonly FakeServe $inner)
            {
                $this->pendingDial = new \React\Promise\Deferred();
            }

            /** Let the held hello land as a success, as if the serve finally answered. */
            public function settleHello(): void
            {
                $this->inner->hello();
                $this->pendingDial->resolve(null);
            }

            public function connect(): \React\Promise\PromiseInterface
            {
                return $this->pendingDial->promise();
            }

            public function hello(): \React\Promise\PromiseInterface
            {
                return $this->inner->hello();
            }

            public function subscribeSession(string $sessionId, ?int $afterSeq, ?\Closure $cursor): \React\Promise\PromiseInterface
            {
                return $this->inner->subscribeSession($sessionId, $afterSeq, $cursor);
            }

            public function unsubscribeSession(string $sessionId): \React\Promise\PromiseInterface
            {
                return $this->inner->unsubscribeSession($sessionId);
            }

            public function sendTurn(string $sessionId, string $text, string $delivery, ?string $idempotencyKey, array $images, array $documents, string $approval = 'not said'): \React\Promise\PromiseInterface
            {
                return $this->inner->sendTurn($sessionId, $text, $delivery, $idempotencyKey, $images, $documents, $approval);
            }

            public function createSession(?string $name, ?string $permissionMode): \React\Promise\PromiseInterface
            {
                return $this->inner->createSession($name, $permissionMode);
            }

            public function respondPermission(string $sessionId, string $askId, string $reply, ?string $note): \React\Promise\PromiseInterface
            {
                return $this->inner->respondPermission($sessionId, $askId, $reply, $note);
            }

            public function cancelSession(string $sessionId, string $mode): \React\Promise\PromiseInterface
            {
                return $this->inner->cancelSession($sessionId, $mode);
            }

            public function sessionSnapshot(string $sessionId, int $limit): \React\Promise\PromiseInterface
            {
                return $this->inner->sessionSnapshot($sessionId, $limit);
            }

            public function execCommand(string $sessionId, string $name, string $args, string $approval = 'not said'): \React\Promise\PromiseInterface
            {
                return $this->inner->execCommand($sessionId, $name, $args, $approval);
            }

            public function pendingPermissions(): \React\Promise\PromiseInterface
            {
                return $this->inner->pendingPermissions();
            }

            public function disconnect(): \React\Promise\PromiseInterface
            {
                return $this->inner->disconnect();
            }

            public function isConnected(): \React\Promise\PromiseInterface
            {
                return $this->inner->isConnected();
            }

            public function followedSessions(): \React\Promise\PromiseInterface
            {
                return $this->inner->followedSessions();
            }

            public function subscribeEvents(\Closure $listener): \React\Promise\PromiseInterface
            {
                return $this->inner->subscribeEvents($listener);
            }

            public function subscribeFollowResults(\Closure $listener): \React\Promise\PromiseInterface
            {
                return $this->inner->subscribeFollowResults($listener);
            }
        };
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $host));

        try {
            $channel->dispose();
            $host->settleHello();
            $this->pump(50);
            $log = implode("\n", $lines);

            self::assertStringNotContainsString('channels.msteams.serve_connected', $log);
            self::assertStringNotContainsString('channels.msteams.serve_lost', $log);
        } finally {
            $channel->dispose();
        }
    }

    /** PL-5d: a channel started with no host starts nothing and says so. */
    public function testWithoutAHostTheChannelStartsNothing(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-nohost', 'appPassword' => 'nohost-secret', 'tenantId' => '9f8e7d6c-5b4a-4321-8765-4321fedcba09',
        ]);
        $lines = [];
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, null, false));

        self::assertContains('channels.msteams: no serve host wired in, nothing started', $lines);
        $channel->dispose();
    }

    /**
     * msteams-18: the periodic ticks are fenced. With the session ledger
     * corrupted under a live connection, the prune tick must swallow at the
     * door, name itself in the log, and still be callable the next tick —
     * an escaping throw here would kill the SHARED loop.
     */
    public function testACorruptSessionDbCostsThePruneTickNotTheLoop(): void
    {
        $lines = [];
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-fence', 'appPassword' => 'fence-secret', 'tenantId' => '2b3c4d5e-6f70-4182-93a4-b5c6d7e8f901',
        ]);
        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }));

        try {
            $mapProp = new \ReflectionProperty(MsTeamsChannel::class, 'map');
            $mapProp->setAccessible(true);
            $map = $mapProp->getValue($channel);
            self::assertNotNull($map, 'the boot must have minted the session ledger');

            // Rot the database under the live handle: settle the WAL into
            // the main file first (probe-proven — without the checkpoint the
            // cached pages never re-read the rot), then overwrite it.
            $settler = new \PDO('sqlite:' . $map->path);
            $settler->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $settler = null;
            file_put_contents($map->path, str_repeat('rot', 4000));

            $prune = new \ReflectionMethod(MsTeamsChannel::class, 'pruneSeenGuarded');
            $prune->setAccessible(true);
            $prune->invoke($channel);
            $prune->invoke($channel); // the next tick still runs
            $warned = \array_values(\array_filter($lines, static fn (string $l): bool => \str_contains($l, 'prune_tick_failed')));
            self::assertGreaterThanOrEqual(2, count($warned), 'each failed tick must name itself');

        } finally {
            $channel->dispose();
        }
    }

    /**
     * msteams-21 (leg b): codes minted by a previous process live in the
     * store, but their addSecret died with that process. Boot must re-register
     * the live pending roster or the first outbound chunk can echo a live
     * pairing code straight through the redaction door.
     */
    public function testAPendingCodeFromTheStoreIsRedactedFromBootOnward(): void
    {
        $this->writeUserConfig(['channels.msteams' => ['enabled' => true]]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [
            'CD234567' => ['userId' => 'peer-x', 'createdAt' => time(), 'expiresAt' => time() + 3600, 'lastReminderAt' => time()],
        ], ['peer-x'], [
            'appId' => 'app-rer', 'appPassword' => 'rer-secret', 'tenantId' => '6a5b4c3d-2e1f-4a0b-9c8d-7e6f5a4b3c2d',
        ]);

        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }));
        try {
            $safetyProp = new \ReflectionProperty(MsTeamsChannel::class, 'safety');
            $safetyProp->setAccessible(true);
            $safety = $safetyProp->getValue($channel);
            self::assertNotNull($safety);

            self::assertStringNotContainsString('CD234567', $safety->outbound('is CD234567 the pairing code?'), 'the boot roster must already carry the stored code');
            self::assertStringContainsString('[redacted]', $safety->outbound('is CD234567 the pairing code?'));
        } finally {
            $channel->dispose();
        }
    }

    /** Run the shared loop for $ms of wall time (timer stops it). */
    private function pump(int $ms): void
    {
        $loop = $this->loop;
        $timer = $loop->addTimer($ms / 1000.0, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($timer);
    }

    /**
     * msteams-19 (022): the mount door is EXACT. A suffixed lookalike
     * (/channels/msteams/api/messagesX) rode the old prefix match into the
     * whole auth+parse pipeline; it must 404 at the door like any foreign
     * path (the bundle's route table has no subroutes).
     */
    public function testASuffixedLookalikePathIsNotFoundAtTheDoor(): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile);
        try {
            $response = $channel->handleRequest(new ServerRequest('POST', 'https://h.test/channels/msteams/api/messagesX'));
            self::assertSame(404, $response->getStatusCode(), 'a suffixed lookalike must not reach the pipeline');

            $exact = $channel->handleRequest(new ServerRequest('POST', 'https://h.test/channels/msteams/api/messages'));
            self::assertNotSame(404, $exact->getStatusCode(), 'the true mount still answers');
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    /**
     * Who somebody is gets asked at the activity's address, so with access control on its token has to vouch for it.
     *
     * @param array<string, mixed> $claims
     */
    #[TestWith([['serviceurl' => 'https://example.test'], true, 200])]
    #[TestWith([['serviceUrl' => 'https://example.test/'], true, 200])]
    #[TestWith([['serviceurl' => 'https://elsewhere.test'], true, 401])]
    #[TestWith([[], true, 401])]
    #[TestWith([['serviceurl' => 'https://elsewhere.test'], false, 200])]
    public function testTheTokenHasToNameTheAddressOfTheActivity(array $claims, bool $hasAccessControl, int $status): void
    {
        $keysFile = self::rosterFixturePath();
        $channel = $this->bootServedChannel($keysFile, $hasAccessControl ? ['authorization' => [
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => []],
            'profiles' => ['reader' => ['tools' => ['Read']]],
            'defaultProfile' => 'reader',
        ]] : [], new FakeGuardedHost());
        try {
            $bearer = 'Bearer ' . self::signedToken(self::$fixturePem, 'app-p4b', $claims);

            self::assertSame($status, $channel->handleRequest(self::webhook(self::INVOKE_BODY, $bearer))->getStatusCode());
        } finally {
            $channel->dispose();
            @unlink($keysFile);
        }
    }

    /** Well-formed invoke Activity — fast-ack law answers 200 inside the request. */
    private const INVOKE_BODY = '{"type":"invoke","id":"p4b-1","name":"adaptiveCard.action","from":{"id":"u-p4b"},"conversation":{"id":"c-p4b","conversationType":"personal"},"serviceUrl":"https://example.test","value":{}}';

    /** PEM of the fixture signing key, set by {@see rosterFixture()}. */
    private static string $fixturePem = '';

    private static function rosterFixturePath(): string
    {
        return sys_get_temp_dir() . '/p4b-keys-' . getmypid() . '-' . uniqid('', true) . '.json';
    }

    /**
     * Generate one throwaway RSA keypair and publish its public half as a
     * JWKS roster file at $keysFile; the private PEM is parked for
     * {@see signedToken()}. No network: the channel reads the file through
     * its file:// roster scheme, same dance the weld test runs.
     */
    private static function writeRosterFixture(string $keysFile): void
    {
        $pair = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($pair, 'openssl must hand out an RSA fixture key');
        openssl_pkey_export($pair, $privatePem);
        $details = openssl_pkey_get_details($pair);
        self::assertIsArray($details);
        self::$fixturePem = (string) $privatePem;
        file_put_contents(
            $keysFile,
            (string) json_encode(['keys' => [Jwk::fromPublicKey($details['key'], 'kid-p4b')]]),
        );
    }

    /**
     * RS256 token for $appId, signed by the fixture key, in a valid window.
     *
     * @param array<string, mixed> $more claims
     */
    private static function signedToken(string $privatePem, string $appId, array $more = []): string
    {
        $encode = static fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $header = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'kid-p4b']));
        $claims = $encode((string) json_encode([
            'aud' => $appId,
            'iss' => 'https://api.botframework.com',
            'sub' => 'p4b-sub',
            'nbf' => time() - 5,
            'exp' => time() + 600,
        ] + $more));
        self::assertTrue(
            openssl_sign($header . '.' . $claims, $signature, $privatePem, OPENSSL_ALGO_SHA256),
        );

        return $header . '.' . $claims . '.' . $encode($signature);
    }

    private static function webhook(string $body, string $authorization): ServerRequest
    {
        $request = new ServerRequest('POST', 'https://h.test/channels/msteams/api/messages');

        return $request->withHeader('Authorization', $authorization)->withBody(Utils::streamFor($body));
    }

    /**
     * Boot the channel with one store triple AND a local JWKS roster, so
     * the crypto door opens only for {@see signedToken()} tokens; returns
     * the started channel (caller disposes and unlinks $keysFile).
     *
     * @param array<string, mixed> $settings of the channel, beside those here
     */
    private function bootServedChannel(string $keysFile, array $settings = [], ?HostServices $host = null): MsTeamsChannel
    {
        self::writeRosterFixture($keysFile);
        $this->writeUserConfig(['channels.msteams' => [
            'enabled' => true,
            'transport' => ['jwksUrl' => 'file://' . $keysFile],
        ] + $settings]);
        $store = new CredentialStore($this->channelsPath(), new FileCredentialWriter($this->channelsPath()));
        $store->writeMsteamsPairing('default', [], [], [
            'appId' => 'app-p4b', 'appPassword' => 'p4b-secret', 'tenantId' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d',
        ]);

        $channel = new MsTeamsChannel();
        $channel->start($this->context(static function (string $line): void {
        }, $host));
        self::assertSame(['default'], $channel->faceNames(), 'the store triple booted one face');

        return $channel;
    }

    /** @param \Closure(string):void $sink */
    private function context(\Closure $sink, ?HostServices $host = null, bool $withHost = true): PluginContext
    {
        return $this->ctx('candy-msteams', 'msteams', $this->homeRoot, $this->loop, $sink, $host, $withHost);
    }

    /** @param \Closure(string):void $sink */
    private function ctx(string $bundle, string $name, string $root, LoopInterface $loop, \Closure $sink, ?HostServices $host = null, bool $withHost = true): PluginContext
    {
        return PluginContext::for($bundle, $name, $root, $loop, $sink, $this->userSection('channels.' . $name), $this->configDir(), $withHost ? ($host ?? new FakeServe($loop)) : null);
    }

    /** @param array<string,mixed> $tree */
    private function writeUserConfig(array $tree): void
    {
        // FLAT dotted keys — 'channels.msteams' is the schema key verbatim,
        // exactly as the settings UI writes it.
        file_put_contents(
            $this->homeRoot . '/.candy-code/config.json',
            (string) json_encode($tree),
        );
    }

    /** The candy-code configuration directory the sandbox HOME carries. */
    private function configDir(): string
    {
        return $this->homeRoot . '/.candy-code';
    }

    private function channelsPath(): string
    {
        return $this->configDir() . '/channels.json';
    }

    /**
     * The settings section a host would freeze for this channel, read from the
     * sandbox's config.json directly so the bundle test never loads candy-code.
     *
     * @return array<string, mixed>
     */
    private function userSection(string $key): array
    {
        $path = $this->configDir() . '/config.json';
        $tree = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        $section = is_array($tree) ? ($tree[$key] ?? []) : [];

        return is_array($section) ? $section : [];
    }
}
