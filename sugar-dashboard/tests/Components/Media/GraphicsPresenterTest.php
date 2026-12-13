<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Media;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Dashboard\Components\Media\GraphicsPresenter;
use SugarCraft\Dashboard\Module\ImagePlacement;

final class GraphicsPresenterTest extends TestCase
{
    private const PNG = "\x89PNG\r\n\x1a\n" . 'pixel-payload';

    private const GIF = 'GIF89a' . 'frame-payload';

    public function testSniffMimeNamesTheFourTransmissibleFormats(): void
    {
        self::assertSame('image/png', GraphicsPresenter::sniffMime(self::PNG));
        self::assertSame('image/gif', GraphicsPresenter::sniffMime(self::GIF));
        self::assertSame('image/jpeg', GraphicsPresenter::sniffMime("\xFF\xD8\xFFpayload"));
        self::assertSame('image/webp', GraphicsPresenter::sniffMime('RIFF' . "\x10\x00\x00\x00" . 'WEBP' . 'data'));
        self::assertNull(GraphicsPresenter::sniffMime('not-an-image'));
        self::assertNull(GraphicsPresenter::sniffMime(''));
    }

    public function testTheDefaultPresenterEmitsNothing(): void
    {
        $presenter = new GraphicsPresenter();

        self::assertSame(GraphicsPresenter::NONE, $presenter->protocol());
        self::assertSame('', $presenter->render(self::PNG));
        self::assertSame('', $presenter->renderPlacements(
            [new ImagePlacement(self::PNG, 0, 0)],
            static fn (string $path): string => $path,
        ));
    }

    public function testTheProtocolRoundTripsAndRefusesUnknownNames(): void
    {
        $presenter = new GraphicsPresenter(GraphicsPresenter::KITTY);
        self::assertSame(GraphicsPresenter::KITTY, $presenter->protocol());
        self::assertSame(GraphicsPresenter::ITERM2, $presenter->withProtocol(GraphicsPresenter::ITERM2)->protocol());
        self::assertSame(GraphicsPresenter::KITTY, $presenter->withProtocol(GraphicsPresenter::KITTY)->protocol());

        $this->expectException(InvalidArgumentException::class);
        $presenter->withProtocol('warp-drive');
    }

    public function testKittyTransmitsOneSmallImageAsBeginChunkEndPlace(): void
    {
        $presenter = new GraphicsPresenter(GraphicsPresenter::KITTY);
        $expected = Ansi::kittyGraphicsBegin(['a' => 't', 'f' => 100, 'i' => 7])
            . Ansi::kittyGraphicsChunk(base64_encode(self::PNG), false)
            . Ansi::kittyGraphicsEnd()
            . Ansi::kittyGraphicsControl(['a' => 'p', 'i' => 7, 'x' => 2, 'y' => 3, 'c' => 5, 'r' => 2]);

        self::assertSame($expected, $presenter->render(self::PNG, 7, 2, 3, 5, 2));
    }

    public function testKittySplitsLargePayloadsAndReassemblesByteForByte(): void
    {
        $bytes = self::PNG . str_repeat('x', 7000);
        $presenter = new GraphicsPresenter(GraphicsPresenter::KITTY);
        $output = $presenter->render($bytes, 1);

        // The open transaction plus every chunk but the tail stay "more"; the
        // tail closes, and the separate end frame closes once more. Reassemble
        // the payloads and compare raw bytes.
        self::assertSame(3, substr_count($output, 'm=1;'));
        self::assertSame(2, substr_count($output, 'm=0;'));

        $payloads = [];
        foreach (explode("\x1b_G", $output) as $frame) {
            if (! str_starts_with($frame, 'm=')) {
                continue;
            }
            $payloads[] = substr($frame, strpos($frame, ';') + 1, -strlen("\x1b\\"));
        }
        self::assertSame(base64_encode($bytes), implode('', $payloads));
    }

    public function testKittyPlacementKeysAreOnlyEmittedWhenSet(): void
    {
        $presenter = new GraphicsPresenter(GraphicsPresenter::KITTY);
        $expected = Ansi::kittyGraphicsBegin(['a' => 't', 'f' => 100, 'i' => 1])
            . Ansi::kittyGraphicsChunk(base64_encode(self::PNG), false)
            . Ansi::kittyGraphicsEnd()
            . Ansi::kittyGraphicsControl(['a' => 'p', 'i' => 1]);

        self::assertSame($expected, $presenter->render(self::PNG));
    }

    public function testIterm2EmitsTheInlineFileEnvelope(): void
    {
        $presenter = new GraphicsPresenter(GraphicsPresenter::ITERM2);
        self::assertSame(
            Ansi::iterm2InlineImage(base64_encode(self::PNG), ['width' => 5, 'height' => 2]),
            $presenter->render(self::PNG, 1, 0, 0, 5, 2),
        );
        self::assertSame(
            Ansi::iterm2InlineImage(base64_encode(self::PNG), []),
            $presenter->render(self::PNG),
        );
    }

    public function testBytesThatSniffAsNothingAreNotTransmitted(): void
    {
        self::assertSame('', (new GraphicsPresenter(GraphicsPresenter::KITTY))->render('plain text'));
        self::assertSame('', (new GraphicsPresenter(GraphicsPresenter::ITERM2))->render('plain text'));
    }

    public function testRenderPlacementsWalksInOrderWithFreshIdsPerSlot(): void
    {
        $files = ['one.png' => self::PNG, 'two.gif' => self::GIF];
        $presenter = new GraphicsPresenter(GraphicsPresenter::KITTY);
        $output = $presenter->renderPlacements(
            [new ImagePlacement('one.png', 1, 2), new ImagePlacement('two.gif', 0, 0, 5, 3)],
            static fn (string $path): string => $files[$path],
        );

        $first = "\x1b_Ga=t,f=100,i=1,m=1;\x1b\\";
        $second = "\x1b_Ga=t,f=100,i=2,m=1;\x1b\\";
        self::assertLessThan(strpos($output, $second), strpos($output, $first));
        self::assertStringContainsString("\x1b_Ga=p,i=1,x=1,y=2\x1b\\", $output);
        self::assertStringContainsString("\x1b_Ga=p,i=2,c=5,r=3\x1b\\", $output);
        self::assertSame(2, substr_count($output, 'a=t,f=100'));
    }
}
