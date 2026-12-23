<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\SessionAccess;
use SugarCraft\Code\Permissions\AccessValidity;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\ToolDeclaration;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Support\ReapsForkedChildrenTrait;
use SugarCraft\Code\ToolCall;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ModeCeiling;

/** A gate that somebody kept allows nothing once the rights it was made with are over. */
final class AccessValidityTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
    }

    /** @return iterable<string, array{\Closure(SessionAccess): mixed, bool}> */
    public static function changes(): iterable
    {
        yield 'their policy is another one' => [static fn (SessionAccess $s): array => $s->authorize(GuardedSession::person('Jane'), self::policy(['Read', 'Edit'])), false];
        yield 'nothing is allowed them any more' => [static fn (SessionAccess $s): array => $s->authorize(GuardedSession::person('Jane'), self::policy()), false];
        yield 'somebody else is behind the name' => [static fn (SessionAccess $s): array => $s->authorize(GuardedSession::person('Jane', 'another'), self::policy(['Read'])), false];
        yield 'the session is closed' => [static fn (SessionAccess $s) => $s->end(), false];
        yield 'the same is said again' => [static fn (SessionAccess $s): array => $s->authorize(GuardedSession::person('Jane'), self::policy(['Read'])), true];
        yield 'somebody else is authorized' => [static fn (SessionAccess $s): array => $s->authorize(GuardedSession::person('John'), self::policy()), true];
    }

    /** @param \Closure(SessionAccess): mixed $change */
    #[DataProvider('changes')]
    public function testAGateThatWasKeptRefusesOnceTheRightsAreOver(\Closure $change, bool $holds): void
    {
        $session = SessionAccess::of('s', null, true);
        $session->guard();
        [$jane] = $session->authorize(GuardedSession::person('Jane'), self::policy(['Read']));
        $gate = (new PermissionGate(PermissionMode::BypassPermissions))->withAccess($session->scope($jane->id)?->alone());
        $handedOn = (new PermissionGate(PermissionMode::BypassPermissions))->withLimitsOf($gate->withMode(PermissionMode::AcceptEdits));
        $read = new ToolCall('Read', ['file_path' => 'a']);
        self::assertSame(PermissionDecision::Allow, $gate->evaluate($read));

        $change($session);

        foreach ([$gate, $handedOn] as $kept) {
            self::assertSame($holds ? PermissionDecision::Allow : PermissionDecision::Deny, $kept->evaluate($read));
            self::assertSame(!$holds, $kept->refuses(new ToolDeclaration('Read')));
            self::assertSame($holds, $kept->limitRefusal($read) === null);
        }
    }

    /** A turn and its sub-agents run in processes of their own, forked before the change. */
    public function testAProcessThatWasForkedBeforeHearsOfIt(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('needs pcntl_fork()');
        }
        $validity = AccessValidity::new();
        [$here, $there] = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, 0) ?: self::fail('no sockets');
        $child = $this->forkTracked();
        if ($child === 0) {
            fwrite($there, $validity->isOver() ? "over\n" : "holds\n");
            fgets($there);
            fwrite($there, $validity->isOver() ? "over\n" : "holds\n");
            ForkedChild::exitNow(0);
        }
        $said = [fgets($here)];
        $validity->end();
        fwrite($here, "ended\n");
        $said[] = fgets($here);

        self::assertSame(["holds\n", "over\n"], $said);
    }

    public function testRightsThatNobodyCanTellOfAreOver(): void
    {
        $validity = AccessValidity::new();
        self::assertFalse($validity->isOver());
        fclose((new \ReflectionProperty($validity, 'word'))->getValue($validity));

        self::assertTrue($validity->isOver());
    }

    /** @param list<string> $tools */
    private static function policy(array $tools = []): AccessPolicy
    {
        return GuardedSession::policy($tools, ceiling: ModeCeiling::AcceptEdits);
    }
}
