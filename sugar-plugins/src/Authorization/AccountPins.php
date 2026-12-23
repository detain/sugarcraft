<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use SugarCraft\Core\Util\FileMode;
use SugarCraft\Plugins\Trust\PrivateBytes;

/**
 * Remembers which account a chat user was matched to first.
 *
 * An email address finds the account, and addresses move: an administrator can
 * give one to somebody else. The first match therefore ties the platform's user id
 * to the account id, both ways and per tenant, and from then on a user who turns
 * up with another account, or an account that turns up with another user, is
 * refused until an operator removes the pin. Tenants and users are looked up in the
 * spelling of {@see Identifier::spelling()}, whoever asks.
 *
 * The bot and the check tool may have the file open at the same time. It is a
 * plain SQLite file without a write-ahead log. The only side file is the journal,
 * which exists during a write and gets the mode of the file itself. Two processes
 * that create the file at once wait for each other.
 */
final class AccountPins
{
    private const SCHEMA_VERSION = 1;

    /** How long a write may wait for the other process. It blocks the bot's loop, so it is short. */
    private const BUSY_MILLISECONDS = 2000;

    private function __construct(private readonly \PDO $db)
    {
    }

    /** Where a channel keeps its pins inside the bot's state directory. */
    public static function pathIn(string $stateDir, string $channel): string
    {
        return "{$stateDir}/{$channel}/account-pins.db";
    }

    /**
     * Opens the file, and creates it (0600, in a 0700 directory) when it is missing.
     *
     * @throws \RuntimeException when the file is not private or not usable
     */
    public static function open(string $path): self
    {
        $dir = \dirname($path);
        if (!\is_dir($dir) && !@\mkdir($dir, 0o700, true) && !\is_dir($dir)) {
            throw new \RuntimeException('the directory of the account pins cannot be created');
        }
        self::refuseUnsafe($path);
        $umask = \umask(0o077);
        try {
            $db = self::connect($path, \PDO::SQLITE_OPEN_READWRITE | \PDO::SQLITE_OPEN_CREATE);
            // IMMEDIATE takes the write lock first, so a second process that opens a
            // new file waits here instead of finding half a schema.
            $db->exec('BEGIN IMMEDIATE');
            $version = self::version($db);
            if ($version === 0) {
                $db->exec(
                    'CREATE TABLE account_pins (
                        platform   TEXT NOT NULL,
                        tenant_id  TEXT NOT NULL,
                        user_id    TEXT NOT NULL,
                        account_id TEXT NOT NULL,
                        pinned_at  INTEGER NOT NULL,
                        PRIMARY KEY (platform, tenant_id, user_id),
                        UNIQUE (platform, tenant_id, account_id)
                    )',
                );
                $db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            }
            $db->exec('COMMIT');
        } catch (\PDOException $e) {
            throw new \RuntimeException('the account pins cannot be opened (' . self::state($e) . ')');
        } finally {
            \umask($umask);
        }
        if (!@\chmod($path, 0o600)) {
            throw new \RuntimeException('the account pins cannot be made private');
        }

        return new self($db);
    }

    /** Opens the file for looking and {@see forget()} only when it is there; null when it is not. */
    public static function openExisting(string $path): ?self
    {
        return \file_exists($path) || \is_link($path) ? self::open($path) : null;
    }

    /** The account this user is tied to, or null. */
    public function accountOf(string $platform, string $tenantId, string $userId): ?string
    {
        return $this->lookup('SELECT account_id FROM account_pins WHERE platform = ? AND tenant_id = ? AND user_id = ?', $platform, Identifier::spelling($tenantId), Identifier::spelling($userId));
    }

    /** The user this account is tied to, or null. */
    public function userOf(string $platform, string $tenantId, string $accountId): ?string
    {
        return $this->lookup('SELECT user_id FROM account_pins WHERE platform = ? AND tenant_id = ? AND account_id = ?', $platform, Identifier::spelling($tenantId), $accountId);
    }

    /**
     * Whether this user and this account belong together: they are tied to each
     * other, or neither is tied to anybody yet. Changes nothing.
     */
    public function agrees(string $platform, string $tenantId, string $userId, string $accountId): bool
    {
        return \in_array($this->accountOf($platform, $tenantId, $userId), [null, $accountId], true)
            && \in_array($this->userOf($platform, $tenantId, $accountId), [null, Identifier::spelling($userId)], true);
    }

    /** Ties a user to an account, and answers whether they are tied to each other now. */
    public function pin(string $platform, string $tenantId, string $userId, string $accountId): bool
    {
        // One statement decides, also between two processes: the row goes in only
        // if neither side is taken. Reading it back tells which case it was.
        if ($this->accountOf($platform, $tenantId, $userId) === null) {
            $this->run(
                'INSERT OR IGNORE INTO account_pins (platform, tenant_id, user_id, account_id, pinned_at) VALUES (?, ?, ?, ?, ?)',
                $platform,
                Identifier::spelling($tenantId),
                Identifier::spelling($userId),
                $accountId,
                (string) \time(),
            );
        }

        return $this->accountOf($platform, $tenantId, $userId) === $accountId;
    }

    /** Removes a user's pin, so that the next match ties them anew. False when there was none. */
    public function forget(string $platform, string $tenantId, string $userId): bool
    {
        return $this->run('DELETE FROM account_pins WHERE platform = ? AND tenant_id = ? AND user_id = ?', $platform, Identifier::spelling($tenantId), Identifier::spelling($userId))->rowCount() > 0;
    }

    private function lookup(string $sql, string ...$values): ?string
    {
        $found = $this->run($sql, ...$values)->fetchColumn();

        return $found === false ? null : (string) $found;
    }

    private function run(string $sql, string ...$values): \PDOStatement
    {
        try {
            $statement = $this->db->prepare($sql);
            $statement->execute($values);

            return $statement;
        } catch (\PDOException $e) {
            throw new \RuntimeException('the account pins cannot be used (' . self::state($e) . ')');
        }
    }

    private static function connect(string $path, int $flags): \PDO
    {
        $db = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::SQLITE_ATTR_OPEN_FLAGS => $flags,
        ]);
        // Before anything that can meet a lock.
        $db->exec('PRAGMA busy_timeout = ' . self::BUSY_MILLISECONDS);

        return $db;
    }

    private static function version(\PDO $db): int
    {
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
        if ($version > self::SCHEMA_VERSION) {
            throw new \RuntimeException('the account pins were written by a newer version');
        }

        return $version;
    }

    /**
     * Whoever can write this file decides who somebody is. One that others could
     * have changed is refused, not repaired, because its rows may already be theirs.
     */
    private static function refuseUnsafe(string $path): void
    {
        \clearstatcache();
        if (\is_link($path)) {
            throw new \RuntimeException('the account pins are a symbolic link');
        }
        if (\file_exists($path)) {
            if (!\is_file($path)) {
                throw new \RuntimeException('the account pins are not a regular file');
            }
            if (FileMode::enforced() && ((int) @\fileperms($path) & 0o022) !== 0) {
                throw new \RuntimeException('the account pins can be changed by other users');
            }
        }
        // Whoever can write the directory can remove the file, and every pin with it.
        if (FileMode::enforced() && ((int) @\fileperms(\dirname($path)) & 0o022) !== 0) {
            throw new \RuntimeException('the directory of the account pins can be changed by other users; set its mode to 0700');
        }
        if (PrivateBytes::refusal($path, PrivateFile::processUid()) !== null) {
            throw new \RuntimeException('the account pins, or their directory, belong to or can be changed by other users');
        }
    }

    private static function state(\PDOException $e): string
    {
        return 'SQLSTATE ' . (\preg_match('/^[0-9A-Z]{1,5}$/D', (string) $e->getCode()) === 1 ? $e->getCode() : 'unknown');
    }
}
