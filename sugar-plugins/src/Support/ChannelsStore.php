<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * The shared channels.json discipline behind the channel bundles' credential
 * stores (P4-10C): the Discord and Teams copies carried this law verbatim,
 * so the lib owns it once.
 *
 * Record shape (version 1):
 *   {version: 1, platforms: {<platform>: {accounts: {<account>: {...}}}}}
 * Each account row carries its platform fields plus `pairingPending` and
 * `allowUsers`; foreign keys (the host's own entrypoint ledger, for example)
 * survive every write because every mutation returns the WHOLE record.
 *
 * Read law: the file must be a regular file, owned by this euid, and mode
 * 0600 — a group/world-readable credential file is a refusal, not a warning.
 * Write law: every write goes through the host's CredentialWriter (0600,
 * atomic); a store built without one refuses to write.
 *
 * The ancestor flag names the one deliberate asymmetry between the bundles:
 * when lstat() cannot even see the path, a directory that exists but cannot
 * be searched (EACCES — a locked configuration home) must NOT masquerade as
 * "unconfigured", because a silent-fresh store answers a stranger's DM with a
 * pairing code the operator can never audit. A bundle that refuses loudly
 * passes true; a bundle that keeps its historic silent-fresh answer passes
 * false and gets exactly the behavior it shipped with before the move.
 */
final class ChannelsStore
{
    public const CURRENT_VERSION = 1;

    public function __construct(
        private readonly string $path,
        private readonly bool $refuseUnsearchableAncestor = true,
        private readonly ?\SugarCraft\Plugins\Channel\CredentialWriter $writer = null,
    ) {
    }

    /** The record's path inside the host's configuration directory. */
    public static function pathIn(string $configDir): string
    {
        return $configDir . '/channels.json';
    }

    /**
     * Fresh-read, mutate, write the whole record. The closure must return
     * the complete record; the version is validated and stamped here so no
     * caller can quietly write a record the read guard would later refuse.
     *
     * @param \Closure(array):array $mutate
     * @return array The record as written.
     */
    public function mutate(\Closure $mutate): array
    {
        if ($this->writer === null) {
            throw new \RuntimeException('channels store writes go through the host writer; this store was built without one');
        }

        return $this->writer->mutate(function (array $data) use ($mutate): array {
            $next = $mutate($data);
            if (!is_array($next)) {
                throw new \RuntimeException('channels store mutation must return the whole record');
            }
            if (($next['version'] ?? self::CURRENT_VERSION) !== self::CURRENT_VERSION) {
                throw new \RuntimeException('channels store mutation must keep version ' . self::CURRENT_VERSION);
            }
            // A store written from absent must self-describe its schema,
            // or the read guard's version law has nothing to read.
            $next['version'] = self::CURRENT_VERSION;

            return $next;
        });
    }

    /**
     * The validated record, or [] for a genuinely absent store. Every other
     * shape problem throws: a credential file that looks wrong is a loud
     * refusal, never a silent empty allowlist.
     *
     * @return array<string, mixed>
     */
    public function read(): array
    {
        \clearstatcache(true, $this->path);
        $stat = @\lstat($this->path);
        if ($stat === false) {
            if (!$this->refuseUnsearchableAncestor) {
                return [];
            }
            $blocker = $this->unsearchableAncestor();
            if ($blocker !== null) {
                throw new \RuntimeException("channels store {$this->path} is unreadable: directory {$blocker} cannot be searched");
            }

            return [];
        }
        if (((int) $stat['mode'] & 0o170000) !== 0o100000) {
            throw new \RuntimeException("channels store {$this->path} is not a regular file");
        }
        if (self::euidMismatch((int) $stat['uid'])) {
            throw new \RuntimeException("channels store {$this->path} is owned by another user");
        }
        $mode = (int) $stat['mode'] & 0o077;
        if ($mode !== 0 && \SugarCraft\Core\Util\FileMode::enforced()) {
            throw new \RuntimeException("channels store {$this->path} is group/world accessible (mode " . \decoct($mode) . '); chmod 600 it');
        }
        $raw = @\file_get_contents($this->path);
        if ($raw === false) {
            throw new \RuntimeException("channels store {$this->path} is not readable");
        }
        try {
            $data = \json_decode($raw, true, 12, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("channels store {$this->path} is not valid JSON: {$e->getMessage()}", 0, $e);
        }
        if (!is_array($data)) {
            throw new \RuntimeException("channels store {$this->path} must hold a JSON object");
        }
        $version = $data['version'] ?? self::CURRENT_VERSION;
        if ((int) $version !== self::CURRENT_VERSION) {
            throw new \RuntimeException('channels store ' . $this->path . ': unsupported version ' . \var_export($version, true));
        }

        return $data;
    }

    /**
     * One account row, or null. Policy decisions belong to the caller; this
     * only reads.
     *
     * @param array<string, mixed> $contents
     * @return array<string, mixed>|null
     */
    public function account(array $contents, string $platform, string $account): ?array
    {
        $row = $contents['platforms'][$platform]['accounts'][$account] ?? null;

        return is_array($row) ? $row : null;
    }

    /**
     * The accounts configured for one platform, sorted for stable display.
     *
     * @return list<string>
     */
    public function accounts(string $platform): array
    {
        $rows = $this->read()['platforms'][$platform]['accounts'] ?? [];
        if (!is_array($rows)) {
            return [];
        }
        $names = [];
        foreach (array_keys($rows) as $name) {
            // Non-string keys are JSON garbage (an int-keyed row); the
            // bundle law skips them rather than stringifying them in.
            if (!is_string($name) || $name === '') {
                continue;
            }
            $names[] = $name;
        }
        sort($names);

        return $names;
    }

    /**
     * The paired roster, string-cast and de-duplicated strictly — the law
     * that keeps a JSON round-trip from splitting one id into two entries.
     *
     * @return list<string>
     */
    public function allowUsers(string $platform, string $account): array
    {
        $row = $this->account($this->read(), $platform, $account) ?? [];
        $users = $row['allowUsers'] ?? [];
        if (!is_array($users)) {
            return [];
        }
        $clean = [];
        foreach ($users as $user) {
            if (!is_string($user) || $user === '' || in_array($user, $clean, true)) {
                continue;
            }
            $clean[] = $user;
        }

        return $clean;
    }

    /**
     * Replace one account's pairing ledger and allowlist in a single whole-
     * record write; the pending set is replaced WHOLE, and extra row fields
     * merge so a token never rides away with a pairing write.
     *
     * @param array<array-key, mixed> $pending
     * @param list<string> $allowUsers
     * @param array<string, mixed> $extra
     */
    public function writePairing(string $platform, string $account, array $pending, array $allowUsers, array $extra = []): void
    {
        $this->mutate(function (array $data) use ($platform, $account, $pending, $allowUsers, $extra): array {
            $row = $data['platforms'][$platform]['accounts'][$account] ?? [];
            if (!is_array($row)) {
                $row = [];
            }
            $row['pairingPending'] = $pending;
            $row['allowUsers'] = array_values(array_map('strval', $allowUsers));
            foreach ($extra as $key => $value) {
                $row[$key] = $value;
            }
            $data['platforms'][$platform]['accounts'][$account] = $row;

            return $data;
        });
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * The nearest existing ancestor of the store path that exists but cannot
     * be searched, or null when the chain is merely missing (ENOENT — the
     * honest "unconfigured" shape) or fully traversable. PHP exposes no
     * errno, so the climb is the only way to tell the two apart; a directory
     * without +x is the EACCES shape worth naming in the refusal.
     */
    private function unsearchableAncestor(): ?string
    {
        $dir = \dirname($this->path);
        while ($dir !== '' && $dir !== '/' && !is_dir($dir)) {
            $parent = \dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        if ($dir === '' || !is_dir($dir)) {
            return null;
        }

        return \SugarCraft\Core\Util\FileMode::searchable($dir) ? null : $dir;
    }

    private static function euidMismatch(int $fileUid): bool
    {
        if (!function_exists('posix_geteuid')) {
            return false;
        }

        return $fileUid !== \posix_geteuid();
    }
}
