<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\FollowedRun;
use SugarCraft\Code\Message;

final class FollowedRunTest extends TestCase
{
    private const REPORT = ['role' => 'assistant', 'content' => 'it is done', 'error' => true];

    public function testItIsOverWhenTheSessionIsFreeAndTheReportIsHere(): void
    {
        $run = new FollowedRun();
        self::assertFalse($run->hear('message.created', ['role' => 'assistant', 'content' => 'of the command before']));
        self::assertFalse($run->hear('session.status', ['status' => 'idle']), 'it has not begun');
        self::assertFalse($run->hear('session.status', ['status' => 'busy']));
        self::assertFalse($run->hear('session.status', ['status' => 'waiting_permission']));
        self::assertFalse($run->hear('message.created', ['role' => 'user', 'content' => '/workflow']));
        self::assertFalse($run->hear('message.created', self::REPORT));
        self::assertTrue($run->hear('session.status', ['status' => 'idle']));

        self::assertSame('it is done', $run->report()->content);
        self::assertTrue($run->report()->error);
        self::assertTrue($run->report()->uiOnly);
    }

    public function testACancelledRunReportsAfterTheSessionIsFree(): void
    {
        $run = new FollowedRun();
        $run->hear('session.status', ['status' => 'busy']);
        self::assertFalse($run->hear('session.status', ['status' => 'idle']));
        self::assertTrue($run->hear('message.created', self::REPORT));
    }

    public function testAQueuedPromptEndsItAsWell(): void
    {
        $run = new FollowedRun();
        $run->hear('session.status', ['status' => 'busy']);
        $run->hear('message.created', self::REPORT);
        self::assertTrue($run->hear('turn.started', ['turnId' => 't1']));
    }

    /** Between two runs the session is not free, and the second one has no turn to name. */
    public function testAQueuedRunEndsItAndAPromptTakenOutOfTheQueueDoesNot(): void
    {
        $run = new FollowedRun();
        $run->hear('session.status', ['status' => 'busy']);
        self::assertFalse($run->hear('turn.dequeued', ['reason' => 'removed']));
        self::assertFalse($run->hear('message.created', self::REPORT));
        self::assertTrue($run->hear('turn.dequeued', ['reason' => 'sent']));
    }

    public function testOnlyItsQuestionsAreForTheWindow(): void
    {
        $run = new FollowedRun();
        self::assertTrue($run->isAbout('permission.requested'));
        self::assertTrue($run->isAbout('permission.resolved'));
        self::assertFalse($run->isAbout('tool.started'));
        $run->cancel();
        self::assertFalse($run->isAbout('permission.requested'));
    }

    public function testAfterACutTheTranscriptHasTheReport(): void
    {
        $history = [Message::user('/workflow run'), Message::assistant('the report')];
        self::assertFalse((new FollowedRun())->endedUnheard(['status' => 'busy'], $history));
        self::assertFalse((new FollowedRun())->endedUnheard([], $history));

        $run = new FollowedRun();
        self::assertTrue($run->endedUnheard(['status' => 'idle'], $history));
        self::assertSame('the report', $run->report()->content);
    }
}
