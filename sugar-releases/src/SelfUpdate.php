<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

use Composer\InstalledVersions;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use SugarCraft\Core\Util\Sanitize;

/**
 * Phar self-update engine: replace the running phar with the latest published
 * one, verified before the swap, with the pre-swap copy kept for a one-shot
 * rollback. Everything app-specific (repo, tag prefix, asset names, pinned key,
 * Composer package, display name) is the {@see ReleaseSource}; the host parses
 * its own argv into {@see UpdateOptions} and supplies the running version.
 *
 *     SelfUpdate::new($source)->run(UpdateOptions::new()->withCheck(), $currentVersion)
 *
 * Extracted from candy-code's `Cli/SelfUpdate`; the fail-closed laws are
 * unchanged and pinned in this lib's SelfUpdateTest:
 *
 *  - PHAR-MODE ONLY: `\Phar::running(false)` empty (a Composer install) is a
 *    LOUD refusal naming the update command that fits the install shape, exit 1.
 *    A silent no-op there would report success while changing nothing.
 *  - LATEST means the newest release of THIS tool's tag family carrying BOTH
 *    required assets (see {@see ReleaseSelector}); two channels, stable
 *    (ordered by {@see Version::compare()}) and latest (rolling `<prefix>latest`,
 *    judged by commit identity). The release list is walked via
 *    `Link: rel="next"` hops by {@see ReleaseProvider} — same-authority
 *    containment and a five-page cap.
 *  - VERIFY BEFORE RENAME: the sidecar is fetched first and must parse to a
 *    lowercase 64-hex digest (its optional name must match the phar asset); the
 *    phar streams to a temp file IN THE PHAR'S OWN DIRECTORY, its sha256
 *    ({@see StreamedHash}: computed with bounded memory, P3-8) is compared
 *    with hash_equals(); with a key pinned the Ed25519 signature leg
 *    runs next (stream-safe signature over the sidecar body preferred, legacy
 *    raw-bytes signature accepted behind a deprecation notice, neither is a
 *    refusal; `--allow-unsigned` is the dev-only bypass and never skips the
 *    sha256 gate). Every download leg judges HTTP status.
 *  - ROLLBACK ONE-SHOT: the running phar is copied to `<phar>.old` before the
 *    rename; `--rollback` renames it back (consuming it) and touches no network.
 *    The live file's permission mode is carried onto temp and `.old`. The swap
 *    and rollback mechanics live in {@see Installer} (P3-8).
 *  - A shutdown hook sweeps the temp path, so a fatal between minting the temp
 *    and renaming it strands nothing.
 *  - WINDOWS CAVEAT: renaming over a running image fails on NT, so on Windows the
 *    verb never attempts that rename against itself: the verified bytes stage at
 *    `<phar>.new` and a detached {@see WindowsSwap} helper retries the rename
 *    until this process exits, logging to `<phar>.swap.log`; `--rollback` runs the
 *    same dance. The legs that CAN still die, die LOUD: a stage that cannot be
 *    placed reports `rename_failed`, an unspawnable helper `swap_spawn_failed`,
 *    with the running phar and `.old` untouched. A stage the helper abandoned is
 *    announced before the next update. On POSIX the fail-loud `rename_failed`
 *    leg is the documented answer, not a defect to route around.
 *  - TIME BOUNDS: connect ceiling, per-read ceiling and a low-speed stall pair,
 *    deliberately no total request timeout (a big phar on a slow link is
 *    legitimate work).
 *
 * EXITS: 0 up to date / swapped / rolled back; 1 refusals and failures, and
 * `--check` finding an update available; 2 usage errors.
 *
 * Report lines go to STDERR (or the stream given to {@see withErrorStream()}),
 * worded through the translator ({@see withTranslator()}, default {@see Lang}).
 * The `with*` seams below exist for the suite and for hosts that pin the world
 * (client, release URL, phar path, key, OS, swap launcher, retry policy) and
 * for the opt-in report behaviors ({@see withOldAnchorRefusal()},
 * {@see withDownloadNotice()}).
 */
final class SelfUpdate
{
    public const EXIT_OK = 0;

    public const EXIT_FAILURE = 1;

    public const EXIT_USAGE = 2;

    /**
     * The legacy raw-bytes signature leg must hold the whole phar in memory;
     * this is the slack added over the file's size when its memory_limit must be
     * raised for the duration of that one leg.
     */
    private const LEGACY_SIG_HEADROOM_BYTES = 67108864;

    private ?ClientInterface $http = null;

    private ?string $releasesUrl = null;

    private ?string $pharPath = null;

    private ?string $publicKey = null;

    private ?bool $windows = null;

    /** @var resource|null */
    private $errorStream = null;

    /** @var (\Closure(string, array<string, string>): string)|null */
    private ?\Closure $translator = null;

    /** @var (\Closure(int, string, string): bool)|null */
    private ?\Closure $swapLauncher = null;

    /** Retry budget for the network legs; null (default) = one attempt, the shipped shape. */
    private ?RetryPolicy $retries = null;

    /**
     * Whole-feed replacement for a non-GitHub source (BO-27); null keeps the
     * GitHub default chain. Deliberately a plain property: the immutable
     * carriers of this lib stay with the fluent engine knobs.
     */
    private ?ReleaseProviderInterface $providerOverride = null;

    /** Finding 157: refuse a swap while a `.old` anchor is unclaimed; default OFF keeps the retire-anyway law. */
    private bool $oldAnchorRefusal = false;

    /** Finding 138: announce the big fetch before it starts; default OFF (candy-code never printed it). */
    private bool $downloadNotice = false;

    private readonly ReleaseSelector $selector;

    private function __construct(private readonly ReleaseSource $source)
    {
        $this->selector = ReleaseSelector::for($source);
    }

    public static function new(ReleaseSource $source): self
    {
        return new self($source);
    }

    public function source(): ReleaseSource
    {
        return $this->source;
    }

    /** The HTTP client (a test mounts a fake release server as a Guzzle handler). */
    public function withHttp(?ClientInterface $http): self
    {
        $c = clone $this;
        $c->http = $http;

        return $c;
    }

    /** Override the first release-list page URL (default: {@see ReleaseSource::releasesUrl()}). */
    public function withReleasesUrl(?string $releasesUrl): self
    {
        $c = clone $this;
        $c->releasesUrl = $releasesUrl;

        return $c;
    }

    /**
     * Answer the update legs through a non-GitHub feed instead of the GitHub
     * default chain (a {@see GitLabReleaseProvider} or a
     * {@see StaticManifestReleaseProvider}). The override arrives fully
     * built: the engine's pinned http client, retry budget, and translator
     * do NOT ride it — construct the provider with its own seams.
     */
    public function withProvider(ReleaseProviderInterface $provider): self
    {
        $c = clone $this;
        $c->providerOverride = $provider;

        return $c;
    }

    /** The phar to swap; null asks the runtime (`\Phar::running(false)`). */
    public function withPharPath(?string $pharPath): self
    {
        $c = clone $this;
        $c->pharPath = $pharPath;

        return $c;
    }

    /** Override the pinned key for this run; '' is the keyless state, null reads the source. */
    public function withPublicKey(?string $publicKey): self
    {
        $c = clone $this;
        $c->publicKey = $publicKey;

        return $c;
    }

    /** Force the Windows relaunch-dance leg on or off; null reads PHP_OS_FAMILY. */
    public function withWindows(?bool $windows): self
    {
        $c = clone $this;
        $c->windows = $windows;

        return $c;
    }

    /** @param resource|null $stream where report lines go; null is STDERR */
    public function withErrorStream(mixed $stream): self
    {
        $c = clone $this;
        $c->errorStream = $stream;

        return $c;
    }

    /**
     * Route wording through the host's catalog: `fn (string $key, array $params): string`
     * receiving the `selfupdate.*` keys of lang/en.php with `{app}`/`{package}` filled.
     *
     * @param (\Closure(string, array<string, string>): string)|null $translator
     */
    public function withTranslator(?\Closure $translator): self
    {
        $c = clone $this;
        $c->translator = $translator;

        return $c;
    }

    /**
     * Replace the detached Windows swap helper launch (default {@see WindowsSwap::launch()}).
     *
     * @param (\Closure(int, string, string): bool)|null $swapLauncher
     */
    public function withSwapLauncher(?\Closure $swapLauncher): self
    {
        $c = clone $this;
        $c->swapLauncher = $swapLauncher;

        return $c;
    }

    /**
     * Wrap the release-list and asset fetches in a {@see RetryPolicy}
     * (transient transport failures and 429/5xx answers only). The default
     * null keeps the shipped shape: one attempt per GET, every failure
     * loud on the spot.
     */
    public function withRetryPolicy(?RetryPolicy $retries): self
    {
        $c = clone $this;
        $c->retries = $retries;

        return $c;
    }

    /**
     * Finding 157: refuse an install swap while a `.old` anchor from an
     * earlier swap sits unclaimed — a second swap would retire the only
     * undo point, and a chain of silent retires can strand a broken
     * artifact with nothing to roll back to. `--check` is never gated.
     * Default false is the shipped candy-code shape (it overwrites the
     * anchor); candy-top enables this in its consumer step (P3-8c-top).
     */
    public function withOldAnchorRefusal(bool $refuse = true): self
    {
        $c = clone $this;
        $c->oldAnchorRefusal = $refuse;

        return $c;
    }

    /**
     * Finding 138: announce the big phar fetch before it starts (a quiet
     * multi-hundred-megabyte download reads like a dead screen). Off by
     * default; hosts that have no other progress surface turn it on.
     */
    public function withDownloadNotice(bool $notice = true): self
    {
        $c = clone $this;
        $c->downloadNotice = $notice;

        return $c;
    }

    /**
     * Run the verb. `$currentVersion` is what the running install reports
     * (`v1.2.3` or a `dev-<sha>` stamp); the host resolves it, the engine only
     * orders it.
     */
    public function run(UpdateOptions $options, string $currentVersion): int
    {
        $problem = $options->validate();
        if ($problem !== null) {
            $this->stderr($this->source->app . ': ' . $this->t($problem[0], $problem[1]));
            $this->stderr($this->t('selfupdate.usage'));

            return self::EXIT_USAGE;
        }
        $check = $options->check;
        $rollback = $options->rollback;
        $allowUnsigned = $options->allowUnsigned;
        $channelArg = $options->channel;

        // null => ask the runtime what phar (if any) we are inside. A test
        // passes the stub it wants swapped; production never does.
        $phar = $this->pharPath ?? \Phar::running(false);
        if ($phar === '') {
            $this->stderr($this->composerRefusal());

            return self::EXIT_FAILURE;
        }

        // Spec (5): name the write problem before anything is downloaded —
        // a refusal after the fetch would waste the bytes it cannot install.
        $dir = \dirname($phar);
        if (!\is_dir($dir) || !\is_writable($dir)) {
            $this->stderr($this->t('selfupdate.dir_not_writable', ['dir' => $dir]));

            return self::EXIT_FAILURE;
        }
        if (!\is_file($phar) || !\is_writable($phar)) {
            $this->stderr($this->t('selfupdate.phar_not_writable', ['path' => $phar]));

            return self::EXIT_FAILURE;
        }

        // DST-3-P2: the live file's mode, captured before anything is
        // written. rename() publishes the TEMP's mode onto the target and
        // copy() gives `.old` the umask's mode, so without pinning the
        // original to both, one self-update could turn a 0700 install into
        // 0755 — or a 0755 phar into something the shell refuses to exec.
        // false (raced unlink between the gate above and this call) reads
        // as "no mode to preserve", never as zero.
        $perms = \fileperms($phar);
        $pharMode = $perms === false ? null : $perms & 0777;

        // The swap mechanics live in the Installer (P3-8): preserve-before-
        // swap, mode carry, the POSIX rename, the Windows relaunch dance, and
        // the one-shot rollback all run through one shared surface, worded
        // through this engine's translator and stream seams.
        $installer = Installer::forPhar($phar, $this->source->app)
            ->withWindows($this->windows)
            ->withErrorStream($this->errorStream)
            ->withSwapLauncher($this->swapLauncher)
            ->withTranslator(\Closure::fromCallable([$this, 't']));
        if ($rollback) {
            return $installer->rollback($pharMode);
        }

        // Finding 157 (P3-8, opt-in): a rollback anchor already on disk means
        // the previous swap's undo point is still live, and a second swap
        // would retire it silently. The refusal keeps one undo hop honest.
        // Default OFF preserves the shipped overwrite behavior.
        if ($this->oldAnchorRefusal && !$check && $installer->anchorExists()) {
            $this->stderr($this->t('selfupdate.old_exists', ['old' => $installer->anchorPath()]));

            return self::EXIT_FAILURE;
        }

        // C-TUI-6.e: announce a leftover `.new` stage (an abandoned swap)
        // before this run's verified download replaces it; the leg lives in
        // the Installer now.
        $installer->announceWindowsLeftover();

        // Resolution moved ahead of the fetch (choosing a channel needs the
        // current version): same seam, same arms, identical value.
        $current = \trim($currentVersion);
        $channel = $channelArg ?? (Version::isDev($current) ? UpdateOptions::CHANNEL_LATEST : UpdateOptions::CHANNEL_STABLE);

        $http = $this->http ?? $this->httpClient();
        // DST-3-P5: one page is not the whole train. The `Link: rel="next"`
        // walk — page cap, same-authority hop containment, and status
        // judgment (P3-8) — lives in the provider now; it hands back the
        // accumulated entries or the refusal wording. A page whose body is
        // not a JSON array contributes nothing, and the selection below
        // answers an empty accumulation the way the old shape answered a
        // non-array single body: no release found.
        [$listRefusal, $releases] = $this->activeProvider()->listReleases($this->releasesUrl);
        if ($listRefusal !== null) {
            $this->stderr($listRefusal);

            return self::EXIT_FAILURE;
        }
        if ($channel === UpdateOptions::CHANNEL_LATEST) {
            $release = $this->selector->selectLatestRelease($releases);
            if ($release === null) {
                $this->stderr($this->t('selfupdate.no_latest_release', [
                    'tag' => $this->source->latestTag(),
                    'phar' => $this->source->pharAsset,
                    'sidecar' => $this->source->sidecarAsset(),
                ]));

                return self::EXIT_FAILURE;
            }
            [$cmp, $latest] = $this->selector->latestDecision($current, $release);
        } else {
            $release = $this->selector->selectRelease($releases);
            if ($release === null) {
                $this->stderr($this->t('selfupdate.no_release', ['phar' => $this->source->pharAsset, 'sidecar' => $this->source->sidecarAsset()]));

                return self::EXIT_FAILURE;
            }
            $cmp = Version::compare($release['version'], $current);
            $latest = $release['version'];
        }

        if ($check) {
            if ($cmp === null) {
                $this->stderr($this->t('selfupdate.check_unknown', ['current' => $current, 'latest' => $latest]));

                return self::EXIT_FAILURE;
            }
            if ($cmp > 0) {
                $this->stderr($this->t('selfupdate.check_available', ['current' => $current, 'latest' => $latest]));

                return self::EXIT_FAILURE;
            }
            $this->stderr($this->t('selfupdate.check_up_to_date', ['current' => $current, 'latest' => $latest]));

            return self::EXIT_OK;
        }

        if ($cmp === null) {
            $this->stderr($this->t('selfupdate.uncomparable', ['current' => $current]));

            return self::EXIT_FAILURE;
        }
        if ($cmp === 0) {
            $this->stderr($this->t('selfupdate.up_to_date', ['current' => $current]));

            return self::EXIT_OK;
        }
        if ($cmp < 0) {
            // The sanctioned downgrade path is --rollback, which returned
            // above without consulting the network at all.
            // On the latest channel the decision is never behind (up-to-date or
            // available, by construction), so this arm is stable-only — and
            // the stable logic is byte-for-byte the one that shipped.
            $this->stderr($this->t('selfupdate.downgrade_refused', ['current' => $current, 'latest' => $latest]));

            return self::EXIT_FAILURE;
        }

        // Sidecar first: a shape it cannot answer with stops the verb before
        // a single phar byte is transferred.
        [$refusal, $sidecarBody] = $this->fetchOk($http, $release['sidecarUrl'], $this->source->sidecarAsset());
        if ($refusal !== null) {
            $this->stderr($refusal);

            return self::EXIT_FAILURE;
        }
        $expected = ReleaseSelector::parseSidecar($sidecarBody);
        if ($expected === null) {
            $this->stderr($this->t('selfupdate.sidecar_malformed', ['asset' => $this->source->sidecarAsset(), 'phar' => $this->source->pharAsset]));

            return self::EXIT_FAILURE;
        }
        $named = ReleaseSelector::sidecarName($sidecarBody);
        if ($named !== '' && $named !== $this->source->pharAsset) {
            $this->stderr($this->t('selfupdate.sidecar_names', ['found' => $named, 'phar' => $this->source->pharAsset]));

            return self::EXIT_FAILURE;
        }

        $temp = $phar . '.tmp-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        // DST-3-P1: every explicit refusal below unlinks the temp, but a
        // FATAL (or any exit path we did not write) used to leave it
        // stranded next to the live phar forever. The sweep hook runs on
        // shutdown regardless; after a successful rename the path is gone
        // and the hook is inert (forget() checks is_file first).
        \register_shutdown_function(static function () use ($temp): void {
            self::forget($temp);
        });
        // Finding 138 (P3-8, opt-in): a multi-hundred-MB download on a
        // legitimate slow link runs for minutes; without one word here the
        // user stares at a dead screen, unable to tell progress from a hang.
        if ($this->downloadNotice) {
            $this->stderr($this->t('selfupdate.downloading', ['asset' => $this->source->pharAsset, 'version' => $latest]));
        }
        [$refusal] = $this->fetchOk($http, $release['pharUrl'], $this->source->pharAsset, $temp);
        if ($refusal !== null) {
            $this->stderr($refusal);

            return self::EXIT_FAILURE;
        }
        if (!\is_file($temp) || \filesize($temp) === 0) {
            self::forget($temp);
            $this->stderr($this->t('selfupdate.empty_download', ['asset' => $this->source->pharAsset]));

            return self::EXIT_FAILURE;
        }

        // The one gate the swap cannot cross without: the bytes on disk must
        // BE the signed bytes. hash_equals, not ==, so the comparison does
        // not short-circuit on the first differing digit. The digest streams
        // with bounded memory ({@see StreamedHash}, P3-8) — identical bytes
        // to the old hash_file() call, one pump of the same primitive.
        $actual = StreamedHash::hashFromFile($temp);
        if ($actual === null || !\hash_equals($expected, $actual)) {
            self::forget($temp);
            $this->stderr($this->t('selfupdate.hash_mismatch', [
                'expected' => $expected,
                'actual' => $actual === null ? $this->t('selfupdate.hash_unreadable') : $actual,
            ]));

            return self::EXIT_FAILURE;
        }

        // Pinned-key leg, after the hash (the temp bytes are the real
        // artifact now) and before the copy (nothing to roll back from if
        // the key rejects). Empty key = the keyless state (the pre-2026-10-20
        // shipped shape, reachable in tests by injecting ''): the leg
        // does not exist, and no --allow-unsigned notice is printed for it.
        $key = $this->publicKey ?? $this->source->publicKey;
        if ($key !== '') {
            if ($allowUnsigned) {
                $this->stderr($this->t('selfupdate.unsigned_allowed'));
            } else {
                $refusal = $this->verifySignature($http, $release, $temp, $key, $sidecarBody);
                if ($refusal !== null) {
                    self::forget($temp);
                    $this->stderr($refusal);

                    return self::EXIT_FAILURE;
                }
            }
        }

        // Keep the running phar BEFORE exchanging it, carry the captured
        // mode onto both halves, and land the bytes — the POSIX rename or
        // the Windows relaunch-dance. All of it is the Installer's law now
        // (P3-8); candy-top's engine adopts the identical sequence in its
        // c-step by consuming this class directly.
        return $installer->swap($temp, $current, $latest, $pharMode);
    }

    /**
     * One GET for one artifact, judged the same way everywhere (DST-3-P4).
     * The client runs with `http_errors` off, so a 404 arrives as a plain
     * response — a leg that read only the body would happily take GitHub's
     * JSON error document as the sidecar, the phar bytes, or the signature.
     * Every download leg therefore runs through here: a TransferException or
     * a status of 400 or more is a `download_failed` refusal naming the
     * status, and a sink the transport half-filled is deleted before the
     * refusal is handed back, so the caller's error path never has to
     * remember it. Delegated to {@see ReleaseProvider::fetchAsset()} (P3-8):
     * the provider's renderer routes the refusal text through this engine's
     * translator, and the half-filled sink is forgotten there.
     *
     * @return array{0: ?string, 1: string} [refusal text (null on success), body (empty when a sink was used)]
     */
    private function fetchOk(ClientInterface $http, string $url, string $asset, ?string $sink = null): array
    {
        if ($this->providerOverride !== null) {
            return $this->providerOverride->fetchAsset($url, $asset, $sink);
        }

        return $this->provider()->withHttp($http)->fetchAsset($url, $asset, $sink);
    }

    /**
     * Verify the downloaded release's detached signature against the pinned
     * key. Returns the refusal text (never silent) or null when the bytes
     * are signed by the key. THREE legs, decided by what the release carries.
     *
     * STREAM-SAFE PATH (the preferred one): {@see SIDECAR_SIGNATURE_ASSET}
     * signs the sidecar BODY, so this leg fetches a few dozen bytes and
     * verifies them against the sidecar text already in hand. The sidecar's
     * digest was already pinned to the temp bytes by the streaming
     * {@see \hash_file()} gate above, so a key that signs the sidecar signs
     * those bytes transitively — and the phar itself never enters memory,
     * whatever the process' memory_limit says.
     *
     * LEGACY PATH (one further release cycle): {@see SIGNATURE_ASSET} signs
     * the raw phar bytes, which forces a whole-file read. That read used to
     * be the one fatal in the verb — a ~119 MB phar under the default 128 MB
     * limit died mid-verify with bytes already streamed and nothing swapped.
     * The leg now raises memory_limit to filesize plus headroom for its own
     * duration and restores it afterwards, and prints a deprecation notice
     * so the window is loud rather than silent. When a release carries BOTH
     * signature assets, the stream-safe leg is the one that runs; the legacy
     * asset is then dead weight, which is exactly how it ages out.
     *
     * NEITHER: a refusal in pinned state — a key that only vets artifacts
     * which happen to ship signatures is a key an attacker can route around
     * by deleting one asset.
     */
    private function verifySignature(ClientInterface $http, array $release, string $temp, string $key, string $sidecarBody): ?string
    {
        if ($release['sigSidecarUrl'] !== '') {
            [$refusal, $signatureBody] = $this->fetchOk($http, $release['sigSidecarUrl'], $this->source->sidecarSignatureAsset());
            if ($refusal !== null) {
                return $refusal;
            }
            if (!Signature::verifyDetached($sidecarBody, $signatureBody, $key)) {
                return $this->t('selfupdate.sig.sidecar_invalid', [
                    'asset' => $this->source->sidecarSignatureAsset(),
                    'sidecar' => $this->source->sidecarAsset(),
                    'phar' => $this->source->pharAsset,
                ]);
            }

            return null;
        }
        if ($release['sigUrl'] === '') {
            return $this->t('selfupdate.signature_missing', [
                'asset' => $this->source->signatureAsset(),
                'sig_sidecar' => $this->source->sidecarSignatureAsset(),
                'phar' => $this->source->pharAsset,
            ]);
        }
        $this->stderr($this->t('selfupdate.sig.deprecated', [
            'asset' => $this->source->signatureAsset(),
            'replacement' => $this->source->sidecarSignatureAsset(),
        ]));
        [$refusal, $signatureBody] = $this->fetchOk($http, $release['sigUrl'], $this->source->signatureAsset());
        if ($refusal !== null) {
            return $refusal;
        }
        $restoreMemory = self::raiseMemoryForRawBytesVerify($temp);
        try {
            $payload = \file_get_contents($temp);
        } finally {
            $restoreMemory();
        }
        if ($payload === false || !Signature::verifyDetached($payload, $signatureBody, $key)) {
            return $this->t('selfupdate.signature_invalid', ['asset' => $this->source->signatureAsset(), 'phar' => $this->source->pharAsset]);
        }

        return null;
    }

    /**
     * The legacy raw-bytes leg holds the whole phar in memory to verify it,
     * so a small memory_limit used to turn that leg into a fatal at the
     * worst possible moment of the swap. Raise JUST for that leg: filesize
     * plus {@see LEGACY_SIG_HEADROOM_BYTES}, and only when the current limit
     * is finite and below what the read needs. Returns a closure that puts
     * the old value back — the caller runs it in a finally, so the widening
     * never outlives one signature check. An unparseable, empty, or
     * unlimited current value answers with the no-op closure: the raise is
     * best-effort, the verification is not.
     */
    private static function raiseMemoryForRawBytesVerify(string $temp): \Closure
    {
        $size = \filesize($temp);
        $needed = ($size === false ? 0 : $size) + self::LEGACY_SIG_HEADROOM_BYTES;
        $previous = (string) \ini_get('memory_limit');
        $current = self::parseShorthandBytes($previous);
        if ($current <= 0 || $current >= $needed || \ini_set('memory_limit', (string) $needed) === false) {
            return static function (): void {};
        }

        return static function () use ($previous): void {
            \ini_set('memory_limit', $previous);
        };
    }

    /**
     * PHP's shorthand-byte notation ('128M', '2G', '1024', '-1') as an int;
     * <= 0 means "no finite limit", the state where nothing must be raised.
     */
    private static function parseShorthandBytes(string $value): int
    {
        $value = \trim($value);
        if ($value === '') {
            return -1;
        }
        $number = (int) $value;

        return match (\strtoupper(\substr($value, -1))) {
            'K' => $number * 1024,
            'M' => $number * 1024 * 1024,
            'G' => $number * 1024 * 1024 * 1024,
            default => $number,
        };
    }

    /**
     * The loud composer-mode refusal, verbatim: what to run instead, stated as
     * the exact command — and the command fits the install shape: a consuming
     * project is pointed at its dependency update, a clone where the tool IS the
     * Composer root package at pulling the clone (`composer update <pkg>` there
     * updates the package's dependencies, not the package). Public and pure so the
     * wording is pinned without a non-phar "phar"; `$rootPackage` is the seam for
     * the runtime's root-package answer.
     */
    public function composerRefusal(?string $rootPackage = null): string
    {
        $package = $this->source->composerPackage;
        if ($package !== '' && ($rootPackage ?? self::rootPackageName()) === $package) {
            return $this->t('selfupdate.composer_mode_root', ['command' => ReleaseSource::PULL_AND_INSTALL_COMMAND]);
        }

        return $this->t('selfupdate.composer_mode', ['command' => $this->source->composerCommand()]);
    }

    /** The package the running code is the ROOT of, or '' when the runtime cannot answer. */
    private static function rootPackageName(): string
    {
        if (!\class_exists(InstalledVersions::class)) {
            return '';
        }
        $name = InstalledVersions::getRootPackage()['name'] ?? null;

        return \is_string($name) ? $name : '';
    }

    /**
     * The production transport. E646 ceilings, the curl stall pair, and the
     * curl-less connect fallback all live in one place now:
     * {@see ReleaseProvider::clientOptions()} (P3-8).
     */
    private function httpClient(): ClientInterface
    {
        return new Client(ReleaseProvider::clientOptions($this->source));
    }

    /**
     * The feed the run talks to: the BO-27 override when one was injected,
     * the GitHub default chain otherwise.
     */
    private function activeProvider(): ReleaseProviderInterface
    {
        return $this->providerOverride ?? $this->provider();
    }

    /**
     * Build the list/asset transport over the current seams. The production
     * default path may hold two stateless Client instances (this provider's
     * lazy client and run()'s `$http` for asset legs via `withHttp`);
     * behavior-identical, disclosed in docs/engine-parity.md.
     */
    private function provider(): ReleaseProvider
    {
        return ReleaseProvider::new($this->source)
            ->withHttp($this->http)
            ->withRetryPolicy($this->retries)
            ->withRenderer(\Closure::fromCallable([$this, 't']));
    }

    /** @param array<string, string> $params */
    private function t(string $key, array $params = []): string
    {
        $params += ['app' => $this->source->app, 'package' => $this->source->composerPackage];

        return $this->translator !== null ? ($this->translator)($key, $params) : Lang::t($key, $params);
    }

    private static function forget(string $path): void
    {
        if (\is_file($path)) {
            @\unlink($path);
        }
    }

    private function stderr(string $text): void
    {
        if ($text !== '') {
            // audit M6/m33 (P3-8 fold, candy-top's law): server-influenced
            // reason bytes must never carry raw escapes to a plain terminal;
            // clean text passes byte-identical.
            \fwrite($this->errorStream ?? \STDERR, Sanitize::untrustedForDisplay($text) . "\n");
        }
    }
}
