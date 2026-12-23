<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams;

use CandyCode\Bundles\MsTeams\Access\AccessControl;
use CandyCode\Bundles\MsTeams\Bridge\ConversationRouter;
use CandyCode\Bundles\MsTeams\Candy\ServeError;
use CandyCode\Bundles\MsTeams\MsTeams\Commands;
use CandyCode\Bundles\MsTeams\MsTeams\GraphThread;
use CandyCode\Bundles\MsTeams\MsTeams\Jwt;
use CandyCode\Bundles\MsTeams\MsTeams\Jwk;
use CandyCode\Bundles\MsTeams\MsTeams\JwtException;
use CandyCode\Bundles\MsTeams\MsTeams\MsTeamsAccount;
use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\MsTeams\TokenBroker;
use CandyCode\Bundles\MsTeams\Support\CredentialStore;
use CandyCode\Bundles\MsTeams\Support\Endpoint;
use CandyCode\Bundles\MsTeams\Support\Keys;
use CandyCode\Bundles\MsTeams\Support\KnownSettings;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\PairingCodes;
use CandyCode\Bundles\MsTeams\Support\QueueGate;
use CandyCode\Bundles\MsTeams\Support\RateLimiter;
use CandyCode\Bundles\MsTeams\Support\SessionMap;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use SugarCraft\Plugins\Channel\AcceptsHttpRequests;
use SugarCraft\Plugins\PluginContext;
use SugarCraft\Plugins\Channel\ChannelInterface;
use SugarCraft\Plugins\Channel\CredentialWriter;
use SugarCraft\Plugins\Channel\WritesCredentials;
use SugarCraft\Plugins\Bridge\HostServicesServeClient;
use SugarCraft\Plugins\Bridge\ServeClient;
use SugarCraft\Plugins\Host\HostServices;

// Entrypoint self-bootstrap: the P1 loader require_once's THIS file and
// nothing else, so the bundle's sibling classes need their autoloader
// registered from inside the entrypoint (the candy-code loader deliberately
// knows nothing about bundle layouts — trust lives at the file door, not in
// a resolver). The defined-guard keeps double registration impossible, and
// __DIR__ is the INSTALL tree, so a marketplace copy resolves its own bytes.
require_once __DIR__ . '/autoload.php';

/**
 * The `sugarcraft/candy-msteams` channel root (docs/SPEC.md §8): Microsoft Teams dialogs, over
 * the INVERSE transport.
 *
 * Discord keeps a websocket to its platform; Teams lets Microsoft POST at
 * US: the daemon's `/channels/msteams/…` mount (docs/SPEC.md §8.1) lands in
 * {@see handleRequest()}, where Bot Framework JWT validation TERMINATES —
 * the candy-code router never speaks Bot Framework, so every byte of that
 * trust door lives here, over an injected signing-key roster. Outbound
 * rides the activity's serviceUrl conversation reference (docs/SPEC.md §8.6). The
 * serve leg calls the host the channel is given (PL-5d): no socket is dialled, and
 * the inbound leg is the only one that crosses a network boundary.
 *
 * Dark until `channels.msteams.enabled === true`; policy read from the
 * USER tier only; credentials only from the 0600 channels store (with the
 * default-account env fallback docs/SPEC.md §8.2 — read HERE, bundle-side, costing the
 * host env roster zero churn). Groups are blocked by default (docs/SPEC.md §8.3).
 * Graph/RSC media and file consent are P3.5 (docs/SPEC.md §8.7): the v1 face fetches
 * platform-hosted attachment bytes only and REFUSES Graph-hosted content
 * with a disclosed note — never a silent drop.
 */
final class MsTeamsChannel implements ChannelInterface, AcceptsHttpRequests, WritesCredentials
{
    /** Activities are small JSON; inline attachment bytes are NOT v1 (docs/SPEC.md §8.7). */
    private const MAX_BODY_BYTES = 1_048_576;

    /**
     * The signing-key roster is a few kilobytes of JWK JSON; a body over
     * this cap is a failed dial, never data (candy-msteams-006).
     */
    private const ROSTER_MAX_BYTES = 1_048_576;

    /** Hard bound on one roster dial — the cost Jwt's window budgets for. */
    private const ROSTER_FETCH_TIMEOUT_SECONDS = 5.0;

    private ?LoopInterface $loop = null;

    private ?Log $log = null;

    private ?TextSafety $safety = null;

    private ?SessionMap $map = null;

    private ?ServeClient $serve = null;

    /** Null while access control is off. */
    private ?AccessControl $access = null;

    /** The in-process host the serve calls go to (PL-5d). */
    private ?HostServices $host = null;

    private ?ConversationRouter $router = null;

    private ?QueueGate $queueGate = null;

    /** @var list<MsTeamsAccount> */
    private array $faces = [];

    /** @var array<string, array{account: string, jwt: Jwt}> appId => validator */
    private array $validators = [];

    /**
     * Accounts whose open-roster footgun warning already fired this process
     * (msteams-08 CODE half): faceConfig may run more than once per account
     * across rebuilds; the warning is a boot announcement, not a litany.
     *
     * @var array<string, true>
     */
    private array $openRosterWarned = [];

    /**
     * Accounts whose unknown-dmPolicy note already fired this process — the
     * same boot-announcement-not-litany law as the roster warning above,
     * because faceConfig may run more than once per account across rebuilds.
     *
     * @var array<string, true>
     */
    private array $dmPolicyWarned = [];

    private string $mountPath = '/channels/msteams/api/messages';

    private ?TimerInterface $pruneTimer = null;

    private bool $disposed = false;

    /** The settings section the host froze at launch (plan 4.14). */
    private array $cfg = [];

    /** Per-source budget for the webhook door: 30 requests a minute, checked before any JWKS dial. */
    private RateLimiter $webhookLimit;

    /** Shutdown window for in-flight Teams posts (dispose law). */
    private const DRAIN_SECONDS = 5.0;

    /**
     * The boot hello's retry ladder. The pre-5d ServeBridge kept it (0.25 s doubling, 30 s cap,
     * 60 attempts); a hello refused at boot must not leave the channel dead until a serve restart.
     */
    private const DIAL_BACKOFF_BASE_SECONDS = 0.25;
    private const DIAL_BACKOFF_MAX_SECONDS = 30.0;
    private const DIAL_MAX_ATTEMPTS = 60;

    /**
     * Ceiling on the webhook door's Retry-After. The advertised wait is derived
     * from the bucket's own debt (candy-msteams-019); the cap keeps a limiter
     * built with a pathologically slow refill from advertising an absurd hour.
     */
    private const RETRY_AFTER_CAP_SECONDS = 60;

    /**
     * The spellings `access.dmPolicy` accepts: the ladder the face's branch
     * match compares (docs/SPEC.md §7.3, README's settings row). Anything else
     * is a typo, and a typo used to fall silently into the ladder's
     * `!== 'pairing'` arm and read as `allowlist` (candy-msteams-030).
     */
    private const DM_POLICIES = ['pairing', 'allowlist', 'open', 'disabled', MsTeamsAccount::DM_DIRECTORY];

    /** What an unreadable spelling is folded to: the shipped default. */
    private const DM_POLICY_DEFAULT = 'pairing';

    private int $dialAttempts = 0;

    private ?TimerInterface $dialTimer = null;

    /** Whether a serve_connected is still awaiting its paired serve_lost (the open episode). */
    private bool $serveEpisodeOpen = false;

    public function __construct()
    {
        $this->webhookLimit = new RateLimiter(30.0, 0.5);
    }

    public function name(): string
    {
        return 'msteams';
    }

    public function start(PluginContext $context, ?CredentialWriter $writer = null): void
    {
        $cfg = $context->config;
        $this->cfg = $cfg;
        if (($cfg['enabled'] ?? false) !== true) {
            ($context->log)('channels.msteams: disabled posture, nothing started');

            return;
        }

        $this->loop = $context->loop;
        $this->log = new Log(function (string $line) use ($context): void {
            ($context->log)($line);
        });
        foreach (KnownSettings::unknownIn($cfg) as $name) {
            $this->log->warn('channels.msteams.unknown_setting', ['setting' => $name]);
        }

        if ($context->stateDir === null || $context->stateDir === '') {
            ($context->log)('channels.msteams: no state directory, nothing started');

            return;
        }
        if ($context->host === null) {
            ($context->log)('channels.msteams: no serve host wired in, nothing started');

            return;
        }
        $this->host = $context->host;
        $store = new CredentialStore(CredentialStore::pathIn($context->stateDir), $writer);
        $accounts = $this->accountNames($cfg, $store);

        $transport = (array) ($cfg['transport'] ?? []);
        $insecure = (bool) ($transport['insecureLoopbackProxy'] ?? false);
        $authBase = Endpoint::authBase(
            (string) (self::nonEmptyString(getenv('MSTEAMS_AUTH_BASE'))
                ?? $transport['authBaseUrl']
                ?? ''),
            $insecure,
        );
        $jwksUrl = Endpoint::jwksUrl(
            (string) (self::nonEmptyString(getenv('MSTEAMS_JWKS_URL'))
                ?? $transport['jwksUrl']
                ?? ''),
            $insecure,
        );

        $secrets = [];
        $credentials = [];
        foreach ($accounts as $account) {
            $triple = $store->msteamsCredentials($account);
            if ($triple === null && $account === 'default') {
                // docs/SPEC.md §8.2 env fallback: default account only, store wins.
                $appId = self::nonEmptyString(getenv(CredentialStore::APP_ID_ENV));
                $appPassword = self::nonEmptyString(getenv(CredentialStore::APP_PASSWORD_ENV));
                $tenantId = self::nonEmptyString(getenv(CredentialStore::TENANT_ID_ENV));
                if ($appId !== null && $appPassword !== null && $tenantId !== null) {
                    $triple = ['appId' => $appId, 'appPassword' => $appPassword, 'tenantId' => $tenantId];
                    $authTenant = self::nonEmptyString(getenv(CredentialStore::AUTH_TENANT_ENV));
                    if ($authTenant !== null) {
                        $triple['authTenant'] = $authTenant;
                    }
                }
            }
            if ($triple === null) {
                $this->log->warn('channels.msteams.account_without_credentials', ['account' => $account]);
                continue;
            }
            if (!CredentialStore::isTenantGuid($triple['tenantId'])) {
                // Loud and whole-channel: a non-GUID tenant would refuse every
                // activity silently at the tenant floor. The value is not echoed —
                // it is a roster secret.
                ($context->log)("channels.msteams: account '{$account}' tenantId is not a directory GUID (8-4-4-4-12 hex) — refusing to start. Use the Directory (tenant) ID, not 'common', 'organizations' or a domain name.");

                return;
            }
            if (isset($triple['authTenant']) && !CredentialStore::isAuthTenant($triple['authTenant'])) {
                // Same loudness as the floor: a bad authority would only
                // surface as msteams_token_error on the first reply.
                ($context->log)("channels.msteams: account '{$account}' authTenant is neither a directory GUID nor 'botframework.com' — refusing to start. Use 'botframework.com' for a multi-tenant bot, or drop the key.");

                return;
            }
            $credentials[$account] = $triple;
            $secrets[] = $triple['appPassword'];
            // The tenant id names the OAuth authority URL embedded in
            // react/http failure prose (TokenBroker/Rest), and that prose
            // travels through fence()/outbound() — roster it beside the secret.
            $secrets[] = $triple['tenantId'];
            if (isset($triple['authTenant']) && CredentialStore::isTenantGuid($triple['authTenant'])) {
                // A GUID authority names a directory just as tenantId does;
                // the shared 'botframework.com' name is public and stays readable.
                $secrets[] = $triple['authTenant'];
            }
        }
        if ($credentials === []) {
            $this->log->warn('channels.msteams.no_usable_accounts');

            return;
        }

        // ONE shared TextSafety for the whole channel: pairing codes minted
        // later register into THIS instance (addSecret), so every face and
        // the router redact the same live roster. withSecrets() replaces —
        // build once with the app passwords, then only add.
        $this->safety = (new TextSafety())->withSecrets($secrets);
        $pairing = new PairingCodes($store, $this->safety);
        // msteams-21: pending codes minted by a PREVIOUS process live in the
        // store, but their addSecret died with that process — without this
        // re-register the first outbound chunk of the new process can echo a
        // live pairing code the very door it should have redacted.
        foreach ($accounts as $account) {
            foreach ($pairing->pending($account) as $row) {
                $code = (string) ($row['code'] ?? '');
                if ($code !== '') {
                    $this->safety->addSecret($code);
                }
            }
        }

        try {
            $this->access = AccessControl::fromSettings(
                $cfg,
                $this->host,
                $context->stateDir,
                $this->loop,
                $this->log,
                ServeError::fromHost(...),
            );
        } catch (\RuntimeException $e) {
            ($context->log)("channels.msteams: {$e->getMessage()} — refusing to start.");

            return;
        }
        $faceConfigs = [];
        foreach (\array_keys($credentials) as $account) {
            $faceConfigs[$account] = $this->faceConfig($cfg, (string) $account);
            if ($this->access !== null && $faceConfigs[$account]['dmScope'] === Keys::DM_MAIN) {
                // One session for everybody's direct messages would show each person what the others wrote.
                ($context->log)("channels.msteams: access control is on, and access.dmScope 'main' puts the direct messages of account '{$account}' into one session — refusing to start. Use '" . Keys::DM_PER_PEER . "'.");
                $this->access->close();
                $this->access = null;

                return;
            }
        }
        if ($this->access !== null && (array) (((array) ($cfg['approvals'] ?? []))['approvers'] ?? []) !== []) {
            $this->log->warn('channels.msteams.approvers_not_used', ['why' => 'access control decides who may approve']);
        }

        $dir = $context->stateDir . '/msteams';
        if (!is_dir($dir)) {
            // msteams-20 leg 030: a read-only config tree must cost ONE clean
            // refusal line and a stopped boot — never a raw PHP warning inside
            // the TUI frame, never a half-boot that dies at the SQLite open.
            // The @mkdir/is_dir guard is the file's own fold idiom.
            if (!@\mkdir($dir, 0700, true) && !is_dir($dir)) {
                ($context->log)("channels.msteams: cannot create the state directory '{$dir}' — refusing to start. Check the config directory permissions.");

                return;
            }
        }
        $this->map = new SessionMap($dir . '/sessions.db');

        $webhookPath = trim((string) ($transport['webhookPath'] ?? '/api/messages'));
        if ($webhookPath === '' || $webhookPath[0] !== '/') {
            $webhookPath = '/' . $webhookPath;
        }
        $this->mountPath = '/channels/msteams' . rtrim($webhookPath, '/');
        if ($this->mountPath === '/channels/msteams') {
            $this->mountPath = '/channels/msteams/api/messages';
        }

        // The serve client and the router exist before any face: a face takes its router at
        // construction, so there is no placeholder to swap in when the serve answers.
        $this->serve = $this->access->people ?? new HostServicesServeClient(
            $this->host,
            static fn (string $method, \Throwable $e): \Throwable => ServeError::fromHost($method, $e),
        );
        $router = new ConversationRouter(
            $this->serve,
            $this->map,
            $this->log,
            $this->safety,
            $this->loop,
            [
                'queue' => (array) ($cfg['queue'] ?? []),
                'approvals' => (array) ($cfg['approvals'] ?? []),
            ],
        );
        $this->router = $router;
        $this->queueGate = new QueueGate(
            $this->loop,
            (int) (((array) ($cfg['queue'] ?? []))['debounceMs'] ?? QueueGate::DEFAULT_DEBOUNCE_MS),
            (int) (((array) ($cfg['queue'] ?? []))['maxPending'] ?? QueueGate::DEFAULT_MAX_PENDING),
        );
        $router->setQueueGate($this->queueGate);
        $router->setPairHandler(function (string $key, array $ref, array $args): void {
            $account = Keys::parse($key)['account'];
            $isDm = \str_starts_with((string) Keys::parse($key)['rest'], 'dm:');
            $actor = (string) (((array) ($ref['__actor'] ?? []))['userId'] ?? '');
            foreach ($this->faces as $face) {
                if ($face->accountName() === $account) {
                    $face->pairCommand($ref, $args, $actor, $isDm);

                    return;
                }
            }
        });

        $roster = $this->rosterProvider($jwksUrl, $this->loop);
        // A cold roster refuses by design (the dial runs on the loop, never
        // inline), so the first Teams message after every restart used to be
        // a 401 while the keys loaded. Queue the dial now, at boot: this call
        // only schedules the fetch, and its cold refusal is the expected answer.
        try {
            $roster();
        } catch (JwtException) {
            // expected: the fetch is queued on the loop
        } catch (\Throwable $e) {
            $this->log?->warn('channels.msteams.jwks_roster_warm_failed', ['error' => $e->getMessage()]);
        }
        foreach ($credentials as $account => $triple) {
            if (isset($this->validators[$triple['appId']])) {
                // msteams-20 leg 032: one appId may not be claimed twice — the
                // overwrite used to hand the FIRST account's validator slot to
                // the later account's Jwt object, so its face verified against
                // another tenant's door (silent-at-verify is the failure mode
                // this refuses). The first triple keeps the validator; the
                // duplicate is announced loudly at boot and gets no face.
                $this->log->warn('channels.msteams.duplicate_appid_refused', ['account' => $account]);

                continue;
            }
            $jwt = new Jwt($triple['appId'], $roster);
            $this->validators[$triple['appId']] = ['account' => $account, 'jwt' => $jwt];
            $broker = new TokenBroker($triple, $this->log, $authBase);
            // Graph reads (thread context) mint their own token; nothing is minted
            // until a read is actually made, so an account that never reads a
            // thread never asks Microsoft for a Graph token.
            $graphBroker = new TokenBroker($triple, $this->log, $authBase, null, GraphThread::SCOPE);
            $rest = new Rest($broker, $this->log, $insecure, $this->loop, $this->safety, null, $graphBroker);
            $this->faces[] = new MsTeamsAccount(
                $account,
                $triple['appId'],
                $rest,
                $router,
                $faceConfigs[$account],
                $this->log,
                $pairing,
                $this->safety,
                $this->loop,
                $triple['tenantId'],
                door: $this->access?->doorFor($rest, $triple['tenantId']),
            );
        }

        foreach ($this->faces as $face) {
            $router->addChannel($face, $face->accountName());
        }

        // The host is in process, so connecting is the hello and nothing more. A refused hello
        // leaves the faces up with no serve, and the router answers what it cannot route, until
        // the retry ladder gets a hello through.
        $this->dialServe();

        // The dedupe ledger stays bounded without a platform-side sweep
        // (docs/SPEC.md §9.5); 6 h is amply frequent for a 7-day keep.
        $this->pruneTimer = $this->loop->addPeriodicTimer(21600.0, function (): void {
            $this->pruneSeenGuarded();
        });
    }

    /**
     * One boot hello, and on refusal the next one after the ladder's delay, up to DIAL_MAX_ATTEMPTS.
     * The router adopts its bindings on the first hello that lands.
     */
    private function dialServe(): void
    {
        if ($this->disposed || $this->host === null) {
            return;
        }
        $this->dialAttempts++;
        $this->host->connect()->then(function (): void {
            if ($this->disposed) {
                return;
            }
            $this->dialTimer = null;
            $this->router?->adoptBindings();
            $this->log?->info('channels.msteams.serve_connected');
            $this->serveEpisodeOpen = true;
        }, function (\Throwable $e): void {
            $this->dialTimer = null;
            $this->log?->warn('channels.msteams.serve_dial_failed', ['error' => $e->getMessage(), 'attempt' => $this->dialAttempts]);
            if ($this->disposed) {
                return;
            }
            if ($this->dialAttempts >= self::DIAL_MAX_ATTEMPTS) {
                $this->log?->warn('channels.msteams.serve_giveup', ['attempts' => $this->dialAttempts]);

                return;
            }
            $delay = \min(
                self::DIAL_BACKOFF_MAX_SECONDS,
                self::DIAL_BACKOFF_BASE_SECONDS * (2 ** \min(8, $this->dialAttempts - 1)),
            );
            $this->dialTimer = $this->loop?->addTimer($delay, fn () => $this->dialServe());
        });
    }

    /** msteams-18: the prune tick, fenced (a corrupt session db must not kill the loop). */
    private function pruneSeenGuarded(): void
    {
        try {
            $this->map?->pruneSeen(7);
            // msteams-22: same cadence sweeps dead bindings/reply-addresses —
            // a live conversation always touches updated_at, so 180 d idle is
            // a conversation that will never speak again.
            $this->map?->pruneBindings();
        } catch (\Throwable $e) {
            $this->log?->warn('channels.msteams.prune_tick_failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The mounted webhook door (docs/SPEC.md §8.1). The candy-code router delivers the
     * WHOLE request under `/channels/msteams/`; this method owns path
     * matching, size capping BEFORE any comparison, JWT validation, and
     * the activity fast-ack law (docs/SPEC.md §8.5: the answer to the model is NOT
     * produced inside the request — 200 returns as soon as the activity
     * is accepted and queued).
     */
    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->loop === null || $this->disposed) {
            return self::json(503, ['error' => 'channel_not_started']);
        }
        $path = rtrim($request->getUri()->getPath(), '/');
        // msteams-19 (022): EXACT mount, not prefix. '/channels/msteams/api/messagesX'
        // must 404 like any other foreign path — the door has no subroutes.
        if ($path !== $this->mountPath) {
            return self::json(404, ['error' => 'not_found']);
        }
        if ($request->getMethod() !== 'POST') {
            return self::json(405, ['error' => 'method_not_allowed']);
        }

        $body = (string) $request->getBody();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            // Over-cap BEFORE any parse or comparison (HookWebhooks doctrine).
            // Debug beside the 413 so a user chasing a silently-dropped big
            // post sees WHY in the log (size only — the body never enters it).
            $this->log->debug('channels.msteams.webhook_body_too_large', ['bytes' => strlen($body)]);

            return self::json(413, ['error' => 'payload_too_large']);
        }
        $remote = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        if (!$this->webhookLimit->take($remote)) {
            $this->log->warn('channels.msteams.webhook_rate_limited');
            // The wait advertised is the debt the bucket itself carries, never
            // a stamped guess (candy-msteams-019): deep debt costs an honestly
            // longer pause, so retried-at-"2" floods stop feeding the stampede.
            $seconds = (int) ceil($this->webhookLimit->retryAfterSeconds($remote));

            return self::json(429, ['error' => 'rate_limited'])
                ->withHeader('Retry-After', (string) max(1, min($seconds, self::RETRY_AFTER_CAP_SECONDS)));
        }
        $bearer = '';
        foreach ($request->getHeader('Authorization') as $header) {
            if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $m) === 1) {
                $bearer = $m[1];
                break;
            }
        }
        if ($bearer === '') {
            $this->log->warn('channels.msteams.webhook_unauthorized', ['why' => 'no bearer']);

            return self::json(401, ['error' => 'unauthorized']);
        }
        $matched = null;
        foreach ($this->validators as $entry) {
            try {
                $matched = ['claims' => $entry['jwt']->validate($bearer), 'account' => $entry['account']];

                break;
            } catch (JwtException $e) {
                if ($e->reason === 'roster') {
                    // Roster unreachable is the OPERATOR's problem, not a
                    // forged token: name it loudly, refuse quietly.
                    $this->log->error('channels.msteams.jwks_roster_unavailable', ['error' => $e->getMessage()]);
                }
            }
        }
        if ($matched === null) {
            $this->log->warn('channels.msteams.webhook_unauthorized', ['why' => 'token refused']);

            return self::json(401, ['error' => 'unauthorized']);
        }

        $activity = json_decode($body, true);
        if (!is_array($activity) || (string) ($activity['type'] ?? '') === '') {
            return self::json(400, ['error' => 'bad_activity']);
        }
        $face = $this->faceForAccount($matched['account']);
        if ($face === null) {
            return self::json(404, ['error' => 'account_not_served']);
        }
        // The serviceUrl the face will dial rides ACTIVITY data — pin it to
        // the same https floor Rest enforces, before the pipeline starts.
        $activity['serviceUrl'] = trim((string) ($activity['serviceUrl'] ?? ''));
        if ($this->access !== null && !AccessControl::isSignedFor($matched['claims'], $activity['serviceUrl'])) {
            // Teams would be asked who the sender is at an address that nobody vouches for.
            $this->log->warn('channels.msteams.service_url_refused', ['signed' => isset(array_change_key_case($matched['claims'])['serviceurl'])]);

            return self::json(401, ['error' => 'unauthorized']);
        }
        try {
            $face->handleActivity($activity);
        } catch (\Throwable $e) {
            // Fast-ack law: a pipeline slip never 500s the webhook into a
            // Microsoft retry storm; it LOUDS in the channel log.
            $this->log->error('channels.msteams.activity_failed', ['error' => $e->getMessage()]);
        }

        return self::json(200, $activity['type'] === 'invoke' ? ['status' => 200] : []);
    }

    public function dispose(): void
    {
        if ($this->disposed) {
            return;
        }
        $this->disposed = true;

        foreach ([$this->pruneTimer, $this->dialTimer] as $timer) {
            if ($timer !== null && $this->loop !== null) {
                $this->loop->cancelTimer($timer);
            }
        }
        $this->pruneTimer = null;
        $this->dialTimer = null;

        // Nothing comes in any more, and what runs for somebody must not outlive the control over it.
        $this->access?->close();

        // Drain before the router and serve go: a reply already on the wire
        // should land, and anything still open after the window is cancelled.
        foreach ($this->faces as $face) {
            $face->drainDeliveries(self::DRAIN_SECONDS);
        }
        $this->queueGate?->cancelAll();
        foreach ($this->faces as $face) {
            $face->cancelAllTimers();
            $face->stop();
        }
        // STEP-15: close the serve episode with its marker before the host door shuts —
        // one serve_lost paired with the serve_connected that opened it, reason carried.
        if ($this->serveEpisodeOpen) {
            $this->serveEpisodeOpen = false;
            $this->log?->info('channels.msteams.serve_lost', ['reason' => 'disposed']);
        }
        $this->host?->disconnect();
        $this->access = null;
        $this->host = null;
        $this->serve = null;
        $this->router = null;
        // Faces are stopped above. Host disconnect drains the events still owed to the
        // in-process client through the live router first, so a late reply is delivered
        // via its face's deliver path before the router and serve are released.
        $this->faces = [];
        $this->validators = [];
    }

    /**
     * Proactive post into a conversation the bot has served before (the
     * host's background-job completion path). The conversation is looked up
     * in the reply-address store the bot filled on its last inbound there;
     * an unknown conversation is refused, never guessed at.
     *
     * @param array<string,mixed> $conversationRef the reference the bot stored for a conversation: `conversationId` is what matters
     *
     * @return \React\Promise\PromiseInterface<void>
     */
    public function notifyConversation(array $conversationRef, string $text): \React\Promise\PromiseInterface
    {
        if ($this->disposed) {
            return \React\Promise\reject(new \RuntimeException('msteams notify refused: channel is not running'));
        }
        foreach ($this->faces as $face) {
            $pending = $face->notifyConversation($conversationRef, $text);
            if ($pending !== null) {
                return $pending;
            }
        }

        return \React\Promise\reject(new \RuntimeException('msteams notify refused: conversation has not been seen by this bot'));
    }

    /** Faces built for the dark-posture e2e seam (tests only). */
    public function faceNames(): array
    {
        return array_map(static fn (MsTeamsAccount $face): string => $face->accountName(), $this->faces);
    }

    // ── config shaping ──

    /** @return list<string> */
    private function accountNames(array $cfg, CredentialStore $store): array
    {
        $names = $store->msteamsAccounts();
        $names[] = 'default';
        foreach (array_keys((array) ($cfg['accounts'] ?? [])) as $extra) {
            $names[] = (string) $extra;
        }

        return array_values(array_unique(array_filter($names, static fn ($n): bool => $n !== '' && $n !== null)));
    }

    /** @return array<string,mixed> */
    private function faceConfig(array $cfg, string $account): array
    {
        $access = (array) ($cfg['access'] ?? []);
        $groups = (array) ($cfg['groups'] ?? []);
        $outbound = (array) ($cfg['outbound'] ?? []);
        $media = (array) ($cfg['media'] ?? []);
        $approvals = (array) ($cfg['approvals'] ?? []);

        $face = [
            'dmPolicy' => (string) ($access['dmPolicy'] ?? self::DM_POLICY_DEFAULT),
            'dmScope' => (string) ($access['dmScope'] ?? Keys::DM_PER_PEER),
            'allowFrom' => (array) ($access['allowFrom'] ?? []),
            'groupPolicy' => (string) ($groups['groupPolicy'] ?? 'allowlist'),
            // docs/SPEC.md §8.3: rows are keyed by Teams conversation id; NO row means
            // the group is not served — the default is BLOCK, so an empty
            // roster here silences every channel and group chat.
            'groups' => (array) ($groups['rows'] ?? []),
            'degraded' => (bool) ($groups['degraded'] ?? false),
            'allowBots' => (string) ($access['allowBots'] ?? 'mentions'),
            'ignoreOtherMentions' => (bool) ($access['ignoreOtherMentions'] ?? true),
            'respondWithoutMention' => (bool) ($access['respondWithoutMention'] ?? false),
            'botName' => (string) ($access['botName'] ?? 'bot'),
            'typing' => (bool) ($outbound['typing'] ?? true),
            'outbound' => $outbound,
            'media' => $media,
            'approvals' => $approvals,
            // Progressive replies: an edited placeholder instead of silence.
            // Off by default, so an upgraded install behaves exactly as before.
            'streamReplies' => (bool) ($cfg['streamReplies'] ?? false),
            // What the bot may put in front of a message: skipped group chat, thread replies.
            'ambient' => (array) ($cfg['ambient'] ?? []),
            'threadContext' => (array) ($cfg['threadContext'] ?? []),
        ];

        // accounts.<id> rows override everything above, per account (docs/SPEC.md §7.11
        // multi-account flattening — same posture as the discord bundle).
        $row = (array) (((array) ($cfg['accounts'] ?? []))[$account] ?? []);
        foreach ($row as $key => $value) {
            $face[$key] = $value;
        }

        // Who approves is one list for the whole channel: the router asks that one, and a pairing
        // approved by another would admit somebody its approvers never saw.
        // With access control on, each person's policy says so instead.
        $face['approvalRoster'] = $this->access === null ? (array) ($approvals['approvers'] ?? []) : [];
        $face['approvals'] = ['approvers' => $face['approvalRoster']] + (array) $face['approvals'];

        // One trusted value for every dmPolicy comparison site downstream.
        // The fold runs AFTER the row override, since an accounts.<id> row is
        // exactly how an unreadable spelling can reach a face that otherwise
        // booted on a good top-level one (candy-msteams-030).
        $face['dmPolicy'] = $this->normaliseDmPolicy($face['dmPolicy'] ?? null, $account);

        if ($this->access === null && $face['dmPolicy'] === MsTeamsAccount::DM_DIRECTORY) {
            $this->log->warn('channels.msteams.dm_policy_directory_without_access_control', ['account' => $account, 'effect' => 'nobody can write a direct message']);
        }

        // Footgun warning, boot-time, once per account: approvals ENABLED
        // with an EMPTY roster means any paired user in the ask's target
        // conversation may answer it (always/deny gating aside, the roster
        // is not consulted). The settings help carries the sentence on the
        // host side; the log says it here so the shape is announced at
        // startup rather than discovered by accident during an ask.
        if ($this->access === null
            && (bool) ($approvals['enabled'] ?? true)
            && $face['approvalRoster'] === []
            && !isset($this->openRosterWarned[$account])) {
            $this->openRosterWarned[$account] = true;
            $this->log->warn('channels.msteams.approvals_open_roster', ['account' => $account]);
        }

        return $face;
    }

    /**
     * Cast the configured dmPolicy once, in the boot that builds the face. A
     * recognised spelling passes through untouched; anything else takes the
     * shipped default and announces itself once per account. The note is a log
     * literal carrying the account label and the operator's own unreadable
     * word — chat copy it is not, so it needs no lang key.
     */
    private function normaliseDmPolicy(mixed $value, string $account): string
    {
        $policy = \is_scalar($value) ? \trim((string) $value) : '';
        if (\in_array($policy, self::DM_POLICIES, true)) {
            return $policy;
        }

        if (!isset($this->dmPolicyWarned[$account])) {
            $this->dmPolicyWarned[$account] = true;
            $this->log->warn('channels.msteams.dm_policy_unknown', ['account' => $account, 'policy' => $policy]);
        }

        return self::DM_POLICY_DEFAULT;
    }

    private function faceForAccount(string $account): ?MsTeamsAccount
    {
        foreach ($this->faces as $face) {
            if ($face->accountName() === $account) {
                return $face;
            }
        }

        return null;
    }

    /**
     * kid → PEM signing roster, refreshed lazily by the Jwt cache.
     *
     * A cold http(s) roster is never fetched on the request path
     * (candy-msteams-006): the first cold ask arms a background refresh
     * on the loop's next tick and is REFUSED immediately, so an inbound
     * activity returns without ever awaiting the network. The refusal
     * rides the same 'roster' channel — the webhook still logs
     * jwks_roster_unavailable, and Jwt's ROSTER_FAILURE_SECONDS window
     * still bounds the re-dial; once the deferred fetch lands, later
     * asks observe the populated roster. A file:// mirror is a local
     * read that stalls on nothing, so it stays inline.
     *
     * Config authority (S13): the URL comes only from the trusted
     * transport.jwksUrl / MSTEAMS_JWKS_URL config — never from wire
     * data — and Endpoint floors it to https (loopback http only behind
     * the explicit insecureLoopbackProxy opt-in). Every read mode shares
     * one body cap and one short timeout, with peer verification
     * explicit.
     *
     * @param (callable(string): string)|null $transport test seam — the
     *        default dials $jwksUrl; fakes replace the wire only, never
     *        the cap, parse, or PEM build.
     *
     * @return \Closure(): array<string,string>
     */
    private function rosterProvider(string $jwksUrl, LoopInterface $loop, ?callable $transport = null): \Closure
    {
        $slot = new class {
            /** @var array<string,string>|null */
            public ?array $roster = null;

            public bool $pending = false;
        };

        return function () use ($jwksUrl, $loop, $transport, $slot): array {
            if (\str_starts_with($jwksUrl, 'file://')) {
                return $this->readRoster($jwksUrl, $transport);
            }
            if ($slot->roster !== null) {
                return $slot->roster;
            }
            if (!$slot->pending) {
                $slot->pending = true;
                $loop->futureTick(function () use ($jwksUrl, $transport, $slot): void {
                    try {
                        $roster = $this->readRoster($jwksUrl, $transport);
                    } catch (\Throwable $e) {
                        $slot->pending = false;
                        $this->log?->warn('channels.msteams.jwks_roster_fetch_failed', ['error' => $e->getMessage()]);

                        return;
                    }
                    $slot->pending = false;
                    if ($roster !== []) {
                        $slot->roster = $roster;
                    }
                });
            }
            // Fail closed: a cold roster refuses the request rather than
            // parking the webhook on the network.
            throw new JwtException('signing-key roster fetch deferred to the event loop', 'roster');
        };
    }

    /**
     * One bounded roster dial: fetch (through the seam when given), cap
     * the body, parse, and build kid → PEM. An unreachable, oversized,
     * or unparseable roster is a refusal, never partial data.
     *
     * @param (callable(string): string)|null $transport
     *
     * @return array<string,string>
     */
    private function readRoster(string $jwksUrl, ?callable $transport): array
    {
        if ($transport !== null) {
            $raw = $transport($jwksUrl);
        } else {
            $handle = @fopen($jwksUrl, 'rb', false, stream_context_create([
                'http' => ['timeout' => self::ROSTER_FETCH_TIMEOUT_SECONDS, 'header' => "User-Agent: candy-code-msteams-bundle/0.1\r\n"],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
            ]));
            if ($handle === false) {
                throw new JwtException('signing-key roster unreachable', 'roster');
            }
            try {
                $raw = @stream_get_contents($handle, self::ROSTER_MAX_BYTES + 1);
            } finally {
                @fclose($handle);
            }
            if ($raw === false) {
                throw new JwtException('signing-key roster unreachable', 'roster');
            }
        }
        if (\strlen($raw) > self::ROSTER_MAX_BYTES) {
            throw new JwtException('signing-key roster exceeds the ' . self::ROSTER_MAX_BYTES . ' byte cap', 'roster');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new JwtException('signing-key roster is not JSON', 'roster');
        }
        $keys = [];
        foreach ((array) ($decoded['keys'] ?? []) as $jwk) {
            if (is_array($jwk) && ($jwk['use'] ?? 'sig') === 'sig') {
                try {
                    $keys[(string) ($jwk['kid'] ?? '')] = Jwk::toPem($jwk);
                } catch (JwtException) {
                    // A single unreadable roster entry never kills the
                    // set — Microsoft rotates keys by overlapping kids.
                    continue;
                }
            }
        }

        return $keys;
    }

    /** @param array<string,mixed> $payload */
    private static function json(int $status, array $payload): ResponseInterface
    {
        return new \GuzzleHttp\Psr7\Response(
            $status,
            ['Content-Type' => 'application/json'],
            (string) json_encode($payload, \JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
