<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\SignalsHandler;
use React\EventLoop\StreamSelectLoop;
use ReflectionClass;
use ReflectionMethod;
use SugarCraft\Pty\Posix\ChildPollTrait;
use SugarCraft\Pty\Tests\Support\RecordingLoop;

/**
 * Pin of the private-property coupling in ChildPollTrait::loopHoldsSignals()
 * (sugar-pty-025): the SIGCHLD fast path in onExit() keeps a child poll
 * signal-driven only while it can prove the loop itself holds the
 * SignalsHandler react/event-loop parks in its private `$signals` property.
 * An upstream rename of that property would make every loop look like it
 * does not hold the handler, and every poll would silently degrade to the
 * 15 ms EXIT_FALLBACK_POLL_SECONDS timer — fail-safe, but invisible.
 *
 * Both arms of the accounting are pinned: held while the loop's own
 * multiplexer carries the disposition, released when it does not (a foreign
 * handler, another loop's handler, or a wrapper loop with no `$signals` at
 * all). The src docblock at loopHoldsSignals() points back here.
 */
final class ReactLoopSignalsPinTest extends TestCase
{
    /**
     * The exact name `loopHoldsSignals()` walks the class hierarchy for. A
     * rename upstream reddens this before any poll silently degrades.
     */
    public function testStreamSelectLoopStillCarriesThePrivateSignalsProperty(): void
    {
        $class = new ReflectionClass(StreamSelectLoop::class);

        $this->assertTrue(
            $class->hasProperty('signals'),
            'react/event-loop renamed or dropped StreamSelectLoop::$signals: '
            .'ChildPollTrait::loopHoldsSignals() can no longer tell a loop\'s own '
            .'multiplexer from a foreign one, so every child poll silently degrades '
            .'to the 15 ms fallback timer (sugar-pty-025).'
        );

        $property = $class->getProperty('signals');

        // The src guard treats a static slot as "not holding" — an upstream
        // flip to static would strand the fast path the same way a rename does.
        $this->assertFalse($property->isStatic(), 'StreamSelectLoop::$signals became static: loopHoldsSignals() refuses every loop (sugar-pty-025).');
        $this->assertTrue($property->isPrivate(), 'StreamSelectLoop::$signals lost its private visibility: the reflection reach in ChildPollTrait should be simplified alongside (sugar-pty-025).');
    }

    /**
     * The held arm: the multiplexer a fresh loop installed for itself at
     * construction is the one its class reports, so the loop is recognized.
     */
    public function testTheLoopsOwnMultiplexerIsHeld(): void
    {
        $loop = new StreamSelectLoop();
        $own = self::signalsOf($loop);

        $this->assertInstanceOf(SignalsHandler::class, $own);
        $this->assertTrue(
            self::loopHoldsSignals($loop, $own),
            'a loop must recognize its own $signals multiplexer or the SIGCHLD fast path is dead (sugar-pty-025).'
        );
    }

    /**
     * The released arm: a handler the loop does not carry — a hand-built one,
     * a second loop's, or any handler against a wrapper loop that has no
     * `$signals` property at all — is refused, and the caller falls to the poll.
     */
    public function testForeignAndWrapperMultiplexersAreReleased(): void
    {
        $loop = new StreamSelectLoop();

        $this->assertFalse(
            self::loopHoldsSignals($loop, new SignalsHandler()),
            'a handler the loop never installed must not read as held.'
        );

        $second = new StreamSelectLoop();
        $this->assertFalse(
            self::loopHoldsSignals($loop, self::signalsOf($second)),
            'a second loop\'s multiplexer must not read as the first loop\'s (sugar-pty-025).'
        );

        // RecordingLoop is the wrapper shape the src docblock names: it
        // delegates to an inner StreamSelectLoop but carries no `signals`
        // property of its own, so it cannot be told apart from a second loop.
        $wrapper = new RecordingLoop();
        $this->assertFalse(
            self::loopHoldsSignals($wrapper, self::signalsOf($loop)),
            'a wrapper loop without a $signals property must take the poll, not claim the handler.'
        );
    }

    /**
     * The full disposition round trip at the shape of the call site
     * (ChildPollTrait::deliverableSigchld()): while a listener is armed,
     * pcntl_signal_get_handler() hands back [own SignalsHandler, 'call'] and
     * the loop is recognized as holding it; after the last removeSignal() the
     * disposition is SIG_DFL again — released.
     */
    public function testDispositionRoundTripHoldsThenReleases(): void
    {
        if (!\defined('SIGCHLD') || !\function_exists('pcntl_signal_get_handler')) {
            $this->markTestSkipped('the disposition round trip needs ext-pcntl with signal_get_handler.');
        }

        $loop = new StreamSelectLoop();
        $listener = static function (): void {
        };

        $loop->addSignal(\SIGCHLD, $listener);
        try {
            $handler = \pcntl_signal_get_handler(\SIGCHLD);

            $this->assertIsArray($handler, 'addSignal() must install the loop\'s SignalsHandler::call as the disposition.');
            $this->assertInstanceOf(SignalsHandler::class, $handler[0] ?? null);

            $this->assertTrue(
                self::loopHoldsSignals($loop, $handler[0]),
                'while the loop\'s own disposition is installed it must read as held (sugar-pty-025).'
            );
        } finally {
            $loop->removeSignal(\SIGCHLD, $listener);
        }

        $this->assertSame(
            \SIG_DFL,
            \pcntl_signal_get_handler(\SIGCHLD),
            'the last removeSignal() must restore SIG_DFL — the released end state.'
        );
    }

    private static function signalsOf(StreamSelectLoop $loop): SignalsHandler
    {
        $property = (new ReflectionClass($loop))->getProperty('signals');
        $property->setAccessible(true);

        return $property->getValue($loop);
    }

    private static function loopHoldsSignals(LoopInterface $loop, SignalsHandler $handler): bool
    {
        $method = new ReflectionMethod(ChildPollTrait::class, 'loopHoldsSignals');
        $method->setAccessible(true);

        return $method->invoke(null, $loop, $handler);
    }
}
