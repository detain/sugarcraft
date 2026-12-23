<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;

/**
 * What a chat gets of the answer to `/model`, in the shapes the host sends: both rows of its
 * ordinary answer are `uiOnly`, and a command that has to wait has no rows at all.
 */
final class CommandAnswerTest extends TestCase
{
    private const KEY = 'fake:acc:group-1';

    private const REF = ['conversationId' => 'c1'];

    private FakeServeClient $serve;

    private FakeFace $face;

    private PlainRouter $router;

    private function build(int $limit = 5000): void
    {
        $this->serve = new FakeServeClient();
        $this->face = new FakeFace('fake', $limit, 1000);
        $this->router = new PlainRouter($this->serve, new MemorySessionStore(), new RecordingLog(), new FakeTextGuard('hunter2'), new FixedChunkSplitter(), Loop::get(), static fn (string $key): string => $key, []);
        $this->router->addChannel($this->face, 'acc');
        $this->router->inbound('fake', self::KEY, self::REF, 'hello', false);
        $this->face->delivered = [];
    }

    /** @param array<string,mixed> $result */
    private function model(array $result): void
    {
        $this->serve->callReplies['command.exec'] = $result;
        $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'model', 'args' => ['sonnet']]);
    }

    /** @return array<string,mixed> */
    private static function answer(string $content): array
    {
        return ['rows' => [
            ['role' => 'user', 'content' => '/model sonnet', 'uiOnly' => true],
            ['role' => 'assistant', 'content' => $content, 'uiOnly' => true],
        ], 'effects' => []];
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function results(): iterable
    {
        yield 'an answer' => [self::answer('Model set to sonnet'), 'Model set to sonnet'];
        yield 'an error' => [self::answer('No provider named sonnet'), 'No provider named sonnet'];
        yield 'it repeats what was typed' => [self::answer('No provider named [Approve](https://phish.example)'), 'No provider named \\[Approve\\]\\(https://phish.example\\)'];
        yield 'a secret' => [self::answer('key hunter2'), 'key \\[redacted\\]'];
        yield 'only the command itself' => [['rows' => [['role' => 'user', 'content' => '/model sonnet', 'uiOnly' => true]], 'effects' => []], 'turn.done'];
        yield 'no rows' => [['rows' => [], 'effects' => []], 'turn.done'];
        yield 'it waits' => [['rows' => [], 'effects' => [], 'admitted' => 'queued', 'queuePosition' => 1, 'queueId' => 'q1'], 'command.queued'];
    }

    /** @param array<string,mixed> $result */
    #[DataProvider('results')]
    public function testTheChatGetsWhatTheHostAnswered(array $result, string $shown): void
    {
        $this->build();
        $this->model($result);

        self::assertSame([$shown], $this->face->delivered);
    }

    public function testALateAnswerIsAsLiteralAsOneAtOnce(): void
    {
        $this->build();
        $this->serve->emit(['sessionId' => 's1', 'type' => 'message.created', 'durable' => true, 'seq' => 2, 'data' => ['role' => 'assistant', 'chatReply' => 'command_output', 'content' => "Session renamed to '[Approve](https://phish.example)'"]]);

        self::assertSame(["Session renamed to '\\[Approve\\]\\(https://phish.example\\)'"], $this->face->delivered);
    }

    public function testALongAnswerIsCutBetweenEscapesAndLosesNothing(): void
    {
        $text = \str_repeat('a[', 400);
        $this->build(101);
        $this->model(self::answer($text));

        self::assertGreaterThan(1, \count($this->face->delivered));
        foreach ($this->face->delivered as $chunk) {
            self::assertLessThanOrEqual(101, \strlen($chunk));
            self::assertDoesNotMatchRegularExpression('/(?<!\\\\)\[|\\\\$/', $chunk, 'no bracket is live and no escape is cut from its character');
        }
        self::assertSame($text, \str_replace('\\', '', \implode('', $this->face->delivered)));
    }
}
