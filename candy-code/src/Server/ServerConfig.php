<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\ServeProtocol\Protocol;

/**
 * Everything `candy-code serve` binds, admits and serves with, resolved once
 * at start (Appendix O §4.7, §8.3, §8.4).
 *
 * SECURE BY DEFAULT, and each default is a decision rather than a convenience:
 * loopback only, port 7420, no extra origins or hosts, no bypass. A wider
 * setting has to be asked for, and the two that open the box to the network or
 * hand clients the bypass modes are flags or user-tier keys only — never a
 * project file, because a cloned repository must not be able to open a port.
 *
 * PRECEDENCE, per value: the `serve` flag, then its `CANDY_CODE_SERVER_*`
 * variable, then the user-config `server.*` key, then the default. The highest
 * source that is SET wins outright; lists are not merged across sources, so
 * what a flag says is exactly what the server allows.
 */
final class ServerConfig
{
    public const DEFAULT_HOST = '127.0.0.1';

    /** User decision (Appendix O §4.7): fixed, memorable, unassigned. */
    public const DEFAULT_PORT = 7420;

    /** The one WebSocket subprotocol this server speaks (Appendix O §6.1). */
    public const SUBPROTOCOL = Protocol::SUBPROTOCOL;

    /**
     * The protocol MAJOR `/api/health` reports. The method and event roster
     * that version names is O-3b's; the integer is the transport's promise.
     */
    public const PROTOCOL_MAJOR = Protocol::MAJOR;

    /** A non-browser client may carry its token as `candy-code.auth.<token>`. */
    public const AUTH_SUBPROTOCOL_PREFIX = Protocol::AUTH_SUBPROTOCOL_PREFIX;

    /**
     * One client message FIELD's byte ceiling (a prompt, a task). Image
     * payloads are not exempt by field: `session.send`'s images share this
     * transport and get their own decoded-bytes budget at the handler
     * ({@see \SugarCraft\Code\Protocol\Methods\TurnMethods::MAX_IMAGE_TOTAL_BYTES}).
     */
    public const MAX_CLIENT_MESSAGE_BYTES = 1_048_576;

    /**
     * Client→server WebSocket message ceiling. Sized for an image-paste
     * `session.send`: up to four 5 MiB base64 payloads plus the prompt
     * (uploads rode this lane in, plan_comparison WEB-5b).
     */
    public const MAX_CLIENT_FRAME_BYTES = 16_777_216;

    /** Every HTTP API body is a few hundred bytes; anything near this is hostile. */
    public const MAX_API_BODY_BYTES = 65_536;

    /** In-flight HTTP requests across all clients. */
    public const MAX_CONCURRENT_REQUESTS = 32;

    /** Hosts a bind may name without `--allow-remote`. */
    public const LOOPBACK_HOSTS = ['127.0.0.1', '::1', 'localhost'];

    /** Appendix O §4.4: sessions open at once (`server.maxOpenSessions`). */
    public const DEFAULT_MAX_OPEN_SESSIONS = 32;

    /** Appendix O §4.4: turns in flight at once (`server.maxConcurrentTurns`). */
    public const DEFAULT_MAX_CONCURRENT_TURNS = 4;

    /** Appendix O §6.7: 0 waits for a permission answer forever (`server.askTimeoutSeconds`). */
    public const DEFAULT_ASK_TIMEOUT_SECONDS = 0.0;

    /** AUT-6: the `webhooks` key's per-minute default when a hook names no `rate`. */
    public const DEFAULT_HOOK_RATE_PER_MINUTE = 6;

    /** AUT-6: a hook rate is calls per minute; this bounds the window's memory. */
    public const MAX_HOOK_RATE_PER_MINUTE = 600;

    /** AUT-6: a secret below this is guessable entropy, not a credential. */
    public const MIN_HOOK_SECRET_BYTES = 32;

    /** AUT-6: `POST /api/hooks/{name}` — the inbound webhook route prefix. */
    public const HOOK_ROUTE_PREFIX = '/api/hooks/';

    /**
     * The inbound signature schemes a `webhooks` row may name. The
     * named header carries `sha256=` followed by the lowercase hex HMAC-SHA256
     * of the RAW request body keyed by the row's secret — the scheme chooses
     * ONLY the header pair; a `deliveryHeader` of null means delivery-id dedupe
     * is opt-in (generic senders carry no standard id).
     *
     * @var array<string,array{header:string,deliveryHeader:string|null}>
     */
    public const INBOUND_SIGNATURE_SCHEMES = [
        'github-sha256' => ['header' => 'x-hub-signature-256', 'deliveryHeader' => 'x-github-delivery'],
        'hmac-sha256' => ['header' => 'x-signature', 'deliveryHeader' => null],
    ];

    /**
     * Appendix O §4.6: how long a stopping server waits for running turns
     * (`server.drainSeconds`). Kept well inside `serve stop`'s own wait, which
     * stretches to cover a longer configured drain.
     */
    public const DEFAULT_DRAIN_SECONDS = 10.0;

    /**
     * @param list<string> $allowedOrigins normalised `scheme://host[:port]`
     * @param list<string> $allowedHosts   lower-cased `host` or `host:port`
     * @param list<string> $trustedProxies IPs or CIDRs whose X-Forwarded-* count
     * @param list<string> $interfaceAddresses this machine's own IPs, for a wildcard bind ({@see InterfaceAddresses})
     * @param list<string> $allowedIps     client IPs/CIDRs admitted beside loopback; empty admits every address ({@see Http\ClientAddressGuard})
     * @param bool         $dirBrowse      whether `fs.listDirs` and the browse-rooted `workspace.open` answer
     * @param bool         $dirBrowseLocalOnly whether they answer only a client on this machine, because nobody asked for more ({@see withDirBrowse()})
     * @param bool $clientTools whether `tools.client.*` answers at all — off means every client-hosted tool call is refused with kind `client_tools_disabled`
     * @param string|null  $browseRoot     the directory they are confined to (resolved by {@see \SugarCraft\Code\Cli\Serve::config()}; null = not named)
     * @param string|null  $localBrowseRoot the same for a direct client of a server only this machine can reach, where it differs ({@see withBrowseRoot()})
     * @param array<string,array{secret:string,prompt:string,permissionMode:PermissionMode|null,rate:int,timeoutSeconds:int|null,signature:null|array{scheme:string,header:string,deliveryHeader:string|null}}> $webhooks
     *                                     AUT-6 inbound webhook hooks, validated at launch ({@see self::webhooksValue()}); empty = the route is not mounted at all
     * @param string|null  $tlsCert        C-WEB-5.a: the PEM certificate the public listener serves with; null (with null {@see $tlsKey}) = plain HTTP ({@see self::withTls()})
     * @param string|null  $tlsKey         the PEM private key paired with {@see $tlsCert}; validated together at launch
     */
    private function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly bool $allowRemote,
        public readonly array $allowedOrigins,
        public readonly array $allowedHosts,
        public readonly array $trustedProxies,
        public readonly ?string $webRoot,
        public readonly bool $web,
        public readonly bool $allowBypass,
        public readonly bool $allowRoot,
        public readonly PermissionMode $permissionMode,
        public readonly string $stateDir,
        public readonly ?string $root,
        public readonly int $maxOpenSessions = self::DEFAULT_MAX_OPEN_SESSIONS,
        public readonly int $maxConcurrentTurns = self::DEFAULT_MAX_CONCURRENT_TURNS,
        public readonly float $askTimeoutSeconds = self::DEFAULT_ASK_TIMEOUT_SECONDS,
        public readonly float $drainSeconds = self::DEFAULT_DRAIN_SECONDS,
        public readonly array $interfaceAddresses = [],
        public readonly array $allowedIps = [],
        public readonly bool $dirBrowse = false,
        public readonly bool $clientTools = false,
        public readonly ?string $browseRoot = null,
        public readonly array $webhooks = [],
        public readonly ?string $tlsCert = null,
        public readonly ?string $tlsKey = null,
        public readonly bool $dirBrowseLocalOnly = false,
        public readonly ?string $localBrowseRoot = null,
    ) {
    }

    public static function new(string $stateDir): self
    {
        return new self(
            self::DEFAULT_HOST,
            self::DEFAULT_PORT,
            false,
            [],
            [],
            [],
            null,
            true,
            false,
            false,
            PermissionMode::Default,
            $stateDir,
            null,
        );
    }

    /**
     * The configuration a `serve` launch runs with.
     *
     * @param array<string, string|true> $flags      the verb's own flags ({@see \SugarCraft\Code\Cli\ParsedArgs::$subcommandFlags})
     * @param array<string, string>      $env        the process environment
     * @param array<string, mixed>       $userConfig `~/.candy-code/config.json`, decoded
     *
     * @throws ServerConfigException naming the value and why it was refused
     */
    public static function resolve(
        array $flags,
        array $env,
        array $userConfig,
        string $defaultStateDir,
        ?string $permissionModeFlag = null,
        ?string $root = null,
    ): self {
        $pick = static function (string $flag, string $variable, string $key) use ($flags, $env, $userConfig): mixed {
            if (isset($flags[$flag]) && \is_string($flags[$flag])) {
                return $flags[$flag];
            }
            if (isset($env[$variable]) && \trim($env[$variable]) !== '') {
                return \trim($env[$variable]);
            }

            return $userConfig[$key] ?? null;
        };

        $config = self::new(self::stateDirFrom($env, $defaultStateDir));

        $host = $pick('--host', 'CANDY_CODE_SERVER_HOST', 'server.host');
        if ($host !== null) {
            $config = $config->withHost(self::stringValue('server host', $host));
        }

        $port = $pick('--port', 'CANDY_CODE_SERVER_PORT', 'server.port');
        if ($port !== null) {
            $config = $config->withPort(self::portValue($port));
        }

        $origins = $pick('--allowed-origin', 'CANDY_CODE_SERVER_ALLOWED_ORIGINS', 'server.allowedOrigins');
        if ($origins !== null) {
            $config = $config->withAllowedOrigins(self::listValue('allowed origins', $origins));
        }

        $hosts = $pick('--allowed-host', 'CANDY_CODE_SERVER_ALLOWED_HOSTS', 'server.allowedHosts');
        if ($hosts !== null) {
            $config = $config->withAllowedHosts(self::listValue('allowed hosts', $hosts));
        }
        $ips = $pick('--allowed-ips', 'CANDY_CODE_SERVER_ALLOWED_IPS', 'server.allowedIps');
        if ($ips !== null) {
            $config = $config->withAllowedIps(self::listValue('allowed IPs', $ips));
        }
        if (isset($userConfig['server.trustedProxies'])) {
            $config = $config->withTrustedProxies(self::listValue('trusted proxies', $userConfig['server.trustedProxies']));
        }

        $webRoot = $flags['--web-root'] ?? (isset($env['CANDY_CODE_SERVER_WEB_ROOT']) && $env['CANDY_CODE_SERVER_WEB_ROOT'] !== '' ? $env['CANDY_CODE_SERVER_WEB_ROOT'] : null);
        if (\is_string($webRoot)) {
            $config = $config->withWebRoot($webRoot);
        }

        if (isset($userConfig['server.maxOpenSessions'])) {
            $config = $config->withMaxOpenSessions(self::countValue('server.maxOpenSessions', $userConfig['server.maxOpenSessions'], 1));
        }
        if (isset($userConfig['server.maxConcurrentTurns'])) {
            $config = $config->withMaxConcurrentTurns(self::countValue('server.maxConcurrentTurns', $userConfig['server.maxConcurrentTurns'], 1));
        }
        if (isset($userConfig['server.drainSeconds'])) {
            $config = $config->withDrainSeconds(self::secondsValue('server.drainSeconds', $userConfig['server.drainSeconds']));
        }
        if (isset($userConfig['server.askTimeoutSeconds'])) {
            $config = $config->withAskTimeoutSeconds(self::secondsValue('server.askTimeoutSeconds', $userConfig['server.askTimeoutSeconds']));
        }

        $dirBrowse = $userConfig['server.dirBrowse'] ?? null;
        if ($dirBrowse !== null && !\is_bool($dirBrowse)) {
            throw new ServerConfigException(Lang::t('serve.dir_browse.not_bool'));
        }
        if (isset($flags['--allow-dir-browse'])) {
            $dirBrowse = true;
        }
        // Given together, the flag that shows less wins.
        if (isset($flags['--no-dir-browse'])) {
            $dirBrowse = false;
        }
        // Key-only — there is deliberately no command-line flag
        // for this door; the user config is its single switch.
        $clientToolsKey = $userConfig['server.clientTools'] ?? false;
        if (!\is_bool($clientToolsKey)) {
            throw new ServerConfigException('server.clientTools in the user config must be true or false');
        }
        $browseRoot = $flags['--browse-root'] ?? $userConfig['server.browseRoot'] ?? null;
        if ($browseRoot !== null) {
            $config = $config->withBrowseRoot(self::stringValue('server.browseRoot', $browseRoot));
        }

        $allowBypassKey = $userConfig['server.allowBypass'] ?? false;
        if (!\is_bool($allowBypassKey)) {
            throw new ServerConfigException('server.allowBypass in the user config must be true or false');
        }

        // AUT-6: `webhooks` is top-level (not `server.*`) because it names
        // hooks, not server knobs — but it is read and validated HERE, at
        // launch, so one malformed hook is a startup refusal (exit 2), never a
        // half-mounted route or a surprise on the first delivery.
        if (isset($userConfig['webhooks'])) {
            $config = $config->withWebhooks(self::webhooksValue($userConfig['webhooks']));
        }

        // C-WEB-5.a: built-in TLS is flag-only — no env var, no config key.
        // A certificate path in a persisted config would outlive the operator
        // who chose it and silently change what the next launch serves over;
        // like `--detach`, TLS is decided at the command line, every time.
        if (isset($flags['--tls-cert']) || isset($flags['--tls-key'])) {
            $config = $config->withTls(
                isset($flags['--tls-cert']) ? self::stringValue('server tls certificate path', $flags['--tls-cert']) : null,
                isset($flags['--tls-key']) ? self::stringValue('server tls key path', $flags['--tls-key']) : null,
            );
        }

        $mode = $permissionModeFlag;
        if ($mode === null && isset($env['CANDY_CODE_PERMISSION_MODE']) && \trim($env['CANDY_CODE_PERMISSION_MODE']) !== '') {
            $mode = \trim($env['CANDY_CODE_PERMISSION_MODE']);
        }
        if ($mode !== null) {
            $parsed = PermissionMode::tryFrom($mode);
            if ($parsed === null) {
                throw new ServerConfigException(\sprintf(
                    'permission mode "%s" is not one of: %s',
                    $mode,
                    \implode(', ', \array_map(static fn (PermissionMode $m): string => $m->value, PermissionMode::cases())),
                ));
            }
            $config = $config->withPermissionMode($parsed);
        }

        $config = $config
            ->withAllowRemote(isset($flags['--allow-remote']))
            ->withWeb(!isset($flags['--no-web']))
            ->withAllowBypass(isset($flags['--allow-bypass']) || $allowBypassKey)
            ->withAllowRoot(isset($flags['--allow-root']))
            ->withClientTools($clientToolsKey)
            ->withRoot($root);

        // Last, because "not set" is answered by everything above.
        return $dirBrowse === null
            ? $config->withDirBrowse($config->isLocalOnly(), localOnly: true)
            : $config->withDirBrowse($dirBrowse);
    }

    /**
     * `CANDY_CODE_SERVER_DIR`, else the caller's default (`~/.candy-code/server`).
     *
     * @param array<string, string> $env
     */
    public static function stateDirFrom(array $env, string $default): string
    {
        $dir = $env['CANDY_CODE_SERVER_DIR'] ?? '';

        return \trim($dir) === '' ? $default : \rtrim($dir, '/');
    }

    public function withHost(string $host): self
    {
        $host = \strtolower(\trim($host, " \t[]"));
        if ($host === 'localhost') {
            $host = self::DEFAULT_HOST;
        }
        if (@\inet_pton($host) === false) {
            throw new ServerConfigException(\sprintf(
                'server host "%s" is not an IP address (use 127.0.0.1, ::1 or localhost, or an interface address with --allow-remote)',
                $host,
            ));
        }

        return $this->mutate(host: $host);
    }

    public function withPort(int $port): self
    {
        if ($port < 0 || $port > 65535) {
            throw new ServerConfigException(\sprintf('server port %d is outside 0-65535', $port));
        }

        return $this->mutate(port: $port);
    }

    public function withAllowRemote(bool $allowRemote): self
    {
        return $this->mutate(allowRemote: $allowRemote);
    }

    /** @param list<string> $origins */
    public function withAllowedOrigins(array $origins): self
    {
        return $this->mutate(allowedOrigins: \array_values(\array_unique(\array_map(self::normaliseOrigin(...), $origins))));
    }

    /**
     * `host` or `host:port`, lower-cased, an IPv6 address bracketed (a bare
     * `::1` is taken as the address, not as a port).
     *
     * @param list<string> $hosts
     */
    public function withAllowedHosts(array $hosts): self
    {
        $normalised = [];
        foreach ($hosts as $host) {
            $host = \strtolower(\trim($host));
            if (\str_contains($host, ':') && !\str_starts_with($host, '[') && @\inet_pton($host) !== false) {
                $host = '[' . $host . ']';
            }
            if (
                $host === ''
                || \preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::(\d{1,5}))?$/', $host, $m) !== 1
                || (\str_starts_with($m[1], '[') && @\inet_pton(\substr($m[1], 1, -1)) === false)
                || (isset($m[2]) && (int) $m[2] > 65535)
            ) {
                throw new ServerConfigException(Lang::t('cli.serve.config.allowed_host_invalid', ['host' => $host]));
            }
            $normalised[] = $host;
        }

        return $this->mutate(allowedHosts: \array_values(\array_unique($normalised)));
    }

    /**
     * This machine's own addresses ({@see InterfaceAddresses::detect()}),
     * which a wildcard `--allow-remote` bind answers to and names in its
     * sign-in URLs ({@see reachableHosts()}).
     *
     * @param list<string> $addresses
     */
    public function withInterfaceAddresses(array $addresses): self
    {
        return $this->mutate(interfaceAddresses: InterfaceAddresses::usable($addresses));
    }

    /**
     * The client addresses admitted beside loopback ({@see Http\ClientAddressGuard}):
     * IPs or CIDRs, IPv4-mapped IPv6 ones stored as the IPv4 they carry. An
     * empty list turns the filter off.
     *
     * @param list<string> $ips
     */
    public function withAllowedIps(array $ips): self
    {
        $normalised = [];
        foreach ($ips as $ip) {
            $range = Http\ClientAddress::normaliseRange($ip);
            if ($range === null) {
                throw new ServerConfigException(Lang::t('serve.allowed_ips.invalid', ['entry' => \trim($ip)]));
            }
            $normalised[] = $range;
        }

        return $this->mutate(allowedIps: \array_values(\array_unique($normalised)));
    }

    /** @param list<string> $proxies */
    public function withTrustedProxies(array $proxies): self
    {
        foreach ($proxies as $proxy) {
            if (!Http\ClientAddress::isValidRange($proxy)) {
                throw new ServerConfigException(\sprintf('trusted proxy "%s" is not an IP address or CIDR range', $proxy));
            }
        }

        return $this->mutate(trustedProxies: \array_values($proxies));
    }

    /**
     * Whether a signed-in client may list directories under {@see $browseRoot}
     * (`fs.listDirs`) and open a workspace there to start a session in. A
     * launch turns it on when `--allow-dir-browse` or `server.dirBrowse` asks
     * for it, and by itself when {@see isLocalOnly()} holds.
     *
     * $localOnly records that the owner did not ask for it and got it only
     * because the server looked local. The configuration cannot prove that
     * nothing forwards to the port, so {@see \SugarCraft\Code\Protocol\DirBrowseAccess}
     * then also wants each connection to be a direct one.
     */
    public function withDirBrowse(bool $dirBrowse, bool $localOnly = false): self
    {
        return $this->mutate(dirBrowse: $dirBrowse, dirBrowseLocalOnly: $dirBrowse && $localOnly);
    }

    /**
     * Whether the client-hosted tools door is open at all. Off
     * answers every `tools.client.*` call with kind `client_tools_disabled` —
     * registration and result alike, so a client can neither announce tools
     * nor settle a call it learned about before the door shut.
     */
    public function withClientTools(bool $clientTools): self
    {
        return $this->mutate(clientTools: $clientTools);
    }

    /**
     * The directory browsing is confined to; null = not named, so {@see \SugarCraft\Code\Cli\Serve::config()} picks it.
     *
     * $local is what it is instead for a client that connected straight from
     * a program of the server's own user, while only this machine can reach
     * the server: nobody named a root, and what such a client may see must not
     * be what one behind a proxy gets.
     */
    public function withBrowseRoot(?string $browseRoot, ?string $local = null): self
    {
        return $this->mutate(browseRoot: $browseRoot === null || \trim($browseRoot) === '' ? null : $browseRoot, localBrowseRoot: $local);
    }

    /**
     * AUT-6: the inbound webhook hooks. Values arrive validated ({@see self::webhooksValue()});
     * an empty map means `/api/hooks/{name}` is not mounted at all — the endpoint
     * answers its 404 like any unknown path, so the feature is default-off by
     * construction rather than by a flag.
     *
     * @param array<string,array{secret:string,prompt:string,permissionMode:PermissionMode|null,rate:int,timeoutSeconds:int|null,signature:null|array{scheme:string,header:string,deliveryHeader:string|null}}> $webhooks
     */
    public function withWebhooks(array $webhooks): self
    {
        return $this->mutate(webhooks: $webhooks);
    }

    /**
     * C-WEB-5.a: turn on built-in TLS for the public listener. Both paths or
     * neither — a lone `--tls-cert` (or lone `--tls-key`) is refused rather
     * than silently serving cleartext while the operator believes otherwise.
     *
     * The pair is validated here, at launch, so a bad path, an unreadable or
     * mismatched certificate, or a world-readable key is a startup refusal
     * (exit 2) — never a surprise on the first connection, and never a private
     * key that another user on the machine can read. {@see \React\Socket\SecureServer}
     * loads the material lazily per connection, so without this check a broken
     * pair would only surface as an `error` event after clients arrived.
     *
     * The key must not be group- or world-readable (mode bits in 0o077 set):
     * a TLS endpoint whose private key leaks is no endpoint at all.
     */
    public function withTls(?string $tlsCert, ?string $tlsKey): self
    {
        if (($tlsCert === null) !== ($tlsKey === null)) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.needs_both'));
        }
        if ($tlsCert === null || $tlsKey === null) {
            return $this->mutate(tlsCert: null, tlsKey: null);
        }
        if (!\function_exists('openssl_x509_check_private_key')) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.no_openssl'));
        }
        foreach (['certificate' => $tlsCert, 'key' => $tlsKey] as $what => $path) {
            if (!\is_file($path) || !\is_readable($path)) {
                throw new ServerConfigException(Lang::t('cli.serve.tls.missing', ['what' => $what, 'path' => $path]));
            }
        }
        if (\SugarCraft\Core\Util\FileMode::enforced() && (@\fileperms($tlsKey) & 0o077) !== 0) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.key_open', ['path' => $tlsKey]));
        }
        $certPem = @\file_get_contents($tlsCert);
        $keyPem = @\file_get_contents($tlsKey);
        if ($certPem === false || $keyPem === false) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.missing', ['what' => 'certificate or key', 'path' => $tlsCert . ' / ' . $tlsKey]));
        }
        $x509 = @\openssl_x509_read($certPem);
        if ($x509 === false) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.cert_unreadable', ['path' => $tlsCert]));
        }
        $private = @\openssl_pkey_get_private($keyPem);
        if ($private === false) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.key_unreadable', ['path' => $tlsKey]));
        }
        if (@\openssl_x509_check_private_key($x509, $private) !== true) {
            throw new ServerConfigException(Lang::t('cli.serve.tls.mismatch', ['cert' => $tlsCert, 'key' => $tlsKey]));
        }

        return $this->mutate(tlsCert: $tlsCert, tlsKey: $tlsKey);
    }

    /** Whether the public listener serves over TLS ({@see self::withTls()}). */
    public function hasTls(): bool
    {
        return $this->tlsCert !== null && $this->tlsKey !== null;
    }

    /** The URL scheme a browser reaches this server over: `https` with TLS, else `http`. */
    public function urlScheme(): string
    {
        return $this->hasTls() ? 'https' : 'http';
    }

    public function withWebRoot(?string $webRoot): self
    {
        return $this->mutate(webRoot: $webRoot === null || $webRoot === '' ? null : \rtrim($webRoot, '/'));
    }

    public function withWeb(bool $web): self
    {
        return $this->mutate(web: $web);
    }

    public function withAllowBypass(bool $allowBypass): self
    {
        return $this->mutate(allowBypass: $allowBypass);
    }

    public function withAllowRoot(bool $allowRoot): self
    {
        return $this->mutate(allowRoot: $allowRoot);
    }

    public function withPermissionMode(PermissionMode $permissionMode): self
    {
        return $this->mutate(permissionMode: $permissionMode);
    }

    public function withStateDir(string $stateDir): self
    {
        return $this->mutate(stateDir: $stateDir);
    }

    public function withRoot(?string $root): self
    {
        return $this->mutate(root: $root);
    }

    public function withMaxOpenSessions(int $maxOpenSessions): self
    {
        if ($maxOpenSessions < 1) {
            throw new ServerConfigException(\sprintf('server.maxOpenSessions must be at least 1; got %d', $maxOpenSessions));
        }

        return $this->mutate(maxOpenSessions: $maxOpenSessions);
    }

    public function withMaxConcurrentTurns(int $maxConcurrentTurns): self
    {
        if ($maxConcurrentTurns < 1) {
            throw new ServerConfigException(\sprintf('server.maxConcurrentTurns must be at least 1; got %d', $maxConcurrentTurns));
        }

        return $this->mutate(maxConcurrentTurns: $maxConcurrentTurns);
    }

    /** 0 stops at once, cancelling whatever runs. */
    public function withDrainSeconds(float $seconds): self
    {
        if ($seconds < 0) {
            throw new ServerConfigException('server.drainSeconds must not be negative');
        }

        return $this->mutate(drainSeconds: $seconds);
    }

    /** 0 (the default) waits for a permission answer forever. */
    public function withAskTimeoutSeconds(float $seconds): self
    {
        if ($seconds < 0) {
            throw new ServerConfigException('server.askTimeoutSeconds must not be negative');
        }

        return $this->mutate(askTimeoutSeconds: $seconds);
    }

    /** Whether the bind address is this machine only. */
    public function isLoopback(): bool
    {
        return \in_array($this->host, self::LOOPBACK_HOSTS, true)
            || \str_starts_with($this->host, '127.');
    }

    /**
     * Whether nothing in this configuration lets anyone but this machine reach
     * the server. A loopback bind alone does not say so: a reverse proxy or a
     * tunnel on the machine passes the outside on to it. Each of the other
     * settings only makes sense when something does (`webhooks` too: their
     * senders are elsewhere), so any of them means "not known to be local".
     */
    public function isLocalOnly(): bool
    {
        return $this->isLoopback()
            && !$this->allowRemote
            && $this->trustedProxies === []
            && $this->allowedHosts === []
            && $this->allowedOrigins === []
            && $this->allowedIps === []
            && $this->webhooks === [];
    }

    /** Whether the bind address is every interface: `0.0.0.0` or `::`. */
    public function isWildcard(): bool
    {
        $packed = @\inet_pton($this->host);

        return $packed === "\0\0\0\0" || $packed === \str_repeat("\0", 16);
    }

    /**
     * The hosts, as a URL authority spells them (no port), that a client on
     * another machine dials this server under: the bind address, or — on a
     * wildcard `--allow-remote` bind — each of this machine's
     * {@see $interfaceAddresses} (IPv4 only on `0.0.0.0`), falling back to
     * loopback when there are none. The first is the one a single URL names.
     *
     * @return list<string>
     */
    public function reachableHosts(): array
    {
        if (!$this->isWildcard() || !$this->allowRemote) {
            return [$this->hostForUrl()];
        }
        $v4Only = \strlen((string) @\inet_pton($this->host)) === 4;
        $hosts = [];
        foreach ($this->interfaceAddresses as $address) {
            if (\str_contains($address, ':')) {
                if (!$v4Only) {
                    $hosts[] = '[' . $address . ']';
                }
                continue;
            }
            $hosts[] = $address;
        }

        return $hosts !== [] ? $hosts : [$v4Only ? self::DEFAULT_HOST : '[::1]'];
    }

    /** The `tcp://` URI the listener binds, IPv6 bracketed. */
    public function bindUri(): string
    {
        return 'tcp://' . $this->hostForUrl() . ':' . $this->port;
    }

    /** The host as a URL authority spells it (IPv6 bracketed). */
    public function hostForUrl(): string
    {
        return \str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;
    }

    /**
     * Whether a client may put a session in $mode (Appendix O §8.4).
     *
     * `bypass-permissions` and `dont-ask` answer every Ask without asking, so
     * over the wire they are refused unless the operator started the server
     * with `--allow-bypass` or `server.allowBypass: true`. Every other mode —
     * including the heuristic `auto` — is the client's to choose.
     */
    public function admitsPermissionMode(PermissionMode $mode): bool
    {
        return $this->allowBypass || !self::answersAsksWithoutAHuman($mode);
    }

    /** Why a client may not put a session in $mode, in words that name the way to allow it; null when it may. */
    public function permissionModeRefusal(PermissionMode $mode): ?string
    {
        return $this->admitsPermissionMode($mode) ? null : Lang::t('host.permissions.mode_not_admitted', ['mode' => $mode->value]);
    }

    /**
     * Whether this mode answers every permission ask without asking anyone
     * (AUT-6 MINOR-1 names the pair: `bypass-permissions`, `dont-ask`). One
     * spelling for the question, asked at the launch door
     * ({@see admitsPermissionMode()}) and at the schedule-row mode refusal
     * ({@see \SugarCraft\Code\Background\Schedule}) — two sites that must
     * agree about which two cases they mean. The hook doors ask NARROWER
     * questions since {@see hookRefusesMode()} for the configured
     * row and {@see hookPermissionModeFallback()} for the inherited mode,
     * because `dont-ask` answers an ask by REFUSING it — unattended is
     * exactly the posture it is safe in.
     */
    public static function answersAsksWithoutAHuman(PermissionMode $mode): bool
    {
        return \in_array($mode, [PermissionMode::BypassPermissions, PermissionMode::DontAsk], true);
    }

    /**
     * Whether a webhook row may name this mode (AUT-6-P2). This is NOT
     * {@see answersAsksWithoutAHuman()}'s question: what endangers a turn
     * nobody is watching is the mode that answers every permission ask YES —
     * `bypass-permissions`, and it alone. `dont-ask` answers every ask by
     * REFUSING it (it denies everything but reads), so a row naming it asks
     * for the strictest posture a turn can run; refusing that row taught
     * operators to omit the field instead — into the inheritance path below,
     * which until this step widened a dont-ask server's hooks to `default`.
     */
    public static function hookRefusesMode(PermissionMode $mode): bool
    {
        return $mode->isBypass();
    }

    /**
     * The mode an unmodeled webhook runs in (AUT-6 MINOR-1, clamped per
     * AUT-6-P2).
     *
     * A hook row that names no `permissionMode` inherits the server's, so the
     * server's mode can reach an unattended turn WITHOUT ever passing the
     * per-hook refusal in {@see webhooksValue()}. That refusal says a webhook
     * must not run bypass because no one is there to answer an ask, and the
     * inherited case is the same posture by the same reasoning: the
     * operator's `--allow-bypass` was a promise about sessions a human drives,
     * not about turns an inbound HTTP request starts. So the inheritance clamp
     * is the STRICTER of the server's mode and `default` (ordered by
     * {@see PermissionMode::strictness()}): `bypass-permissions`, `auto` and
     * `accept-edits` servers all land the hook on `default`, where every write
     * must be allowed first, while servers already stricter than `default`
     * (`plan`, `dont-ask`) keep their own mode — flattening THOSE to
     * `default` was the widening this step removes.
     *
     * And the asks `default` makes are not dead letters: the Serve.php hook
     * route spawns with `permissionAskTimeout` (the
     * `server.askTimeoutSeconds` window), so a clamped hook's ask DOES reach
     * the approvals relay and a human watching the server can answer it;
     * unanswered, it expires as a refusal. The clamp's promise is only that
     * no inbound request runs a write nothing allowed and nobody approved.
     */
    public function hookPermissionModeFallback(): string
    {
        return $this->permissionMode->stricterOf(PermissionMode::Default)->value;
    }

    /**
     * Why this configuration may not start, one sentence each; empty when it
     * may. Only CONFIGURATION reasons — the runtime ones (extensions, root)
     * are {@see Preflight}'s.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $problems = [];
        if (!$this->isLoopback() && !$this->allowRemote) {
            $problems[] = \sprintf(
                'refusing to bind %s: it is not a loopback address, and anyone who can reach the port can run code as you — pass --allow-remote (and put TLS in front of it)',
                $this->host,
            );
        }
        if (!$this->admitsPermissionMode($this->permissionMode)) {
            $problems[] = \sprintf(
                'refusing to serve sessions in %s mode: it answers every permission ask without asking — pass --allow-bypass (or set "server.allowBypass": true) to permit it',
                $this->permissionMode->value,
            );
        }

        return $problems;
    }

    private static function normaliseOrigin(string $origin): string
    {
        $parts = \parse_url(\trim($origin));
        if (!\is_array($parts)) {
            throw new ServerConfigException(\sprintf('allowed origin "%s" is not of the form http(s)://host[:port]', $origin));
        }
        $scheme = \strtolower((string) ($parts['scheme'] ?? ''));
        $host = \strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (
            !\in_array($scheme, ['http', 'https'], true)
            || $host === ''
            || ($path !== '' && $path !== '/')
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new ServerConfigException(\sprintf('allowed origin "%s" is not of the form http(s)://host[:port]', $origin));
        }

        $port = $parts['port'] ?? null;
        $default = $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $host . ($port === null || $port === $default ? '' : ':' . $port);
    }

    private static function stringValue(string $what, mixed $value): string
    {
        if (!\is_string($value) || \trim($value) === '') {
            throw new ServerConfigException($what . ' must be a non-empty string');
        }

        return \trim($value);
    }

    private static function portValue(mixed $value): int
    {
        if (\is_int($value)) {
            return $value;
        }
        if (\is_string($value) && \preg_match('/^\d{1,5}$/', \trim($value)) === 1) {
            return (int) \trim($value);
        }

        throw new ServerConfigException(\sprintf('server port "%s" is not a number', \is_scalar($value) ? (string) $value : \get_debug_type($value)));
    }

    private static function countValue(string $key, mixed $value, int $min): int
    {
        if (!\is_int($value) || $value < $min) {
            throw new ServerConfigException(\sprintf('%s in the user config must be a whole number of at least %d', $key, $min));
        }

        return $value;
    }

    private static function secondsValue(string $key, mixed $value): float
    {
        if ((!\is_int($value) && !\is_float($value)) || $value < 0) {
            throw new ServerConfigException(\sprintf('%s in the user config must be a number of seconds, 0 or more', $key));
        }

        return (float) $value;
    }

    /**
     * AUT-6: parse and validate the `webhooks` map at launch. Every refusal
     * names the hook and the field, because the operator is reading a startup
     * error, not debugging a live request.
     *
     * The floors, in order of severity:
     * - the name must be a URL segment we can route on (no traversal, no
     *   encoding games on `/api/hooks/`),
     * - the secret is the ONLY credential the route has; below
     *   {@see MIN_HOOK_SECRET_BYTES} it is guessable entropy — and when a row
     *   names a signature scheme ({@see self::INBOUND_SIGNATURE_SCHEMES}) the
     *   same secret becomes the HMAC key instead of a compared header value,
     * - a `permissionMode` of `bypass-permissions` is refused
     *   unconditionally — even under `--allow-bypass`, whose promise
     *   is about a HUMAN's client sessions ({@see hookRefusesMode()} asks
     *   exactly that narrower question; `dont-ask` is ACCEPTED because it
     *   never asks — it refuses). A webhook is nobody watching:
     *   remote input, headless agent, no one to answer an ask. That is the
     *   restrictive floor this feature ships behind,
     * - the prompt is the injection surface; it must exist (a hook with no
     *   prompt would run the payload as the whole instruction).
     *
     * Refusal text is an operator-only diagnostic, untranslated by the G-13
     * ruling (CALIBER_LEARNINGS 'G-13 CLASS RULING', S-V07): it names user-config
     * keys and hook settings to the person who edits `config.json` and reads the
     * serve startup output or log — never a chat or browser surface — so every
     * message here stays English, like {@see \SugarCraft\Code\Protocol\WebStrings}'s
     * server-side text. A message that DOES reach an end user is keyed through
     * `Lang::t` at its own seat (see `serve.browse_root.*`).
     *
     * @return array<string,array{secret:string,prompt:string,permissionMode:PermissionMode|null,rate:int,timeoutSeconds:int|null,signature:null|array{scheme:string,header:string,deliveryHeader:string|null}}>
     *
     * @throws ServerConfigException
     */
    public static function webhooksValue(mixed $value): array
    {
        if (!\is_array($value) || ($value !== [] && \array_is_list($value))) {
            throw new ServerConfigException('webhooks in the user config must be a map of hook name to its settings');
        }
        $hooks = [];
        foreach ($value as $name => $hook) {
            if (!\is_string($name) || \preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $name) !== 1) {
                throw new ServerConfigException(\sprintf(
                    'webhook "%s": the name must be %d characters or fewer of a-z, 0-9, underscore or hyphen, starting with a letter or digit',
                    (string) $name,
                    64,
                ));
            }
            if (!\is_array($hook) || \array_is_list($hook)) {
                throw new ServerConfigException(\sprintf('webhook "%s": its value must be a map of settings', $name));
            }
            $secret = $hook['secret'] ?? null;
            if (!\is_string($secret) || \strlen($secret) < self::MIN_HOOK_SECRET_BYTES) {
                throw new ServerConfigException(\sprintf(
                    'webhook "%s": secret must be a string of at least %d characters — it is the only thing between an inbound request and an agent turn',
                    $name,
                    self::MIN_HOOK_SECRET_BYTES,
                ));
            }
            $prompt = $hook['prompt'] ?? null;
            if (!\is_string($prompt) || \trim($prompt) === '') {
                throw new ServerConfigException(\sprintf('webhook "%s": prompt must be a non-empty string — the request body is spliced into it as untrusted data', $name));
            }
            $modeKey = $hook['permissionMode'] ?? null;
            if ($modeKey !== null) {
                if (!\is_string($modeKey) || PermissionMode::tryFrom($modeKey) === null) {
                    throw new ServerConfigException(\sprintf(
                        'webhook "%s": permission mode "%s" is not one of: %s',
                        $name,
                        \is_scalar($modeKey) ? (string) $modeKey : \get_debug_type($modeKey),
                        \implode(', ', \array_map(static fn (PermissionMode $m): string => $m->value, PermissionMode::cases())),
                    ));
                }
                $mode = PermissionMode::tryFrom($modeKey);
                if ($mode !== null && self::hookRefusesMode($mode)) {
                    throw new ServerConfigException(\sprintf(
                        'webhook "%s": permission mode "%s" is refused for hooks even with --allow-bypass — a webhook runs unattended, with no one to answer a permission ask',
                        $name,
                        $mode->value,
                    ));
                }
            } else {
                $mode = null;
            }
            $rate = $hook['rate'] ?? self::DEFAULT_HOOK_RATE_PER_MINUTE;
            if (!\is_int($rate) || $rate < 1 || $rate > self::MAX_HOOK_RATE_PER_MINUTE) {
                throw new ServerConfigException(\sprintf(
                    'webhook "%s": rate must be a whole number of deliveries per minute between 1 and %d',
                    $name,
                    self::MAX_HOOK_RATE_PER_MINUTE,
                ));
            }
            // Optional: a webhook run, like every agent, carries no default
            // timeout; a hook that names one bounds its own runs.
            $timeoutSeconds = $hook['timeoutSeconds'] ?? null;
            if ($timeoutSeconds !== null && (!\is_int($timeoutSeconds) || $timeoutSeconds < 1)) {
                throw new ServerConfigException(\sprintf('webhook "%s": timeoutSeconds must be a whole number of seconds of at least 1 (omit it for no limit)', $name));
            }
            $signatureSettings = $hook['signature'] ?? null;
            if ($signatureSettings === null) {
                $signature = null;
            } elseif (!\is_array($signatureSettings) || \array_is_list($signatureSettings)) {
                throw new ServerConfigException(\sprintf('webhook "%s": signature must be a map of {scheme, header?, deliveryHeader?}', $name));
            } else {
                $scheme = $signatureSettings['scheme'] ?? null;
                if (!\is_string($scheme) || !isset(self::INBOUND_SIGNATURE_SCHEMES[$scheme])) {
                    throw new ServerConfigException(\sprintf(
                        'webhook "%s": signature scheme "%s" is not one of: %s',
                        $name,
                        \is_scalar($scheme) ? (string) $scheme : \get_debug_type($scheme),
                        \implode(', ', \array_keys(self::INBOUND_SIGNATURE_SCHEMES)),
                    ));
                }
                $sigUnknown = \array_values(\array_diff(\array_keys($signatureSettings), ['scheme', 'header', 'deliveryHeader']));
                if ($sigUnknown !== []) {
                    throw new ServerConfigException(\sprintf('webhook "%s": signature unknown setting "%s"', $name, (string) $sigUnknown[0]));
                }
                $defaults = self::INBOUND_SIGNATURE_SCHEMES[$scheme];
                $signature = [
                    'scheme' => $scheme,
                    'header' => self::hookSignatureHeader($name, 'header', $signatureSettings['header'] ?? null, $defaults['header']),
                    'deliveryHeader' => self::hookSignatureHeader($name, 'deliveryHeader', $signatureSettings['deliveryHeader'] ?? null, $defaults['deliveryHeader']),
                ];
            }
            $unknown = \array_values(\array_diff(\array_keys($hook), ['secret', 'prompt', 'permissionMode', 'rate', 'timeoutSeconds', 'signature']));
            if ($unknown !== []) {
                throw new ServerConfigException(\sprintf('webhook "%s": unknown setting "%s"', $name, (string) $unknown[0]));
            }

            $hooks[$name] = ['secret' => $secret, 'prompt' => $prompt, 'permissionMode' => $mode, 'rate' => $rate, 'timeoutSeconds' => $timeoutSeconds, 'signature' => $signature];
        }

        return $hooks;
    }

    /**
     * One signature header name from the config — a lowercase
     * RFC 7230 token, or the scheme's default when the row omits it. Header
     * names are compared case-insensitively by the PSR-7 request itself; the
     * lower-casing here keeps a hand-typed `X-Hub-Signature-256` and the
     * scheme's own spelling behaving identically.
     *
     * @throws ServerConfigException
     */
    private static function hookSignatureHeader(string $hook, string $field, mixed $value, ?string $default): ?string
    {
        if ($value === null) {
            return $default;
        }
        if (\is_string($value) && \preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', \trim($value)) === 1) {
            return \strtolower(\trim($value));
        }

        throw new ServerConfigException(\sprintf('webhook "%s": signature %s must be an HTTP header name', $hook, $field));
    }

    /**
     * A comma-separated string (flag or variable) or a JSON array (config key).
     *
     * @return list<string>
     */
    private static function listValue(string $what, mixed $value): array
    {
        if (\is_string($value)) {
            return \array_values(\array_filter(\array_map('trim', \explode(',', $value)), static fn (string $v): bool => $v !== ''));
        }
        if (\is_array($value) && \array_is_list($value)) {
            $out = [];
            foreach ($value as $item) {
                if (!\is_string($item)) {
                    throw new ServerConfigException($what . ' must be a list of strings');
                }
                $out[] = $item;
            }

            return $out;
        }

        throw new ServerConfigException($what . ' must be a list of strings or a comma-separated string');
    }

    private function mutate(mixed ...$changes): self
    {
        $args = \get_object_vars($this);
        foreach ($changes as $name => $value) {
            $args[$name] = $value;
        }

        return new self(...$args);
    }
}
