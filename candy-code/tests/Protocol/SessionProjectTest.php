<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionDirectory;
use SugarCraft\Code\Protocol\SessionProject;

/** The verdict alone; what the methods do with it is WorkspaceSharedStoreTest's. */
final class SessionProjectTest extends TestCase
{
    public function testOnlyTheSessionsOwnDirectoryIsNotRefused(): void
    {
        $here = \dirname(__DIR__);
        $gone = $here . '/no-such-directory';
        self::assertNull(SessionProject::refusal(SessionDirectory::of(['cwd' => $here]), $here));
        self::assertNull(SessionProject::refusal(SessionDirectory::of(null), $here), 'a session this server has no row for');

        $elsewhere = SessionProject::refusal(SessionDirectory::of(['cwd' => __DIR__]), $here);
        self::assertSame(['session_elsewhere', __DIR__], [$elsewhere?->refusalKind(), $elsewhere?->data['root'] ?? null]);
        $missing = SessionProject::refusal(SessionDirectory::of(['cwd' => $gone]), $here);
        self::assertSame(['session_root_missing', $gone], [$missing?->refusalKind(), $missing?->data['root'] ?? null]);
    }
}
