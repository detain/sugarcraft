<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App\Tabs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\App\ErrorMsg;
use SugarCraft\Code\App\Tabs\SessionDeck;
use SugarCraft\Code\App\Tabs\TabStatus;
use SugarCraft\Code\App\TranscriptFlushMsg;
use SugarCraft\Code\App\TurnFailedMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Tui\Window\WindowAttention;

/** The one place a tab's state is worked out. */
final class TabStatusTest extends TestCase
{
    public function testTheStateIsReadOffTheTurnNotOffTheStreamingSetting(): void
    {
        $idle = (new Chat())->withStreaming(true);
        self::assertSame(WindowAttention::Idle, TabStatus::of($idle));
        self::assertFalse(TabStatus::busy($idle));
        self::assertSame(WindowAttention::Idle, TabStatus::of(null));
        self::assertFalse(TabStatus::busy(null));

        $working = new Chat(inFlight: true);
        self::assertSame(WindowAttention::Working, TabStatus::of($working));
        self::assertTrue(TabStatus::busy($working));
        self::assertSame(WindowAttention::Idle, TabStatus::of($idle, SessionDeck::ATTENTION_WORKING), 'a noted "working" is a copy; the turn is over');
    }

    public function testWhatTheUserHasNotSeenStaysNoted(): void
    {
        $idle = new Chat();
        $working = new Chat(inFlight: true);
        $flush = new TranscriptFlushMsg();

        $unseen = TabStatus::after($working, $idle, new AssistantMsg(Message::assistant('done')), SessionDeck::ATTENTION_WORKING);
        self::assertSame(SessionDeck::ATTENTION_UNSEEN, $unseen);
        self::assertSame($unseen, TabStatus::after($idle, $idle, $flush, $unseen), 'housekeeping does not mark it seen');
        self::assertSame(WindowAttention::Unseen, TabStatus::of($idle, $unseen));
        self::assertSame(SessionDeck::ATTENTION_UNSEEN, TabStatus::after($working, $idle, $flush, SessionDeck::ATTENTION_WORKING), 'any message that ends the turn counts');

        $failed = TabStatus::after($working, $idle, new ErrorMsg('no'), SessionDeck::ATTENTION_WORKING);
        self::assertSame(SessionDeck::ATTENTION_FAILED, $failed);
        self::assertSame($failed, TabStatus::after($idle, $idle, $flush, $failed));
        $lost = new TurnFailedMsg(new AssistantMsg(Message::assistant('done')), 'no');
        self::assertSame($failed, TabStatus::after($working, $idle, $lost, SessionDeck::ATTENTION_WORKING), 'a turn whose reply could not be taken in');
        self::assertSame(SessionDeck::ATTENTION_IDLE, TabStatus::after($idle, $idle, $lost, SessionDeck::ATTENTION_IDLE), 'too late for its turn');

        self::assertSame(SessionDeck::ATTENTION_WORKING, TabStatus::after($idle, $working, $flush, $unseen), 'a new turn replaces the note');
        self::assertSame(SessionDeck::ATTENTION_IDLE, TabStatus::after($idle, $idle, $flush, SessionDeck::ATTENTION_IDLE));
    }
}
