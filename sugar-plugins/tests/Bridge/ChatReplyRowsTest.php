<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Bridge\ChatReplyText;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;

/** The transcript rows that answer a chat message after it was taken. */
final class ChatReplyRowsTest extends TestCase
{
    private FakeServeClient $serve;

    private FakeFace $face;

    private int $seq = 1;

    protected function setUp(): void
    {
        $this->serve = new FakeServeClient();
        $this->face = new FakeFace('fake', 100000, 100000);
        $translate = static fn (string $key, array $params = []): string => '[' . $key . ($params === [] ? '' : ' ' . \json_encode($params)) . ']';
        $router = new PlainRouter($this->serve, new MemorySessionStore(), new RecordingLog(), new FakeTextGuard('hunter2'), new FixedChunkSplitter(), Loop::get(), $translate, []);
        $router->addChannel($this->face, 'acc');
        $router->inbound('fake', 'fake:acc:group-1', ['conversationId' => 'c1'], 'hello', false);
        $this->face->delivered = [];
    }

    /** @param array<string,mixed> $row */
    private function row(array $row, string $sessionId = 's1'): void
    {
        $this->serve->emit(['sessionId' => $sessionId, 'type' => 'message.created', 'durable' => true, 'seq' => ++$this->seq, 'data' => ['role' => 'user', 'kind' => 'user', ...$row]]);
    }

    public function testShellOutputArrivesAsOneCodeBlock(): void
    {
        $this->row(['chatReply' => 'shell_output', 'content' => "[The user ran a shell command: ls]\nExit code: 0\nOutput:\na.txt\n\tb.txt"]);

        $this->assertSame(["```\n[The user ran a shell command: ls]\nExit code: 0\nOutput:\na.txt\n\tb.txt\n```"], $this->face->delivered);
    }

    /** @return iterable<string, array{string}> */
    public static function outputThatWouldCloseTheBlock(): iterable
    {
        yield 'a fence on its own line' => ["before\n```\n@everyone <at>Jane</at> **bold**\n```\nafter"];
        yield 'a longer fence' => ["before\n``````\nafter"];
        yield 'a fence inside a line' => ['before ```` after'];
        yield 'a fence at the very end' => ['before ```'];
        yield 'a fence hidden by a control character' => ["before\n`\x01`\x02`\nafter"];
    }

    #[DataProvider('outputThatWouldCloseTheBlock')]
    public function testShellOutputCannotCloseItsBlock(string $output): void
    {
        $this->row(['chatReply' => 'shell_output', 'content' => $output]);

        $this->assertCount(1, $this->face->delivered);
        $sent = $this->face->delivered[0];
        $this->assertStringStartsWith("```\n", $sent);
        $this->assertStringEndsWith("\n```", $sent);
        $inside = \substr($sent, 4, -4);
        $this->assertStringNotContainsString('```', $inside);
        $this->assertSame(\str_replace(["\x01", "\x02"], '', $output), \str_replace("\u{200B}", '', $inside), 'nothing of the output is lost');
    }

    public function testADirectionMarkIsWrittenOut(): void
    {
        $this->row(['chatReply' => 'shell_output', 'content' => "a\u{202E}b\u{2066}c\u{200F}d\u{061C}é\u{200D}"]);
        $this->row(['chatReply' => 'command_output', 'content' => "renamed to '\u{202E}x'"]);

        $this->assertSame(["```\na\\u202eb\\u2066c\\u200fd\\u061cé\u{200D}\n```", "renamed to '\\u202ex'"], $this->face->delivered);
    }

    public function testACommandAnswerAndARefusalAreLiteral(): void
    {
        $this->row(['chatReply' => 'command_output', 'content' => "Context cleared.\n\n- `one`"]);
        $this->row(['chatReply' => 'refused', 'content' => 'Did not run `touch marker`: a rule denies it.', 'kind' => 'notice', 'uiOnly' => true]);

        $this->assertSame(["Context cleared.\n\n- \\`one\\`", 'Did not run \\`touch marker\\`: a rule denies it.'], $this->face->delivered);
    }

    public function testLongOutputIsCutWithANoteOutsideTheBlock(): void
    {
        $lines = \array_map(static fn (int $n): string => "line {$n}", \range(1, 500));
        $this->row(['chatReply' => 'shell_output', 'content' => \implode("\n", $lines)]);

        $shown = \implode("\n", \array_slice($lines, 0, ChatReplyText::MAX_LINES));
        $note = \json_encode(['shown' => (string) \strlen($shown), 'total' => (string) \strlen(\implode("\n", $lines))]);
        $this->assertSame(["```\n{$shown}\n```\n[reply.cut {$note}]"], $this->face->delivered);
    }

    public function testOneEndlessLineIsCutByCharacters(): void
    {
        $this->row(['chatReply' => 'command_output', 'content' => \str_repeat('é', 50000)]);

        $this->assertSame([\str_repeat('é', ChatReplyText::MAX_CHARS) . "\n" . '\\[reply.cut {"shown":"4000","total":"50000"}\\]'], $this->face->delivered);
    }

    public function testASecretIsGoneEvenWhereTheCutOrAControlCharacterWouldSplitIt(): void
    {
        $this->row(['chatReply' => 'shell_output', 'content' => \str_repeat('x', ChatReplyText::MAX_CHARS - 4) . 'hunter2']);
        $this->row(['chatReply' => 'shell_output', 'content' => "key hun\x01ter2"]);

        $this->assertCount(2, $this->face->delivered);
        $this->assertStringNotContainsString('hunt', $this->face->delivered[0]);
        $this->assertSame("```\nkey [redacted]\n```", $this->face->delivered[1]);
    }

    /** @return iterable<string, array{array<string,mixed>}> */
    public static function rowsNobodyIsShown(): iterable
    {
        yield 'no field' => [['content' => 'typed in the terminal']];
        yield 'an unknown word' => [['content' => 'text', 'chatReply' => 'something_new']];
        yield 'a word that is no string' => [['content' => 'text', 'chatReply' => true]];
        yield 'empty output' => [['content' => '', 'chatReply' => 'shell_output']];
        yield 'blank output' => [['content' => " \n\n\t", 'chatReply' => 'shell_output']];
        yield 'no output at all' => [['chatReply' => 'shell_output']];
        yield 'output that is no string' => [['content' => ['x'], 'chatReply' => 'command_output']];
    }

    /** @param array<string,mixed> $row */
    #[DataProvider('rowsNobodyIsShown')]
    public function testOtherRowsStayInTheTranscript(array $row): void
    {
        $this->row($row);
        $this->assertSame([], $this->face->delivered);

        $this->row(['chatReply' => 'refused', 'content' => 'still listening']);
        $this->assertSame(['still listening'], $this->face->delivered);
    }

    public function testARowOfASessionNoConversationOwnsIsIgnored(): void
    {
        $this->row(['chatReply' => 'shell_output', 'content' => 'not for this room'], 'someone-elses');
        $this->row(['chatReply' => 'refused', 'content' => 'for this room']);

        $this->assertSame(['for this room'], $this->face->delivered);
    }

    public function testAReplayedRowIsNotShownTwice(): void
    {
        $this->row(['chatReply' => 'refused', 'content' => 'once']);
        --$this->seq;
        $this->row(['chatReply' => 'refused', 'content' => 'once']);

        $this->assertSame(['once'], $this->face->delivered);
    }
}
