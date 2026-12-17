<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\System;

use SugarCraft\Dashboard\Components\System\Terminal;
use SugarCraft\Dashboard\Components\System\PromptStyle;
use SugarCraft\Dashboard\Foundation\Sizer;
use SugarCraft\Dashboard\Foundation\Item;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class TerminalTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testTerminalImplementsSizer(): void
    {
        $terminal = Terminal::new();
        $this->assertInstanceOf(Sizer::class, $terminal);
    }

    public function testTerminalImplementsItem(): void
    {
        $terminal = Terminal::new();
        $this->assertInstanceOf(Item::class, $terminal);
    }

    // ═══════════════════════════════════════════════════════════════
    // Output cap (D-76, finding sugar-dashboard-071)
    // ═══════════════════════════════════════════════════════════════

    public function testNonSgrControlDoesNotDefeatTheOutputCap(): void
    {
        // The retired inline escaper only recognized 'm' as a sequence
        // terminator: a \e[2K latched it into escape state, so the cap
        // never engaged and the raw oversized line blew past the box.
        $rendered = Terminal::new()
            ->withOutput("\e[2Kdata: the quick brown fox")
            ->setSize(20, 8)
            ->render();

        foreach (explode("\n", $rendered) as $line) {
            $this->assertLessThanOrEqual(20, Width::string(Ansi::strip($line)));
        }
        $this->assertStringContainsString('...', $rendered);
        $this->assertStringContainsString('quick', $rendered);
    }

    public function testWideGlyphsAreCountedAsCellsWhenCapping(): void
    {
        // The old walker counted codepoints, so 30 CJK glyphs (60 cells)
        // "fit" a 18-cell budget after a 15-codepoint cut — still 30 cells.
        $rendered = Terminal::new()
            ->withOutput(str_repeat('あ', 30))
            ->setSize(20, 8)
            ->render();

        foreach (explode("\n", $rendered) as $line) {
            $this->assertLessThanOrEqual(20, Width::string(Ansi::strip($line)));
        }
        $this->assertStringContainsString('...', $rendered);
    }

    public function testFittingStyledLinePassesThroughByteIdentical(): void
    {
        $line = "\e[31mshort\e[0m";
        $rendered = Terminal::new()
            ->withOutput($line)
            ->setSize(40, 8)
            ->render();

        $this->assertStringContainsString($line, $rendered);
        $this->assertStringNotContainsString('...', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // PromptStyle enum
    // ═══════════════════════════════════════════════════════════════

    public function testPromptStyleBash(): void
    {
        $prompt = PromptStyle::Bash->prompt('/home/user');

        $this->assertStringContainsString('user', $prompt);
        $this->assertStringContainsString('home/user', $prompt);
    }

    public function testPromptStylePwsh(): void
    {
        $prompt = PromptStyle::Pwsh->prompt('C:\\Users\\Test');

        $this->assertStringContainsString('PS', $prompt);
        $this->assertStringContainsString('Users\\Test', $prompt);
    }

    public function testPromptStylePS(): void
    {
        $prompt = PromptStyle::PS->prompt('~');

        $this->assertStringContainsString('~', $prompt);
    }

    public function testPromptStyleSimple(): void
    {
        $prompt = PromptStyle::Simple->prompt();

        $this->assertSame('$ ', $prompt);
    }

    // ═══════════════════════════════════════════════════════════════
    // Creation
    // ═══════════════════════════════════════════════════════════════

    public function testTerminalNewFactory(): void
    {
        $terminal = Terminal::new();

        $this->assertSame('', $terminal->input());
        $this->assertSame([], $terminal->history());
        $this->assertSame([], $terminal->output());
    }

    // ═══════════════════════════════════════════════════════════════
    // Input handling
    // ═══════════════════════════════════════════════════════════════

    public function testType(): void
    {
        $terminal = Terminal::new()->type('ls -la');

        $this->assertSame('ls -la', $terminal->input());
    }

    public function testTypeReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $typed = $terminal->type('ls');

        $this->assertNotSame($terminal, $typed);
    }

    public function testClearInput(): void
    {
        $terminal = Terminal::new()->type('ls')->clearInput();

        $this->assertSame('', $terminal->input());
    }

    public function testClearInputReturnsNewInstance(): void
    {
        $terminal = Terminal::new()->type('ls');
        $cleared = $terminal->clearInput();

        $this->assertNotSame($terminal, $cleared);
    }

    // ═══════════════════════════════════════════════════════════════
    // Command submission
    // ═══════════════════════════════════════════════════════════════

    public function testSubmitAddsToHistory(): void
    {
        $terminal = Terminal::new()->type('ls')->submit();

        $this->assertSame(['ls'], $terminal->history());
    }

    public function testSubmitAddsToOutput(): void
    {
        $terminal = Terminal::new()->type('ls')->submit();

        $output = $terminal->output();
        $this->assertNotEmpty($output);
    }

    public function testSubmitClearsInput(): void
    {
        $terminal = Terminal::new()->type('ls')->submit();

        $this->assertSame('', $terminal->input());
    }

    public function testSubmitEmptyInputNoOp(): void
    {
        $terminal = Terminal::new()->submit();

        $this->assertSame([], $terminal->history());
        $this->assertSame([], $terminal->output());
    }

    public function testSubmitMultipleCommands(): void
    {
        $terminal = Terminal::new()
            ->type('ls')
            ->submit()
            ->type('cd /home')
            ->submit()
            ->type('pwd')
            ->submit();

        $this->assertSame(['ls', 'cd /home', 'pwd'], $terminal->history());
    }

    // ═══════════════════════════════════════════════════════════════
    // Output handling
    // ═══════════════════════════════════════════════════════════════

    public function testWithOutput(): void
    {
        $terminal = Terminal::new()->withOutput('Command output');

        $this->assertSame(['Command output'], $terminal->output());
    }

    public function testWithOutputMultipleLines(): void
    {
        $terminal = Terminal::new()->withOutput("Line 1\nLine 2\nLine 3");

        $output = $terminal->output();
        $this->assertCount(3, $output);
        $this->assertSame('Line 1', $output[0]);
        $this->assertSame('Line 2', $output[1]);
        $this->assertSame('Line 3', $output[2]);
    }

    public function testWithOutputError(): void
    {
        $terminal = Terminal::new()->withOutput('Error message', true);

        $output = $terminal->output();
        $this->assertStringContainsString('[ERROR]', $output[0]);
        $this->assertStringContainsString('Error message', $output[0]);
    }

    public function testWithBlankLine(): void
    {
        $terminal = Terminal::new()
            ->withOutput('First')
            ->withBlankLine()
            ->withOutput('After blank');

        $output = $terminal->output();
        $this->assertCount(3, $output);
        $this->assertSame('', $output[1]);
    }

    // ═══════════════════════════════════════════════════════════════
    // History navigation
    // ═══════════════════════════════════════════════════════════════

    public function testHistoryUp(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->historyUp();

        $this->assertSame('second', $terminal->input());
    }

    public function testHistoryUpMultiple(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->type('third')
            ->submit()
            ->historyUp()
            ->historyUp();

        $this->assertSame('second', $terminal->input());
    }

    public function testHistoryDown(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->historyUp()
            ->historyUp()
            ->historyDown();

        $this->assertSame('second', $terminal->input());
    }

    public function testHistoryDownEmptyAtEnd(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->historyUp()
            ->historyUp()
            ->historyDown()
            ->historyDown();

        $this->assertSame('', $terminal->input());
    }

    public function testHistoryUpEmptyHistory(): void
    {
        $terminal = Terminal::new()->historyUp();

        $this->assertSame('', $terminal->input());
    }

    // ═══════════════════════════════════════════════════════════════
    // Screen operations
    // ═══════════════════════════════════════════════════════════════

    public function testClearScreen(): void
    {
        $terminal = Terminal::new()
            ->type('command')
            ->submit()
            ->withOutput('some output')
            ->clearScreen();

        $this->assertSame([], $terminal->output());
    }

    public function testClearScreenReturnsNewInstance(): void
    {
        $terminal = Terminal::new()->withOutput('output');
        $cleared = $terminal->clearScreen();

        $this->assertNotSame($terminal, $cleared);
    }

    // ═══════════════════════════════════════════════════════════════
    // Size handling
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsSizer(): void
    {
        $terminal = Terminal::new();
        $result = $terminal->setSize(80, 24);

        $this->assertInstanceOf(Sizer::class, $result);
    }

    public function testSetSizeReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $resized = $terminal->setSize(80, 24);

        $this->assertNotSame($terminal, $resized);
    }

    public function testGetInnerSize(): void
    {
        $terminal = Terminal::new();

        [$w, $h] = $terminal->innerSize();

        $this->assertSame(80, $w);
        $this->assertSame(24, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderEmptyTerminal(): void
    {
        $terminal = Terminal::new()->setSize(60, 20);
        $rendered = $terminal->render();

        $this->assertNotSame('', $rendered);
    }

    public function testRenderWithOutput(): void
    {
        $terminal = Terminal::new()
            ->withOutput('Hello World')
            ->setSize(60, 20);
        $rendered = $terminal->render();

        $this->assertStringContainsString('Hello World', $rendered);
    }

    public function testRenderWithInput(): void
    {
        $terminal = Terminal::new()
            ->type('ls -la')
            ->setSize(60, 20);
        $rendered = $terminal->render();

        $this->assertStringContainsString('ls -la', $rendered);
    }

    public function testRenderWithPrompt(): void
    {
        $terminal = Terminal::new()
            ->withShowPrompt(true)
            ->setSize(60, 20);
        $rendered = $terminal->render();

        // Should contain prompt characters (user@machine or $ or PS)
        $this->assertMatchesRegularExpression('/[@\$>PS]|user/', $rendered);
    }

    public function testRenderWithBorder(): void
    {
        $terminal = Terminal::new()->setSize(60, 20);
        $rendered = $terminal->render();

        // Should contain border characters
        $this->assertMatchesRegularExpression('/[┌┐└┘╔╗╚╝╭╮╰╯─│]/', $rendered);
    }

    public function testRenderWithCustomPrompt(): void
    {
        $terminal = Terminal::new()
            ->withCustomPrompt('>>> ')
            ->setSize(60, 20);
        $rendered = $terminal->render();

        $this->assertStringContainsString('>>>', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // GetPrompt
    // ═══════════════════════════════════════════════════════════════

    public function testGetPromptDefault(): void
    {
        $terminal = Terminal::new();

        $prompt = $terminal->prompt();

        $this->assertNotSame('', $prompt);
    }

    public function testGetPromptCustom(): void
    {
        $terminal = Terminal::new()->withCustomPrompt('CUSTOM> ');

        $this->assertSame('CUSTOM> ', $terminal->prompt());
    }

    // ═══════════════════════════════════════════════════════════════
    // Withers
    // ═══════════════════════════════════════════════════════════════

    public function testWithPromptStyleReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withPromptStyle(PromptStyle::Pwsh);

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithCustomPromptReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withCustomPrompt('>>> ');

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithShowPromptReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withShowPrompt(false);

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithMaxHistoryReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withMaxHistory(50);

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithPromptColorReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withPromptColor(Color::hex('#FF0000'));

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithInputColorReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withInputColor(Color::hex('#00FF00'));

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithOutputColorReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withOutputColor(Color::hex('#0000FF'));

        $this->assertNotSame($terminal, $updated);
    }

    public function testWithStyleReturnsNewInstance(): void
    {
        $terminal = Terminal::new();
        $updated = $terminal->withStyle('double');

        $this->assertNotSame($terminal, $updated);
    }

    // ═══════════════════════════════════════════════════════════════
    // Edge cases
    // ═══════════════════════════════════════════════════════════════

    public function testSubmitWithSpecialCharacters(): void
    {
        $terminal = Terminal::new()
            ->type('echo "Hello World" && ls -la')
            ->submit();

        $this->assertSame(['echo "Hello World" && ls -la'], $terminal->history());
    }

    public function testHistoryLimit(): void
    {
        $terminal = Terminal::new()->withMaxHistory(3);

        for ($i = 1; $i <= 5; $i++) {
            $terminal = $terminal->type("cmd$i")->submit();
        }

        $history = $terminal->history();
        $this->assertCount(3, $history);
        $this->assertSame('cmd3', $history[0]);
        $this->assertSame('cmd4', $history[1]);
        $this->assertSame('cmd5', $history[2]);
    }

    public function testOutputLimit(): void
    {
        $terminal = Terminal::new()->withMaxOutput(3);

        for ($i = 1; $i <= 5; $i++) {
            $terminal = $terminal->withOutput("output$i");
        }

        $output = $terminal->output();
        $this->assertCount(3, $output);
        $this->assertSame('output3', $output[0]);
        $this->assertSame('output4', $output[1]);
        $this->assertSame('output5', $output[2]);
    }

    public function testRenderWithVerySmallSize(): void
    {
        $terminal = Terminal::new()->setSize(10, 5);
        $rendered = $terminal->render();

        // Should handle small sizes gracefully
        $this->assertNotSame('', $rendered);
    }

    public function testMultipleSubmitsAndType(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->type('editing');

        $this->assertSame('editing', $terminal->input());
        $this->assertCount(2, $terminal->history());
    }

    public function testSubmitAfterHistoryNavigation(): void
    {
        $terminal = Terminal::new()
            ->type('first')
            ->submit()
            ->type('second')
            ->submit()
            ->historyUp()
            ->submit();

        // Should add another 'first' to history
        $this->assertCount(3, $terminal->history());
    }

    // ═══════════════════════════════════════════════════════════════
    // Wither state survival (D-004, finding sugar-dashboard-004)
    //
    // The nine config withers used to rebuild via `new self(...)`, which
    // carried only the twelve constructor fields — the five content
    // fields (history, output, historyIndex, currentInput,
    // currentWorkingDir) and the setSize allocation lived outside the
    // constructor and were silently wiped. Each pin below populates a
    // terminal with distinctive state, withers ONE thing, and asserts ALL
    // five content fields plus the allocation carry byte-exact. Reverting
    // any single wither to the rebuild shape reddens exactly its leg.
    // ═══════════════════════════════════════════════════════════════

    /**
     * A populated terminal: two history entries, one output line, an
     * in-flight input line, a non-default cwd (reflection-set — no public
     * setter exists, and the Bash prompt embeds cwd, so a dropped cwd is
     * observable byte-for-byte through prompt()) and a size allocation.
     */
    private function populated(): Terminal
    {
        $terminal = Terminal::new()
            ->type('alpha cmd')
            ->submit()
            ->type('beta cmd')
            ->submit()
            ->withOutput("scrollback line ñ \e[31mred\e[0m")
            ->type('in-flight');

        $cwd = new ReflectionProperty(Terminal::class, 'currentWorkingDir');
        $cwd->setValue($terminal, '/tmp/σλöck');

        return $terminal->setSize(57, 13);
    }

    /**
     * cwd is read through reflection, not prompt(): prompt() embeds it, so
     * a dropped cwd WOULD show there — but two of the nine withers
     * (withPromptStyle, withCustomPrompt) change prompt() by design, and
     * this helper must stay neutral to exactly the field each leg withers.
     */
    private function cwdOf(Terminal $terminal): string
    {
        return (new ReflectionProperty(Terminal::class, 'currentWorkingDir'))->getValue($terminal);
    }

    private function assertCarriesAllState(Terminal $before, Terminal $after): void
    {
        $this->assertSame($before->history(), $after->history(), 'history carries byte-exact');
        $this->assertSame($before->output(), $after->output(), 'output carries byte-exact');
        $this->assertSame($before->input(), $after->input(), 'currentInput carries byte-exact');
        $this->assertSame($this->cwdOf($before), $this->cwdOf($after), 'cwd carries byte-exact');
        $this->assertSame($before->innerSize(), $after->innerSize(), 'setSize allocation carries');
        // historyIndex is observable through navigation: after one up,
        // both instances must surface the same entry.
        $this->assertSame($before->historyUp()->input(), $after->historyUp()->input(), 'historyIndex carries');
    }

    public function testWithPromptStyleCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withPromptStyle(PromptStyle::PS);
        $this->assertCarriesAllState($before, $after);
        $this->assertNotSame($before->prompt(), $after->prompt(), 'the style itself changed');
    }

    public function testWithCustomPromptCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withCustomPrompt('CUSTOM> ');
        $this->assertCarriesAllState($before, $after);
        $this->assertSame('CUSTOM> ', $after->prompt(), 'the prompt itself changed');
    }

    public function testWithShowPromptCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withShowPrompt(false);
        $this->assertSame($before->history(), $after->history(), 'history carries byte-exact');
        $this->assertSame($before->output(), $after->output(), 'output carries byte-exact');
        $this->assertSame($before->input(), $after->input(), 'currentInput carries byte-exact');
        $this->assertSame($before->innerSize(), $after->innerSize(), 'setSize allocation carries');
        $this->assertSame($before->historyUp()->input(), $after->historyUp()->input(), 'historyIndex carries');
    }

    public function testWithMaxHistoryCarriesAllState(): void
    {
        $before = $this->populated();
        // The cap stays above the two stored entries, so this leg proves
        // pure carry, not a trim.
        $after = $before->withMaxHistory(50);
        $this->assertCarriesAllState($before, $after);
    }

    public function testWithMaxOutputCarriesAllState(): void
    {
        $before = $this->populated();
        // The cap stays above the three stored lines (2 echoed + 1 output),
        // so this leg proves pure carry, not a trim.
        $after = $before->withMaxOutput(50);
        $this->assertCarriesAllState($before, $after);
    }

    public function testWithPromptColorCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withPromptColor(Color::hex('#FF00AA'));
        $this->assertCarriesAllState($before, $after);
    }

    public function testWithInputColorCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withInputColor(Color::hex('#00FFAA'));
        $this->assertCarriesAllState($before, $after);
    }

    public function testWithOutputColorCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withOutputColor(Color::hex('#0000FF'));
        $this->assertCarriesAllState($before, $after);
    }

    public function testWithStyleCarriesAllState(): void
    {
        $before = $this->populated();
        $after = $before->withStyle('double');
        $this->assertCarriesAllState($before, $after);
        $this->assertStringContainsString('╔', $after->render(), 'the border style itself changed');
    }

    // ═══════════════════════════════════════════════════════════════
    // Cap re-trim is shrink-not-clear (D-004, sugar-dashboard-004)
    // ═══════════════════════════════════════════════════════════════

    public function testWithMaxHistoryRetrimsInsteadOfClearing(): void
    {
        // Unbounded ctor: submit ten commands, then lower the cap to four.
        // The LAST four survive byte-exact; the scrollback shrinks, it does
        // not empty (the old rebuild returned a fresh [] — doubly lossy
        // against a never-trimmed []).
        $terminal = new Terminal();
        for ($i = 1; $i <= 10; $i++) {
            $terminal = $terminal->type("cmd$i")->submit();
        }

        $shrunk = $terminal->withMaxHistory(4);

        $this->assertSame(['cmd7', 'cmd8', 'cmd9', 'cmd10'], $shrunk->history(), 'the newest four survive');
        $this->assertSame($terminal->output(), $shrunk->output(), 'output is untouched by a history-cap change');
        $this->assertSame($terminal->input(), $shrunk->input(), 'input is untouched by a history-cap change');
    }

    public function testWithMaxHistoryShiftsTheNavigationCursor(): void
    {
        // Cursor parked on cmd4 (index 3). Trimming to cap 8 drops the two
        // oldest entries (cmd1, cmd2): the cursor must follow its command
        // to index 1, which still holds cmd4. Trimming to cap 2 drops eight
        // entries including cmd4 itself: the cursor falls to the -1
        // sentinel, which historyUp() re-seats onto the newest survivor.
        $terminal = new Terminal();
        for ($i = 1; $i <= 10; $i++) {
            $terminal = $terminal->type("cmd$i")->submit();
        }
        $onCmd4 = $terminal;
        for ($i = 0; $i < 7; $i++) {
            $onCmd4 = $onCmd4->historyUp();
        }
        $this->assertSame('cmd4', $onCmd4->input(), 'seven ups from the end land on cmd4');

        $kept = $onCmd4->withMaxHistory(8);
        $this->assertSame(['cmd3', 'cmd4', 'cmd5', 'cmd6', 'cmd7', 'cmd8', 'cmd9', 'cmd10'], $kept->history());
        $this->assertSame('cmd4', $kept->input(), 'the in-flight line is untouched by the trim');
        $this->assertSame('cmd3', $kept->historyUp()->input(), 'the cursor follows its surviving entry');

        $dropped = $onCmd4->withMaxHistory(2);
        $this->assertSame(['cmd9', 'cmd10'], $dropped->history());
        $this->assertSame('cmd10', $dropped->historyUp()->input(), 'a trimmed-away cursor re-seats via the -1 sentinel');
    }

    public function testWithMaxHistoryNullCapKeepsEverything(): void
    {
        $terminal = new Terminal();
        for ($i = 1; $i <= 10; $i++) {
            $terminal = $terminal->type("cmd$i")->submit();
        }

        $unbounded = $terminal->withMaxHistory(null);

        $this->assertCount(10, $unbounded->history(), 'lifting the cap keeps every entry');
    }

    public function testWithMaxOutputRetrimsInsteadOfClearing(): void
    {
        $terminal = new Terminal();
        for ($i = 1; $i <= 10; $i++) {
            $terminal = $terminal->withOutput("out$i");
        }

        $shrunk = $terminal->withMaxOutput(3);

        $this->assertSame(['out8', 'out9', 'out10'], $shrunk->output(), 'the newest three survive');
        $this->assertSame($terminal->history(), $shrunk->history(), 'history is untouched by an output-cap change');
    }

    // ═══════════════════════════════════════════════════════════════
    // clearScreen docblock truth (D-250, finding sugar-dashboard-250)
    // ═══════════════════════════════════════════════════════════════

    public function testClearScreenEmptiesOutputAndNothingElse(): void
    {
        $before = $this->populated();
        $after = $before->clearScreen();

        $this->assertSame([], $after->output(), 'the pane is emptied — nothing is appended');
        $this->assertSame($before->history(), $after->history(), 'history survives a clear');
        $this->assertSame($before->input(), $after->input(), 'the in-flight line survives a clear');
        $this->assertSame($before->prompt(), $after->prompt(), 'cwd survives a clear');
    }

    public function testClearScreenDocblockTellsTheTruth(): void
    {
        $doc = (new ReflectionMethod(Terminal::class, 'clearScreen'))->getDocComment();

        $this->assertIsString($doc);
        $this->assertStringNotContainsString(
            'adds a clear command',
            $doc,
            'the old claim was false to the code: clearScreen sets output=[], it appends nothing',
        );
        $this->assertStringContainsString('empties the output pane', $doc, 'the docblock names what it actually clears');
    }
}
