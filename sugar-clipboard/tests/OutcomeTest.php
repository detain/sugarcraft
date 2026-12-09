<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Attempt;
use SugarCraft\Clipboard\Outcome;
use SugarCraft\Clipboard\Support;

/**
 * The write result as a truth object: bytes for the wire, the clipping
 * disclosure, the attempt ledger, and the one honest answer to "did this
 * copy land, and by which route?".
 */
final class OutcomeTest extends TestCase
{
    public function testACredibleTerminalSucceedsWithoutAnyTool(): void
    {
        $outcome = Outcome::new("\x1b]52;c;QQ==\x07", false, 1, Support::Accepted, []);

        self::assertTrue($outcome->succeeded());
        self::assertSame('osc52', $outcome->via());
        self::assertSame([], $outcome->attempts());
    }

    public function testRefusedTerminalWithFailedToolsIsAnHonestFailure(): void
    {
        $attempt = Attempt::new('xclip', ['xclip', '-selection', 'clipboard'], false);
        $outcome = Outcome::new("\x1b]52;c;QQ==\x07", false, 1, Support::Refused, [$attempt]);

        self::assertFalse($outcome->succeeded());
        self::assertNull($outcome->via(), 'nothing delivered — via() never claims a route that failed');
    }

    public function testTheFirstSucceedingToolWinsTheViaCredit(): void
    {
        $failed = Attempt::new('xclip', ['xclip'], false);
        $worked = Attempt::new('xsel', ['xsel', '--clipboard', '--input'], true);
        $outcome = Outcome::new('', false, 0, Support::Unknown, [$failed, $worked]);

        self::assertTrue($outcome->succeeded());
        self::assertSame('xsel', $outcome->via());
    }

    public function testClippingAndOriginalBytesAreCarriedThrough(): void
    {
        $outcome = Outcome::new('bytes', true, 12_345, Support::Conditional, []);

        self::assertTrue($outcome->clipped());
        self::assertSame(12_345, $outcome->originalBytes());
        self::assertSame(Support::Conditional, $outcome->support());
        self::assertFalse($outcome->succeeded(), 'Conditional is not credible — by design an OSC 52 leg alone must not claim success');
    }

    public function testConstructorRefusesANegativeOriginalByteCount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('the original byte count cannot be negative');
        Outcome::new('', false, -1, Support::Accepted, []);
    }

    public function testConstructorRefusesNonAttemptEntries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('every fallback outcome must be an Attempt');
        /** @psalm-suppress InvalidArgument — deliberately the wrong element type */
        Outcome::new('', false, 0, Support::Accepted, ['not-an-attempt']);
    }

    public function testEmitWritesTheExactBytesToAnyStream(): void
    {
        $stream = fopen('php://memory', 'wb');
        self::assertIsResource($stream);

        $outcome = Outcome::new("\x1b]52;c;QQ==\x07", false, 1, Support::Accepted, []);
        $written = $outcome->emit($stream);

        rewind($stream);
        $bytes = stream_get_contents($stream);
        fclose($stream);

        self::assertSame(strlen($outcome->bytes()), $written);
        self::assertSame($outcome->bytes(), $bytes);
    }
}
