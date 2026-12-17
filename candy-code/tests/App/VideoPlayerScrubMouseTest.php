<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\TestCase;
use SugarCraft\ColorProfile\Probe\Capability;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Renderer as LiveRenderer;
use SugarCraft\Code\Tests\Support\VideoPlayerScriptedDecoder;
use SugarCraft\Code\Tui\Menu\ShellMenu;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tui\VideoPlayer\VideoPlayerScreen;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Zone;
use SugarCraft\Video\Decode\RgbFrame;
use SugarCraft\Video\Player;
use SugarCraft\Video\Render\Mode;
use SugarCraft\Video\Render\RendererFactory;

/**
 * D23 (plan :203): the video player's scrubber row under the mouse, end to
 * end.
 *
 * The seat registers `vid:scrub:<digit>` deciles over the text-mode chrome
 * row only — the graphics leg keeps its "refuses paint and mark together"
 * seam. App's shell leg lets a completed left-click on one of those zones
 * through to the shared chrome tracker, and the click answers by TYPING the
 * digit: the Player's own percent-seek key arm (`0`-`9`) does the seeking,
 * so unknown-length refusal and every clamp stay keyboard-side. The wheel
 * stays inert over the picture (W5.4) — it has no digit to type.
 *
 * @see App::handleShellMouse()
 * @see TuiRenderer::renderVideoPlayer()
 * @see VideoPlayerScreen::scrubBuckets()
 */
final class VideoPlayerScrubMouseTest extends TestCase
{
    private const VARS = ['CANDY_CODE_DISABLE_MOUSE', 'CANDY_CODE_DISABLE_MOUSE_CLICKS'];
    private const SCRUB_CLIP = '/media/sess/clip.mp4';

    private ProviderInterface $provider;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::VARS as $var) {
            putenv($var);
        }

        $this->provider = $this->createMock(ProviderInterface::class);
        $this->provider->method('name')->willReturn('TestProvider');

        TuiRenderer::resetSizeCache();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        $this->resetClickTracker();
        $this->resetChromeTracker();
    }

    protected function tearDown(): void
    {
        foreach (self::VARS as $var) {
            putenv($var);
        }

        TuiRenderer::resetSizeCache();
        LiveRenderer::scanner()->clear();
        LiveRenderer::setZoneOrigin(0, 0);
        $this->resetClickTracker();
        $this->resetChromeTracker();

        parent::tearDown();
    }

    public function testThePaintedRunIsHitTestableZones(): void
    {
        $app = $this->videoApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        $buckets = $app->videoPlayer->scrubBuckets(100);
        [, $row] = $this->locate($view->body, '0:00');

        self::assertNotSame([], $buckets, 'fixture: the chrome row painted a track');

        foreach ($buckets as [$from, $to, $id]) {
            $zone = TuiRenderer::chromeZoneAt($from + intdiv($to - $from, 2) + 1, $row);
            self::assertInstanceOf(Zone::class, $zone, "cell of {$id} must answer the mouse");
            self::assertSame($id, $zone->id);
        }
    }

    public function testACompletedClickTypesTheDecilesOwnDigit(): void
    {
        $app = $this->videoApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->runCellFor($app, '5');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd, 'the click itself hands back nothing — the seek rides the player update');
        self::assertNotNull($after->videoPlayer, 'the player stays open under the click');

        [$typed] = $this->videoApp()->update(new KeyMsg(KeyType::Char, '5'));

        self::assertSame(
            $typed->videoPlayer->player()->position(),
            $after->videoPlayer->player()->position(),
            'clicking the 50 % decile lands exactly where typing 5 lands',
        );
        self::assertGreaterThan(0.0, $after->videoPlayer->player()->position(), 'the click really moved the playhead');
    }

    public function testTheFarEndOfTheRunSeeksLikeTheNineKey(): void
    {
        $app = $this->videoApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->runCellFor($app, '9');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);

        [$typed] = $this->videoApp()->update(new KeyMsg(KeyType::Char, '9'));

        self::assertSame($typed->videoPlayer->player()->position(), $after->videoPlayer->player()->position());
    }

    public function testAMalformedZoneIdTypesNothing(): void
    {
        $app = $this->videoApp();
        TuiRenderer::renderView($app, 100, 30);
        TuiRenderer::chromeScanner()->scan(Mark::zone(VideoPlayerScreen::ZONE_PREFIX . '12', 'junk row'), 100);

        self::assertInstanceOf(Zone::class, TuiRenderer::chromeZoneAt(1, 1), 'fixture: the zone answers');

        [$pressed] = $app->update(new MouseClickMsg(1, 1, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg(1, 1, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(
            0.0,
            $after->videoPlayer->player()->position(),
            'a two-digit tail is not a key either — the digit guard refuses it',
        );
    }

    public function testTheWheelStaysInertOverThePicture(): void
    {
        $app = $this->videoApp();
        TuiRenderer::renderView($app, 100, 30);

        [$after, $cmd] = $app->update(new MouseWheelMsg(10, 10, MouseButton::WheelDown, MouseAction::Press));

        self::assertNull($cmd);
        self::assertSame($app->videoPlayer, $after->videoPlayer, 'W5.4 law: the wheel answers to nothing here');
        self::assertSame(0.0, $after->videoPlayer->player()->position());
    }

    public function testForeignChromeStaysSwallowedWhileThePlayerIsUp(): void
    {
        $app = $this->videoApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->locate($view->body, $this->menuName(1));

        $zone = TuiRenderer::chromeZoneAt($col, $row);
        self::assertInstanceOf(Zone::class, $zone, 'the menu title is a real zone to hit');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame($app->videoPlayer, $after->videoPlayer, 'the player ignored it, as it did before any zones');
    }

    public function testTheRightButtonStandsDown(): void
    {
        $app = $this->videoApp();
        TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->runCellFor($app, '5');

        [$pressed] = $app->update(new MouseClickMsg($col, $row, MouseButton::Right, MouseAction::Press));
        [$after, $cmd] = $pressed->update(new MouseReleaseMsg($col, $row, MouseButton::Right, MouseAction::Release));

        self::assertNull($cmd);
        self::assertSame(0.0, $after->videoPlayer->player()->position());
    }

    public function testDisablingClicksStripsTheRunFromTheHitMap(): void
    {
        $app = $this->videoApp();
        $view = TuiRenderer::renderView($app, 100, 30);
        [$col, $row] = $this->runCellFor($app, '5');

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');

        self::assertNull(TuiRenderer::chromeZoneAt($col, $row), 'the scan gate empties the chrome registry');
    }

    public function testTheGraphicsLegStillRefusesPaintAndMarkTogether(): void
    {
        $this->armGraphicsCapableSeat();

        try {
            [$player] = $this->vpScriptedPlayer(Mode::Kitty);
            $app = App::new($this->provider, 'test-model')
                ->withChat(new Chat())
                ->withVideoPlayer(VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, Mode::Kitty));
            $view = TuiRenderer::renderView($app, 100, 30);

            [, $row] = $this->locate($view->body, '0:00');
            $zone = TuiRenderer::chromeZoneAt(6, $row);

            self::assertTrue(
                $zone === null || !str_starts_with($zone->id, VideoPlayerScreen::ZONE_PREFIX),
                'the cell-grid seat is the only one that registers deciles',
            );

            [$pressed] = $app->update(new MouseClickMsg(6, $row, MouseButton::Left, MouseAction::Press));
            [$after, $cmd] = $pressed->update(new MouseReleaseMsg(6, $row, MouseButton::Left, MouseAction::Release));

            self::assertNull($cmd);
            self::assertSame(0.0, $after->videoPlayer->player()->position());
        } finally {
            RendererFactory::setDiagnoseForTesting(null);
        }
    }

    public function testMarkingTheRunNeverTouchesThePaintedBytes(): void
    {
        $live = TuiRenderer::renderView($this->videoApp(), 100, 30)->body;

        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS=1');
        $unmarked = TuiRenderer::renderView($this->videoApp(), 100, 30)->body;
        putenv('CANDY_CODE_DISABLE_MOUSE_CLICKS');

        self::assertSame(
            str_contains($live, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            str_contains($unmarked, \chr(0xEE) . \chr(0x80) . \chr(0x80)),
            'zone sentinels belong to the scratch feed, never to the frame',
        );
        self::assertSame($live, $unmarked, 'clicks on or off, the player paints the same bytes');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function videoApp(Mode $mode = Mode::HalfBlock): App
    {
        [$player] = $this->vpScriptedPlayer($mode);

        return App::new($this->provider, 'test-model')
            ->withChat(new Chat())
            ->withVideoPlayer(VideoPlayerScreen::ready(self::SCRUB_CLIP, $player, $mode));
    }

    /**
     * A 1-based display column inside the bucket of the given decile digit,
     * and the chrome row it sits on.
     *
     * @return array{0: int, 1: int}
     */
    private function runCellFor(App $app, string $digit): array
    {
        $view = TuiRenderer::renderView($app, 100, 30);
        [, $row] = $this->locate($view->body, '0:00');

        foreach ($app->videoPlayer->scrubBuckets(100) as [$from, $to, $id]) {
            if ($id === VideoPlayerScreen::ZONE_PREFIX . $digit) {
                return [$from + intdiv($to - $from, 2) + 1, $row];
            }
        }

        self::fail("no decile bucket for digit {$digit}");
    }

    /**
     * Script the capability memo so this process believes the seat speaks the
     * graphics protocols (the M1 door's sanctioned test seam; the caller
     * clears it in its finally block).
     */
    private function armGraphicsCapableSeat(): void
    {
        RendererFactory::setDiagnoseForTesting(new ProbeReport([
            Capability::Sixel->value => 'terminfo:sixel',
            Capability::KittyKeyboard->value => 'env:TERM=xterm-kitty',
            Capability::ITerm2->value => 'env:TERM_PROGRAM=iTerm.app',
        ]));
    }

    /**
     * @return array{0: Player, 1: VideoPlayerScriptedDecoder}
     */
    private function vpScriptedPlayer(Mode $mode = Mode::HalfBlock, bool $png = false): array
    {
        $decoder = new VideoPlayerScriptedDecoder($this->vpSolidFrames(4, $mode, $png));

        return [Player::fromDecoder($decoder, 8, 3, 10.0, $mode, 4, self::SCRUB_CLIP, paused: false), $decoder];
    }

    /**
     * @return list<RgbFrame>
     */
    private function vpSolidFrames(int $count, Mode $mode, bool $png): array
    {
        // HalfBlock decodes at cell width by double cell height; graphics
        // protocols work in pixels, but the scripted clip stays tiny.
        [$w, $h] = $mode === Mode::HalfBlock ? [8, 6] : [80, 60];
        $frames = [];

        for ($i = 0; $i < $count; $i++) {
            $tint = chr(40 + $i * 30);
            $frames[] = new RgbFrame(
                $png ? '' : str_repeat($tint, $w * $h * 3),
                $w,
                $h,
                $png ? 'vp-scripted-png' : null,
            );
        }

        return $frames;
    }

    /**
     * The display column and row of `$needle` in a rendered frame, 1-based.
     *
     * @return array{0: int, 1: int}
     */
    private function locate(string $frame, string $needle): array
    {
        foreach (explode("\n", $frame) as $index => $line) {
            $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $line);
            $at = mb_strpos($plain, $needle);
            if ($at === false) {
                continue;
            }

            return [Width::string(mb_substr($plain, 0, $at)) + 1, $index + 1];
        }

        self::fail("frame does not contain '{$needle}'");
    }

    private function menuName(int $index): string
    {
        return ShellMenu::tree(null)->menus[$index - 1]->label;
    }

    private function resetClickTracker(): void
    {
        (new \ReflectionProperty(Chat::class, 'clickTracker'))->setValue(null, null);
    }

    private function resetChromeTracker(): void
    {
        (new \ReflectionProperty(App::class, 'chromeClickTracker'))->setValue(null, null);
    }
}
