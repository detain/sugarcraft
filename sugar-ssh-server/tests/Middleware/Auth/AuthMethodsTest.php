<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Middleware\Auth;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware\Auth\AuthMethods;
use SugarCraft\SshServer\Session;
use PHPUnit\Framework\TestCase;

final class AuthMethodsTest extends TestCase
{
    private function session(): Session
    {
        return new Session(
            user: 'alice', clientHost: '127.0.0.1', clientPort: 1, serverHost: '127.0.0.1',
            serverPort: 22, term: 'xterm', cols: 80, rows: 24, tty: null,
            command: null, lang: 'C.UTF-8',
        );
    }

    private function stdout(): array
    {
        $w = fopen('php://memory', 'w+');
        $this->assertNotFalse($w);
        return [$w, fn() => $this->readAll($w)];
    }

    private function readAll($r): string
    {
        rewind($r);
        return (string) stream_get_contents($r);
    }

    public function testWritesBannerWithAllMethods(): void
    {
        [$out, $read] = $this->stdout();
        $am = new AuthMethods(['publickey', 'password', 'keyboard-interactive'], $out, announce: true);
        $reached = false;
        $am->handle(Context::background(), $this->session(), function (Context $c, Session $s) use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
        $banner = $read();
        $this->assertStringStartsWith('SSH_AUTH_METHODS', $banner);
        $this->assertStringContainsString('publickey', $banner);
        $this->assertStringContainsString('password', $banner);
        $this->assertStringContainsString('keyboard-interactive', $banner);
    }

    public function testStoresMethodsInContext(): void
    {
        [$out, $read] = $this->stdout();
        $receivedCtx = null;
        $am = new AuthMethods(['publickey', 'password'], $out);
        $am->handle(Context::background(), $this->session(), function (Context $c, Session $s) use (&$receivedCtx): void {
            $receivedCtx = $c;
        });
        $this->assertNotNull($receivedCtx);
        $methods = AuthMethods::fromContext($receivedCtx);
        $this->assertSame(['publickey', 'password'], $methods);
        // Declaring the list is not the same as announcing it (audit MAJOR 7):
        // the record lands in Context and the client's channel stays clean.
        $this->assertSame('', $read());
    }

    public function testTheBannerIsOffUntilTheStackAsksForIt(): void
    {
        [$out, $read] = $this->stdout();
        $am = new AuthMethods(['publickey', 'password'], $out);
        $reached = false;
        $am->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
        $this->assertSame('', $read());
    }

    public function testFromContextReturnsEmptyWhenKeyMissing(): void
    {
        $ctx = Context::background();
        $methods = AuthMethods::fromContext($ctx);
        $this->assertSame([], $methods);
    }

    public function testFromContextReturnsEmptyWhenValueNotArray(): void
    {
        $ctx = Context::background()->withValue('auth.methods', 'not an array');
        $methods = AuthMethods::fromContext($ctx);
        $this->assertSame([], $methods);
    }

    public function testCallsNextEvenWithEmptyMethodsList(): void
    {
        [$out] = $this->stdout();
        $am = new AuthMethods([], $out);
        $reached = false;
        $am->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
    }

    public function testBannerFormatIsSpaceSeparated(): void
    {
        [$out, $read] = $this->stdout();
        $am = new AuthMethods(['a', 'b', 'c'], $out, announce: true);
        $am->handle(Context::background(), $this->session(), function (): void {});
        $banner = trim($read());
        $this->assertSame('SSH_AUTH_METHODS a b c', $banner);
    }

    public function testConstructorWithInvalidStdoutThrowsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AuthMethods(['publickey'], 'not a resource');
    }

    public function testConstructorWithNullStdoutOpensPhpStdout(): void
    {
        // A null stream resolves to php://stdout without throwing. It stays
        // unwritten under the default, which is also why the suite prints
        // nothing here (audit MAJOR 7: this test used to leak a banner line
        // into every full-suite run).
        $am = new AuthMethods(['publickey'], null);
        $reached = false;
        $am->handle(Context::background(), $this->session(), function () use (&$reached): void {
            $reached = true;
        });
        $this->assertTrue($reached);
    }

    public function testFromContextRefusesNonStringMember(): void
    {
        // Audit 043: the @var list<string> on fromContext used to be a bare
        // assertion over whatever landed under the key. A poisoned write —
        // the body's `['a', 7]` case — must refuse loud, not ride the
        // docblock claim into the caller's implode() or method switch.
        foreach ([42, 3.14, null, [], true] as $poison) {
            $ctx = Context::background()->withValue('auth.methods', ['a', $poison]);

            try {
                AuthMethods::fromContext($ctx);
                $this->fail('a non-string member must die at validation, got type ' . \gettype($poison));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('string values', $e->getMessage());
            }
        }
    }

    public function testFromContextRefusesNonSequentialKeys(): void
    {
        // The key arm of the same law: `list<string>` promises 0-based
        // sequential keys, and an associative or gapped write breaks that
        // promise as loudly as a bad member type does.
        foreach ([[0 => 'a', 2 => 'c'], ['x' => 'publickey'], [1 => 'a']] as $poison) {
            $ctx = Context::background()->withValue('auth.methods', $poison);

            try {
                AuthMethods::fromContext($ctx);
                $this->fail('a non-list key set must die at validation');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('string values', $e->getMessage());
            }
        }
    }

    public function testFromContextReturnsTheListUnchangedWhenEveryMemberIsChecked(): void
    {
        // The other polarity: a clean list is returned as a list, element
        // for element — the validation earns the docblock, it does not
        // replace it with a coercion.
        $ctx = Context::background()->withValue('auth.methods', ['publickey', 'password']);
        $this->assertSame(['publickey', 'password'], AuthMethods::fromContext($ctx));
    }
}
