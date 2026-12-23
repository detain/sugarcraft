<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerRequest;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** Runs bin/authorizer-sql against an SQLite database, as the bot would. */
final class AuthorizerSqlTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('needs pdo_sqlite');
        }
        $this->dir = Scratch::dir('directory');
        $db = new \PDO('sqlite:' . $this->dir . '/directory.db');
        $db->exec("
            CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT, name TEXT, status TEXT, staff INTEGER);
            CREATE TABLE roles (user_id INTEGER, role TEXT);
            INSERT INTO users VALUES
                (1, 'jane@example.com', 'Jane', 'active', 1),
                (2, 'Joe@Example.COM', 'Joe', 'active', 1),
                (3, 'twin@example.com', 'Twin 1', 'active', 1),
                (4, 'TWIN@example.com', 'Twin 2', 'locked', 1),
                (5, 'left@example.com', 'Left', 'locked', 1),
                (6, 'client@example.com', 'Client', 'active', 0),
                (7, 'unknown@example.com', 'Unknown', NULL, 1),
                (8, 'nameless@example.com', '', 'active', 1);
            INSERT INTO roles VALUES (1, 'staff'), (1, 'admin'), (1, NULL), (1, 'staff'), (2, 'staff');
        ");
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    /** @param array<string, mixed> $change */
    private function config(array $change = [], int $mode = 0600): string
    {
        $path = Scratch::put($this->dir . '/directory.json', \json_encode($change + [
            'dsn' => 'sqlite:' . $this->dir . '/directory.db',
            'account' => $this->account(),
            'grants' => [['prefix' => 'role:', 'query' => 'SELECT role FROM roles WHERE user_id = :account ORDER BY role']],
        ], \JSON_THROW_ON_ERROR));
        \chmod($path, $mode);

        return $path;
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function account(array $change = []): array
    {
        return $change + [
            'query' => 'SELECT id, email, name, status, staff FROM users WHERE lower(email) = :email',
            'id' => 'id',
            'email' => 'email',
            'label' => 'name',
            'require' => ['status' => ['active'], 'staff' => ['1']],
        ];
    }

    /** @return array{0: int, 1: string, 2: string} status, stdout, stderr */
    private function runProgram(string $config, string $stdin, ?string $program = null): array
    {
        $argv = [\PHP_BINARY, $program ?? \dirname(__DIR__, 3) . '/bin/authorizer-sql', "--config={$config}"];
        $in = Scratch::put($this->dir . '/stdin', $stdin);
        $process = \proc_open($argv, [['file', $in, 'r'], ['pipe', 'w'], ['file', $this->dir . '/stderr', 'w']], $pipes, '/');
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);

        return [\proc_close($process), $out, (string) \file_get_contents($this->dir . '/stderr')];
    }

    private static function request(string $email): string
    {
        return (new AuthorizerRequest(new PersonIdentity('msteams', 't', 'u', $email), null))->toJson();
    }

    private function ask(string $email, ?string $config = null): AuthorizerAnswer
    {
        [$status, $out, $err] = $this->runProgram($config ?? $this->config(), self::request($email));
        self::assertSame([0, ''], [$status, $err]);

        return AuthorizerAnswer::fromJson($out);
    }

    /** @param array<string, mixed> $change */
    private function assertFails(string $why, array $change): void
    {
        [$status, $out, $err] = $this->runProgram($this->config($change), self::request('jane@example.com'));
        self::assertSame([1, ''], [$status, $out]);
        self::assertStringContainsString($why, $err);
        self::assertStringNotContainsString($this->dir, $err);
        self::assertStringNotContainsString('jane', $err);
        self::assertSame(1, \substr_count($err, "\n"));
    }

    public function testOneMatchIsAnsweredWithItsGrants(): void
    {
        $answer = $this->ask('jane@example.com');

        self::assertTrue($answer->allowed);
        self::assertSame('1', $answer->account);
        self::assertSame('Jane', $answer->label);
        self::assertSame(['role:admin', 'role:staff'], $answer->grants, 'no empty and no repeated grant');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function people(): iterable
    {
        yield 'other case on both sides' => ['JOE@example.com', true];
        yield 'without a name' => ['nameless@example.com', true];
        yield 'nobody' => ['nobody@example.com', false];
        yield 'two accounts, even if one is locked' => ['twin@example.com', false];
        yield 'wrong status' => ['left@example.com', false];
        yield 'wrong number' => ['client@example.com', false];
        yield 'no status' => ['unknown@example.com', false];
        yield 'quote' => ["x'or'1'='1@example.com", false];
        yield 'comment' => ["jane@example.com'--", false];
        yield 'pattern' => ['%@example.com', false];
        yield 'one-letter pattern' => ['_ane@example.com', false];
    }

    #[DataProvider('people')]
    public function testOnlyExactlyOneMatchThatMeetsTheConditionsIsAllowed(string $email, bool $allowed): void
    {
        self::assertSame($allowed, $this->ask($email)->allowed);
        // Nothing in an address may have changed the data.
        self::assertSame(8, (int) (new \PDO('sqlite:' . $this->dir . '/directory.db'))->query('SELECT count(*) FROM users')->fetchColumn());
    }

    public function testAnAddressTheDatabaseOnlyConsidersSimilarIsRefused(): void
    {
        // LIKE stands in for a collation that ignores accents or treats letters alike.
        $config = $this->config(['account' => $this->account([
            'query' => "SELECT id, 'jan' || char(233) || '@example.com' AS email, name, status, staff FROM users WHERE id = 1 AND email LIKE :email",
        ])]);
        self::assertFalse($this->ask('jane@example.com', $config)->allowed);

        $config = $this->config(['account' => $this->account([
            'query' => 'SELECT id, email, name, status, staff FROM users WHERE email LIKE :email',
        ])]);
        self::assertFalse($this->ask('jan_@example.com', $config)->allowed);
        self::assertTrue($this->ask('jane@example.com', $config)->allowed);
    }

    public function testAQueryThatCannotBeUsedIsAnErrorAndNotANo(): void
    {
        $grant = static fn (string $query): array => ['grants' => [['prefix' => 'x:', 'query' => $query]]];

        $this->assertFails('the account query failed (error HY000)', ['account' => $this->account(['query' => 'SELECT nothing FROM users WHERE email = :email'])]);
        $this->assertFails('account.label', ['account' => $this->account(['label' => 'nickname'])]);
        $this->assertFails('account.require', ['account' => $this->account(['require' => ['State' => ['active']]])]);
        $this->assertFails('same name', ['account' => $this->account(['query' => 'SELECT *, 9 AS id FROM users WHERE email = :email'])]);
        $this->assertFails('account.id', ['account' => $this->account(['query' => 'SELECT NULL AS id, email, name, status, staff FROM users WHERE email = :email'])]);
        $this->assertFails('grants[0] failed', $grant('SELECT role FROM missing WHERE user_id = :account'));
        $this->assertFails('must return one column', $grant('SELECT role, user_id FROM roles WHERE user_id = :account'));
        $this->assertFails('more grants than an answer can hold', $grant(
            'WITH RECURSIVE n(i) AS (SELECT :account UNION ALL SELECT i + 1 FROM n WHERE i < 9000) SELECT printf(\'grant-%d\', i) FROM n',
        ));
    }

    public function testAQueryCannotWrite(): void
    {
        $this->assertFails('the account query failed', ['account' => $this->account(['query' => 'DELETE FROM users WHERE email = :email RETURNING *'])]);
    }

    public function testAMissingDatabaseIsNotCreated(): void
    {
        $this->assertFails('cannot connect to the database', ['dsn' => 'sqlite:' . $this->dir . '/other.db']);
        self::assertFileDoesNotExist($this->dir . '/other.db');
    }

    public function testAPipeInPlaceOfTheDatabaseIsNotWaitedFor(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('needs ext-posix');
        }
        \posix_mkfifo($this->dir . '/pipe', 0600);
        try {
            $this->assertFails('not a regular file', ['dsn' => 'sqlite:' . $this->dir . '/pipe']);
        } finally {
            \unlink($this->dir . '/pipe');
        }
    }

    public function testFilesOthersCanReadAndLinksAreRefused(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('File modes are a POSIX matter.');
        }
        $request = self::request('jane@example.com');
        foreach ([0644, 0640, 0604] as $mode) {
            [$status, $out, $err] = $this->runProgram($this->config([], $mode), $request);
            self::assertSame([1, ''], [$status, $out]);
            self::assertStringContainsString('the configuration file can be reached by other users', $err);
        }

        \symlink($this->config(), $this->dir . '/link.json');
        self::assertStringContainsString('symbolic link', $this->runProgram($this->dir . '/link.json', $request)[2]);

        $password = Scratch::put($this->dir . '/password', 'hunter2');
        $this->assertFails('the password file can be reached by other users', ['passwordFile' => $password]);
        \chmod($password, 0600);
        self::assertTrue($this->ask('jane@example.com', $this->config(['passwordFile' => $password]))->allowed);
    }

    public function testAnythingButOneRequestIsAnError(): void
    {
        $config = $this->config();
        foreach (['', 'hello', '[]', self::request('jane@example.com') . 'x', \str_repeat(' ', 70_000) . self::request('jane@example.com')] as $stdin) {
            [$status, $out, $err] = $this->runProgram($config, $stdin);
            self::assertSame([1, ''], [$status, $out]);
            self::assertStringNotContainsString('jane', $err);
        }
        self::assertSame(2, $this->runProgram('', self::request('jane@example.com'))[0]);
    }

    public function testRunsFromAnInstalledPackageToo(): void
    {
        // vendor/sugarcraft/sugar-plugins/bin next to vendor/autoload.php
        $package = $this->dir . '/vendor/sugarcraft/sugar-plugins/bin';
        \mkdir($package, 0755, true);
        \mkdir($this->dir . '/vendor/sugarcraft/sugar-plugins/src/Authorization/Cli', 0755, true);
        $report = 'src/Authorization/Cli/FatalReport.php';
        \copy(\dirname(__DIR__, 3) . '/' . $report, \dirname($package) . '/' . $report);
        \copy(\dirname(__DIR__, 3) . '/bin/authorizer-sql', $package . '/authorizer-sql');
        $autoload = \var_export(\dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        Scratch::put($this->dir . '/vendor/autoload.php', "<?php return require {$autoload};");

        [$status, $out] = $this->runProgram($this->config(), self::request('jane@example.com'), $package . '/authorizer-sql');
        self::assertSame(0, $status);
        self::assertTrue(AuthorizerAnswer::fromJson($out)->allowed);
    }
}
