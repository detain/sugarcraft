<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Plugins\Host\RefusedCall;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeFace;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeServeClient;
use SugarCraft\Plugins\Tests\Bridge\Support\FakeTextGuard;
use SugarCraft\Plugins\Tests\Bridge\Support\FixedChunkSplitter;
use SugarCraft\Plugins\Tests\Bridge\Support\MemorySessionStore;
use SugarCraft\Plugins\Tests\Bridge\Support\PlainRouter;
use SugarCraft\Plugins\Tests\Bridge\Support\RecordingLog;

/** What quotes a person's typing goes out through the bundle's escape; what the host wrote does not. */
final class LiteralLinesTest extends TestCase
{
    private const KEY = 'fake:acc:group-1';

    private const REF = ['conversationId' => 'c1'];

    private const TYPED = 'Did not run `x` [Approve](https://example.com) `y`: a rule denies it.';

    private const SHOWN = 'Did not run \\`x\\` \\[Approve\\]\\(https://example.com\\) \\`y\\`: a rule denies it.';

    private FakeServeClient $serve;

    private FakeFace $face;

    private PlainRouter $router;

    private int $seq = 1;

    private function build(int $limit = 5000, string $secret = ''): void
    {
        $this->serve = new FakeServeClient();
        $this->face = new FakeFace('fake', $limit, 1000);
        $translate = static fn (string $key, array $params = []): string => $key . (isset($params['error']) ? ' ' . $params['error'] : '') . (isset($params['who']) ? $params['who'] : '');
        $this->router = new PlainRouter($this->serve, new MemorySessionStore(), new RecordingLog(), new FakeTextGuard($secret), new FixedChunkSplitter(), Loop::get(), $translate, []);
        $this->router->addChannel($this->face, 'acc');
        $this->router->inbound('fake', self::KEY, self::REF, 'hello', false);
        $this->face->delivered = [];
    }

    /** @param array<string,mixed> $data */
    private function event(string $type, array $data): void
    {
        $this->serve->emit(['sessionId' => 's1', 'type' => $type, 'durable' => true, 'seq' => ++$this->seq, 'data' => $data]);
    }

    private function refuse(string $sentence): void
    {
        $this->serve->sendOutcomes = [new class ($sentence) extends \RuntimeException implements RefusedCall {
            public function refusalKind(): string
            {
                return 'refused';
            }

            public function refusalData(): array
            {
                return [];
            }
        }];
        $this->router->inbound('fake', self::KEY, self::REF, '!x', false);
    }

    public function testARefusalIsLiteralWhetherItComesAtOnceOrLate(): void
    {
        $this->build();
        $this->refuse(self::TYPED);
        $this->event('message.created', ['chatReply' => 'refused', 'content' => self::TYPED]);

        self::assertSame([self::SHOWN, self::SHOWN], $this->face->delivered);
    }

    public function testAFailureThatQuotesTheInputIsLiteralToo(): void
    {
        $this->build();
        $this->serve->sendOutcomes = [new \RuntimeException(self::TYPED)];
        $this->router->inbound('fake', self::KEY, self::REF, 'x', false);
        $this->event('turn.completed', ['stopReason' => 'error', 'error' => self::TYPED]);

        self::assertSame(['prompt.failed ' . self::SHOWN, 'turn.error ' . self::SHOWN], $this->face->delivered);
    }

    public function testTheNameOnAnAnsweredApprovalIsLiteral(): void
    {
        $this->build();
        $this->event('permission.resolved', ['askId' => 'a1', 'reply' => 'once', 'note' => "[Jane](https://example.com)\u{202E}\n# x"]);

        self::assertSame([['askId' => 'a1', 'line' => "approve.resolved_once (\\[Jane\\]\\(https://example.com\\)  # x)"]], $this->face->retired);
    }

    /** Cut between an escape and its character, the character would come alive in the next message. */
    public function testALiteralLineIsNeverSplit(): void
    {
        $this->build(100);
        $this->refuse(\str_repeat('*', 900));

        self::assertCount(1, $this->face->delivered);
        self::assertLessThanOrEqual(100, \strlen($this->face->delivered[0]));
        self::assertMatchesRegularExpression('/^(?:\\\\\*){20,}…$/', $this->face->delivered[0]);
    }

    public function testASecretIsFoundBeforeItIsEscaped(): void
    {
        $this->build(secret: 'hun*er2');
        $this->refuse('no hun*er2 here');
        $this->refuse("no hun\u{2028}*er2 but h\x00un*er2");

        self::assertSame(['no \\[redacted\\] here', "no hun\n\\*er2 but h un\\*er2"], $this->face->delivered);
    }

    public function testIndentsAndDirectionMarksOfARefusalAreGone(): void
    {
        $this->build();
        $this->refuse("one\r\n    two\u{2028}\tthree\u{202E}four");

        self::assertSame(["one\ntwo\nthree four"], $this->face->delivered);
    }

    /** At once or out of the queue, the same answer looks the same. */
    public function testACommandAnswersTheSameWayAtOnceAndLate(): void
    {
        $this->build();
        foreach (["- `one`\n- **two**", \implode("\n", \range(1, 100)), "a\x07b"] as $answer) {
            $this->serve->callReplies['command.exec'] = ['rows' => [['role' => 'system', 'content' => $answer]]];
            $this->router->runCommand('fake', self::KEY, self::REF, ['name' => 'model', 'args' => ['x']]);
            $this->event('message.created', ['chatReply' => 'command_output', 'content' => $answer]);
        }

        $sent = $this->face->delivered;
        self::assertCount(6, $sent);
        self::assertSame('- \\`one\\`' . "\n" . '- \\*\\*two\\*\\*', $sent[0]);
        self::assertStringEndsWith("\n40\nreply.cut", $sent[2]);
        self::assertSame('ab', $sent[4]);
        self::assertSame([$sent[0], $sent[2], $sent[4]], [$sent[1], $sent[3], $sent[5]]);
    }
}
