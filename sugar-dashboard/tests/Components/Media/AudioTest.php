<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Media;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Media\Audio;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Components\Media\WaveformStyle;

/**
 * D-36 (finding sugar-dashboard-031): the eight style withers rebuilt via
 * `new self(...)`, resetting the seven playback fields that live outside the
 * constructor signature — one withStyle after a now-playing chain dropped the
 * track back to 0:00 / 3:00, paused, at default volume, with no waveform.
 * The withers are clone-based now; these pins byte-pin the whole render across
 * the style sweep so the chain cannot regress.
 */
final class AudioTest extends TestCase
{
    private const BASELINE = <<<'TXT'
╭──────────────────────────────────────────────────────────╮
│Unknown Track - Unknown Artist                 2:00 / 4:00│
│▂▁▂▁▁                                                     │
│⏸ 🔉━───                                                  │
╰──────────────────────────────────────────────────────────╯
TXT;

    private const LINE_STYLE_RENDER = <<<'TXT'
╭──────────────────────────────────────────────────────────╮
│Unknown Track - Unknown Artist                 2:00 / 4:00│
│●··●·                                                     │
│⏸ 🔉━───                                                  │
╰──────────────────────────────────────────────────────────╯
TXT;

    private const TITLED_RENDER = <<<'TXT'
╭──────────────────────────────────────────────────────────╮
│Neon Highway - Unknown Artist                  2:00 / 4:00│
│▂▁▂▁▁                                                     │
│⏸ 🔉━───                                                  │
╰──────────────────────────────────────────────────────────╯
TXT;

    private const ARTISTED_RENDER = <<<'TXT'
╭──────────────────────────────────────────────────────────╮
│Unknown Track - The Curb                       2:00 / 4:00│
│▂▁▂▁▁                                                     │
│⏸ 🔉━───                                                  │
╰──────────────────────────────────────────────────────────╯
TXT;

    private const DOUBLED_RENDER = <<<'TXT'
╔══════════════════════════════════════════════════════════╗
║Unknown Track - Unknown Artist                 2:00 / 4:00║
║▂▁▂▁▁                                                     ║
║⏸ 🔉━───                                                  ║
╚══════════════════════════════════════════════════════════╝
TXT;

    private const BLOCKS_WAVEFORM_ROW = <<<'TXT'
│███████                                                   │
TXT;

    public function testNewCreatesDefaultInstance(): void
    {
        $audio = Audio::new();
        $this->assertInstanceOf(Audio::class, $audio);
    }

    public function testSetSizeReturnsSizerInterface(): void
    {
        $audio = Audio::new();
        $result = $audio->setSize(60, 6);
        $this->assertInstanceOf(\SugarCraft\Dashboard\Foundation\Sizer::class, $result);
    }

    public function testRenderReturnsNonEmptyString(): void
    {
        $audio = Audio::new()->setSize(60, 6);
        $rendered = $audio->render();
        $this->assertNotEmpty($rendered);
    }

    public function testRenderContainsBorderCharacters(): void
    {
        $audio = Audio::new()->setSize(60, 6);
        $rendered = $audio->render();
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testWithWaveformData(): void
    {
        $audio = Audio::new();
        $result = $audio->withWaveformData([0.5, 0.8, 0.3, 1.0, 0.6]);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithPosition(): void
    {
        $audio = Audio::new();
        $result = $audio->withPosition(60);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithDuration(): void
    {
        $audio = Audio::new();
        $result = $audio->withDuration(300);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithPlaying(): void
    {
        $audio = Audio::new();
        $result = $audio->withPlaying(true);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithVolume(): void
    {
        $audio = Audio::new();
        $result = $audio->withVolume(50);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithTitleAndArtist(): void
    {
        $audio = Audio::new();
        $result = $audio->withTitle('Test Song')->withArtist('Test Artist');
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testWithWaveformStyle(): void
    {
        $audio = Audio::new();
        $result = $audio->withWaveformStyle(WaveformStyle::Line);
        $this->assertInstanceOf(Audio::class, $result);
    }

    public function testGetInnerSize(): void
    {
        $audio = Audio::new()->setSize(60, 6);
        $size = $audio->innerSize();
        $this->assertIsArray($size);
        $this->assertCount(2, $size);
        $this->assertEquals(60, $size[0]);
        $this->assertEquals(6, $size[1]);
    }

    public function testSmallDimensionsReturnEmpty(): void
    {
        $audio = Audio::new()->setSize(5, 5);
        $rendered = $audio->render();
        $this->assertSame('', $rendered);
    }

    /**
     * The now-playing chain: sized player, mid-track, waveform loaded,
     * playing, volume 40. Every style wither must carry all of it.
     */
    private static function nowPlaying(): Audio
    {
        return Audio::new()
            ->withDuration(240)
            ->withPosition(120)
            ->withPlaying(true)
            ->withVolume(40)
            ->withWaveformData([0.9, 0.4, 0.7, 0.2, 0.5])
            ->setSize(60, 6);
    }

    public function testNowPlayingChainIsBytePinned(): void
    {
        $this->assertSame(self::BASELINE, self::nowPlaying()->render());
    }

    public function testStyleWithersCarryTheNowPlayingChain(): void
    {
        $chain = self::nowPlaying();
        $red = Color::hex('#FF0000');

        $cases = [
            'withWaveformStyle' => [$chain->withWaveformStyle(WaveformStyle::Line), self::LINE_STYLE_RENDER],
            'withWaveformColor' => [$chain->withWaveformColor($red), self::BASELINE],
            'withProgressColor' => [$chain->withProgressColor($red), self::BASELINE],
            'withTrackColor' => [$chain->withTrackColor($red), self::BASELINE],
            'withTextColor' => [$chain->withTextColor($red), self::BASELINE],
            'withTitle' => [$chain->withTitle('Neon Highway'), self::TITLED_RENDER],
            'withArtist' => [$chain->withArtist('The Curb'), self::ARTISTED_RENDER],
            'withStyle' => [$chain->withStyle('double'), self::DOUBLED_RENDER],
        ];

        foreach ($cases as $label => [$carried, $expected]) {
            $this->assertSame($expected, $carried->render(), "$label dropped the now-playing chain");
            $this->assertSame([60, 6], $carried->innerSize(), "$label dropped the setSize allocation");
        }
    }

    public function testWaveformStyleBlocksCarriesWaveformData(): void
    {
        // Seven block cells from the carried waveform data (2+1+2+1+1); had
        // the wither reset the data, this row would be a progress bar.
        $row = explode("\n", self::nowPlaying()->withWaveformStyle(WaveformStyle::Blocks)->render())[2];
        $this->assertSame(self::BLOCKS_WAVEFORM_ROW, $row);
    }
}
