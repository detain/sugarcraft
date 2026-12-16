<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\InputReader;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\PasteEndMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\PasteStartMsg;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Role;

/**
 * E704: bracketed paste end-to-end.
 *
 * The two enablement halves and every semantic the operator ruled on, pinned
 * at the level each one lives on: the `bracketedPaste` flag on the options the
 * binary launches with (without it the terminal never wraps a paste in the
 * `CSI 200~ … CSI 201~` envelope and every pasted line submits on its own);
 * the envelope's wire shape at `InputReader` (ONE paste message, newlines kept
 * inside it, escapes already stripped by the default sanitize); and the ingest
 * at `Chat::update()` — insert-at-caret, cursor at the end of the pasted text,
 * verbatim content, no submit, no pre-trim, and the user's own Enter after
 * that submitting the WHOLE draft as one message.
 *
 * The pre-E704 behaviour was a deliberate drop, pinned by identity in
 * {@see KeyHelpTest::testTheTwoRoutesAgreeOnEveryBlankAndNonBlankDraft()};
 * that pin is flipped there, and this file is what the flip points at.
 */
final class PasteIngestTest extends TestCase
{
    private function pasteBox(string $draft = '', int $cols = 100, int $rows = 30): Chat
    {
        return (new Chat(
            history: [],
            inputBuf: $draft,
            backend: new EchoBackend(),
        ))->withSize($cols, $rows);
    }

    /**
     * The frame with every SGR/OSC sequence stripped — what a row of the
     * input box LOOKS like once the cursor styling and borders' colours are
     * taken away, which is all a "does the draft paint on two rows" question
     * needs. (Named apart from InputWrapTest::plain(): the helper-drift guard
     * groups private helpers BY NAME across files.)
     */
    private function plainFrameOf(Chat $chat): string
    {
        $view = $chat->view();

        return (string) preg_replace(
            '/\e\[[0-9;?]*[a-zA-Z]|\e\][^\a\e]*(\a|\e\\\\)/',
            '',
            is_string($view) ? $view : $view->body,
        );
    }

    // ── enablement half one: the flag ────────────────────────────────────

    public function testTheProgramLaunchesWithBracketedPasteAskedFor(): void
    {
        $options = Chat::programOptions();

        $this->assertTrue(
            $options->bracketedPaste,
            'E704: without mode 2004 the terminal sends the paste as a byte burst and each Enter in it '
            . 'submits a line on its own — the whole bug this pins the door against',
        );
        $this->assertFalse(
            (new ProgramOptions())->bracketedPaste,
            'fixture: sugar-core defaults this OFF, so the line above is Chat opting IN, not inheriting',
        );
        $this->assertTrue($options->useAltScreen, 'fixture: the alt-screen the app has always asked for');
        $this->assertTrue(
            $options->sanitizePaste,
            'the default sanitize stays ON: paste payloads are escape/control-stripped at InputReader '
            . 'before Chat ever sees them — the ingest arm must not widen that',
        );
    }

    // ── enablement half two: the wire ────────────────────────────────────

    public function testOneBracketedEnvelopeDecodesToOnePasteMessage(): void
    {
        $msgs = (new InputReader())->parse("\x1b[200~line1\nline2\x1b[201~");

        $pastes = array_values(array_filter(
            $msgs,
            static fn (object $msg): bool => $msg instanceof PasteMsg,
        ));
        $this->assertCount(1, $pastes, 'the envelope is ONE message, not a message per line');
        $this->assertSame("line1\nline2", $pastes[0]->content, 'newlines survive inside the envelope');
        $this->assertSame(
            [],
            array_values(array_filter(
                $msgs,
                static fn (object $msg): bool => $msg instanceof KeyMsg,
            )),
            'and none of the envelope bytes, the newline included, decodes as a keystroke — which is '
            . 'exactly the per-line-submit burst the flag exists to prevent',
        );
        $this->assertInstanceOf(PasteStartMsg::class, $msgs[0], 'fixture: envelope shape on the wire');
        $this->assertInstanceOf(PasteEndMsg::class, $msgs[1]);
        $this->assertInstanceOf(PasteMsg::class, $msgs[2]);
    }

    public function testTheSanitizeIsTheBoundaryTheArmInsertsWhatItIsGiven(): void
    {
        $msgs = (new InputReader())->parse("\x1b[200~hi\x1b[7mred\x07!\x1b[201~");
        $paste = $msgs[2] ?? null;

        $this->assertInstanceOf(PasteMsg::class, $paste);
        $this->assertSame(
            'hired!',
            $paste->content,
            'the default-on sanitize stripped the escape and the BEL upstream — printable text survives',
        );

        [$after] = $this->pasteBox()->update($paste);
        $this->assertSame(
            'hired!',
            $after->inputBuf,
            'and update() inserts the payload VERBATIM — the arm adds no second strip and, symmetrically, '
            . 'no second licence: whatever the boundary decided is exactly what the draft gets',
        );
    }

    // ── the ingest arm ───────────────────────────────────────────────────

    public function testPasteIntoAnEmptyDraftComposesOneMultiRowDraftWithTheCaretAtTheEnd(): void
    {
        [$after] = $this->pasteBox()->update(new PasteMsg("line1\nline2"));

        $this->assertSame("line1\nline2", $after->inputBuf);
        $this->assertSame(11, $after->inputCursorOffset(), 'caret at the END of the pasted text');
        $this->assertSame(1, $after->input->line(), '…which for a two-row paste is row 1');
        $this->assertSame(5, $after->input->column(), '…at column 5 — the row-reset law every single edit follows');
        $this->assertSame([], $after->history, 'a paste alone sends nothing');
        $this->assertFalse($after->inFlight);
    }

    public function testThePastedDraftRendersAsGenuineTwoRowBoxContent(): void
    {
        [$after] = $this->pasteBox()->update(new PasteMsg("line1\nline2"));

        $rows = explode("\n", $this->plainFrameOf($after));

        $withLine1 = array_values(array_filter($rows, static fn (string $r): bool => str_contains($r, 'line1')));
        $withLine2 = array_values(array_filter($rows, static fn (string $r): bool => str_contains($r, 'line2')));
        $this->assertCount(1, $withLine1, 'the first pasted row paints on exactly one frame row');
        $this->assertCount(1, $withLine2, 'the second pasted row paints on its OWN frame row — the box grew');
        $this->assertNotSame($withLine1, $withLine2, 'and the two rows are distinct frame rows');
    }

    public function testTheEnterAfterAPasteSubmitsTheWholeDraftAsOneMessage(): void
    {
        $chat = $this->pasteBox();
        [$pasted] = $chat->update(new PasteMsg("line1\nline2"));
        [$submitted] = $pasted->update(new KeyMsg(KeyType::Enter));

        $users = array_values(array_filter(
            $submitted->history,
            static fn ($m): bool => $m->role === Role::User,
        ));
        $this->assertCount(1, $users, 'ONE history message for the whole two-line paste');
        $this->assertSame("line1\nline2", $users[0]->content);
        $this->assertSame('', $submitted->inputBuf, 'and the box emptied, as every submit does');
    }

    public function testAPasteWithATrailingEnterIsStillOneDraftAndOneSubmitTrimmedAsAlways(): void
    {
        $chat = $this->pasteBox();
        [$pasted] = $chat->update(new PasteMsg("line1\nline2\n"));

        $this->assertSame(
            "line1\nline2\n",
            $pasted->inputBuf,
            'verbatim: the trailing newline is the DRAFT\'s until submit() speaks — no pre-trim here',
        );

        [$submitted] = $pasted->update(new KeyMsg(KeyType::Enter));
        $users = array_values(array_filter(
            $submitted->history,
            static fn ($m): bool => $m->role === Role::User,
        ));
        $this->assertCount(1, $users, 'the paste submits ONCE, not once per line');
        $this->assertSame(
            "line1\nline2",
            $users[0]->content,
            'and submit()\'s existing trim eats the trailing newline — unchanged on the submit side',
        );
    }

    public function testAnEmptyPasteIsANoOp(): void
    {
        $chat = $this->pasteBox('why');
        [$after] = $chat->update(new PasteMsg(''));

        $this->assertSame('why', $after->inputBuf);
        $this->assertSame(3, $after->inputCursorOffset(), 'the caret did not move');
        $this->assertSame([], $after->history);
    }

    public function testAPasteIntoMidDraftInsertsAtTheCaretNotAtTheEnd(): void
    {
        $chat = $this->pasteBox('ab');
        [$moved] = $chat->update(new KeyMsg(KeyType::Left));
        [$after] = $moved->update(new PasteMsg('X'));

        $this->assertSame('aXb', $after->inputBuf);
        $this->assertSame(2, $after->inputCursorOffset(), 'caret sits just past the inserted text');
    }

    public function testAMultiRowPasteIntoAMultiRowDraftSplitsUnderTheCaret(): void
    {
        $chat = $this->pasteBox("ab\ncd");
        [$moved] = $chat->update(new KeyMsg(KeyType::Left));
        $this->assertSame(4, $moved->inputCursorOffset(), 'fixture: caret between c and d');

        [$after] = $moved->update(new PasteMsg("X\nY"));

        $this->assertSame("ab\ncX\nYd", $after->inputBuf);
        $this->assertSame(7, $after->inputCursorOffset(), 'end of the pasted text, not of the row it started in');
    }

    // ── the whole chain, bytes to history ────────────────────────────────

    public function testTheFullChainFromEnvelopeBytesToOneUserMessage(): void
    {
        $chat = $this->pasteBox();
        foreach ((new InputReader())->parse("\x1b[200~a\nb\x1b[201~") as $msg) {
            [$chat] = $chat->update($msg);
        }

        $this->assertSame("a\nb", $chat->inputBuf, 'Start/End markers dropped, payload ingested');

        [$submitted] = $chat->update(new KeyMsg(KeyType::Enter));
        $users = array_values(array_filter(
            $submitted->history,
            static fn ($m): bool => $m->role === Role::User,
        ));
        $this->assertCount(1, $users, 'the two-line paste reached history as ONE message');
        $this->assertSame("a\nb", $users[0]->content);
    }

    public function testTheIngestIsRepeatableWithNoStateBetweenRuns(): void
    {
        $once = $this->pasteBox();
        [$once] = $once->update(new PasteMsg("line1\nline2"));
        [$once] = $once->update(new KeyMsg(KeyType::Enter));

        $twice = $this->pasteBox();
        [$twice] = $twice->update(new PasteMsg("line1\nline2"));
        [$twice] = $twice->update(new KeyMsg(KeyType::Enter));

        $this->assertSame($once->inputBuf, $twice->inputBuf);
        $this->assertSame(
            array_map(static fn ($m): string => $m->role->name . '|' . $m->content, $once->history),
            array_map(static fn ($m): string => $m->role->name . '|' . $m->content, $twice->history),
        );
    }

    public function testACarriageReturnPasteNeverPaintsACarriageReturn(): void
    {
        // A user report: a pasted multi-line block ran "beyond the chat text
        // boundary and wrapped the screen". Terminals (and tmux's
        // paste-buffer) send a pasted newline as CR; kept in the draft, the
        // CR reached the terminal and every row after it was drawn from
        // column 0, over the sidebar. The editor now reads CR / CRLF as the
        // line break it is.
        $long = str_repeat('word ', 30);
        [$chat] = $this->pasteBox(cols: 60)->update(new PasteMsg("first {$long}\rsecond\r\nthird"));

        $this->assertSame("first {$long}\nsecond\nthird", $chat->inputBuf);

        $view = $chat->view();
        $body = is_string($view) ? $view : $view->body;
        $this->assertStringNotContainsString("\r", $body);
        foreach (explode("\n", $body) as $row) {
            $this->assertLessThanOrEqual(60, \SugarCraft\Core\Util\Width::string($row), 'no row wider than the pane');
        }
    }

    // =========================================================================
    // ISS-051: pastes beyond the thresholds collapse to a one-line chip in
    // the draft and expand again at every boundary that sends the text.
    // =========================================================================

    public function testABigPasteCollapsesToAChipInTheDraft(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));

        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        $this->assertSame('[Pasted text #1 +300 lines]', $chat->inputBuf);
        $this->assertSame($payload, $chat->expandPasteChips($chat->inputBuf), 'the payload is filed, not lost');
    }

    public function testAPasteJustUnderBothThresholdsStaysVerbatim(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "l{$i}", range(1, Chat::PASTE_COLLAPSE_LINES)));
        $this->assertLessThanOrEqual(Chat::PASTE_COLLAPSE_BYTES, strlen($payload));

        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        $this->assertSame($payload, $chat->inputBuf);
    }

    public function testASingleLineOverTheByteThresholdStillCollapses(): void
    {
        $payload = str_repeat('x', Chat::PASTE_COLLAPSE_BYTES + 1);

        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        $this->assertSame('[Pasted text #1 +1 lines]', $chat->inputBuf);
    }

    public function testTheEnterAfterAChippedPasteSubmitsTheWholePayload(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "p{$i}", range(1, 40)));
        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        [$submitted] = $chat->update(new KeyMsg(KeyType::Enter));

        $users = array_values(array_filter($submitted->history, static fn ($m): bool => $m->role === Role::User));
        $this->assertCount(1, $users, 'one message, exactly as the verbatim path sends it');
        $this->assertSame($payload, $users[0]->content, 'the model sees the paste, never the marker');
        $this->assertSame('', $submitted->inputBuf);
    }

    public function testTwoChipsInOneDraftCarryTheirOwnPayloadsInOrder(): void
    {
        $first = implode("\n", array_map(static fn (int $i): string => "a{$i}", range(1, 12)));
        $second = implode("\n", array_map(static fn (int $i): string => "b{$i}", range(1, 13)));

        [$chat] = $this->pasteBox()->update(new PasteMsg($first));
        [$chat] = $chat->update(new PasteMsg($second));

        $this->assertSame(
            '[Pasted text #1 +12 lines][Pasted text #2 +13 lines]',
            $chat->inputBuf,
            'the second chip is numbered distinctly and lands at the caret, after the first',
        );
        $this->assertSame($first . $second, $chat->expandPasteChips($chat->inputBuf));
    }

    public function testAHandTypedChipTextWithNoChipFiledSurvivesLiterally(): void
    {
        [$submitted] = $this->pasteBox(draft: '[Pasted text #9 +1 lines]')->update(new KeyMsg(KeyType::Enter));

        $users = array_values(array_filter($submitted->history, static fn ($m): bool => $m->role === Role::User));
        $this->assertSame('[Pasted text #9 +1 lines]', $users[0]->content, 'typing the marker is typing text');
    }

    public function testTheChipPaintsOneRowOfBoxNotThreeHundred(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));
        [$chat] = $this->pasteBox(cols: 80, rows: 24)->update(new PasteMsg($payload));

        $plain = (string) preg_replace(
            '/\e\[[0-9;?]*[a-zA-Z]|\e\][^\a\e]*(\a|\e\\\\)/',
            '',
            is_string($view = $chat->view()) ? $view : $view->body,
        );

        $this->assertStringContainsString('[Pasted text #1 +300 lines]', $plain, 'the chip is what the user sees');
        $this->assertLessThan(30, count(explode("\n", $plain)), 'and the frame is a frame, not a paste dump');
    }

    // =========================================================================
    // C-paste: a terminal delivers a pasted newline as CR. The chip route
    // must read it as the line break it is, exactly as the verbatim route's
    // TextArea::insertString() does, or every LF-counting reader downstream
    // sees one giant line.
    // =========================================================================

    public function testAChippedCarriageReturnPasteCountsItsRealLinesAndFilesLf(): void
    {
        $payload = implode("\r", array_map(static fn (int $i): string => "carriage line {$i}", range(1, 300)));
        $this->assertGreaterThan(Chat::PASTE_COLLAPSE_BYTES, strlen($payload), 'fixture: over the byte threshold too');

        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        $this->assertSame('[Pasted text #1 +300 lines]', $chat->inputBuf, 'the label counts CR-delimited lines');
        $expanded = $chat->expandPasteChips($chat->inputBuf);
        $this->assertStringNotContainsString("\r", $expanded, 'the filed payload is LF-only');
        $this->assertSame(str_replace("\r", "\n", $payload), $expanded);
    }

    public function testASmallCarriageReturnPasteCollapsesOnTheLineThreshold(): void
    {
        $payload = implode("\r", array_map(static fn (int $i): string => "r{$i}", range(1, Chat::PASTE_COLLAPSE_LINES + 2)));
        $this->assertLessThan(Chat::PASTE_COLLAPSE_BYTES, strlen($payload), 'fixture: only the line threshold can fire');

        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        $this->assertSame('[Pasted text #1 +12 lines]', $chat->inputBuf);
    }

    /**
     * The exact report, end to end: a >2 KB CR-delimited markdown prompt
     * opening `# `, delivered as bracketed-paste bytes in 4096-byte reads
     * with the last read splitting `ESC[201~`, through the real parser into
     * the chat. Enter must dispatch a turn, and the next keystroke must land
     * in an EMPTY box — not on the end of the restored paste.
     */
    public function testTheReportedPasteThroughTheParserSendsATurnAndLeavesTheBoxClear(): void
    {
        $body = '# EXECUTE THE PLAN' . "\r" . implode("\r", array_map(static fn (int $i): string => "step {$i}: do the thing carefully", range(1, 200)));
        $bytes = "\x1b[200~" . $body . "\x1b[201~";
        $head = substr($bytes, 0, -4);
        $this->assertStringEndsWith("\x1b[", $head, 'fixture: the last read splits the end marker');
        $reads = [...str_split($head, 4096), substr($bytes, -4)];
        $this->assertGreaterThan(2, count($reads));

        $reader = new InputReader();
        $chat = $this->pasteBox();
        foreach ($reads as $read) {
            foreach ($reader->parse($read) as $msg) {
                [$chat] = $chat->update($msg);
            }
        }
        $this->assertSame('[Pasted text #1 +201 lines]', $chat->inputBuf, 'one paste, filed under one chip');

        [$sent, $cmd] = $chat->update(new KeyMsg(KeyType::Enter));
        $this->assertNotNull($cmd, 'a turn is dispatched');
        $this->assertTrue($sent->inFlight);
        $users = array_values(array_filter($sent->history, static fn ($m): bool => $m->role === Role::User && !$m->uiOnly));
        $this->assertCount(1, $users);
        $this->assertSame(str_replace("\r", "\n", $body), $users[0]->content, 'the model gets the paste, LF-delimited');

        [$typed] = $sent->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame('x', $typed->inputBuf, 'the next keystroke starts a fresh draft');
    }

    // =========================================================================
    // CC-QA-5: chip detection at expansion is STRUCTURAL — located by the
    // bracketed '#N' id and the '+' count tail, not by byte-exact rendered
    // text. One spliced character (the review's repro: caret edits inside the
    // chip) or a width rewrap used to un-detect the chip, and the payload
    // then survived as a literal marker into the transcript and store.
    // =========================================================================

    public function testAPasteSurvivesATypedCharacterSplicedIntoTheChip(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));
        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        // The review's exact repro: End, ten Rights (clamped), ten Lefts stop
        // the caret between '#1' and ' +300', and one typed 'Z' lands there.
        $broken = str_replace('#1 ', '#1Z ', $chat->inputBuf);
        $this->assertSame('[Pasted text #1Z +300 lines]', $broken, 'the spliced shape the repro submits');

        $this->assertSame($payload, $chat->expandPasteChips($broken), 'the chip is still recognized, the payload still sent');
    }

    public function testAPasteSurvivesAWidthRewrapOfTheChip(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));
        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        // Same chip, one space traded for a line break — the shape a rewrap
        // of the placeholder produces between paint and submit.
        $rewrapped = str_replace(' +300', "\n+300", $chat->inputBuf);

        $this->assertSame($payload, $chat->expandPasteChips($rewrapped), 'a rewrapped chip still expands');
    }

    public function testATokenizedChipShapeExpandsFromTheNumberAlone(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));
        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        // The forward-compatible shape the pending LANG REQUEST proposes (a
        // per-chip token riding the template); the matcher must key on the
        // number alone so the strings lane can adopt it without a code edit.
        $this->assertSame($payload, $chat->expandPasteChips('[Pasted text #1:7f3a +300 lines]'));
    }

    public function testHandTypedBracketTextWithoutAFiledIdIsLeftAlone(): void
    {
        $payload = implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 300)));
        [$chat] = $this->pasteBox()->update(new PasteMsg($payload));

        // Chip #1 is filed. Text with a hash-number but no chip tail, and a
        // chip-tail shape for an id nobody filed, are prose — they ride on.
        $this->assertSame('[look at #1]', $chat->expandPasteChips('[look at #1]'));
        $this->assertSame('[issue #3 +1]', $chat->expandPasteChips('[issue #3 +1]'));
    }
}
