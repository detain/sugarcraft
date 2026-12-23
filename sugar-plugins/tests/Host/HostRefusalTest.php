<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Host\HostRefusal;
use SugarCraft\Plugins\Host\RefusedCall;

final class HostRefusalTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function kindsWithASentence(): iterable
    {
        yield 'a prompt' => ['refused'];
        yield 'a command' => ['command_refused'];
        yield 'a permission mode' => ['permission_mode_refused'];
    }

    #[DataProvider('kindsWithASentence')]
    public function testTheSentenceIsFoundInsideTheBundlesOwnError(string $kind): void
    {
        $wrapped = new \RuntimeException('channel-bridge: session.send: x', 0, self::refusal($kind, 'Ask in words.'));

        self::assertSame('Ask in words.', HostRefusal::in($wrapped)?->sentence);
        self::assertSame($kind, HostRefusal::in($wrapped)?->kind);
    }

    /** Their messages are written for a client program or name something internal. */
    public function testEveryOtherFailureHasNone(): void
    {
        self::assertNull(HostRefusal::in(self::refusal('invalid_params', 'sessionId: expected a string')));
        self::assertNull(HostRefusal::in(self::refusal('refused', " \n ")));
        self::assertNull(HostRefusal::in(new \RuntimeException('refused')));
    }

    public function testTheSentenceIsSafeToShow(): void
    {
        self::assertSame("one\ntwo [31m", HostRefusal::in(self::refusal('refused', "one\ntwo\x1b[31m\x07"))?->sentence);

        $long = HostRefusal::in(self::refusal('refused', \str_repeat('ä', 5000)))?->sentence ?? '';
        self::assertSame(1000, \mb_strlen($long));
        self::assertStringEndsWith('ä…', $long);
    }

    private static function refusal(string $kind, string $message): RefusedCall
    {
        return new class($kind, $message) extends \RuntimeException implements RefusedCall {
            public function __construct(private readonly string $kind, string $message)
            {
                parent::__construct($message);
            }

            public function refusalKind(): string
            {
                return $this->kind;
            }

            public function refusalData(): array
            {
                return ['kind' => $this->kind];
            }
        };
    }
}
