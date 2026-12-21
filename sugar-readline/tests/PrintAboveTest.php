<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Input\Driver\StreamInputDriver;
use SugarCraft\Readline\Readline;
use SugarCraft\Readline\TextareaPrompt;
use SugarCraft\Readline\TextPrompt;

/**
 * printAbove() — the repaint-aware notice channel (finding 027).
 *
 * A handler that echoes writes BELOW the pump's frame; the next repaint()
 * climbs the frame's row count from there and draws the prompt over the
 * notice, one row lower than it started. printAbove() sequences the write
 * against the frame instead: climb to the frame top, erase it, write the
 * notice, repaint the frame directly beneath. These pins hold the whole
 * contract on the wire — the climb, the clamp of lastPaintedRows, the
 * immediate redraw — plus the sanitizer that stops foreign control bytes
 * from moving the pump's cursor.
 *
 * The harness mirrors ReadmeApiRosterTest's socket-pair discipline: the
 * handlers must reach the RUNNING instance (the fluent chain clones), so
 * $live is assigned after the chain completes, exactly as the shipped
 * example does.
 */
final class PrintAboveTest extends TestCase
{
    private ?Readline $live = null;

    protected function tearDown(): void
    {
        $this->live = null;
    }

    public function testNoticeIsWrittenAboveTheFrameAndTheFrameKeepsItsSeat(): void
    {
        $captured = $this->drive(TextPrompt::new('> '), "a\r", 'a', '[notice]');

        self::assertSame(
            "\r\x1b[0J\x1b[1;36m> \x1b[0m\x1b[7m \x1b[0m\n"
            . "\r\x1b[1A\x1b[0J[notice]\n"
            . "\r\x1b[0J\x1b[1;36m> \x1b[0m\x1b[7m \x1b[0m\n"
            . "\r\x1b[1A\x1b[0J\x1b[1;36m> \x1b[0ma\x1b[7m \x1b[0m\n",
            $captured,
            'the notice must climb to the frame top and the frame must be repainted below it'
        );
        self::assertSame(1, substr_count($captured, '[notice]'), 'the notice is never redrawn over');
    }

    public function testEveryRowOfAMultiRowFrameIsClimbedOver(): void
    {
        $captured = $this->drive(new TextareaPrompt('Body'), "x\r", 'x', '[paste]');

        self::assertStringContainsString(
            "\r\x1b[2A\x1b[0J[paste]\n\r\x1b[0J\x1b[1;36mBody\x1b[0m\n\x1b[7m \x1b[0m\n",
            $captured,
            'a two-row frame must be erased whole before the notice lands on its seat'
        );
    }

    public function testForeignControlBytesCannotMoveTheCursor(): void
    {
        $captured = $this->drive(TextPrompt::new('> '), "a\r", 'a', "\x1b[2A\x1b[31mred\x1b[0m\x07!");

        self::assertStringContainsString("\x1b[0J[2A[31mred[0m!\n", $captured);
        self::assertStringNotContainsString("\x1b[31m", $captured, 'the notice carries no live SGR');
    }

    public function testEmptyAnnouncementWritesNothingAtAll(): void
    {
        $captured = $this->drive(TextPrompt::new('> '), "a\r", 'a', "\x07\x1b");

        self::assertSame(
            "\r\x1b[0J\x1b[1;36m> \x1b[0m\x1b[7m \x1b[0m\n"
            . "\r\x1b[1A\x1b[0J\x1b[1;36m> \x1b[0ma\x1b[7m \x1b[0m\n",
            $captured,
            'nothing left to announce after sanitizing means the frame is not touched'
        );
    }

    public function testHeadlessRunSwallowsTheAnnouncement(): void
    {
        $in  = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($in);
        [$iw, $ir] = $in;
        \fwrite($iw, "a\r");
        \fclose($iw);

        $readline = (new Readline(new StreamInputDriver($ir)))
            ->onKey('a', function ($event): void {
                $this->live?->printAbove('[notice]');
            });
        $this->live = $readline;

        try {
            $result = $readline->run(TextPrompt::new('> '), null);
        } finally {
            \fclose($ir);
        }

        self::assertTrue($result->submitted);
        self::assertSame('a', $result->value, 'a headless run has no screen: the notice is dropped, the pump is not derailed');
    }

    public function testRunEndReleasesThePaintState(): void
    {
        foreach (['paintSink', 'activePrompt', 'inRun'] as $field) {
            $property = new \ReflectionProperty(Readline::class, $field);
            self::assertFalse($property->isPublic(), $field . ' is pump-internal state');
        }

        $source = \file_get_contents(__DIR__ . '/../src/Readline.php');
        self::assertIsString($source);
        self::assertMatchesRegularExpression(
            '/finally \{.*?\$this->inRun = false;\s*\$this->paintSink = null;\s*\$this->activePrompt = null;/s',
            $source,
            'every run() exit path must drop the paint state, or a later printAbove() would write into a screen the pump no longer owns'
        );
    }

    /**
     * Drive $keys through the pump with a printAbove($notice) handler bound
     * to $key, painting to the writer end of a socket pair, and return every
     * byte the sink received.
     */
    private function drive(object $prompt, string $keys, string $key, string $notice): string
    {
        $in  = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $out = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($in);
        self::assertIsArray($out);
        [$iw, $ir] = $in;
        [$ow, $or] = $out;

        \fwrite($iw, $keys);
        \fclose($iw);

        $readline = (new Readline(new StreamInputDriver($ir)))
            ->onKey($key, function ($event) use ($notice): void {
                $this->live?->printAbove($notice);
            });
        // The chain is done: this is the instance run() paints on, and the
        // one printAbove() must clamp.
        $this->live = $readline;

        try {
            $readline->run($prompt, $ow);
        } finally {
            \fclose($ir);
            \fclose($ow);
        }

        $captured = '';
        while (false !== ($chunk = \fread($or, 65536)) && $chunk !== '') {
            $captured .= $chunk;
        }
        \fclose($or);

        return $captured;
    }
}
