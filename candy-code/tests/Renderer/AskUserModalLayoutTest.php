<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Tools\ToolCall as EngineToolCall;
use SugarCraft\Code\Tui\PermissionModal\PermissionAnswer;
use SugarCraft\Code\Tui\PermissionModal\PermissionAnswers;
use SugarCraft\Code\Tui\PermissionModal\PermissionModal;
use SugarCraft\Code\Tui\PermissionModal\QuestionFormLayout;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * The agent's own question (`AskUser`) is a form, not a call: the question
 * once, every option in full, and a compact key line (owner report
 * 2026-12-17: "it starts showing a description of what the question is but
 * doesn't actually show what the options are").
 *
 * Driven through the engine turn's real route, as
 * {@see \SugarCraft\Code\Tests\Permissions\QuestionAwareModalTest} does: the
 * question arrives as a `PermissionAsked` built exactly the way
 * {@see AskUserTool::execute()} builds it, and the pump puts the modal up.
 */
final class AskUserModalLayoutTest extends TestCase
{
    private const QUESTION = 'I found two places where the session state could be persisted, and they have different '
        . 'trade-offs that matter for long sessions. The first keeps everything in one file and is simple to reason '
        . 'about, but it rewrites a large file on every turn. The second is fast, but it introduces a second store '
        . 'that can drift from the transcript. Which one should I build, given that resume speed matters more to '
        . 'you than disk use, and that we already ship a compaction pass that shrinks the transcript?';

    private const OPTIONS = [
        'Persist in the session JSONL file alongside the transcript, which keeps one source of truth but rewrites a large file on every turn',
        'Persist in a sidecar SQLite database next to the session, which is fast but introduces a second store that can drift',
        'Keep it in memory and rebuild it from the transcript on resume, which costs startup time on long sessions',
        'Do not persist it at all and accept that a restart loses the state, which is the cheapest option by far',
    ];

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function sizes(): iterable
    {
        yield '80x24' => [80, 24];
        yield '80x40' => [80, 40];
        yield '160x40' => [160, 40];
        yield '250x50' => [250, 50];
    }

    #[DataProvider('sizes')]
    public function testEveryOptionIsShownInFullAndTheQuestionOnce(int $cols, int $rows): void
    {
        $chat = $this->asking(self::QUESTION, self::OPTIONS, $cols, $rows);
        $box = $this->box($chat);
        $text = self::unboxed($box);

        foreach (self::OPTIONS as $index => $option) {
            self::assertStringContainsString(($index + 1) . '. ' . $option, $text, "option " . ($index + 1) . " at {$cols}x{$rows}");
        }
        self::assertStringContainsString('(recommended)', $text);
        self::assertSame(1, substr_count($text, 'I found two places'), 'the question is drawn once');
        self::assertStringNotContainsString('AskUser(question:', $text, 'no argument dump');
        self::assertStringNotContainsString("Agent's note", $text, 'no caption repeating the question');
        self::assertStringNotContainsString('y = option 1', $text, 'no key line folded into the question');
        self::assertStringContainsString('1–4 pick', $text, 'the footer names the answers');
        self::assertStringContainsString('x decline and stop', $text);

        $boxRows = explode("\n", Ansi::strip($box));
        self::assertLessThanOrEqual($rows - 2, \count($boxRows), 'OD-4: the box stays within rows - 2');
        foreach ($boxRows as $row) {
            self::assertLessThanOrEqual($cols, Width::of($row));
        }
    }

    public function testTheBoxWidensForLongOptionsAndStaysCompactForAShortQuestion(): void
    {
        self::assertSame(128 + 6, $this->boxWidth($this->asking(self::QUESTION, self::OPTIONS, 160, 40)));
        self::assertSame(140 + 6, $this->boxWidth($this->asking(self::QUESTION, self::OPTIONS, 250, 50)));
        self::assertSame(60 + 6, $this->boxWidth($this->asking('Proceed?', [], 250, 50)), 'a yes/no question is not a huge empty box');
    }

    public function testAQuestionTooTallForThePaneScrollsAndTheOptionsStayPut(): void
    {
        $chat = $this->asking(self::QUESTION, self::OPTIONS, 80, 20);
        $text = self::unboxed($this->box($chat));
        self::assertStringContainsString('↑/↓ or PgUp/PgDn to scroll', $text, 'the question says it scrolls');
        self::assertStringContainsString('lines 1–', $text);

        [$down] = $chat->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $down->permissionScroll());
        self::assertSame(PermissionPromptStage::Armed, $down->permissionStage(), 'scrolling never disarms');
        $scrolled = self::unboxed($this->box($down));
        self::assertStringContainsString('lines 2–', $scrolled);
        foreach (self::OPTIONS as $option) {
            self::assertStringContainsString($option, $scrolled, 'the options are pinned while the question scrolls');
        }

        // Scrolled to the end, the question's last words are reachable.
        $end = $chat;
        foreach (range(1, 20) as $_) {
            [$end] = $end->update(new KeyMsg(KeyType::PageDown));
        }
        self::assertStringContainsString('shrinks the transcript?', self::unboxed($this->box($end)));
    }

    /**
     * On a pane too short to pin the options and the footer together, the
     * whole form scrolls instead of dropping rows: every option must still
     * surface in some frame, with its number, its words, and the question.
     */
    public function testEveryOptionIsReachableByScrollingOnTinyPanes(): void
    {
        foreach ([[80, 8], [30, 12]] as [$cols, $rows]) {
            $chat = $this->asking(self::QUESTION, self::OPTIONS, $cols, $rows);
            $view = PermissionModal::view($chat, $chat->theme());
            self::assertNotNull($view, 'an AskUser question always owns the modal');
            $seen = self::contentRows($view->rows);

            foreach (range(1, $view->maxScroll) as $step) {
                [$chat] = $chat->update(new KeyMsg(KeyType::Down));
                $frame = PermissionModal::view($chat, $chat->theme());
                self::assertNotNull($frame);
                $content = self::contentRows($frame->rows, true);
                // One Down scrolls exactly one row: the frame's last content
                // row is the one that just slid into view. Frames landing on
                // a blank spacer row bring no new words, and skip harmlessly.
                if ($content !== []) {
                    $seen[] = $content[\count($content) - 1];
                }
            }
            $seen = (string) preg_replace('/\s+/u', ' ', implode(' ', $seen));

            foreach (self::OPTIONS as $index => $option) {
                self::assertStringContainsString(
                    ($index + 1) . '. ' . $option,
                    $seen,
                    'option ' . ($index + 1) . " is unreachable at {$cols}x{$rows}"
                );
            }
            self::assertStringContainsString('shrinks the transcript?', $seen, "the question's own words are reachable at {$cols}x{$rows}");
            self::assertStringContainsString('pick', $seen, "the footer is reachable at {$cols}x{$rows}");
        }
    }

    public function testTheFirstFrameOnANormalPaneAlreadyShowsTheFirstOption(): void
    {
        $text = self::unboxed($this->box($this->asking(self::QUESTION, self::OPTIONS, 80, 24)));

        self::assertStringContainsString('1. ' . self::OPTIONS[0], $text, 'no scroll key is needed to reach the first option');
    }

    public function testTheOptionsStayOnScreenWhileAnAnswerIsTyped(): void
    {
        [$writing] = $this->asking(self::QUESTION, self::OPTIONS, 100, 40)->update(new KeyMsg(KeyType::Char, 'r'));
        [$writing] = $writing->update(new KeyMsg(KeyType::Char, '2'));

        $text = self::unboxed($this->box($writing));
        self::assertStringContainsString('Your answer: 2', $text);
        foreach (self::OPTIONS as $option) {
            self::assertStringContainsString($option, $text);
        }
        self::assertStringContainsString('send this answer', $text);
    }

    public function testALongTypedAnswerKeepsItsNewestWordsInView(): void
    {
        [$writing] = $this->asking(self::QUESTION, self::OPTIONS, 100, 40)->update(new KeyMsg(KeyType::Char, 'r'));
        // Typed in one paste-sized burst: 1,500 characters, the last word
        // the one being checked.
        [$writing] = $writing->update(new KeyMsg(KeyType::Char, str_repeat('word ', 299) . 'ENDMARKER'));
        self::assertStringEndsWith('ENDMARKER', $writing->inputBuf, 'fixture: the whole answer is in the draft');

        $text = self::unboxed($this->box($writing));
        self::assertStringContainsString('ENDMARKER', $text, 'the end of the draft, where the typing is, stays on screen');
        self::assertStringContainsString('earlier lines', $text, 'the rows above it are counted, not silently gone');
        self::assertStringContainsString('send this answer', $text);
    }

    public function testAnElicitationsLongChoiceListIsDrawnWholeAndStaysAnswerable(): void
    {
        // The AskUser tool refuses more than six options, but an MCP
        // elicitation's enum rides the same ask uncapped.
        $options = array_map(static fn (int $i): string => "Region choice {$i}", range(1, 12));
        $chat = $this->asking('Pick a region?', $options, 100, 40);

        $text = self::unboxed($this->box($chat));
        foreach ($options as $index => $option) {
            self::assertStringContainsString(($index + 1) . '. ' . $option, $text, 'no option is dropped from the form');
        }
        self::assertStringContainsString('1–9 pick', $text, 'a digit picks the first nine');
        self::assertStringContainsString('10–12: press r and type the number', $text, 'the rest say how to answer them');

        [$picked] = $chat->update(new KeyMsg(KeyType::Char, '8'));
        self::assertNull($picked->pendingPermission(), 'a digit past six answers its option');
    }

    public function testSixOptionsAndAYesNoQuestionBothFit(): void
    {
        $six = array_map(static fn (int $i): string => "Choice number {$i} with a fairly long explanation of what it would do to the project", range(1, 6));
        $text = self::unboxed($this->box($this->asking('Which one?', $six, 80, 30)));
        foreach ($six as $index => $option) {
            self::assertStringContainsString(($index + 1) . '. ' . $option, $text);
        }
        self::assertStringContainsString('1–6', $text);

        $yesNo = self::unboxed($this->box($this->asking(str_repeat('Is this the right call for the long term? ', 12), [], 100, 40)));
        self::assertStringContainsString('y yes', $yesNo);
        self::assertStringContainsString('the long term?', $yesNo);
        self::assertStringNotContainsString('more lines', $yesNo, 'the whole question is shown, never cut to 8 rows');
    }

    public function testTheModelsTextIsShownVisiblyNotInterpreted(): void
    {
        $text = Ansi::strip($this->box($this->asking("Pick \x1b[2J one", ["red \x1b[31m", 'green'], 100, 40)));

        self::assertStringNotContainsString("\x1b[2J", $text);
        self::assertStringContainsString('^[[2J', $text);
        self::assertStringContainsString('^[[31m', $text);
    }

    public function testTheQuestionFormIsDrawnFromTheAnswerList(): void
    {
        $chat = $this->asking('Which store?', ['JSONL', 'SQLite'], 120, 40);

        self::assertSame(
            PermissionModal::view($chat, $chat->theme())?->rows,
            QuestionFormLayout::view($chat, $chat->theme())->rows,
            'an AskUser question is laid out as a form',
        );

        $answers = PermissionAnswers::for(PermissionPromptStage::Armed, AskUserTool::NAME, ['JSONL', 'SQLite']);
        self::assertContainsOnlyInstancesOf(PermissionAnswer::class, $answers);
        self::assertSame('1–2', $answers[0]->keys);
        $text = self::unboxed($this->box($chat));
        foreach ($answers as $answer) {
            self::assertStringContainsString($answer->keys . ' ' . $answer->text(), $text, 'every answer in the list is a footer segment');
        }
    }

    // ---- harness ----------------------------------------------------------

    /** @param list<string> $options */
    private function asking(string $question, array $options, int $cols, int $rows): Chat
    {
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(new EngineToolCall('call_q', AskUserTool::NAME, [
                'description' => AskUserTool::label($question),
                'question' => $question,
                'options' => $options,
            ]), HookResult::ask(AskUserTool::prompt($question, $options)), 'default'),
            static function (): void {
            },
        );
        self::assertNotNull($ask);
        $inbox = new \ArrayObject();
        $chat = (new Chat(
            history: [Message::user('go')],
            backend: new EchoBackend(),
            inFlight: true,
            generation: 1,
            liveToolEvents: $inbox,
        ))->withSize($cols, $rows);
        $inbox[] = [1, new PermissionAsked($ask)];
        [$chat] = $chat->update(new ToolEventPumpMsg());
        self::assertSame($ask, $chat->pendingPermission()?->pendingAsk, 'fixture: the modal must be up');

        return $chat;
    }

    private function box(Chat $chat): string
    {
        return PermissionModal::render($chat, $chat->theme());
    }

    private function boxWidth(Chat $chat): int
    {
        return Width::of(explode("\n", Ansi::strip($this->box($chat)))[0]);
    }

    /** The box's text with its border, padding and wrapping undone. */
    private static function unboxed(string $box): string
    {
        $rows = [];
        foreach (explode("\n", Ansi::strip($box)) as $row) {
            $rows[] = (string) preg_replace('/^[\s│╭╮╰╯─]+|[\s│╭╮╰╯─]+$/u', '', $row);
        }

        return (string) preg_replace('/\s+/u', ' ', implode(' ', $rows));
    }

    /**
     * The view's rows with the scroll hint and blanks taken out: what a
     * frame actually shows of the question itself. With $scrolled only the
     * rows above the hint: the ones below it are pinned.
     *
     * @param list<string> $rows
     *
     * @return list<string>
     */
    private static function contentRows(array $rows, bool $scrolled = false): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $plain = trim((string) preg_replace('/\x{1b}\[[0-9;]*m/u', '', $row));
            if (preg_match('~\d+–\d+(?: of |/)\d+~u', $plain) === 1) {
                if ($scrolled) {
                    break;
                }
                continue;
            }
            if ($plain === '') {
                continue;
            }
            $kept[] = $plain;
        }

        return $kept;
    }

    /**
     * The frame without color: every SGR sequence dropped and each row
     * right-trimmed, so the snapshot pins the layout the pane actually shows
     * rather than the palette that paints it.
     */
    private static function plainFrame(string $box): string
    {
        $rows = [];
        foreach (explode("\n", $box) as $row) {
            $rows[] = rtrim((string) preg_replace('/\x{1b}\[[0-9;]*m/u', '', $row));
        }

        return implode("\n", $rows);
    }

    /**
     * The small-pane layout is frozen as committed snapshots, not only
     * asserted property by property: CANDY_CODE_UPDATE_GOLDENS=1 rewrites
     * these three files; the default run fails closed against the committed
     * bytes, and a red diff shows the whole frame, like the prompt
     * snapshots' discipline.
     *
     * @return array<string,array{0:int,1:int}>
     */
    public static function goldenSizes(): array
    {
        return ['80x24' => [80, 24], '160x40' => [160, 40], '250x50' => [250, 50]];
    }

    #[DataProvider('goldenSizes')]
    public function testTheAskUserFormMatchesItsCommittedSnapshot(int $cols, int $rows): void
    {
        $plain = self::plainFrame($this->box($this->asking(self::QUESTION, self::OPTIONS, $cols, $rows)));
        $path = __DIR__ . '/golden/askuser-' . $cols . 'x' . $rows . '.txt';

        if (getenv('CANDY_CODE_UPDATE_GOLDENS') === '1') {
            $dir = \dirname($path);
            if (!\is_dir($dir)) {
                self::assertTrue(mkdir($dir, 0777, true), 'cannot create the golden directory');
            }
            self::assertGreaterThan(0, (int) file_put_contents($path, $plain . "\n"), 'cannot write the golden');

            return;
        }

        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            self::fail("Snapshot missing: {$path} - regenerate it with CANDY_CODE_UPDATE_GOLDENS=1. Actual frame:\n" . $plain . "\n(end)");
        }

        self::assertSame($bytes, $plain . "\n", 'the AskUser form at ' . $cols . 'x' . $rows . " drifted from tests/Renderer/golden/askuser-{$cols}x{$rows}.txt");
    }
}
