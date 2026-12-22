<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\Transcript\StepNarration;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * A finished run of thoughts and tool calls is painted as ONE summary row
 * (`▸ 💭 3 thoughts, 🔧 5 tool calls (Bash ×3, Read ×2), ✗ 1 error`); model
 * prose separates the runs (including the prose an engine turn keeps on its
 * hidden step records), still-running calls stay visible below it, and the
 * existing expansion map (click, Ctrl+O) opens it.
 *
 * @internal
 */
final class ActivityGroupRowTest extends TestCase
{
    protected function setUp(): void
    {
        Renderer::setAgentView(null);
        Renderer::scanner()->clear();
    }

    protected function tearDown(): void
    {
        Renderer::setAgentView(null);
        Renderer::scanner()->clear();
        SessionSettings::reset();
        UiSettings::forget();
    }

    /** @param list<Message> $history */
    private static function chat(array $history, int $cols = 140): Chat
    {
        return new Chat(history: $history, backend: new EchoBackend(), cols: $cols, rows: 60);
    }

    private static function call(string $name, string $id, string $out = 'OUTPUT-BODY'): Message
    {
        return Message::assistant('')->withToolResults([ToolResult::ok($name, $out, $id)]);
    }

    private static function plain(string $frame): string
    {
        return Ansi::strip($frame);
    }

    /** @return list<Message> */
    private static function busyRun(): array
    {
        return [
            Message::user('fix it'),
            Message::assistant('', null, 'look first'),
            self::call('Bash', 'c1'),
            self::call('Read', 'c2'),
            Message::assistant('', null, 'then run it'),
            self::call('Bash', 'c3'),
            self::call('Bash', 'c4'),
            self::call('Read', 'c5'),
            Message::assistant('', null, 'one more look'),
            Message::assistant('')->withToolResults([ToolResult::error('Bash', 'exit 2', 'c6')]),
        ];
    }

    public function testACollapsedRunIsOneSummaryRowWithItsCounts(): void
    {
        $frame = self::plain(Renderer::render(self::chat(self::busyRun())));

        self::assertStringContainsString('▸ 💭 3 thoughts, 🔧 6 tool calls (Bash ×4, Read ×2), ✗ 1 error', $frame);
        self::assertStringNotContainsString('🔧 tool:', $frame, 'no member row is painted while folded');
        self::assertStringNotContainsString('Thought', $frame);
        self::assertStringContainsString('click or ctrl+o to expand', $frame, 'the group is the Ctrl+O target, so it advertises the chord');
    }

    public function testModelProseSeparatesTwoRuns(): void
    {
        $frame = self::plain(Renderer::render(self::chat([
            self::call('Grep', 'a1'),
            self::call('Grep', 'a2'),
            Message::assistant('I found the call site.'),
            self::call('Edit', 'b1'),
            self::call('Edit', 'b2'),
        ])));

        self::assertStringContainsString('🔧 2 tool calls (Grep ×2)', $frame);
        self::assertStringContainsString('I found the call site.', $frame);
        self::assertStringContainsString('🔧 2 tool calls (Edit ×2)', $frame);
        self::assertLessThan(strpos($frame, 'Edit ×2'), strpos($frame, 'I found the call site.'));
    }

    public function testALoneCallKeepsItsOwnRow(): void
    {
        $frame = self::plain(Renderer::render(self::chat([Message::user('x'), self::call('Grep', 'solo')])));

        self::assertStringContainsString('🔧 tool: Grep', $frame);
        self::assertStringNotContainsString('tool calls', $frame);
        self::assertStringNotContainsString('1 tool call', $frame);
    }

    public function testTheTopThreeNamesAreListedThenTheRestCounted(): void
    {
        $history = [];
        foreach (['Bash', 'Bash', 'Read', 'Edit', 'Grep', 'Glob'] as $i => $name) {
            $history[] = self::call($name, 'k' . $i);
        }
        $frame = self::plain(Renderer::render(self::chat($history)));

        self::assertStringContainsString('🔧 6 tool calls (Bash ×2, Read, Edit, +2)', $frame);
    }

    public function testCallsThatNeverRanAreCountedApartFromErrors(): void
    {
        $frame = self::plain(Renderer::render(self::chat([
            Message::assistant('')->withToolResults([ToolResult::denied('Bash', DenialKind::Refused, 'no', 'd1')]),
            self::call('Read', 'd2'),
        ])));

        self::assertStringContainsString('🔧 2 tool calls (Bash, Read), ⊘ 1 not run', $frame);
        self::assertStringNotContainsString('error', $frame);
    }

    public function testAnOpenGroupPaintsItsMembersBelowTheHeader(): void
    {
        $chat = self::chat(self::busyRun())->toggleToolOutput('group.' . Renderer::thoughtKey('look first'));
        $frame = self::plain(Renderer::render($chat));

        self::assertStringContainsString('▾ 💭 3 thoughts', $frame);
        self::assertSame(6, substr_count($frame, '🔧 tool: '), 'every member row is back');
        self::assertSame(3, substr_count($frame, '💭 Thought'));
        self::assertStringNotContainsString('OUTPUT-BODY', $frame, 'opening the group does not open its members');
    }

    public function testRunningCallsStayVisibleBelowTheFoldedSummary(): void
    {
        $running = Message::toolRunning(new ToolCall('Bash', ['command' => 'make test'], 'live1'))->withReasoning('now test it');
        $frame = self::plain(Renderer::render(self::chat([
            self::call('Read', 'r1'),
            self::call('Read', 'r2'),
            $running,
        ])));

        self::assertStringContainsString('▸ 💭 1 thought, 🔧 2 tool calls (Read ×2) · ', $frame);
        self::assertStringContainsString('1 running', $frame);
        self::assertStringContainsString('make test', $frame, 'the running call is painted');
        self::assertStringNotContainsString('💭 Thought', $frame, 'its thought is counted in the summary, not repeated');
        self::assertLessThan(strpos($frame, 'make test'), strpos($frame, '2 tool calls'));
    }

    public function testTheSummaryIsOneRowAtEveryNarrowWidth(): void
    {
        foreach ([24, 30, 40, 60] as $cols) {
            $frame = Renderer::render(self::chat(self::busyRun(), $cols));
            $rows = explode("\n", self::plain($frame));
            $heads = array_values(array_filter($rows, static fn (string $r): bool => str_contains($r, '▸ ')));
            self::assertCount(1, $heads, "one summary row at {$cols} cols");
            self::assertLessThanOrEqual($cols, Width::string($heads[0]), "never wider than the pane at {$cols} cols");
            self::assertStringContainsString('💭', $heads[0], 'the counts survive; the advice is cut first');
        }
    }

    public function testHostileToolNamesAreScrubbed(): void
    {
        $frame = Renderer::render(self::chat([
            self::call("evil\x1b]2;pwned\x07\u{E000}x", 'h1'),
            self::call("two\nlines", 'h2'),
        ]));

        self::assertStringNotContainsString("\x1b]2;", $frame);
        self::assertStringNotContainsString('pwned' . "\x07", $frame);
        self::assertStringContainsString('two lines', self::plain($frame), 'a line break in a name folds to one row');
    }

    public function testScreenReaderModeKeepsTheSummaryNarratable(): void
    {
        SessionSettings::apply(['screenReader' => true]);
        UiSettings::forget();

        $frame = self::plain(Renderer::render(self::chat(self::busyRun())));
        self::assertStringContainsString('▸ 💭 3 thoughts, 🔧 6 tool calls', $frame);
    }

    public function testVerboseOutputPaintsEveryRowAsBefore(): void
    {
        SessionSettings::apply(['expandToolOutput' => true]);
        UiSettings::forget();

        $frame = self::plain(Renderer::render(self::chat(self::busyRun())));
        self::assertStringNotContainsString('tool calls', $frame);
        self::assertSame(6, substr_count($frame, '🔧 tool: '));
    }

    public function testCtrlOOpensTheNewestGroupThenWorksPerRowInsideIt(): void
    {
        $chat = self::chat([
            self::call('Grep', 'a1'),
            self::call('Grep', 'a2'),
            Message::assistant('Next part.'),
            self::call('Edit', 'b1'),
            self::call('Edit', 'b2'),
        ]);
        $ctrlO = new KeyMsg(KeyType::Char, 'o', ctrl: true);

        [$open] = $chat->update($ctrlO);
        self::assertTrue($open->isToolOutputExpanded('group.b1'), 'the newest group opens');
        self::assertFalse($open->isToolOutputExpanded('group.a1'), 'the older group stays folded');
        self::assertFalse($open->isToolOutputExpanded('b2'));

        [$row] = $open->update($ctrlO);
        self::assertTrue($row->isToolOutputExpanded('b2'), 'inside an open group Ctrl+O is the per-row newest again');
        self::assertTrue($row->isToolOutputExpanded('group.b1'));
    }

    public function testAnAgentViewTranscriptGroupsTheSameWay(): void
    {
        Renderer::setAgentView([
            'id' => 'run-1',
            'name' => 'explore',
            'state' => null,
            'rows' => [Message::user('task'), self::call('Glob', 'v1'), self::call('Read', 'v2')],
            'composer' => null,
            'to' => null,
            'outlook' => null,
            'attach' => null,
            'siblings' => [],
            'transcript' => true,
            'workflow' => null,
        ]);

        $frame = self::plain(Renderer::render(self::chat([Message::user('parent')])));
        self::assertStringContainsString('🔧 2 tool calls (Glob, Read)', $frame);
        self::assertStringNotContainsString('ctrl+o', $frame, 'the parent\'s Ctrl+O does not reach the view\'s rows');
    }

    private static function stepRecord(string $prose, string $stepId, string $thought, string ...$callIds): Message
    {
        return Message::assistant($prose, null, $thought)
            ->withToolCalls(array_map(static fn(string $id): ToolCall => new ToolCall('Write', [], $id), $callIds))
            ->withStepId($stepId)
            ->withUserVisible(false);
    }

    private static function stepResult(string $id, string $stepId): Message
    {
        return Message::assistant('File created: ' . $id)->withToolResults([ToolResult::ok('Write', 'File created: ' . $id, $id)])->withStepId($stepId);
    }

    /**
     * The history an engine turn leaves, built the way the app builds it:
     * the tool rows its live events drew (each with the thought that led to
     * it), folded with the turn's transcript by the settle. The model wrote
     * prose before its first and second steps, none before its third, then
     * a tool-free reply; or, $stopped, the step ceiling ended it after the
     * third step, whose prose comes back as the reply.
     *
     * @return list<Message>
     */
    private static function engineTurn(bool $stopped = false): array
    {
        $shown = [
            Message::user('write the files'),
            TranscriptProjector::resultRow(ToolResult::ok('Write', 'File created: w1', 'w1'), 'plan the config'),
            TranscriptProjector::resultRow(ToolResult::ok('Write', 'File created: w2', 'w2'), 'the first source'),
            TranscriptProjector::resultRow(ToolResult::ok('Write', 'File created: w3', 'w3'), 'the second source'),
        ];
        $rows = [
            self::stepRecord('First I will create the config file.', 's_e_1', 'plan the config', 'w1'),
            self::stepResult('w1', 's_e_1'),
            self::stepRecord('Config written. Now the two sources.', 's_e_2', 'the first source', 'w2'),
            self::stepResult('w2', 's_e_2'),
            self::stepRecord($stopped ? 'One more write.' : '', 's_e_3', 'the second source', 'w3'),
            self::stepResult('w3', 's_e_3'),
        ];
        $reply = $stopped
            ? Message::assistant('One more write.')->withTurnTranscript($rows)->withStepsTruncated(true)
            : Message::assistant('All three files are written.')->withStepId('s_e_4')->withTurnTranscript($rows);

        [$history, $settled] = StepNarration::settle($shown, $reply);

        return [...$history, $settled];
    }

    public function testAnEngineTurnPaintsItsProseBetweenTheGroupsItSplits(): void
    {
        $frame = self::plain(Renderer::render(self::chat(self::engineTurn())));

        $first = strpos($frame, 'First I will create the config file.');
        $lone = strpos($frame, '💭 1 thought, 🔧 1 tool call (Write)');
        $second = strpos($frame, 'Config written. Now the two sources.');
        $group = strpos($frame, '💭 2 thoughts, 🔧 2 tool calls (Write ×2)');
        $reply = strpos($frame, 'All three files are written.');
        self::assertNotFalse($first, 'the first step\'s prose is painted');
        self::assertNotFalse($second, 'the second step\'s prose is painted');
        self::assertNotFalse($group, 'the prose splits the run: only the last two calls fold');
        self::assertNotFalse($lone, 'the first step\'s thought and call fold on their own');
        self::assertTrue($first < $lone && $lone < $second && $second < $group && $group < $reply, 'prose, group, prose, group, reply');
        self::assertStringNotContainsString('💭 Thought', $frame, 'a narration is painted without the thought its tool row folds');
        self::assertSame(3, substr_count($frame, Lang::t('tui.chat.assistant_label') . "\n"), 'each narration and the reply wear the model\'s label');
    }

    public function testAnOpenGroupHoldsTheCallsAndTheProseStaysOutside(): void
    {
        $chat = self::chat(self::engineTurn())->toggleToolOutput('group.' . Renderer::thoughtKey('the first source'));
        $frame = self::plain(Renderer::render($chat));

        self::assertStringContainsString('click to collapse', $frame);
        self::assertSame(1, substr_count($frame, 'Config written. Now the two sources.'));
        self::assertLessThan(strpos($frame, 'click to collapse'), strpos($frame, 'Config written. Now the two sources.'), 'the prose sits above the group, not inside it');
        self::assertSame(2, substr_count($frame, '🔧 tool: Write'), 'the open group\'s two calls; the first group stays folded');
    }

    public function testVerboseOutputPaintsTheProseInline(): void
    {
        SessionSettings::apply(['expandToolOutput' => true]);
        UiSettings::forget();

        $frame = self::plain(Renderer::render(self::chat(self::engineTurn())));

        self::assertStringNotContainsString('tool calls', $frame);
        self::assertSame(1, substr_count($frame, 'First I will create the config file.'));
        self::assertSame(1, substr_count($frame, 'Config written. Now the two sources.'));
        self::assertLessThan(strpos($frame, 'File created: w2'), strpos($frame, 'Config written. Now the two sources.'));
        self::assertSame(3, substr_count($frame, '💭 Thought'), 'one thought per call: the narrations do not paint theirs again');
    }

    public function testAStoppedTurnPaintsItsLastStepsProseOnceAsTheModels(): void
    {
        $history = self::engineTurn(stopped: true);
        $frame = self::plain(Renderer::render(self::chat($history)));

        self::assertSame(1, substr_count($frame, 'One more write.'), 'the reply copy and the narration are one sentence');
        self::assertSame(1, substr_count($frame, 'Config written. Now the two sources.'));
        self::assertStringNotContainsString(Lang::t('tui.chat.local_label') . "\n", $frame, 'the model wrote the reply: it is not a local row');
    }
}
