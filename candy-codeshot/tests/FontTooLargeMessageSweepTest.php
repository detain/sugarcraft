<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\CodeShot\Support\FontTooLarge;

/**
 * STEP-28 pins for the typed refusal: the engine line sweeps its path at
 * construction, while the public typed fields the CLI localizes through
 * stay byte-exact for path-consuming callers.
 */
final class FontTooLargeMessageSweepTest extends TestCase
{
    public function testTheEngineLineSweepsThePathWhileTheTypedPropertyStaysRaw(): void
    {
        $path = "/fonts/bold-\x1b[31mBigger.ttf";
        $exception = new FontTooLarge($path, 40 * 1_048_576, 32 * 1_048_576);

        $message = $exception->getMessage();
        $this->assertStringContainsString('Font file too large to embed', $message);
        $this->assertStringContainsString('32 MiB', $message);
        $this->assertStringContainsString('/fonts/bold-Bigger.ttf', $message);
        $this->assertStringNotContainsString("\x1b", $message);
        $this->assertSame($path, $exception->path, 'the typed path property must stay byte-exact');
    }

    public function testTheSweptMessageIsStableUnderTheCliDisplayChoke(): void
    {
        // Construction-time sweep and the display choke converge: re-sweeping
        // the finished line changes nothing, so the CLI output a user sees is
        // byte-identical before and after STEP-28.
        $path = "/fonts/\x1b]0;forged-title\x07name.ttf";
        $message = (new FontTooLarge($path, 999, 1024))->getMessage();

        $this->assertStringContainsString('/fonts/name.ttf', $message);
        $this->assertSame(Sanitize::untrustedForDisplay($message), $message);
    }
}
