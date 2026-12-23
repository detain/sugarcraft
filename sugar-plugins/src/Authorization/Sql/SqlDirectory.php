<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Sql;

use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerRequest;
use SugarCraft\Plugins\Authorization\EmailAddress;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\Principal;
use SugarCraft\Plugins\Authorization\OneLine;
use SugarCraft\Plugins\Authorization\PrivateFile;

/**
 * Finds one person's account and grants in a database.
 *
 * Values are only ever bound to real prepared statements. The database decides
 * which row matches, but not whether it is the right one: many collations treat
 * `jané@example.com` and `jane@example.com` as equal, so the address in the row is
 * compared again here, byte for byte after lowering A to Z.
 */
final class SqlDirectory
{
    private function __construct(
        private readonly SqlDirectoryConfig $config,
        private readonly \PDO $db,
    ) {
    }

    /**
     * @throws SqlDirectoryException
     * @throws \SugarCraft\Plugins\Authorization\PrivateFileException when the password file is not private
     */
    public static function connect(SqlDirectoryConfig $config): self
    {
        $password = $config->passwordFile === null ? null : PrivateFile::secret($config->passwordFile, 'the password file');
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_CASE => \PDO::CASE_NATURAL,
            \PDO::ATTR_ORACLE_NULLS => \PDO::NULL_NATURAL,
        ];
        $file = \substr($config->dsn, \strlen('sqlite:'));
        if ($config->driver === 'sqlite' && @\file_exists($file) && !\is_file($file)) {
            // Opening a pipe would wait for a writer that may never come.
            throw new SqlDirectoryException('cannot connect to the database: it is not a regular file');
        }
        if ($config->driver === 'sqlite' && \defined('PDO::SQLITE_ATTR_OPEN_FLAGS')) {
            // Without this a wrong path would create an empty database.
            $options[\PDO::SQLITE_ATTR_OPEN_FLAGS] = \PDO::SQLITE_OPEN_READONLY;
        }
        if ($config->driver === 'mysql' && \defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
            $options[\PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
        }

        try {
            return new self($config, new \PDO($config->dsn, $config->username, $password, $options));
        } catch (\PDOException $e) {
            throw SqlDirectoryException::at('cannot connect to the database', $e);
        }
    }

    /**
     * @throws SqlDirectoryException when a query fails or returns something unusable
     */
    public function find(AuthorizerRequest $request): AuthorizerAnswer
    {
        $email = $request->person->email;
        if ($email === null) {
            return AuthorizerAnswer::refuse();
        }

        // Two rows are enough to know that it is not exactly one.
        $rows = $this->rows($this->config->accountQuery, ':email', $email, 'the account query', 2);
        if (\count($rows) !== 1) {
            return AuthorizerAnswer::refuse();
        }
        $row = $rows[0];
        $found = self::text($this->column($row, $this->config->emailColumn, 'account.email'), 'account.email');
        if ($found === null || EmailAddress::normalize($found) !== $email) {
            return AuthorizerAnswer::refuse();
        }
        foreach ($this->config->require as $column => $accepted) {
            $value = self::text($this->column($row, (string) $column, 'account.require'), 'account.require');
            if (!\in_array($value, $accepted, true)) {
                return AuthorizerAnswer::refuse();
            }
        }

        $id = $this->column($row, $this->config->idColumn, 'account.id');
        $account = self::text($id, 'account.id');
        if ($account === null || $account === '') {
            throw new SqlDirectoryException('the matching row has no value for account.id');
        }
        $label = (string) self::text($this->column($row, $this->config->labelColumn, 'account.label'), 'account.label');

        try {
            return AuthorizerAnswer::allow(
                $account,
                OneLine::of($label, Principal::MAX_LABEL) === '' ? $account : $label,
                $this->grants($id),
            );
        } catch (InvalidShapeException $e) {
            throw new SqlDirectoryException('the database holds a value that cannot be used: ' . $e->getMessage());
        }
    }

    /** @return list<string> */
    private function grants(mixed $id): array
    {
        $grants = [];
        foreach ($this->config->grants as $i => $source) {
            $what = "the query grants[{$i}]";
            foreach ($this->rows($source['query'], ':account', $id, $what) as $row) {
                if (\count($row) !== 1) {
                    throw new SqlDirectoryException("{$what} must return one column");
                }
                $name = self::text(\reset($row), "grants[{$i}]");
                // What an outer join leaves empty is no grant.
                if ($name !== null && $name !== '') {
                    $grants[$source['prefix'] . $name] = true;
                }
            }
        }

        return \array_map(\strval(...), \array_keys($grants));
    }

    /**
     * @return list<array<string, mixed>> at most $limit rows
     */
    private function rows(string $query, string $placeholder, mixed $value, string $what, int $limit = \PHP_INT_MAX): array
    {
        try {
            $statement = $this->db->prepare($query);
            $statement->bindValue($placeholder, $value, \is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
            $statement->execute();
            $rows = [];
            while (\count($rows) < $limit && ($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
                // Two columns of one name, such as the ids of two joined tables,
                // would silently become the last of them.
                if (\count($row) !== $statement->columnCount()) {
                    throw new SqlDirectoryException("{$what} returns two columns with the same name");
                }
                $rows[] = $row;
            }
            $statement->closeCursor();

            return $rows;
        } catch (\PDOException $e) {
            throw SqlDirectoryException::at("{$what} failed", $e);
        }
    }

    /** @param array<string, mixed> $row */
    private function column(array $row, string $name, string $setting): mixed
    {
        if (!\array_key_exists($name, $row)) {
            throw new SqlDirectoryException("the account query does not return the column that {$setting} names");
        }

        return $row[$name];
    }

    /** The text of a database value; true and false become 1 and 0. */
    private static function text(mixed $value, string $setting): ?string
    {
        return match (true) {
            $value === null, \is_string($value) => $value,
            \is_int($value) => (string) $value,
            \is_bool($value) => $value ? '1' : '0',
            default => throw new SqlDirectoryException("the column for {$setting} is neither text nor a whole number"),
        };
    }
}
