<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Async\CancellationSource;
use SugarCraft\SshServer\Context;

/**
 * Structural pins for the P1-7c fold: Context's cancellation signal is
 * a sugar-async CancellationSource owned per cancelable node — not a
 * hand-rolled bool. ContextTest pins the public behavior; these pins
 * hold the internals honest, so a future edit cannot quietly re-spread
 * the flag the audit asked to remove while keeping the green suite.
 */
final class ContextCancellationSourceFoldTest extends TestCase
{
    private static function sourceOf(Context $ctx): ?CancellationSource
    {
        $prop = new ReflectionProperty(Context::class, 'source');

        return $prop->getValue($ctx);
    }

    public function testCancelableNodesOwnASugarAsyncSourceAndInertNodesOwnNone(): void
    {
        $this->assertNull(self::sourceOf(Context::background()));

        $armed = Context::background()->withCancelable();
        $this->assertInstanceOf(CancellationSource::class, self::sourceOf($armed));

        $deadlined = Context::background()->withDeadline(
            new \DateTimeImmutable('+1 hour'),
        );
        $this->assertInstanceOf(CancellationSource::class, self::sourceOf($deadlined), 'withDeadline implies cancelable, so the node must be born with a source');

        $plainHop = Context::background()->withValue('a', '1');
        $this->assertNull(self::sourceOf($plainHop), 'a hop off an inert chain stays inert');

        $carryHop = $armed->withValue('a', '1');
        $this->assertInstanceOf(CancellationSource::class, self::sourceOf($carryHop), 'a hop off a cancelable chain stays cancelable, exactly as the flag it replaced propagated');
    }

    public function testEveryCancelableNodeOwnsItsOwnSource(): void
    {
        $base = Context::background()->withCancelable();
        $child = $base->withCancelable();
        $hop = $base->withValue('key', 'val');

        $this->assertNotSame(self::sourceOf($base), self::sourceOf($child), 'sources are per-node: a derived cancel must not reach upward');
        $this->assertNotSame(self::sourceOf($base), self::sourceOf($hop));
    }

    public function testCancelMarksTheSourceThroughItsOwnDoor(): void
    {
        $ctx = Context::background()->withCancelable();
        $source = self::sourceOf($ctx);
        $this->assertInstanceOf(CancellationSource::class, $source);

        $this->assertTrue($source->token()->isCancelled() === false, 'precondition: born live');
        $this->assertTrue($ctx->cancel());

        $this->assertTrue($source->isCancelled(), 'cancel() must flow through the sugar-async source');
        $this->assertTrue($source->token()->isCancelled(), 'the token view of the same signal must agree');
        $this->assertTrue($source->isSoftCancelled(), 'per the source contract, a hard cancel subsumes the soft channel');
    }

    public function testInertCancelTouchesNoSignal(): void
    {
        $ctx = Context::background();

        $this->assertFalse($ctx->cancel());
        $this->assertNull(self::sourceOf($ctx), 'an inert node never had a source to mark');
    }
}
