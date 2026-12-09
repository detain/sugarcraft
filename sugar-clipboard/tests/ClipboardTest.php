<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Clipboard\Chain;
use SugarCraft\Clipboard\Clipboard;
use SugarCraft\Clipboard\Fallback;
use SugarCraft\Clipboard\Osc52;
use SugarCraft\Clipboard\Support;
use SugarCraft\Clipboard\Terminal;
use SugarCraft\Clipboard\Terminator;

/**
 * The façade's law in pins: OSC 52 bytes ride every write unchanged, the
 * fallback policy decides who else runs, and the native tools never see a
 * clipped copy. Every Terminal here carries an explicit environment and an
 * explicit tty answer, and every Chain runs on a fake probe plus a runner
 * seam — no test depends on the box or spawns a process.
 */
final class ClipboardTest extends TestCase
{
    /** @return array<string, string> */
    private static function termEnv(array $overrides = []): array
    {
        return array_merge([
            'TMUX' => '',
            'TERM_PROGRAM' => '',
            'STY' => '',
            'WT_SESSION' => '',
            'TERM' => '',
        ], $overrides);
    }

    private static function acceptedTerminal(): Terminal
    {
        return Terminal::new(self::termEnv(['TERM_PROGRAM' => 'iTerm.app']), null, true);
    }

    private static function unknownTerminal(): Terminal
    {
        return Terminal::new(self::termEnv(['TERM' => 'dummy-terminal']), null, true);
    }

    /** @return array<string, string> */
    private static function chainEnv(array $overrides = []): array
    {
        return array_merge([
            'TMUX' => '',
            'TERM_PROGRAM' => '',
            'WAYLAND_DISPLAY' => '',
            'DISPLAY' => '',
            'WSL_INTEROP' => '',
            'WSL_DISTRO_NAME' => '',
        ], $overrides);
    }

    /** A chain whose single Darwin candidate always "succeeds" via the seam. */
    private static function succeedingChain(): Chain
    {
        return Chain::new('Darwin', self::chainEnv(),
            static fn (string $binary): string => $binary,
            static fn (array $argv, string $text): bool => true);
    }

    /** A chain that records the text each tool receives and reports failure. */
    private static function recordingChain(array &$captured): Chain
    {
        return Chain::new('Linux', self::chainEnv(['DISPLAY' => ':0']),
            static fn (string $binary): string => $binary,
            static function (array $argv, string $text) use (&$captured): bool {
                $captured[] = $text;
                return false;
            });
    }

    public function testWriteEmitsTheExactOsc52SetSequence(): void
    {
        $outcome = (Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::acceptedTerminal(), self::succeedingChain(), Fallback::Never))
            ->write('hello');

        self::assertSame("\x1b]52;c;" . base64_encode('hello') . "\x07", $outcome->bytes());
        self::assertFalse($outcome->clipped());
        self::assertSame(5, $outcome->originalBytes());
        self::assertSame(Support::Accepted, $outcome->support());
        self::assertSame([], $outcome->attempts(), 'Fallback::Never keeps the native tools out');
        self::assertTrue($outcome->succeeded());
        self::assertSame('osc52', $outcome->via());
    }

    public function testWhenUnsupportedSkipsTheChainOnACredibleTerminal(): void
    {
        $outcome = (Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::acceptedTerminal(), self::succeedingChain(), Fallback::WhenUnsupported))
            ->write('hello');

        self::assertSame([], $outcome->attempts());
        self::assertTrue($outcome->succeeded());
    }

    public function testWhenUnsupportedRunsTheChainWhenTheTerminalRefusesOsc52(): void
    {
        $outcome = (Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::unknownTerminal(), self::succeedingChain(), Fallback::WhenUnsupported))
            ->write('hello');

        self::assertCount(1, $outcome->attempts());
        self::assertTrue($outcome->attempts()[0]->succeeded());
        self::assertSame('pbcopy', $outcome->via(), 'the tool that actually delivered the copy wins the via() credit');
    }

    public function testAlwaysRunsTheChainEvenWhenOsc52IsCredible(): void
    {
        $outcome = (Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::acceptedTerminal(), self::succeedingChain(), Fallback::Always))
            ->write('hello');

        self::assertSame("\x1b]52;c;" . base64_encode('hello') . "\x07", $outcome->bytes(),
            'the OSC 52 leg rides regardless — candy-code\'s shipped belt law');
        self::assertCount(1, $outcome->attempts());
    }

    public function testTheNativeToolsNeverSeeAClippedCopy(): void
    {
        $captured = [];
        $clipboard = (Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::unknownTerminal(), self::recordingChain($captured), Fallback::WhenUnsupported))
            ->withMaxChars(4);

        $outcome = $clipboard->write('abcdefgh');

        self::assertSame("\x1b]52;c;" . base64_encode('abcd') . "\x07", $outcome->bytes(),
            'the OSC 52 leg carries the clipped copy');
        self::assertTrue($outcome->clipped());
        self::assertSame(8, $outcome->originalBytes());
        self::assertSame('abcdefgh', $captured[0], 'the chain receives the FULL text — a half-yank written to xclip is worse than a truncated escape');
    }

    public function testSequenceIsThePureConstructorOfTheSameBytes(): void
    {
        $clipboard = Clipboard::new('c', Terminator::Bel, Osc52::MAX_CHARS, Osc52::MAX_BYTES,
            self::acceptedTerminal(), self::succeedingChain(), Fallback::Never);

        self::assertSame($clipboard->sequence('hi'), $clipboard->write('hi')->bytes());
    }

    public function testQueryAndTerminatorFollowThrough(): void
    {
        self::assertSame("\x1b]52;c;?\x07", (Clipboard::new())->query());
        self::assertSame("\x1b]52;c;?\x1b\\", (Clipboard::new())->withTerminator(Terminator::St)->query());
    }

    public function testParseAndAnswerDelegateThroughTheFaçade(): void
    {
        $frame = (Clipboard::new())->sequence('secret');
        $parsed = Clipboard::parse($frame);
        self::assertNotNull($parsed);
        self::assertSame('write', $parsed['kind']);
        self::assertSame('c', $parsed['selection']);
        self::assertSame('secret', Osc52::decode($parsed['data']));

        self::assertSame(Osc52::set('plain', 'p'), Clipboard::answer('plain', 'p'),
            'a query reply IS a set-shaped body — the façade names the law instead of a second implementation');
    }

    public function testCommaSelectionsAreCarriedVerbatim(): void
    {
        $bytes = (Clipboard::new('c,p'))->sequence('x');
        self::assertSame("\x1b]52;c,p;" . base64_encode('x') . "\x07", $bytes);
    }

    public function testConstructorGuards(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Clipboard::new('z');
    }

    public function testConstructorRefusesNegativeCeilings(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Clipboard::new('c', Terminator::Bel, -1, 10);
    }

    public function testWithersAreImmutableAndNormalizeSelection(): void
    {
        $clipboard = Clipboard::new('c');
        $primary = $clipboard->withSelection('p');

        self::assertNotSame($clipboard, $primary);
        self::assertSame('c', $clipboard->selection());
        self::assertSame('p', $primary->selection());

        $belt = $clipboard->withFallback(Fallback::Always);
        self::assertSame(Fallback::WhenUnsupported, $clipboard->fallback());
        self::assertSame(Fallback::Always, $belt->fallback());

        $shrunk = $clipboard->withMaxChars(10);
        self::assertSame(Osc52::MAX_CHARS, $clipboard->maxChars());
        self::assertSame(10, $shrunk->maxChars());
    }

    public function testDefaultsAreDocumentedAndAccessible(): void
    {
        $clipboard = Clipboard::new();

        self::assertSame('c', $clipboard->selection());
        self::assertSame(Terminator::Bel, $clipboard->terminator());
        self::assertSame(Osc52::MAX_CHARS, $clipboard->maxChars());
        self::assertSame(Osc52::MAX_BYTES, $clipboard->maxBytes());
        self::assertSame(Fallback::WhenUnsupported, $clipboard->fallback());
        self::assertInstanceOf(Terminal::class, $clipboard->terminal());
        self::assertInstanceOf(Chain::class, $clipboard->chain());
    }
}
