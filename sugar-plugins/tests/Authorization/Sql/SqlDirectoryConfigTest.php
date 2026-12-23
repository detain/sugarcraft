<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization\Sql;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\Sql\SqlDirectoryConfig;

final class SqlDirectoryConfigTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        return [
            'dsn' => 'mysql:host=db.example.com;dbname=example',
            'username' => 'reader',
            'passwordFile' => '/etc/example/password',
            'account' => [
                'query' => 'SELECT id, email, name, status FROM users WHERE email = :email',
                'id' => 'id',
                'email' => 'email',
                'label' => 'name',
                'require' => ['status' => ['active', '1']],
            ],
            'grants' => [['prefix' => 'role:', 'query' => 'SELECT role FROM roles WHERE user_id = :account']],
        ];
    }

    public function testReadsAFullConfiguration(): void
    {
        $config = SqlDirectoryConfig::fromJson(\json_encode(self::valid(), \JSON_THROW_ON_ERROR));

        self::assertSame('mysql', $config->driver);
        self::assertSame('reader', $config->username);
        self::assertSame(['status' => ['active', '1']], $config->require);
        self::assertSame('role:', $config->grants[0]['prefix']);
    }

    public function testALimitThatIsWrittenTwiceIsNotDropped(): void
    {
        $json = \str_replace(
            '"require":{',
            '"require":{"status":["hunter2"]},"require":{',
            \json_encode(self::valid(), \JSON_THROW_ON_ERROR),
        );
        try {
            SqlDirectoryConfig::fromJson($json);
            self::fail('accepted a repeated key');
        } catch (InvalidShapeException $e) {
            self::assertSame('account.require', $e->path);
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function broken(): iterable
    {
        $account = static fn (array $change): array => ['account' => $change + self::valid()['account']];

        yield 'unknown key' => [['password' => 'hunter2'], 'password'];
        yield 'dsn from elsewhere' => [['dsn' => 'uri:file:///hunter2'], 'dsn'];
        yield 'dsn alias' => [['dsn' => 'hunter2'], 'dsn'];
        yield 'driver without prepared statements' => [['dsn' => 'dblib:host=hunter2'], 'dsn'];
        yield 'account query without placeholder' => [$account(['query' => "SELECT 'hunter2'"]), 'account.query'];
        yield 'a longer placeholder' => [$account(['query' => 'SELECT :email_hunter2']), 'account.query'];
        yield 'a cast is no placeholder' => [$account(['query' => 'SELECT hunter2::email']), 'account.query'];
        yield 'unknown account key' => [$account(['requires' => []]), 'account.requires'];
        yield 'empty requirement' => [$account(['require' => ['status' => []]]), 'account.require.status'];
        yield 'requirement without list' => [$account(['require' => ['status' => 'hunter2']]), 'account.require.status'];
        yield 'requirement of the wrong type' => [$account(['require' => ['status' => [1]]]), 'account.require.status[0]'];
        yield 'grant query without placeholder' => [['grants' => [['prefix' => 'x:', 'query' => 'SELECT hunter2']]], 'grants[0].query'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('broken')]
    public function testNamesTheKeyOfAMistakeAndNotItsValue(array $change, string $path): void
    {
        try {
            SqlDirectoryConfig::fromJson(\json_encode($change + self::valid(), \JSON_THROW_ON_ERROR));
            self::fail('accepted a broken configuration');
        } catch (InvalidShapeException $e) {
            self::assertStringStartsWith($path, $e->path);
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }
}
