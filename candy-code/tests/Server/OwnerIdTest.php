<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Server\Auth\OwnerId;
use SugarCraft\Code\Server\Auth\TokenStore;

/** What an operator typed is found again under this name: it has to outlive the token, and to say nothing of it. */
final class OwnerIdTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/candy_owner_id_' . \uniqid('', true);
        \mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (['account', 'token'] as $file) {
            @\unlink($this->dir . '/' . $file);
        }
        @\rmdir($this->dir);
    }

    private function owner(?string $override = null): ?string
    {
        return OwnerId::forTokenStore(TokenStore::new($this->dir)->withOverride($override))->value();
    }

    public function testItStaysOverRestartsAndEveryChangeOfTheToken(): void
    {
        $name = $this->owner();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $name);
        self::assertSame(0o600, \fileperms($this->dir . '/' . OwnerId::FILE) & 0o777);

        self::assertSame($name, $this->owner(), 'a restart');
        TokenStore::new($this->dir)->rotate();
        self::assertSame($name, $this->owner(), 'another token');
        self::assertSame($name, $this->owner(\str_repeat('ab', 32)), 'a token from the environment');
    }

    public function testItIsNotMadeFromTheToken(): void
    {
        $token = \str_repeat('ab', 32);
        $name = $this->owner($token);
        \unlink($this->dir . '/' . OwnerId::FILE);

        self::assertNotSame($name, $this->owner($token), 'the same token, another owner');
    }

    public function testAFileThatHoldsNoNameIsReplaced(): void
    {
        \file_put_contents($this->dir . '/' . OwnerId::FILE, "../../elsewhere\n");
        $name = $this->owner();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $name);
        self::assertSame($name, $this->owner());
    }

    public function testWithoutAUsableStateDirectoryThereIsNone(): void
    {
        self::assertNull(OwnerId::forTokenStore(TokenStore::new('/nonexistent/state')->withOverride(\str_repeat('ab', 32)))->value());
    }
}
