<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use SugarCraft\Code\Bundles\Bundle;
use SugarCraft\Code\Bundles\BundleDiscovery;
use SugarCraft\Code\Channels\BundleChannelLoader;
use SugarCraft\Code\Channels\ChannelInboundLog;
use SugarCraft\Code\Channels\ChannelsStore;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\ProjectRoot;

/**
 * The three channel/bundle legs of `doctor`, kept out of DoctorChecks so the
 * roster file stays a thin seat (SourceSizeRatchet) and its own no-read law
 * (exactly one `file_get_contents` for `config file`) stays pinned.
 *
 * Same two laws as the roster, harder: READ-ONLY — these legs call no writer
 * (never ChannelsStore::recordEntrypoint(), never BundleChannelLoader::load(),
 * never ChannelInboundLog::rows()), require no files, and open no handles
 * beyond the one channels.json byte read that diagnoses a corrupt record
 * INLINE — ChannelsStore::read() now throws on those same bytes (M-1 made the
 * swallow loud), and the doctor must REPORT the broken state to the operator,
 * not re-throw it. NO NETWORK — trust-state inspection
 * only; a Discord/Teams dial would prove the creds work, not that the state
 * is sound, and doctor answers the second question only.
 *
 * Redaction law: pairing codes, app passwords, and tenant ids live in
 * channels.json and NEVER leave these rows — details carry paths, file modes,
 * and counts only. Bundle and trusted names are configuration the operator
 * typed, so they print; HOME paths are doctor-appropriate evidence.
 */
final class DoctorChannelsChecks
{
    /**
     * `channels store` — the 0600 cred store: presence, readability, mode,
     * and (loudly) corruption. A corrupt store reads as [] at boot; without
     * this row that failure is invisible until "my channels vanished".
     */
    public static function channelsStoreRow(?callable $configDir = null): array
    {
        $dir = self::resolveDir($configDir);
        if ($dir === '') {
            return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.channels_store_unresolved')];
        }

        $path = $dir . '/' . ChannelsStore::FILE_NAME;
        if (!is_file($path)) {
            return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.config_absent', ['path' => $path])];
        }
        if (!is_readable($path)) {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.config_unreadable', ['path' => $path])];
        }
        $mode = self::looseModeSuffix($path);
        if ($mode !== null) {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.file_loose_mode', ['path' => $path, 'mode' => $mode])];
        }

        // The ONLY content read in this class. ChannelsStore::read() now throws
        // on these same bytes (M-1 made the swallow loud), so the doctor still
        // reads raw bytes here to DIAGNOSE the broken record, not re-throw it.
        $raw = (string) @file_get_contents($path);
        if (trim($raw) === '') {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.channels_store_empty', ['path' => $path])];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.config_invalid', [
                'path' => $path,
                'error' => json_last_error_msg(),
            ])];
        }

        $ledger = isset($decoded['seenEntrypoints']) && is_array($decoded['seenEntrypoints'])
            ? $decoded['seenEntrypoints']
            : [];
        return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.channels_store_ok', [
            'path' => $path,
            'channels' => (string) (count($decoded) - (isset($decoded['seenEntrypoints']) ? 1 : 0)),
            'ledger' => (string) count($ledger),
        ])];
    }

    /**
     * `channel bundles` — read-only preview of next launch's quarantine:
     * stale trusted names, entry points that escape their bundle or sit on
     * loose bytes, and first-sight entry points the loader would hold back.
     * Mirrors BundleChannelLoader's decision order without its writes or its
     * require_once — the loader executes quarantined bytes only AFTER they
     * were seen clean twice; doctor never executes anything at all.
     *
     * @param list<Bundle>|null $bundles      fixture seam; null = live discovery
     * @param list<string>|null $trustedNames fixture seam; null = frozen config read
     */
    public static function channelBundlesRow(
        ?string $root = null,
        ?array $bundles = null,
        ?array $trustedNames = null,
        ?ChannelsStore $store = null,
    ): array {
        $trusted = $trustedNames ?? Bootstrap::trustedBundleChannelNames();
        if ($trusted === []) {
            return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.bundles_dark')];
        }

        $shadowed = [];
        if ($bundles === null) {
            $paths = Bootstrap::readUserConfig()[BundleDiscovery::SETTING_KEY] ?? [];
            // The launch and serve boot resolve the project tier through
            // ProjectRoot, so a subdirectory launch sees the repository's
            // bundles; doctor must read the same tree or it calls them stale.
            $projectRoot = ProjectRoot::lookup($root ?? (getcwd() ?: ''));
            $discovery = new BundleDiscovery($projectRoot, is_array($paths) ? $paths : [], $trusted);
            $bundles = $discovery->discover();
            $shadowed = $discovery->shadowedTrustedCopies();
        }
        $store ??= ChannelsStore::new();

        $byName = [];
        foreach ($bundles as $bundle) {
            $byName[$bundle->name] = $bundle;
        }
        $stale = array_values(array_diff($trusted, array_keys($byName)));

        $entryPoints = 0;
        $escaping = 0;
        $loose = [];
        $unarmed = 0;
        $projectTier = [];
        foreach ($trusted as $name) {
            $bundle = $byName[$name] ?? null;
            if ($bundle === null) {
                continue;
            }
            // Name trust is user-tier only (ruling 2026-11-20): a project-tier copy
            // of a trusted name is refused by the loader, so it is reported as such
            // and never counted as armed or first-sight.
            if ($bundle->tier !== 'user') {
                if ($bundle->hasTrustGatedContent()) {
                    $projectTier[] = $name;
                }
                continue;
            }
            foreach ($bundle->entrypoints()['channel'] ?? [] as $entry) {
                ++$entryPoints;
                if (!\SugarCraft\Core\Util\PathJail::below($entry['path'], $bundle->dir)) {
                    ++$escaping;
                    continue;
                }
                $reason = BundleChannelLoader::refuseLooseBytes($entry['path']);
                if ($reason !== null) {
                    $loose[] = $reason;
                    continue;
                }
                if (!$store->seenEntrypoint($entry['path'])) {
                    ++$unarmed;
                }
            }
        }
        // A project copy that a user-tier twin shadowed never reaches $bundles, yet
        // the launch refuses its channel and hook content just the same
        // (Bootstrap::bundles() reads the same shadowedTrustedCopies()).
        foreach ($shadowed as $copy) {
            if ($copy->hasTrustGatedContent()) {
                $projectTier[] = $copy->name;
            }
        }
        $projectTier = array_values(array_unique($projectTier));

        $problems = [];
        if ($stale !== []) {
            $problems[] = Lang::t(count($stale) === 1 ? 'cli.doctor.bundles_stale_one' : 'cli.doctor.bundles_stale_other', [
                'count' => (string) count($stale),
                'names' => implode(', ', $stale),
            ]);
        }
        if ($escaping > 0) {
            $problems[] = Lang::t($escaping === 1 ? 'cli.doctor.bundles_escape_one' : 'cli.doctor.bundles_escape_other', ['count' => (string) $escaping]);
        }
        if ($loose !== []) {
            $problems[] = Lang::t(count($loose) === 1 ? 'cli.doctor.bundles_loose_one' : 'cli.doctor.bundles_loose_other', [
                'count' => (string) count($loose),
                'reasons' => implode(', ', array_unique($loose)),
            ]);
        }
        if ($unarmed > 0) {
            $problems[] = Lang::t($unarmed === 1 ? 'cli.doctor.bundles_first_sight_one' : 'cli.doctor.bundles_first_sight_other', ['count' => (string) $unarmed]);
        }
        if ($projectTier !== []) {
            $problems[] = Lang::t('cli.doctor.bundles_project_tier', [
                'count' => (string) count($projectTier),
                'names' => implode(', ', $projectTier),
            ]);
        }
        if ($problems !== []) {
            return ['status' => 'WARN', 'detail' => implode('; ', $problems)];
        }
        return ['status' => 'OK', 'detail' => Lang::t($entryPoints === 1 ? 'cli.doctor.bundles_ok_one' : 'cli.doctor.bundles_ok_other', ['count' => (string) $entryPoints])];
    }

    /**
     * `inbound log` — the durable inbound ledger's posture: presence, mode
     * (the 0600 law), and how many `.corral-*` quarantine siblings it has
     * left behind. Names only, never rows(): the corralled bytes failed to
     * parse once and must not be re-parsed to answer a status question.
     */
    public static function inboundLogRow(?callable $configDir = null): array
    {
        $dir = self::resolveDir($configDir);
        if ($dir === '') {
            return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.channels_store_unresolved')];
        }

        $path = $dir . '/' . ChannelInboundLog::FILE_NAME;
        $corrals = 0;
        foreach (is_dir($dir) ? (array) @scandir($dir) : [] as $entry) {
            if (is_string($entry) && str_starts_with($entry, ChannelInboundLog::FILE_NAME . '.corral-')) {
                ++$corrals;
            }
        }

        if (!is_file($path)) {
            if ($corrals > 0) {
                return ['status' => 'WARN', 'detail' => Lang::t($corrals === 1 ? 'cli.doctor.inbound_corralled_one' : 'cli.doctor.inbound_corralled_other', [
                    'count' => (string) $corrals,
                    'path' => $path,
                ])];
            }
            return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.config_absent', ['path' => $path])];
        }
        if (!is_readable($path)) {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.config_unreadable', ['path' => $path])];
        }
        $mode = self::looseModeSuffix($path);
        if ($mode !== null) {
            return ['status' => 'FAIL', 'detail' => Lang::t('cli.doctor.file_loose_mode', ['path' => $path, 'mode' => $mode])];
        }
        if ($corrals > 0) {
            return ['status' => 'WARN', 'detail' => Lang::t($corrals === 1 ? 'cli.doctor.inbound_corralled_one' : 'cli.doctor.inbound_corralled_other', [
                'count' => (string) $corrals,
                'path' => $path,
            ])];
        }
        return ['status' => 'OK', 'detail' => Lang::t('cli.doctor.inbound_ok', [
            'path' => $path,
            'bytes' => self::bytes((int) filesize($path)),
        ])];
    }

    /** The trusted config dir, same seam shape as ChannelsStore::new(). */
    private static function resolveDir(?callable $configDir): string
    {
        return trim((string) ($configDir === null ? Bootstrap::trustedConfigDirPath() : $configDir()));
    }

    /** Octal tail ('0644') when group/world bits are set, null when strict. */
    private static function looseModeSuffix(string $path): ?string
    {
        $perms = @fileperms($path);
        if ($perms === false || !\SugarCraft\Core\Util\FileMode::enforced() || ($perms & 0077) === 0) {
            return null;
        }
        return substr(sprintf('0%o', $perms & 0777), -4);
    }

    /** The `config file` row's byte shape, kept local so DoctorChecks stays sealed. */
    private static function bytes(int $count): string
    {
        if ($count >= 1048576) {
            return round($count / 1048576, 1) . ' MiB';
        }
        if ($count >= 1024) {
            return round($count / 1024, 1) . ' KiB';
        }
        return $count . ' B';
    }
}
