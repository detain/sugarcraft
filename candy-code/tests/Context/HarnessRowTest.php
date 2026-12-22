<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Backend\SocketSteerInbox;
use SugarCraft\Code\Context\HarnessRow;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tests\Support\HarnessRows;

/**
 * One answer to "did the user write this row?", from the record on the row
 * where there is one and from its shape where there is not.
 */
final class HarnessRowTest extends TestCase
{
    /** @return iterable<string, array{Message}> */
    public static function harnessRows(): iterable
    {
        foreach (HarnessRows::all() as $name => $row) {
            yield $name => [$row];
        }
    }

    #[DataProvider('harnessRows')]
    public function testARowTheHarnessMadeIsNeverAPrompt(Message $row): void
    {
        $this->assertTrue(HarnessRow::is($row));
        $this->assertFalse(HarnessRow::isPrompt($row));
        $this->assertNull(HarnessRow::promptText($row));
    }

    #[DataProvider('harnessRows')]
    public function testARowSavedBeforeTheOriginWasRecordedIsJudgedByItsShape(Message $row): void
    {
        $this->assertTrue(HarnessRow::is($row->withOrigin(null)));
    }

    public function testTheRecordWinsOverTheText(): void
    {
        $pasted = HarnessRows::sessionEnd();
        $this->assertTrue(HarnessRow::is(Message::user($pasted)), 'unrecorded, the shape decides');
        $this->assertTrue(HarnessRow::isPrompt(Message::user($pasted)->withOrigin(RowOrigin::Person)), 'a user can paste a notice');
        $this->assertTrue(HarnessRow::is(Message::user('go on')->withOrigin(RowOrigin::Harness)));
    }

    public function testAMidTurnSteerIsAPromptHoweverItIsHeld(): void
    {
        $steer = SocketSteerInbox::PREFIX . 'use the other branch';
        $hidden = Message::user($steer)->withUserVisible(false);

        $this->assertSame('use the other branch', HarnessRow::promptText($hidden));
        $this->assertSame('use the other branch', HarnessRow::promptText(new UserMessage($steer)));
        $this->assertTrue(HarnessRow::isNotice(new UserMessage(SocketSteerInbox::PREFIX . HarnessRows::sessionEnd())), 'a served host steers its results in');
    }

    public function testAPromptNamesWhatWasAttachedToIt(): void
    {
        $row = Message::user('look at this')->attachFile('/srv/app/routes.php', '<?php');

        $this->assertSame("look at this\n[Attached: /srv/app/routes.php]", HarnessRow::promptText($row));
    }

    public function testARowTheModelNeverReadsIsNeither(): void
    {
        $echo = Message::user('/help')->withUiOnly();
        $this->assertNull(HarnessRow::originOf($echo));
        $this->assertNull(HarnessRow::originOf(Message::assistant('done')));
    }

    public function testTheRecordSurvivesTheSavedTranscriptAndEveryCopy(): void
    {
        $row = Message::user('x')->withOrigin(RowOrigin::Notice);
        $this->assertSame(RowOrigin::Notice, Message::fromArray(json_decode((string) json_encode($row), true))->origin);
        $this->assertArrayNotHasKey('origin', Message::user('x')->jsonSerialize(), 'an unrecorded row keeps its stored shape');
        $this->assertArrayNotHasKey('origin', $row->toWire(), 'never sent to a provider');

        $typed = UserMessage::notice('x');
        $this->assertSame(RowOrigin::Notice, $typed->withContent('y')->origin());
        $this->assertSame(RowOrigin::Notice, $typed->withAttachment(new Attachment('/a', AttachmentType::File))->origin());
        $this->assertSame((new UserMessage('x'))->toArray(), $typed->toArray(), 'the origin never reaches the wire');
    }

    public function testTheSubmissionDoorRecordsWhoWrote(): void
    {
        $door = static fn (string $text, bool $typed): ?RowOrigin => TurnController::new()->userTurnMessage($text, $typed, sys_get_temp_dir(), null, null)[0]->origin;

        $this->assertSame(RowOrigin::Person, $door(HarnessRows::shellEnd(), true), 'typed or pasted by the user');
        $this->assertSame(RowOrigin::Notice, $door(HarnessRows::shellEnd(), false));
        $this->assertSame(RowOrigin::Notice, $door(HarnessRows::sessionEnd(), false));
        $this->assertSame(RowOrigin::Person, $door('Review the diff and report.', false), 'a command\'s expansion is what the user asked for');
    }

    public function testANoticeNamesTheWorkItReports(): void
    {
        $subject = HarnessRow::noticeSubject(BackgroundResultInbox::PREFIX . HarnessRows::sessionEnd('router-audit', 'Audit the router') . "\n\n" . HarnessRows::sessionEnd('router-audit', 'Audit the router'));

        $this->assertSame("router-audit\nAudit the router", $subject);
        $this->assertSame('', HarnessRow::noticeSubject('nothing here'));
        $this->assertSame('watch the suite', HarnessRow::noticeSubject(HarnessRows::shellEnd('watch the suite')));
    }
}
