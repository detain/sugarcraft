<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Screen\Screen;
use SugarCraft\Vterm\Terminal;
use SugarCraft\Vterm\Terminal\Terminal as EmulatorTerminal;

/**
 * DCS passthrough sinks on both paths: the hook fires with the parser's
 * decoded DCS parts, a string return queues as a reply on the emulator
 * ring, and without a hook the DCS keeps dropping silently — byte for
 * byte as before the feature existed.
 */
final class DcsHandlerTest extends TestCase
{
    private const FRAME = "\x1bP1;2x34\x1b\\";

    public function testEmulatorHookReceivesDecodedDcsParts(): void
    {
        $term = new EmulatorTerminal(80, 24);
        $seen = [];
        $term->attachOnDcs(
            static function (int $final, array $params, int $prefix, int $intermediate, string $data) use (&$seen): void {
                $seen[] = ['final' => $final, 'params' => $params, 'prefix' => $prefix, 'data' => $data];
            }
        );
        $term->feed(self::FRAME . 'ok');

        self::assertCount(1, $seen);
        self::assertSame(0x78, $seen[0]['final'], 'control byte x');
        self::assertSame([1, 2], $seen[0]['params']);
        self::assertSame(0, $seen[0]['prefix']);
        self::assertSame('34', $seen[0]['data']);
        self::assertSame('o', $term->screen()->cell(0, 0)->char);
    }

    public function testEmulatorHookStringReturnQueuesReply(): void
    {
        $term = new EmulatorTerminal(80, 24);
        $term->attachOnDcs(static fn (): string => "\x1bP0\$r\x1b\\");
        $term->feed(self::FRAME);
        self::assertSame(["\x1bP0\$r\x1b\\"], $term->replies());
    }

    public function testEmulatorNullHookDropsDcsByteIdentically(): void
    {
        $withFrame = new EmulatorTerminal(80, 24);
        $withFrame->feed(self::FRAME . 'hi');
        $bare = new EmulatorTerminal(80, 24);
        $bare->feed('hi');
        self::assertSame($bare->screen()->cell(0, 0)->char, $withFrame->screen()->cell(0, 0)->char);
        self::assertSame('h', $withFrame->screen()->cell(0, 0)->char);
        self::assertSame([], $withFrame->replies());
    }

    public function testRendererFacadeHookFiresOnceAndGridUnaffected(): void
    {
        $term = Terminal::new(20, 4);
        $count = 0;
        $term->attachOnDcs(
            static function (int $final, array $params, int $prefix, int $intermediate, string $data) use (&$count): void {
                ++$count;
            }
        );
        $term->feed(self::FRAME . 'hi');
        self::assertSame(1, $count);
        $screen = Screen::fromBuffer($term->snapshot()->grid);
        self::assertSame('h', $screen->cell(0, 0)->char);
        self::assertSame('i', $screen->cell(0, 1)->char);
    }

    public function testRendererFacadeWithoutHookSilentlyDrops(): void
    {
        $hooked = Terminal::new(20, 4);
        $hooked->feed(self::FRAME . 'hi');
        $bare = Terminal::new(20, 4);
        $bare->feed('hi');
        self::assertTrue($bare->snapshot()->equals($hooked->snapshot()));
    }
}
