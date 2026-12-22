<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as ChatRenderer;
use SugarCraft\Code\Tui\Renderer;
use SugarCraft\Style\Style;

/**
 * rv-devops-1 / rv-a11y-M1: the NO_COLOR / TERM=dumb / CLICOLOR_FORCE family
 * must apply to the WHOLE frame, not just PaneFrame's border glyphs. The
 * ladder itself lives in sugar-core's ColorProfile::detect() (unit-pinned by
 * PaneFrameTest::testDetectionRoutesStandardCapabilityVariables); these tests
 * pin WHEN candy-code consults it and what the negotiated frame bytes look
 * like end-to-end through the real render path.
 */
final class AmbientColorProfileTest extends TestCase
{
    private ProviderInterface $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Renderer::resetSizeCache();
        Renderer::resetColorProfileCacheForTesting();
        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');
    }

    protected function tearDown(): void
    {
        Renderer::resetColorProfileCacheForTesting();
        Renderer::resetSizeCache();
        parent::tearDown();
    }

    private function shellFrame(): string
    {
        Renderer::setSize(120, 40);
        return Renderer::render(App::new($this->provider, 'test-model'), 120, 40);
    }

    /**
     * Every colour-bearing SGR parameter in $frame: 38/48/58 introduce a
     * direct-colour or palette form, 30-37/40-47/90-97/100-107 are the
     * named palette slots. Attribute one-numerals (1,3,4,5,7,9,53…) are NOT
     * colour parameters, so the check reads whole semicolon-separated
     * fields, never substrings.
     *
     * @return list<string> the offending SGR tokens, empty when the frame is colour-free
     */
    private static function colourSgrTokens(string $frame): array
    {
        $offending = [];
        foreach (explode("\x1b[",$frame) as $chunk) {
            if (!preg_match('/^([0-9;:]*)m/', $chunk, $m)) {
                continue;
            }
            foreach (preg_split('/[;:]/', $m[1]) as $param) {
                if ($param === '') {
                    continue;
                }
                $n = (int) $param;
                if ($n === 38 || $n === 48 || $n === 58
                    || ($n >= 30 && $n <= 37) || ($n >= 40 && $n <= 47)
                    || ($n >= 90 && $n <= 97) || ($n >= 100 && $n <= 107)) {
                    $offending[] = "\x1b[" . $m[1] . 'm';
                    break;
                }
            }
        }
        return $offending;
    }

    // =========================================================================
    // Negotiation timing (when the ladder is consulted)
    // =========================================================================

    public function testNegotiationOnAPipedStdoutLeavesTheAmbientAlone(): void
    {
        // The suite runs piped, so this is also the proof the whole existing
        // snapshot/golden corpus stays on today's TrueColor bytes.
        self::assertNull(Renderer::negotiateColorProfile(['NO_COLOR' => '1'], false));

        Renderer::applyAmbientColorProfile();
        self::assertNull(Style::getDefaultProfile(), 'piped stdout must not set an ambient profile');
    }

    public function testNegotiationRoutesTheEnvironmentLadderOnATty(): void
    {
        self::assertSame(ColorProfile::Ascii, Renderer::negotiateColorProfile(['NO_COLOR' => '1', 'TERM' => 'xterm'], true));
        self::assertSame(ColorProfile::NoTty, Renderer::negotiateColorProfile(['TERM' => 'dumb'], true));
        self::assertSame(ColorProfile::TrueColor, Renderer::negotiateColorProfile(['CLICOLOR_FORCE' => '1', 'TERM' => 'xterm'], true));
        // CP-22: sugar-colorprofile's chain owns the ladder and an explicit
        // force variable outranks the passive NO_COLOR preference (the
        // documented asymmetry in DetectionChain), where the pre-CP-22 core
        // ladder ordered NO_COLOR first.
        self::assertSame(ColorProfile::TrueColor, Renderer::negotiateColorProfile(['NO_COLOR' => '1', 'CLICOLOR_FORCE' => '1'], true));
        self::assertSame(ColorProfile::TrueColor, Renderer::negotiateColorProfile(['COLORTERM' => 'truecolor', 'TERM' => 'xterm'], true));
        self::assertSame(ColorProfile::Ansi256, Renderer::negotiateColorProfile(['TERM' => 'xterm-256color'], true));
    }

    // =========================================================================
    // Frame bytes under a negotiated profile
    // =========================================================================

    public function testMonochromeAmbientFrameCarriesZeroColourSgr(): void
    {
        // Positive control first: today's default frame does contain colours,
        // so a passing negative below cannot be vacuous.
        $colourful = $this->shellFrame();
        self::assertStringContainsString('38;2;', $colourful);
        self::assertNotSame([], self::colourSgrTokens($colourful));

        Style::setDefaultProfile(ColorProfile::Ascii);
        $frame = $this->shellFrame();

        self::assertSame([], self::colourSgrTokens($frame), 'NO_COLOR-style frame must emit no colour SGR');
        // Text and structure survive: the frame is still the full 120x40 shell.
        self::assertStringContainsString('welcome to candycode', strtolower($frame));
        self::assertStringContainsString('▢ chat', $frame);
    }

    /**
     * Launch code reads a theme before the first frame asks the terminal what
     * it can show, so a theme built before the answer must not outlive it.
     */
    public function testAReplysMarkdownFollowsTheProfileThatArrivedAfterItsTheme(): void
    {
        $reply = "Text `code` and [a link](http://example.com)\n\n```php\nfunction f(int \$a) { return 'x'; } // note\n```\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n> quote";
        foreach (['dark', 'light', 'dracula', 'tokyoNight', 'ansi'] as $theme) {
            Style::setDefaultProfile(null);
            $chat = (new Chat(history: [Message::assistant($reply)]))->withThemeName($theme)->withSize(90, 40);
            self::assertStringContainsString('38;2;', ChatRenderer::render($chat), "{$theme}: the control frame is in color");

            Style::setDefaultProfile(ColorProfile::Ascii);
            self::assertSame([], self::colourSgrTokens(ChatRenderer::render($chat)), "{$theme} without color");

            Style::setDefaultProfile(ColorProfile::Ansi);
            self::assertDoesNotMatchRegularExpression('/[34]8[;:][25][;:]/', ChatRenderer::render($chat), "{$theme} on 16 colors");
        }
    }

    public function testNoTtyAmbientFrameCarriesNoEscapeAtAll(): void
    {
        Style::setDefaultProfile(ColorProfile::NoTty);
        $frame = $this->shellFrame();

        self::assertStringNotContainsString("\x1b[", $frame);
        self::assertNotSame('', $frame);
    }

    public function testNullAmbientIsByteIdenticalToExplicitTrueColorAmbient(): void
    {
        Renderer::setSize(120, 40);
        $app = App::new($this->provider, 'test-model');
        $withTrueColorAmbient = Renderer::render($app, 120, 40);

        Style::setDefaultProfile(ColorProfile::TrueColor);
        $sameAppSecondPass = Renderer::render($app, 120, 40);

        self::assertSame($withTrueColorAmbient, $sameAppSecondPass);
        self::assertStringContainsString('38;2;', $sameAppSecondPass);
    }
}
