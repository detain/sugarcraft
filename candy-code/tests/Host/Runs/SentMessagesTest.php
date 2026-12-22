<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\BackgroundRunProjection;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Host\Runs\LostMessage;
use SugarCraft\Code\Host\Runs\RunEnd;
use SugarCraft\Code\Host\Runs\SentMessages;
use SugarCraft\Code\Lang;

/** A message the user sent a run was read, or the user is told that nobody read it; and once only. */
final class SentMessagesTest extends TestCase
{
    private string $scope;

    private AgentInbox $inbox;

    private SubAgentTranscriptLog $log;

    private AgentLiveRegistry $registry;

    private RunEnd $end = RunEnd::Going;

    protected function setUp(): void
    {
        $this->scope = 'sent-' . bin2hex(random_bytes(6));
        $this->inbox = AgentInbox::forSession($this->scope) ?? self::fail('no home');
        $this->log = SubAgentTranscriptLog::forRun($this->scope, 'run-1');
        $this->log->user('port it');
        $this->registry = AgentLiveRegistry::new();
    }

    protected function tearDown(): void
    {
        $box = AgentInbox::directoryFor($this->scope, (string) AgentInbox::defaultRoot());
        foreach ([...(glob($box . '/*/*') ?: []), $this->log->path()] as $file) {
            @unlink($file);
        }
        foreach ([...(glob($box . '/*') ?: []), $box, \dirname($this->log->path())] as $dir) {
            @rmdir($dir);
        }
    }

    public function testAMessageThatIsReadIsForgottenWhileTheRunGoesOn(): void
    {
        self::assertFalse($this->sent()->follows('run-1'));
        $this->send('only the docs');
        self::assertSame([], $this->sent()->settle());
        self::assertTrue($this->sent()->waiting());
        self::assertTrue($this->sent()->follows('run-1'), 'so its result does not tell of the message a second time');
        self::assertTrue(BackgroundRunProjection::followsAny($this->registry), 'the poll goes on until its fate is known');

        MailboxTurnInbox::new($this->inbox, 'run-1', $this->log)->drain(1);

        self::assertSame([], $this->sent()->settle());
        self::assertFalse($this->sent()->waiting());
        self::assertFalse(BackgroundRunProjection::followsAny($this->registry));
    }

    public function testAMessageTheRunSaysItDroppedIsReportedAtOnceWithoutItsEnd(): void
    {
        $message = $this->send('only the docs');
        MailboxTurnInbox::undelivered($this->inbox, 'run-1', $this->log, read: false);

        $lost = $this->sent()->settle();

        self::assertSame([[$message->msgId, 'run-1', 'coder', 'conversation']], array_map(static fn (LostMessage $m): array => [$m->msgId, $m->runId, $m->name, $m->sessionId], $lost));
        self::assertSame(Lang::t('host.runs.message_lost', ['name' => 'coder', 'text' => 'only the docs']), $lost[0]->notice());
        self::assertSame([], $this->sent()->settle(), 'told once');
    }

    /** Killed, or over between the user's Enter and the write: the run itself says nothing. */
    public function testWhatIsUnreadWhenTheRunIsOverIsLostAndItsTranscriptSaysSo(): void
    {
        $ids = [$this->send('only the docs')->msgId, $this->send('and the tests')->msgId];
        $this->end = RunEnd::Over;

        self::assertSame($ids, array_column($this->sent()->settle(), 'msgId'));

        self::assertSame($ids, $this->dropped());
        self::assertSame([], $this->inbox->unread('run-1'), 'a run that goes on with this one is not sent it as well');
        self::assertFalse($this->sent()->waiting());
    }

    public function testARunWithoutATranscriptIsJudgedByItsMailbox(): void
    {
        $this->send('one', log: null);
        $this->send('two', log: null);
        $this->end = RunEnd::Over;

        self::assertCount(2, $this->sent()->settle());
    }

    /** The transcript is read to its end before the mailbox is asked, so what the run read last counts as read. */
    public function testTheEndOfARunIsJudgedByAllItWroteBefore(): void
    {
        $this->send('only the docs');
        MailboxTurnInbox::new($this->inbox, 'run-1', $this->log)->drain(1);
        // The marks went missing: the transcript still says it was read.
        unlink(AgentInbox::directoryFor($this->scope, (string) AgentInbox::defaultRoot()) . '/run-1/inbox.jsonl.read_markers');
        $this->end = RunEnd::Over;

        self::assertSame([], $this->sent()->settle());
    }

    public function testAWorkflowsRunThatStoppedKeepsTheMessageForTheAgentThatGoesOn(): void
    {
        $message = $this->send('only the docs');
        $this->end = RunEnd::Resumable;

        $lost = $this->sent()->settle();

        self::assertSame([true], array_column($lost, 'keptForResume'));
        self::assertSame(Lang::t('host.runs.message_kept', ['name' => 'coder', 'text' => 'only the docs']), $lost[0]->notice());
        self::assertSame([$message->msgId], $this->inbox->unread('run-1'), 'the resumed run reads it');
        self::assertSame([$message->msgId], $this->dropped());
    }

    /** What the transcript shows as read is not called lost by whoever finds it unread in the mailbox. */
    public function testAReadMessageWhoseMarkIsGoneIsNotNotedAsLost(): void
    {
        $this->send('only the docs');
        MailboxTurnInbox::new($this->inbox, 'run-1', $this->log)->drain(1);
        file_put_contents(AgentInbox::directoryFor($this->scope, (string) AgentInbox::defaultRoot()) . '/run-1/inbox.jsonl.read_markers', '');

        self::assertSame(0, MailboxTurnInbox::undelivered(AgentInbox::forSession($this->scope) ?? self::fail(), 'run-1', $this->log, read: false));
        self::assertSame([], $this->dropped());
    }

    private function send(string $text, string|null|false $log = false): AgentMessage
    {
        $told = $this->sent()->follow($this->inbox, 'run-1', 'run-1', 'coder', 'conversation', $log === false ? $this->log->path() : $log, fn (): RunEnd => $this->end);
        $message = $this->inbox->send('run-1', AgentMessage::fromUser($text));
        $told($message);

        return $message;
    }

    private function sent(): SentMessages
    {
        return SentMessages::of($this->registry);
    }

    /** @return list<string> ids the transcript's notes name */
    private function dropped(): array
    {
        $notes = array_filter(AgentTranscriptTail::readAll($this->log->path()), static fn (array $item): bool => ($item['status'] ?? null) === 'inbox');

        return array_values(array_column($notes, 'msgId'));
    }
}
