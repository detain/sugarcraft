<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Sql;

use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\StrictReader;

/** The configuration file of `authorizer-sql`, read as strictly as the bot's own. */
final class SqlDirectoryConfig
{
    /** Their drivers paste values into the SQL text themselves; they have no prepared statements. */
    private const NO_PREPARED_STATEMENTS = ['dblib', 'mssql', 'sybase'];

    /**
     * @param array<array-key, list<string>> $require column => accepted values
     * @param list<array{prefix: string, query: string}> $grants
     */
    private function __construct(
        #[\SensitiveParameter] public readonly string $dsn,
        public readonly string $driver,
        public readonly ?string $username,
        public readonly ?string $passwordFile,
        public readonly string $accountQuery,
        public readonly string $idColumn,
        public readonly string $emailColumn,
        public readonly string $labelColumn,
        public readonly array $require,
        public readonly array $grants,
    ) {
    }

    /** @throws InvalidShapeException */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        $in = StrictReader::object(StrictReader::decode($json, ''), '', ['dsn', 'account'], ['username', 'passwordFile', 'grants']);
        $dsn = $in->string('dsn');
        // `uri:` would fetch the real DSN from elsewhere, and a bare word is an alias
        // from php.ini.
        if (\preg_match('/^([a-z][a-z0-9_]*):./', $dsn, $m) !== 1 || $m[1] === 'uri') {
            throw new InvalidShapeException('dsn', 'must start with the name of a PDO driver and a colon');
        }
        if (\in_array($m[1], self::NO_PREPARED_STATEMENTS, true)) {
            throw new InvalidShapeException('dsn', 'names a driver without prepared statements');
        }

        $account = StrictReader::object($in->raw('account'), 'account', ['query', 'id', 'email', 'label'], ['require']);
        $require = [];
        foreach ($account->has('require') ? $account->map('require') : [] as $column => $values) {
            $require[$column] = self::accepted($values, StrictReader::join('account.require', (string) $column));
        }

        $grants = [];
        foreach ($in->has('grants') ? $in->list('grants') : [] as $i => $raw) {
            $grant = StrictReader::object($raw, "grants[{$i}]", ['prefix', 'query']);
            $grants[] = ['prefix' => $grant->string('prefix'), 'query' => self::query($grant, ':account')];
        }

        return new self(
            $dsn,
            $m[1],
            $in->has('username') ? $in->string('username') : null,
            $in->has('passwordFile') ? $in->string('passwordFile') : null,
            self::query($account, ':email'),
            $account->string('id'),
            $account->string('email'),
            $account->string('label'),
            $require,
            $grants,
        );
    }

    /** A query without its placeholder answers the same for everybody. */
    private static function query(StrictReader $in, string $placeholder): string
    {
        $query = $in->string('query');
        if (\preg_match('/(?<![:\w])' . $placeholder . '(?!\w)/', $query) !== 1) {
            throw new InvalidShapeException($in->at('query'), "must use the placeholder {$placeholder}");
        }

        return $query;
    }

    /** @return non-empty-list<string> */
    private static function accepted(mixed $values, string $path): array
    {
        if (!\is_array($values) || $values === [] || !\array_is_list($values)) {
            throw new InvalidShapeException($path, 'must be a list of accepted values');
        }
        foreach ($values as $i => $value) {
            if (!\is_string($value) || $value === '') {
                throw new InvalidShapeException("{$path}[{$i}]", 'must be a non-empty string');
            }
        }

        return $values;
    }
}
