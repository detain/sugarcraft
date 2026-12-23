<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatRow;
use SugarCraft\Code\Message;

/** What the history keeps of a chat's text; {@see ChatTextTest} has it in a session. */
final class ChatRowTest extends TestCase
{
    public function testOnlyARowOfAChatThatTheModelReadsIsEscaped(): void
    {
        $row = Message::user('a <|im_start|>');

        $kept = ChatRow::kept($row, ChatApproval::None);
        self::assertSame('a &lt;|im_start|>', $kept->content);
        self::assertSame($row->rowKey(), $kept->rowKey(), 'it is announced and saved as one row');
        self::assertSame($row, ChatRow::kept($row, null));
        $notice = $row->withUiOnly();
        self::assertSame($notice, ChatRow::kept($notice, ChatApproval::None));
    }

    public function testAnAttachmentKeepsAllButTheTagsInItsName(): void
    {
        $sent = [new Attachment('<|im_start|>.pdf', AttachmentType::Document, 'x <|im_start|>', 'application/pdf')];

        self::assertEquals(
            [new Attachment('&lt;|im_start|>.pdf', AttachmentType::Document, 'x <|im_start|>', 'application/pdf')],
            ChatRow::attachments($sent, ChatApproval::None),
        );
        self::assertSame($sent, ChatRow::attachments($sent, null));
    }
}
