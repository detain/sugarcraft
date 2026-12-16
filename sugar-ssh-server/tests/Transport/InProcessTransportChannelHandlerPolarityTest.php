<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Transport;

use PHPUnit\Framework\TestCase;
use SugarCraft\SshServer\Channel\ChannelHandler;
use SugarCraft\SshServer\Channel\DefaultChannelHandler;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Transport\InProcessTransport;

/**
 * Handler-seam polarity pins (audit sugar-ssh-server-010).
 *
 * `withChannelHandler()` is the immutable door: the clone carries the
 * handler, the receiver stays exactly as it was — the Server.php
 * doctrine (`use()`, `withMiddleware()`, `withTransport()`) applied to
 * the transport's handler slot. The branch hazard this removes: under
 * the in-place setter, two Servers built from ONE transport instance
 * shared its single handler slot, so the later registration silently
 * rewired the earlier server's channel dispatch. Each `with*` branch
 * now carries its own handler; these tests pin that, plus the BC
 * residue (`setChannelHandler()` still works, now `@internal`).
 */
final class InProcessTransportChannelHandlerPolarityTest extends TestCase
{
    private function handlerOf(InProcessTransport $transport): ?ChannelHandler
    {
        $property = new \ReflectionProperty(InProcessTransport::class, 'channelHandler');
        $property->setAccessible(true);

        return $property->getValue($transport);
    }

    public function testWithChannelHandlerReturnsCloneAndLeavesReceiverUntouched(): void
    {
        $original = new InProcessTransport();
        $handler  = new DefaultChannelHandler();
        $clone    = $original->withChannelHandler($handler);

        $this->assertNotSame($original, $clone, 'withChannelHandler must clone, not mutate');
        $this->assertNull($this->handlerOf($original), 'the receiver keeps its unset slot');
        $this->assertSame($handler, $this->handlerOf($clone), 'the clone carries the handler');
    }

    public function testBranchedServersEachCarryTheirOwnHandler(): void
    {
        $base    = new InProcessTransport();
        $routeA  = new DefaultChannelHandler();
        $routeB  = new DefaultChannelHandler();
        $serverA = Server::new()->withTransport($base->withChannelHandler($routeA));
        $serverB = Server::new()->withTransport($base->withChannelHandler($routeB));

        $transportA = $serverA->transport();
        $transportB = $serverB->transport();
        $this->assertInstanceOf(InProcessTransport::class, $transportA);
        $this->assertInstanceOf(InProcessTransport::class, $transportB);
        $this->assertNotSame($transportA, $transportB, 'each branch is its own transport');
        $this->assertSame($routeA, $this->handlerOf($transportA), 'branch A dispatches its own handler');
        $this->assertSame($routeB, $this->handlerOf($transportB), 'branch B dispatches its own handler');
        $this->assertNull($this->handlerOf($base), 'the shared base was never rewired by either branch');

        // The hazard the wither removes, restated as behavior: rewiring
        // one branch in place (the retired setter polarity, still live
        // for BC) cannot leak into the other branch, because they are
        // no longer the same object.
        $intruder = new DefaultChannelHandler();
        $transportA->setChannelHandler($intruder);
        $this->assertSame($routeB, $this->handlerOf($transportB), 'rewiring branch A leaves branch B alone');
        $this->assertSame($intruder, $this->handlerOf($transportA), 'the BC setter still arms the receiver it is called on');
    }

    public function testTheSetterRemainsPublicButIsMarkedInternal(): void
    {
        $method = new \ReflectionMethod(InProcessTransport::class, 'setChannelHandler');
        $this->assertTrue($method->isPublic(), 'BC: the setter must stay callable from outside');

        $doc = (string) $method->getDocComment();
        $this->assertStringContainsString('@internal', $doc, 'the mutable seam must be labelled internal');
        $this->assertStringContainsString('withChannelHandler()', $doc, 'the docblock must point at the immutable door');

        $wither = new \ReflectionMethod(InProcessTransport::class, 'withChannelHandler');
        $this->assertTrue($wither->isPublic(), 'the wither is the public seam');
        $this->assertSame('self', (string) $wither->getReturnType(), 'the wither returns the transport polarity');
    }
}
