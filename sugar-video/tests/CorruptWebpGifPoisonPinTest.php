<?php

declare(strict_types=1);

namespace SugarCraft\Video\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Video\Decode\AnimatedWebpDecoder;
use SugarCraft\Video\Decode\GifDecoder;
use SugarCraft\Video\Tests\Support\AnimatedWebpBytes;

/**
 * HH-27 pin (sugar-video-STEP-27): the upstream audit's `extractGifFrame`
 * "silent 4-byte 'GIF8' poison" has no PHP counterpart in this port — the
 * annotation was misattributed (finding sugar-video-006 is the embedding
 * teardown ladder; the orchestrator struck the covers claim, ledger R29).
 * What survives is the acceptance's shape: the two live seams that could
 * each have carried a GIF-prefixed fallback out of a corrupt-WebP failure
 * refuse loud instead, and these pins keep a future "fallback frame"
 * refactor from re-opening that door.
 *
 *   1. AnimatedWebpDecoder::open() on a container whose RIFF/VP8X/ANIM/ANMF
 *      all parse but whose frame bitstream is garbage throws
 *      RuntimeException('... bitstream failed to decode ...') BEFORE any
 *      frame is handed out — no fallback frame, so no consumer ever holds
 *      bytes a `file -i` would mislabel as image/gif.
 *   2. GifDecoder::open() on a payload that opens with the 4-byte 'GIF8'
 *      prefix but is not GIF87a/GIF89a — the poison shape itself — is
 *      refused by the upstream signature gate before any decode, and
 *      GifDecoder::isGifFile() answers false: the prefix alone never buys
 *      GIF routing on the ffmpeg-less salvage path.
 */
final class CorruptWebpGifPoisonPinTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        AnimatedWebpDecoder::setWebpCapableForTesting(null);
        AnimatedWebpDecoder::setStillDecodeForTesting(null);
        foreach ($this->dirs as $dir) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($dir . '/' . $entry);
                }
            }
            @rmdir($dir);
        }
        $this->dirs = [];
        parent::tearDown();
    }

    private function file(string $bytes, string $name): string
    {
        $dir = sys_get_temp_dir() . '/reel-poison-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException("could not create fixture dir {$dir}");
        }
        $this->dirs[] = $dir;

        $path = $dir . '/' . $name;
        if (file_put_contents($path, $bytes) === false) {
            throw new \RuntimeException("could not write fixture {$path}");
        }

        return $path;
    }

    public function testAGarbageFrameBitstreamRefusesAtOpenInsteadOfYieldingAFallbackFrame(): void
    {
        if (!AnimatedWebpDecoder::supports()) {
            $this->markTestSkipped('this PHP\'s GD cannot decode WebP');
        }

        // The still is a structurally complete RIFF/WEBP carrying one VP8
        // chunk of pure junk: the ANMF header parses, the still is extracted,
        // and only the bitstream decode fails — the exact upstream
        // extractGifFrame scenario, one frame so a swallowed refusal could
        // not hide behind a sibling frame's canvas.
        $garbageStill = AnimatedWebpBytes::container([
            ['fourcc' => 'VP8 ', 'payload' => str_repeat("\xde\xad\xbe\xef", 8)],
        ]);
        $bytes = AnimatedWebpBytes::animContainer(32, 32, [
            ['still' => $garbageStill, 'duration' => 100],
        ]);

        // GD announces its refusal as an E_WARNING from imagecreatefromstring
        // before returning false; the typed RuntimeException is the contract,
        // so the incidental warning is muted for the call (PHPUnit's
        // error handler honours the lowered error_reporting).
        $previous = error_reporting(E_ERROR | E_PARSE);
        $decoder = new AnimatedWebpDecoder();
        try {
            $decoder->open($this->file($bytes, 'garbage-bitstream.webp'), 8, 4, 10.0);
            $this->fail('a corrupt frame bitstream must refuse at open, not yield a fallback frame');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('bitstream failed to decode', $e->getMessage());
        } finally {
            error_reporting($previous);
        }

        // The refused decoder hands out nothing — a consumer that ignored the
        // throw still cannot receive a frame, let alone GIF-prefixed bytes.
        self::assertNull($decoder->next());
    }

    public function testTheGif8PoisonPrefixIsRefusedByTheSignatureGateBeforeAnyDecode(): void
    {
        // 4-byte 'GIF8' prefix, then NOT 7a/9a — the mislabeled-output shape
        // the upstream audit feared a fallback frame would smuggle out.
        $poison = 'GIF8pa' . str_repeat("\x00", 64);
        self::assertStringStartsWith('GIF8', $poison);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a GIF');

        (new GifDecoder())->open($this->file($poison, 'poison.gif'), 4, 4, 10.0);
    }

    public function testIsGifFileNeverRoutesThePoisonPrefixButStillAcceptsRealSignatures(): void
    {
        self::assertFalse(
            GifDecoder::isGifFile($this->file('GIF8pa' . str_repeat("\x00", 64), 'poison-route.gif')),
            'the 4-byte GIF8 prefix alone must not buy the GIF salvage route',
        );

        foreach (['GIF87a', 'GIF89a'] as $signature) {
            self::assertTrue(
                GifDecoder::isGifFile($this->file($signature . str_repeat("\x00", 64), $signature . '.bin')),
                "{$signature} is container magic and routes as GIF",
            );
        }
    }
}
