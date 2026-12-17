<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests\Render;

use PHPUnit\Framework\TestCase;
use SugarCraft\ColorProfile\ColorProfile;
use SugarCraft\ColorProfile\Probe\Capability;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\Image\TermDb;
use SugarCraft\Video\Render\FrameRenderer;
use SugarCraft\Video\Render\GraphicsRenderer;
use SugarCraft\Video\Render\Mode;
use SugarCraft\Video\Render\RendererFactory;

/**
 * The M1 capability door and the M28 probe memo.
 *
 * @covers \SugarCraft\Video\Render\RendererFactory
 */
final class CapabilityDoorTest extends TestCase
{
    private const GRAPHICS = [
        Capability::Sixel->value => 'terminfo:sixel',
        Capability::KittyKeyboard->value => 'env:TERM=xterm-kitty',
        Capability::ITerm2->value => 'env:TERM_PROGRAM=iTerm.app',
    ];

    protected function tearDown(): void
    {
        RendererFactory::setDiagnoseForTesting(null);
    }

    public function testGraphicsRungsPassTheDoorWhenTheSeatClaimsThem(): void
    {
        RendererFactory::setDiagnoseForTesting(new ProbeReport(self::GRAPHICS));

        foreach ([Mode::Sixel, Mode::Kitty, Mode::Iterm2] as $mode) {
            $this->assertTrue(RendererFactory::supports($mode));
            $this->assertInstanceOf(GraphicsRenderer::class, RendererFactory::new($mode));
        }
    }

    public function testAnUnsupportedGraphicsRungIsALoudRefusalNotEscapeBytes(): void
    {
        RendererFactory::setDiagnoseForTesting(new ProbeReport([]));

        foreach ([Mode::Sixel, Mode::Kitty, Mode::Iterm2] as $mode) {
            $this->assertFalse(RendererFactory::supports($mode));
            try {
                RendererFactory::new($mode);
                $this->fail("{$mode->name} must not build on a text-only seat");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('is not supported', $e->getMessage());
                $this->assertStringContainsString($mode->label(), $e->getMessage());
                $this->assertStringContainsString(
                    RendererFactory::autoMode()->label(),
                    $e->getMessage(),
                    'the refusal must name the mode this seat actually gets',
                );
            }
        }
    }

    /**
     * The door may refuse an EXPLICIT choice, but the auto ladder is never an
     * explicit choice: on a seat with no graphics capability EVERY ladder leg
     * must walk to a rung that passes this very door. The legs are walked
     * through the pure seam with explicit profiles, so no CI host's live
     * color profile can hide one. This is the structural law the ladder and
     * the door share signals for — and the production default path
     * (Player::open() with no mode, the candy-code ladder fallback) renders
     * through it on every ordinary terminal.
     */
    public function testTheAutoLadderDegradesOnABlindSeatInsteadOfHandingTheDoorAGarbageMode(): void
    {
        RendererFactory::setDiagnoseForTesting(new ProbeReport([]));

        $modern = TermDb::matchChain(['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor']);

        foreach ([ColorProfile::TrueColor, ColorProfile::Ansi256, ColorProfile::Ansi, null] as $profile) {
            $mode = RendererFactory::autoModeFrom(false, false, false, $profile, $modern);
            $this->assertFalse(
                $mode->isGraphics(),
                'a seat that claimed no graphics protocol must not be auto-picked into one (profile ' . var_export($profile, true) . ')',
            );
            $this->assertTrue(
                RendererFactory::supports($mode),
                'the ladder must never hand the door a mode this seat cannot receive (profile ' . var_export($profile, true) . ')',
            );
        }

        $this->assertInstanceOf(FrameRenderer::class, RendererFactory::auto(), 'auto() must build, never throw');
    }

    public function testTextRungsAreAlwaysTransportSafe(): void
    {
        RendererFactory::setDiagnoseForTesting(new ProbeReport([]));

        foreach ([Mode::Ascii, Mode::Ansi256, Mode::TrueColor, Mode::HalfBlock, Mode::QuarterBlock] as $mode) {
            $this->assertTrue(RendererFactory::supports($mode));
            $this->assertInstanceOf(FrameRenderer::class, RendererFactory::new($mode));
        }
    }

    public function testTheLiveProbeIsMemoizedOncePerProcess(): void
    {
        RendererFactory::setDiagnoseForTesting(null);

        $first = RendererFactory::diagnose();
        $this->assertSame($first, RendererFactory::diagnose(), 'M28: one negotiation per process, not per keypress');
    }

    public function testEveryAcquisitionPathFlowsThroughTheSingleDoor(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Render/RendererFactory.php');
        $this->assertSame(
            1,
            substr_count($src, '= Mosaic::diagnose();'),
            'the live probe is called from exactly one memoized site',
        );
        $this->assertSame(2, substr_count($src, 'self::supports($mode)'), 'one door, consulted by new() and the m16 roster');

        $player = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Player.php');
        $this->assertStringNotContainsString(
            'Mosaic::diagnose',
            $player,
            'the mode cycle rides the shared door, not a private re-probe',
        );
    }

    /**
     * @testdox m34: the graphics door refuses typed when ext-gd is absent
     */
    public function testTheGraphicsDoorCarriesTheImageExtensionGate(): void
    {
        $src = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Render/RendererFactory.php');

        $this->assertStringContainsString("function_exists('imagecreatetruecolor')", $src);
        $this->assertStringContainsString('decoder.gd_missing', $src);
        $this->assertStringContainsString('isGraphics()', $src);
    }
}
