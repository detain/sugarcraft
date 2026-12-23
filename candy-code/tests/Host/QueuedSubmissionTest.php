<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\QueuedSubmission;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Permissions\PermissionMode;

/** Waiting changes nothing about a message: it goes out held to what it came in with. */
final class QueuedSubmissionTest extends TestCase
{
    public function testAReleasedMessageIsStillHeldToItsSendersLimits(): void
    {
        $released = $this->entry()->release(static fn (string $text): string => $text);

        self::assertNotNull($released);
        $this->assertLimits($released[1]);
        self::assertSame('k1', $released[1]->idempotencyKey);
        self::assertFalse($released[1]->resolveMentions);
        self::assertTrue($released[1]->notice);
    }

    public function testWhatIsLeftOfASteeredMessageIsToo(): void
    {
        $turn = new CancellationSource();
        $entry = $this->entry()->withSteer($turn, 's1')->withQueueId('q1');
        $turn->acknowledgeSteer('s1', 2);

        $released = $entry->release(static fn (string $text): string => 'files of ' . $text);

        self::assertNotNull($released);
        self::assertSame('files of !ls', $released[0]);
        $this->assertLimits($released[1]);
    }

    private function entry(): QueuedSubmission
    {
        return QueuedSubmission::of('!ls', SubmitOptions::new()
            ->withAttachments([new Attachment('a.png', AttachmentType::Image, 'x', 'image/png')])
            ->withModeCeiling(PermissionMode::Plan)
            ->withApproval(ChatApproval::Open)
            ->withResolveMentions(false)
            ->withNotice(true)
            ->withIdempotencyKey('k1'));
    }

    private function assertLimits(SubmitOptions $options): void
    {
        self::assertSame(PermissionMode::Plan, $options->modeCeiling);
        self::assertSame(ChatApproval::Open, $options->approval);
        self::assertCount(1, $options->attachments);
    }
}
