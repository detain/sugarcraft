<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support\Directories;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Support\Directories\DirectoryBrowserException;
use SugarCraft\Code\Support\Directories\DirectorySlot;
use SugarCraft\Code\Support\Directories\DirectorySlots;

/**
 * Who may start a child, with children that end when the test says so: one
 * that hangs in the kernel ({@see DirectorySlots::late()} and no
 * {@see DirectorySlots::release()}) cannot be made with a real process.
 */
final class DirectorySlotsTest extends TestCase
{
    private DirectorySlots $slots;

    /** @var array<string, DirectorySlot> name => what it got */
    private array $got = [];

    /** @var array<string, string> name => why it got nothing */
    private array $refused = [];

    protected function setUp(): void
    {
        $this->slots = DirectorySlots::new();
    }

    public function testAChildThatCannotBeEndedKeepsItsSlotAndNoSecondOneIsStartedForItsDirectory(): void
    {
        $this->take('hung', '/dead');
        $this->take('waiting', '/dead', 'other');
        self::assertSame(['hung'], \array_keys($this->got));

        $this->slots->late($this->got['hung']);
        self::assertSame(['waiting' => DirectoryBrowserException::REASON_SLOW], $this->refused, 'nobody waits for it any longer');
        $this->take('later', '/dead');
        self::assertSame(DirectoryBrowserException::REASON_SLOW, $this->refused['later']);
        self::assertSame([1, 1], [$this->slots->taken(), $this->slots->lateOnes()]);

        for ($i = 1; $i < DirectorySlots::MAX_CHILDREN; ++$i) {
            $this->take('hung ' . $i, '/dead/' . $i, 'c' . $i);
            $this->slots->late($this->got['hung ' . $i]);
        }
        $this->take('fine', '/x', 'c9');
        self::assertArrayNotHasKey('fine', $this->got, 'every slot is held by a child that hangs');

        $this->slots->release($this->got['hung']);
        self::assertArrayHasKey('fine', $this->got);
        $this->slots->release($this->got['fine']);
        $this->take('again', '/dead');
        self::assertArrayHasKey('again', $this->got, 'its child is gone, so it may be asked about again');
    }

    public function testWhatAChildWillAskAboutLaterIsTakenToo(): void
    {
        $this->take('list', '/a');
        $this->slots->claim($this->got['list'], ['/b', '/c']);
        $this->take('b', '/b');
        $this->take('c', '/c');
        self::assertSame(['list'], \array_keys($this->got));

        $this->slots->advance($this->got['list']);
        self::assertSame(['list'], \array_keys($this->got));
        $this->slots->advance($this->got['list']);
        self::assertSame(['list', 'b'], \array_keys($this->got), 'it is past that one');

        $this->slots->late($this->got['list']);
        self::assertSame(['c' => DirectoryBrowserException::REASON_SLOW], $this->refused);
    }

    public function testAClientWithTooManyQuestionsIsRefusedAndOthersAreNot(): void
    {
        $each = DirectorySlots::MAX_PER_CLIENT + DirectorySlots::MAX_WAITING_PER_CLIENT;
        for ($i = 0; $i <= $each; ++$i) {
            $this->take('g' . $i, '/g/' . $i, 'greedy');
        }
        self::assertCount(DirectorySlots::MAX_PER_CLIENT, $this->got);
        self::assertSame(['g' . $each => DirectoryBrowserException::REASON_BUSY], $this->refused);
        $this->take('other', '/x', 'other');
        self::assertArrayHasKey('other', $this->got);

        // In the order they came, as the client's own children end.
        $this->slots->release($this->got['g0']);
        self::assertSame('g' . DirectorySlots::MAX_PER_CLIENT, \array_key_last($this->got));
        $this->finish();
    }

    /** End every child, and those started in its place, so that no timer is left. */
    private function finish(): void
    {
        while (($name = \array_key_first($this->got)) !== null) {
            $slot = $this->got[$name];
            unset($this->got[$name]);
            $this->slots->release($slot);
        }
        self::assertSame(0, $this->slots->taken());
    }

    private function take(string $name, string $path, string $client = 'me'): void
    {
        $this->slots->take($path, $client, function (DirectorySlot $slot) use ($name): void {
            $this->got[$name] = $slot;
        }, function (DirectoryBrowserException $e) use ($name): void {
            $this->refused[$name] = $e->reason;
        });
    }
}
