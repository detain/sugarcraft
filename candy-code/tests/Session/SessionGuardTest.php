<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Session\SessionGuard;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionStore;

/** What a stored row says about a session being guarded, and that no copy of one loses it. */
final class SessionGuardTest extends TestCase
{
    private string $path;

    private SessionStore $store;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/guard' . bin2hex(random_bytes(4)) . '.db';
        $this->store = new SessionStore($this->path);
        $this->store->createSession('s', 'p', 'm', name: 'a name');
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($this->path . $suffix)) {
                unlink($this->path . $suffix);
            }
        }
    }

    #[TestWith([null, false])]
    #[TestWith(['', false])]
    #[TestWith(['{"other":1}', false])]
    #[TestWith(['{"guarded":true}', true])]
    #[TestWith(['{"guarded":false}', true])]
    #[TestWith(['{"guarded":null}', true])]
    #[TestWith(['{damaged', null])]
    public function testAnyValueUnderTheKeyGuards(?string $metadata, ?bool $guarded): void
    {
        self::assertSame($guarded, SessionGuard::of($metadata));
    }

    public function testGuardingKeepsWhatElseTheRowSays(): void
    {
        self::assertSame('{"other":1,"guarded":true}', SessionGuard::into('{"other":1}'));
        self::assertNull(SessionGuard::into('{damaged'), 'what cannot be read is not written over');
    }

    public function testACopyOfASessionNobodyCanTellAboutIsGuarded(): void
    {
        self::assertNull(SessionGuard::copied(null, false));
        self::assertTrue(SessionGuard::of(SessionGuard::copied(null, true)));
        self::assertTrue(SessionGuard::of(SessionGuard::copied(null, null)));
    }

    public function testTheStoreGuardsARowOnce(): void
    {
        self::assertFalse($this->store->isGuarded('s'));
        self::assertFalse($this->store->isGuarded('no such row'));
        self::assertFalse($this->store->guardSession('no such row'));

        self::assertTrue($this->store->guardSession('s'));
        self::assertTrue($this->store->isGuarded('s'));
    }

    #[TestWith([null, false])]
    #[TestWith(['{"guarded":true}', true])]
    #[TestWith(['{damaged', true])]
    public function testAForkAndAChildAreGuardedAsTheirParentIs(?string $metadata, bool $guarded): void
    {
        (new \PDO('sqlite:' . $this->path))->prepare('UPDATE sessions SET metadata = ? WHERE id = ?')->execute([$metadata, 's']);

        $child = $this->store->createChildSession('s', SessionKind::Subagent, 'helper', null, 'p', 'm');
        self::assertSame($guarded, $this->store->isGuarded($child));
        $fork = $this->store->forkSession('s');
        self::assertSame($guarded, $this->store->isGuarded($fork));
    }
}
