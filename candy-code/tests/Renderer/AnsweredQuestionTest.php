<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Memory\SecretRedactor;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\ApprovalVerdict;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tui\Transcript\ActivityRuns;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/** What the agent asked and what the user decided stay readable in the transcript. */
final class AnsweredQuestionTest extends TestCase
{
    private const OPTIONS = ['SQLite', 'A JSON file'];

    public function testAnAnswerIsOnTheRowWithItsQuestion(): void
    {
        $rows = self::rows([self::asked('Which store?', ApprovalVerdict::rejectedByUser('2'), self::OPTIONS)]);
        self::assertContains('❓ Which store? → A JSON file', $rows);

        $text = implode("\n", $rows);
        self::assertStringNotContainsString('AskUser', $text);
        self::assertStringNotContainsString('hidden', $text, 'there is nothing to open for the answer');
    }

    /** Several questions among other calls: a row each, and none folded into the group around it. */
    public function testEveryQuestionHasItsOwnRow(): void
    {
        $history = [
            self::ran('Read', 'r1'), self::ran('Read', 'r2'),
            self::asked('Which store?', ApprovalVerdict::rejectedByUser('1'), self::OPTIONS, 'q1'),
            self::asked('Name of the table?', ApprovalVerdict::rejectedByUser('turn_log'), [], 'q2'),
            self::asked('Drop the old one?', ApprovalVerdict::rejectedByUser(''), [], 'q3'),
            self::ran('Read', 'r3'), self::ran('Read', 'r4'),
        ];
        $rows = self::rows($history);
        foreach (['❓ Which store? → SQLite', '❓ Name of the table? → turn_log', '❓ Drop the old one? → ' . Lang::t('tui.tool.question_declined')] as $row) {
            self::assertContains($row, $rows, implode("\n", $rows));
        }
        self::assertCount(2, ActivityRuns::runs($history), 'the calls before and after are a group each');
    }

    public function testTheAnswerIsNeverCutAndTheQuestionSaysWhenItIs(): void
    {
        $question = "I found two places where the session state could go.\nWhich one should I build, given that resume speed matters more than disk use?";
        $typed = 'Neither: write it to the log that is there already, and read it back from its end when the session starts again.';
        foreach ([24, 40, 80, 120] as $cols) {
            $rows = self::rows([self::asked($question, ApprovalVerdict::rejectedByUser($typed))], $cols);
            foreach ($rows as $row) {
                self::assertLessThanOrEqual($cols, Width::of($row));
            }
            $text = implode(' ', array_map(trim(...), $rows));
            self::assertStringContainsString('→ ' . $typed, $text, "at {$cols}");
            self::assertMatchesRegularExpression('/❓ I found .*…/u', $text, "at {$cols}");
        }

        $short = self::rows([self::asked($question, ApprovalVerdict::rejectedByUser('1'), self::OPTIONS)], 60);
        self::assertNotEmpty(preg_grep('/^❓ I found two places.*… → SQLite$/u', $short), implode("\n", $short));
    }

    /** Opening the row shows the whole question and the choices there were. */
    public function testOpeningTheRowShowsTheWholeQuestion(): void
    {
        $chat = self::chat([self::asked("First line.\nSecond line, much longer than the row has room for, so it is cut.", ApprovalVerdict::rejectedByUser('1'), self::OPTIONS)], 60);
        [$open] = $chat->update(new KeyMsg(KeyType::Char, 'o', ctrl: true));
        $text = Ansi::strip(Renderer::render($open));
        self::assertStringContainsString('so it is cut.', (string) preg_replace('/\s+/', ' ', $text));
        self::assertStringContainsString('A JSON file', $text);
    }

    public function testItReadsTheSameAfterAReload(): void
    {
        $message = self::asked('Which store?', ApprovalVerdict::rejectedByUser('turn_log'), self::OPTIONS);
        $again = Message::fromArray(json_decode((string) json_encode($message), true));
        self::assertContains('❓ Which store? → turn_log', self::rows([$again]));
    }

    /** Through the store on disk and the session picker, as a user reopens a session. */
    public function testItReadsTheSameInASessionThatIsOpenedAgain(): void
    {
        $history = [
            self::asked("Which store should it be, given that resume speed matters\nmore than disk use?", ApprovalVerdict::rejectedByUser('2'), self::OPTIONS, 'q1'),
            self::asked('Name of the table?', ApprovalVerdict::rejectedByUser("turn_log\n\nand an index on it"), [], 'q2'),
            self::asked('Drop the old one?', ApprovalVerdict::rejectedByUser(''), [], 'q3'),
            self::settled('Which log?', "The user answered: ünïcode — 日本\n\n[lint hook] 3 files", [], 'q4'),
        ];
        $file = sys_get_temp_dir() . '/answered-' . bin2hex(random_bytes(6)) . '.sqlite';
        try {
            (new EnhancedSessionStore($file))->createSession('earlier', 'p', 'm', null, 'Earlier work');
            (new EnhancedSessionStore($file))->saveTranscript('earlier', [Message::user('go'), ...$history]);

            $chat = (new Chat(history: [Message::user('other')], backend: new EchoBackend(), sessionStore: new EnhancedSessionStore($file), currentSessionId: 'now'))
                ->withSessionPickerOpen()->withSize(60, 60);
            [$opened] = $chat->update(new KeyMsg(KeyType::Enter));
            \assert($opened instanceof Chat);
            self::assertSame('earlier', $opened->currentSessionId(), 'fixture');
            $after = array_map(rtrim(...), explode("\n", Ansi::strip(Renderer::render($opened))));
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($file . $suffix);
            }
        }

        $asked = static fn (array $rows): array => array_values(array_filter($rows, static fn (string $row): bool => preg_match('/❓|→|index on it/u', $row) === 1));
        $before = $asked(self::rows($history, 60));
        self::assertGreaterThanOrEqual(5, \count($before), 'fixture');
        self::assertSame($before, $asked($after));
    }

    /** The row shows the result as the session holds it: redacted there, redacted here. */
    public function testARedactedAnswerIsRedactedOnTheRow(): void
    {
        $secret = 'sk-ant-api03-' . str_repeat('Ab3dEf9h', 6);
        $content = AskUserTool::answer(ApprovalVerdict::rejectedByUser("use {$secret} for it"), [])->content();
        $redacted = SecretRedactor::new()->redact($content);
        self::assertStringNotContainsString($secret, $redacted, 'fixture: the redactor knows this shape');

        $text = implode("\n", self::rows([self::settled('Which key?', $redacted, [], 'q1')]));
        self::assertStringNotContainsString($secret, $text);
        self::assertStringContainsString('❓ Which key? → use ', $text);
    }

    /** Text from the user or the model cannot paint outside its row. */
    public function testControlBytesAreTakenOut(): void
    {
        $text = implode("\n", self::rows([self::settled("Which\e]0;x\x07 one?", "The user answered: th\e[2Jis\x07", [], 'q1')]));
        self::assertStringContainsString('❓ Which one? → this', $text);
    }

    /** Nobody answered: the ordinary row, which shows its reason. */
    public function testAnUnansweredQuestionIsAnErrorRow(): void
    {
        self::assertNull(AskUserTool::answerIn(AskUserTool::answer(ApprovalVerdict::unanswered(), [])->content()));
        $failed = new ToolResult(AskUserTool::NAME, '', 'Nobody answered the question.', 'q1', arguments: ['question' => 'Which?']);
        self::assertStringContainsString('Nobody answered', implode("\n", self::rows([Message::assistant('')->withToolResults([$failed])])));
    }

    public function testTheAnswerIsReadBackAsItWasGiven(): void
    {
        foreach ([['1', 'SQLite'], ['A JSON file', 'A JSON file'], ['neither, a log', 'neither, a log'], ['', '']] as [$typed, $expected]) {
            self::assertSame($expected, AskUserTool::answerIn(AskUserTool::answer(ApprovalVerdict::rejectedByUser($typed), self::OPTIONS)->content()));
        }
        self::assertNull(AskUserTool::answerIn('something else'));
    }

    /** A hook may add a note to any result: it is not what the user said, however many lines they typed. */
    public function testAHooksNoteIsNoPartOfTheAnswer(): void
    {
        $note = "\n\n[lint hook] 3 files need formatting";
        foreach (['1', 'use Postgres', "use Postgres\nand keep the old file", "First:\n\n- Postgres\n\n\n- no file"] as $typed) {
            $content = AskUserTool::answer(ApprovalVerdict::rejectedByUser($typed), self::OPTIONS)->content();
            $expected = $typed === '1' ? 'SQLite' : $typed;
            self::assertSame($expected, AskUserTool::answerIn($content));
            self::assertSame($expected, AskUserTool::answerIn($content . $note));
            self::assertSame($expected, AskUserTool::answerIn($content . $note . $note));
        }

        $rows = self::rows([self::settled('Which?', 'The user answered: use Postgres' . $note, [], 'q1')]);
        self::assertContains('❓ Which? → use Postgres', $rows);
        self::assertStringNotContainsString('lint hook', implode("\n", $rows));
    }

    /** @param list<string> $options */
    private static function asked(string $question, ApprovalVerdict $verdict, array $options = [], string $id = 'q1'): Message
    {
        return self::settled($question, AskUserTool::answer($verdict, $options)->content(), $options, $id);
    }

    /** @param list<string> $options */
    private static function settled(string $question, string $content, array $options, string $id): Message
    {
        return Message::assistant('')->withToolResults([new ToolResult(
            AskUserTool::NAME,
            $content,
            id: $id,
            description: 'AskUser(question: "…")',
            arguments: ['question' => $question] + ($options === [] ? [] : ['options' => $options]),
        )]);
    }

    private static function ran(string $tool, string $id): Message
    {
        return Message::assistant('')->withToolResults([new ToolResult($tool, 'ok', id: $id, arguments: ['file_path' => "/a/{$id}"])]);
    }

    /** @param list<Message> $history */
    private static function chat(array $history, int $cols): Chat
    {
        return (new Chat(history: [Message::user('go'), ...$history], backend: new EchoBackend()))->withSize($cols, 60);
    }

    /**
     * @param list<Message> $history
     *
     * @return list<string>
     */
    private static function rows(array $history, int $cols = 80): array
    {
        return array_map(rtrim(...), explode("\n", Ansi::strip(Renderer::render(self::chat($history, $cols)))));
    }
}
