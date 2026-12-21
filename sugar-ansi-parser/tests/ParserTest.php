<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use SugarCraft\AnsiParser\Parser\CsiHandler;
use SugarCraft\AnsiParser\Parser\DebugHandler;
use SugarCraft\AnsiParser\Parser\Handler;
use SugarCraft\AnsiParser\Parser\OscHandler;
use SugarCraft\AnsiParser\Parser\Parser;
use SugarCraft\AnsiParser\Parser\State;
use SugarCraft\AnsiParser\Tests\Support\CapableDispatchRecorder;
use PHPUnit\Framework\TestCase;

final class ParserTest extends TestCase
{
    public function testFeedParsesSgrSequence(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("hello\x1b[31mworld\x1b[0m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis, 'Expected at least one CSI dispatch');

        $sgr31 = array_filter($csis, static fn($e) =>
            $e['detail']['final'] === ord('m')
            && in_array(31, $e['detail']['params'], true)
        );
        $this->assertNotEmpty($sgr31, 'Expected sgr([31]) invocation');

        $sgrReset = array_filter($csis, static fn($e) =>
            $e['detail']['final'] === ord('m')
            && in_array(0, $e['detail']['params'], true)
        );
        $this->assertNotEmpty($sgrReset, 'Expected sgr([0]) reset');
    }

    public function testPartialInputResumesCorrectly(): void
    {
        $handler = new DebugHandler();
        $parser   = new Parser($handler);

        $parser->feed("\x1b[");
        $this->assertSame(1, $parser->currentState()->value);

        $parser->feed("31m");
        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('m'), $csis[0]['detail']['final']);
    }

    public function testUtf8RuneArrivesWhole(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xc3\xa9");

        $prints = $handler->filter('print');
        $this->assertCount(1, $prints, 'UTF-8 rune should arrive as a single printChar call');
        $this->assertSame("é", $prints[0]['detail']);
    }

    public function testResetClearsState(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[31mred");
        $parser->reset();

        $this->assertSame(0, $parser->currentState()->value);
    }

    public function testDiscardAbandonsInFlightStringsWithoutDispatch(): void
    {
        // sap-07 (finding 020): discard() is the anti-verb of reset().
        // NOTE the stream discipline: an ESC arriving INSIDE an in-flight
        // string dispatches it first (the fidelity contract), so each
        // in-flight leg gets its own parser — feeding `ESC P` after a bare
        // `ESC ]` OSC would legitimately deliver an oscDispatch before any
        // discard() ran.
        $oscHandler = new DebugHandler();
        $osc        = new Parser($oscHandler);
        $osc->feed("\x1b]0;half an osc");
        $osc->discard();
        $this->assertSame([], $oscHandler->filter('osc'), 'discard must not dispatch OSC');
        $this->assertSame(State::Ground, $osc->currentState());

        // The next sequence starts clean: no 'half an osc' bleed-through.
        $osc->feed("\x1b]1;fresh\x07");
        $log = $oscHandler->filter('osc');
        $this->assertCount(1, $log);
        $this->assertSame('1;fresh', $log[0]['detail']);

        $dcsHandler = new DebugHandler();
        $dcs        = new Parser($dcsHandler);
        $dcs->feed("\x1bPqhalf a dcs");
        $dcs->discard();
        $this->assertSame([], $dcsHandler->filter('dcs'), 'discard must not dispatch DCS');
        $this->assertSame(State::Ground, $dcs->currentState());
    }

    public function testResetKeepsItsFlushSemantics(): void
    {
        // Regression pin beside the discard() arms: reset() must STILL
        // dispatch the in-flight string (the documented flush-first law).
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]0;in flight");
        $parser->reset();

        $this->assertCount(1, $handler->filter('osc'), 'reset() flush semantics unchanged');
    }

    public function testIncompleteCsiAtEndDispatchesNothing(): void
    {
        // sap-16 (finding 019): flush() recovers STRING states only — an
        // in-flight CSI at end-of-stream is the documented lossy edge,
        // test-cited here. (Contrast arm below: a bare ESC/CsiParam tail
        // never dispatches, while an in-flight OSC does.)
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[1;2");
        $parser->flush();

        $this->assertSame([], $handler->filter('csi'), 'the unrecovered sequence dispatches nothing');
        $this->assertSame([], $handler->log, 'not even executes or prints may leak from the tail');
        $this->assertSame(State::Ground, $parser->currentState(), 'flush always lands in Ground');

        // The documented contrast: a string state IS recovered by flush().
        $stringEnd = new DebugHandler();
        $stringParser = new Parser($stringEnd);
        $stringParser->parseComplete("\x1b]0;x");
        $this->assertCount(1, $stringEnd->filter('osc'), 'string states keep their end-of-stream dispatch');
    }

    public function testDoubledEscapeNeitherCancelsNorCorruptsTheFollowingFinal(): void
    {
        // sap-16 (finding 019) re-pin of the (Escape, 0x1B) -> Clear -> Escape
        // anywhere edge: the second ESC re-enters Escape with cleared slots,
        // so `ESC ESC M` still dispatches escDispatch(ord('M')) exactly once.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b\x1bM");

        $escs = $handler->filter('esc');
        $this->assertCount(1, $escs);
        $this->assertSame(ord('M'), $escs[0]['detail']['final']);
        $this->assertSame(0, $escs[0]['detail']['intermediate']);
        $this->assertSame(State::Ground, $parser->currentState());
    }

    public function testDiscardAbandonsUtf8AssemblyWithoutEmission(): void
    {
        // Emission is a dispatch too: even $replaceMalformed mode must stay
        // silent under discard(), where flush()/reset() would print U+FFFD.
        $handler = new DebugHandler();
        $parser  = new Parser($handler, true);

        $parser->feed("b\xE4\xB8"); // 'b' then an incomplete 3-byte rune
        $parser->discard();

        $this->assertSame(
            ['b'],
            array_map(static fn(array $e): string => $e['detail'], $handler->filter('print')),
            'no partial-rune residue and no replacement char may surface',
        );
        $this->assertSame(State::Ground, $parser->currentState());

        // Contrast arm (documented behavior, unchanged): reset() under the
        // same flag DOES emit the replacement character.
        $flushed = new DebugHandler();
        $flushParser = new Parser($flushed, true);
        $flushParser->feed("c\xE4\xB8");
        $flushParser->reset();
        $this->assertSame(
            ['c', "\xEF\xBF\xBD"],
            array_map(static fn(array $e): string => $e['detail'], $flushed->filter('print')),
        );
    }

    public function testResetClearsStaleParams(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // Feed partial CSI with params
        $parser->feed("\x1b[31;5");
        $parser->reset();
        // Feed CSI final byte after reset — stale params must not leak
        $parser->feed("\x1b[m");

        $csis = $handler->filter('csi');
        // After reset, \x1b[m should dispatch with empty params ([]),
        // proving the old [31, 5] did not leak
        $this->assertNotEmpty($csis, 'Should have a CSI dispatch after reset');
        $this->assertSame([], $csis[count($csis) - 1]['detail']['params']);
    }

    public function testFlushDispatchesInFlightString(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Hello");
        $parser->flush();

        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs);
        $this->assertSame('2;Hello', $oscs[0]['detail']);
    }

    public function testExecuteC0ControlChars(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("a\x07b");

        $executes = $handler->filter('execute');
        $this->assertNotEmpty($executes, 'BEL (0x07) should produce an execute action');
    }

    public function testGroundStatePrintsPrintableAscii(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("ABC");

        $prints = $handler->filter('print');
        $this->assertCount(3, $prints);
        $this->assertSame('A', $prints[0]['detail']);
        $this->assertSame('B', $prints[1]['detail']);
        $this->assertSame('C', $prints[2]['detail']);
    }

    public function testGroundStateExecutesC0Controls(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x00\x01\x02"); // SOH, STX, ETX

        $executes = $handler->filter('execute');
        $this->assertCount(3, $executes);
    }

    public function testEscapeStateTransitions(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b"); // ESC

        $this->assertSame(State::Escape->value, $parser->currentState()->value);
    }

    public function testEscapeDispatchSequence(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1bD"); // IND (index)

        $esc = $handler->filter('esc');
        $this->assertNotEmpty($esc, 'ESC D should dispatch');
        $this->assertSame(ord('D'), $esc[0]['detail']['final']);
        $this->assertSame(0, $esc[0]['detail']['intermediate']);
    }

    public function testCsiEntryState(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b["); // ESC [

        $this->assertSame(State::CsiEntry->value, $parser->currentState()->value);
    }

    public function testCsiDispatchWithParams(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[1;2m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame([1, 2], $csis[0]['detail']['params']);
        $this->assertSame(ord('m'), $csis[0]['detail']['final']);
    }

    public function testCsiDispatchWithPrivateMarker(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[?25h");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('?'), $csis[0]['detail']['prefix']);
        $this->assertSame(25, $csis[0]['detail']['params'][0]);
        $this->assertSame(ord('h'), $csis[0]['detail']['final']);
    }

    public function testCsiDispatchCUU(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[3A");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('A'), $csis[0]['detail']['final']);
        $this->assertSame([3], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchCUD(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[5B");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('B'), $csis[0]['detail']['final']);
        $this->assertSame([5], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchCUF(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[2C");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('C'), $csis[0]['detail']['final']);
        $this->assertSame([2], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchCUB(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[4D");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('D'), $csis[0]['detail']['final']);
        $this->assertSame([4], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchCUP(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[10;20H");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('H'), $csis[0]['detail']['final']);
        $this->assertSame([10, 20], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchEraseDisplay(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[2J");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('J'), $csis[0]['detail']['final']);
        $this->assertSame([2], $csis[0]['detail']['params']);
    }

    public function testCsiDispatchEraseLine(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[K");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('K'), $csis[0]['detail']['final']);
    }

    public function testOscStringWithBelTerminator(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Hello World\x07");

        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs, 'OSC should be dispatched');
        $this->assertSame('2;Hello World', $oscs[0]['detail']);
    }

    public function testOscStringWithStTerminator(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Hello World\x1b\\");

        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs, 'OSC with ST terminator should be dispatched');
        $this->assertSame('2;Hello World', $oscs[0]['detail']);
    }

    public function testOscHyperlink(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]8;;https://example.com\x1b\\");

        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs);
        $this->assertSame('8;;https://example.com', $oscs[0]['detail']);
    }

    public function testDcsStringPassthrough(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1bP1;2;3mystring\x1b\\");

        $dcs = $handler->filter('dcs');
        $this->assertNotEmpty($dcs, 'DCS should be dispatched');
        $this->assertSame(ord('m'), $dcs[0]['detail']['final']);
        $this->assertSame([1, 2, 3], $dcs[0]['detail']['params']);
        $this->assertSame('ystring', $dcs[0]['detail']['data']);
    }

    public function testSosPmApcDispatch(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1bXtest string\x1b\\");

        $sos = $handler->filter('sos');
        $this->assertNotEmpty($sos, 'SOS should be dispatched');
        $this->assertSame('test string', $sos[0]['detail']);
    }

    public function testPmString(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b^pm string\x1b\\");

        $pm = $handler->filter('pm');
        $this->assertNotEmpty($pm);
        $this->assertSame('pm string', $pm[0]['detail']);
    }

    public function testApcString(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b_apc string\x1b\\");

        $apc = $handler->filter('apc');
        $this->assertNotEmpty($apc);
        $this->assertSame('apc string', $apc[0]['detail']);
    }

    public function testUtf8TwoByteSequence(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xc3\xa9");

        $prints = $handler->filter('print');
        $this->assertCount(1, $prints);
        $this->assertSame("é", $prints[0]['detail']);
    }

    public function testUtf8ThreeByteSequence(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xe2\x82\xac");

        $prints = $handler->filter('print');
        $this->assertCount(1, $prints);
        $this->assertSame("€", $prints[0]['detail']);
    }

    public function testUtf8FourByteSequence(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xf0\x9f\x98\x80");

        $prints = $handler->filter('print');
        $this->assertCount(1, $prints);
        $this->assertSame("😀", $prints[0]['detail']);
    }

    public function testUtf8InterleavedWithEscapes(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xc3\xa9\x1b[31m");

        $prints = $handler->filter('print');
        $csis = $handler->filter('csi');

        $this->assertCount(1, $prints, 'UTF-8 rune should arrive before escape');
        $this->assertNotEmpty($csis, 'SGR should be dispatched after UTF-8');
    }

    public function testPrematureStTerminatesOsc(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Hello\x1b\\");
        $parser->feed(" World");

        $oscs = $handler->filter('osc');
        $this->assertCount(1, $oscs, 'OSC should be dispatched once on ST');
        $this->assertSame('2;Hello', $oscs[0]['detail']);
    }

    public function testRunawayCsiAbortsOnOtherCsi(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b["); // enters CsiEntry
        $parser->feed("xxx"); // stays in CsiParam (no dispatch final byte)
        $parser->feed("\x1b["); // new CSI aborts the previous one

        $csis = $handler->filter('csi');
        // Should have only one CSI dispatch when the second CSI arrives
        // because "xxx" are not valid final bytes in CsiParam
        $this->assertCount(1, $csis, 'Runaway CSI should be aborted by new ESC [');
    }

    public function testEmbedded7BitC1EscapedForm(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[1m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame(ord('m'), $csis[0]['detail']['final']);
    }

    public function test8BitC1DirectForm(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x9b1m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis, '8-bit CSI (0x9B) should be treated same as ESC [');
        $this->assertSame(ord('m'), $csis[0]['detail']['final']);
    }

    public function testTabCharacterExecutes(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\t");

        $executes = $handler->filter('execute');
        $this->assertNotEmpty($executes, 'Tab (0x09) should produce an execute action');
    }

    public function testBackspaceExecutes(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x08");

        $executes = $handler->filter('execute');
        $this->assertNotEmpty($executes, 'Backspace (0x08) should produce an execute action');
    }

    public function testCsiWithSubparamSeparator(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[1:2:3m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        // ':' is a sub-parameter separator, params should be [1, 2, 3]
        $this->assertSame([1, 2, 3], $csis[0]['detail']['params']);
    }

    public function testFlushInGroundStateIsNoOp(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("hello");
        $parser->flush();

        $this->assertSame(State::Ground->value, $parser->currentState()->value);
        $prints = $handler->filter('print');
        $this->assertCount(5, $prints);
    }

    public function testFlushInOscStringDispatches(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Unterminated");
        $this->assertSame(State::OscString->value, $parser->currentState()->value);

        $parser->flush();

        $this->assertSame(State::Ground->value, $parser->currentState()->value);
        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs);
        $this->assertSame('2;Unterminated', $oscs[0]['detail']);
    }

    public function testC1DirectFormsAnywhereTransition(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("A\x9b1mB");

        $csis = $handler->filter('csi');
        $prints = $handler->filter('print');

        $this->assertCount(2, $prints, 'A and B should be printed');
        $this->assertNotEmpty($csis, '8-bit CSI should trigger CSI dispatch');
    }

    public function testAnywhereEscapeAbortsCsiAndEntersEscape(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[31m");
        $this->assertSame(State::Ground->value, $parser->currentState()->value);

        $parser->feed("\x1b"); // anywhere ESC
        $this->assertSame(State::Escape->value, $parser->currentState()->value);
    }

    public function testAnywhereCsiEntryFor8BitC1(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[31m\x9b1m");

        $csis = $handler->filter('csi');
        $this->assertCount(2, $csis);
    }

    public function testAnywhereOscStringFor8BitC1(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]2;Hello\x07\x9d1;2m");

        $oscs = $handler->filter('osc');
        $this->assertCount(1, $oscs, 'First OSC should be dispatched');
        $this->assertSame('2;Hello', $oscs[0]['detail']);
        // The second OSC (after 0x9D) is still in-flight and not dispatched
        // because there's no BEL/ST terminator
    }

    public function testUtf8InvalidContinuationDropsAndRetries(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xc3\xc3"); // two lead bytes, second drops first and enters Utf8

        $prints = $handler->filter('print');
        $this->assertCount(0, $prints, 'Incomplete UTF-8 is dropped on flush');
    }

    public function testUtf8IncompleteSequenceAtEndOfInput(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\xc3"); // only lead byte, no continuation

        $parser->flush();

        $prints = $handler->filter('print');
        $this->assertCount(0, $prints, 'Incomplete UTF-8 should be dropped on flush');
    }

    public function testCsiWithIntermediateBytes(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[1;2;3 X");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis, 'CSI with intermediates should dispatch');
        $this->assertSame(ord(' '), $csis[0]['detail']['intermediate']);
    }

    public function testDcsWithIntermediateBytes(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1bP1;2;3 X\x1b\\");

        $dcs = $handler->filter('dcs');
        $this->assertNotEmpty($dcs, 'DCS with intermediates should dispatch');
        $this->assertSame(ord(' '), $dcs[0]['detail']['intermediate']);
    }

    public function testDcsDigitAfterIntermediatesNeverForgesACommand(): void
    {
        // sap-04 (finding 014) behavioral pins. Before the row fix,
        // `ESC P / 1 payload ST` dispatched dcsDispatch(final=49) — the
        // digit forged into the command byte. Now the digit is ignored
        // in-state: the FIRST LEGAL FINAL (0x40-0x7E) wins, and a prelude
        // that never reaches one dispatches nothing at all.
        $handler = new DebugHandler();
        (new Parser($handler))->parseComplete("\x1bP/1payload\x9c");

        $dcs = $handler->filter('dcs');
        $this->assertCount(1, $dcs);
        $this->assertSame(ord('p'), $dcs[0]['detail']['final'], 'the digit must not become the command');
        $this->assertSame(ord('/'), $dcs[0]['detail']['intermediate']);
        $this->assertSame('ayload', $dcs[0]['detail']['data']);

        $abandoned = new DebugHandler();
        (new Parser($abandoned))->parseComplete("\x1bP/1\x9c");
        $this->assertSame([], $abandoned->filter('dcs'), 'a digit-only prelude must not forge any command');

        // The legal entry leg `ESC P <params> <final>` is untouched (the
        // annotation's verify requirement for start()'s OR-in).
        $legal = new DebugHandler();
        (new Parser($legal))->parseComplete("\x1bP1qdata\x1b\\");

        $legalDcs = $legal->filter('dcs');
        $this->assertCount(1, $legalDcs);
        $this->assertSame(ord('q'), $legalDcs[0]['detail']['final']);
        $this->assertSame([1], $legalDcs[0]['detail']['params']);
    }

    public function testUtf8LeadMidSequenceAbandonsIt(): void
    {
        // sap-05 (finding 015) behavioral pin of the DOCUMENTED outcome: an
        // in-flight UTF-8 lead is taken by the anywhere Utf8 edge — the rune
        // completes and prints, the CSI never dispatches, Ground resumes.
        // (DEC/xterm would continue collecting; parity here is with the
        // charmbracelet table, disclosed in the README machine section.)
        $handler = new DebugHandler();
        (new Parser($handler))->parseComplete("\x1b[1\xC3\xA9m");

        $this->assertSame([], $handler->filter('csi'), 'the abandoned sequence must not dispatch');
        $this->assertSame(
            ['é', 'm'],
            array_map(static fn(array $e): string => $e['detail'], $handler->filter('print')),
            'the whole rune first, then the post-abandonment byte prints normally',
        );
    }

    public function testCsiIntermediateDigitBandEchoesTailToGround(): void
    {
        // sap-05 (finding 003) behavioral pin of the inherited echo: after
        // the CI band drops the sequence, the remaining bytes are ordinary
        // Ground input — nothing dispatches, the tail prints.
        $handler = new DebugHandler();
        (new Parser($handler))->parseComplete("\x1b[ 5m");

        $this->assertSame([], $handler->filter('csi'), 'the dropped sequence must not dispatch');
        $this->assertSame(
            ['m'],
            array_map(static fn(array $e): string => $e['detail'], $handler->filter('print')),
            'the drop byte itself is consumed by the transition; only the tail echoes',
        );
    }

    public function testEmptyFirstParamDefaultsToOne(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b[;2m");

        $csis = $handler->filter('csi');
        $this->assertNotEmpty($csis);
        $this->assertSame([-1, 2], $csis[0]['detail']['params']);
    }

    public function testParseCompleteFlushesTrailingOsc(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // Unterminated OSC — parseComplete should still dispatch it
        $parser->parseComplete("\x1b]2;Title");

        $oscs = $handler->filter('osc');
        $this->assertCount(1, $oscs, 'Unterminated OSC should be dispatched on parseComplete');
        $this->assertSame('2;Title', $oscs[0]['detail']);
    }

    public function testCanceledOscDispatchesTruncatedThenReenteredOsc(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // CAN cancels the in-flight OSC, but fidelity says the truncated
        // payload dispatches first (a canceled string never vanishes);
        // the following C1 OSC then dispatches with ONLY its own payload.
        // The CAN byte is consumed as the terminator — no execute echo —
        // and nothing of "a" bleeds into "b".
        $parser->feed("\x1b]a\x18");
        $parser->feed("\x9db\x9c");

        $oscs = $handler->filter('osc');
        $this->assertCount(2, $oscs, 'Canceled OSC dispatches truncated, re-entered OSC dispatches after');
        $this->assertSame('a', $oscs[0]['detail'], 'Truncated payload must surface, not vanish');
        $this->assertSame('b', $oscs[1]['detail'], 'Canceled payload must not bleed');
        $this->assertSame([], $handler->filter('execute'), 'The CAN byte is consumed, never echoed');
    }

    /**
     * Every cross-type C1 introducer pair discards the
     * pending payload instead of bleeding it into the foreign sequence's
     * dispatch — an APC fragment arriving as OSC data is a title-injection
     * vector from untrusted peers. Same-type continuation stays pinned in
     * testC1ReintroducerPreservesStringPayload.
     *
     * @return array{string, string, string, string} [origin opener, introducer, foreign type, origin type]
     */
    public static function crossTypeIntroducerProvider(): iterable
    {
        yield 'sos -> osc' => ["\x1bX", "\x9d", 'osc', 'sos'];
        yield 'sos -> pm'  => ["\x1bX", "\x9e", 'pm', 'sos'];
        yield 'sos -> apc' => ["\x1bX", "\x9f", 'apc', 'sos'];
        yield 'pm -> sos'  => ["\x1b^", "\x98", 'sos', 'pm'];
        yield 'pm -> osc'  => ["\x1b^", "\x9d", 'osc', 'pm'];
        yield 'pm -> apc'  => ["\x1b^", "\x9f", 'apc', 'pm'];
        yield 'apc -> sos' => ["\x1b_", "\x98", 'sos', 'apc'];
        yield 'apc -> osc' => ["\x1b_", "\x9d", 'osc', 'apc'];
        yield 'apc -> pm'  => ["\x1b_", "\x9e", 'pm', 'apc'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('crossTypeIntroducerProvider')]
    public function testCrossTypeIntroducerDispatchesWithoutStalePayload(string $opener, string $introducer, string $foreign, string $origin): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // 'FRAG' collected in the origin sequence must NEVER reach any
        // dispatch; only the foreign sequence's own 'NEW' may.
        $parser->feed($opener . 'FRAG' . $introducer . 'NEW' . "\x9c");

        $events = $handler->filter($foreign);
        $this->assertCount(1, $events, "the foreign $foreign sequence should dispatch once");
        $this->assertSame('NEW', $events[0]['detail'], 'stale payload must not bleed across types');
        $this->assertCount(0, $handler->filter($origin), "the abandoned $origin sequence must not dispatch its fragment");
    }

    public function testOscAndDcsSwallowForeignIntroducersAsPayload(): void
    {
        // OSC/DCS parity (pre-existing, re-pinned by the C2 extension):
        // in OscString/DcsString the C1 introducers are Put bytes, so no
        // cross-type jump exists to leak at all.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]FRAG\x98NEW\x9c");
        $parser->feed("\x1bPqFRAG\x9dNEW\x9c");

        $oscs = $handler->filter('osc');
        $dcs  = $handler->filter('dcs');
        $this->assertCount(1, $oscs);
        $this->assertSame("FRAG\x98NEW", $oscs[0]['detail']);
        $this->assertCount(0, $handler->filter('sos'));
        $this->assertCount(1, $dcs);
        $this->assertSame("FRAG\x9dNEW", $dcs[0]['detail']['data']);
    }

    public function testCrossTypeIntroducerFromApcIntoOscIsTheProbeShape(): void
    {
        // Exact p8a probe: "\x1b_a\x9Db0;t\x07" used to dispatch
        // oscDispatch('ab0;t') — the APC fragment 'a' forged into the OSC
        // payload. Post-fix the OSC carries only 'b0;t'.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b_a\x9Db0;t\x07");

        $apcs = $handler->filter('apc');
        $oscs = $handler->filter('osc');
        $this->assertCount(1, $oscs);
        $this->assertSame('b0;t', $oscs[0]['detail']);
        // The abandoned APC fragment is discarded, not dispatched.
        $this->assertCount(0, $apcs, 'a canceled APC must not dispatch its stale fragment');
    }

    public function testRawUtf8InsideApcStaysInPayloadAndPrintsNothing(): void
    {
        // Before the Put-range extension the UTF-8 lead in
        // the anywhere table won over the narrow 0x20-0x7F Put, so the CJK
        // rune ESCAPED the sequence — printChar fired mid-string and the
        // bytes vanished from the dispatch.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b_a中b\x9c");

        $prints = $handler->filter('print');
        $this->assertCount(0, $prints, 'no byte of an APC payload may print');
        $apcs = $handler->filter('apc');
        $this->assertCount(1, $apcs);
        $this->assertSame("a中b", $apcs[0]['detail'], 'raw >=0x80 bytes stay in the payload');
    }

    public function testRawUtf8InsideSosAndPmStayInPayload(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1bXqé\x9c");
        $parser->feed("\x1b^r€\x9c");

        $this->assertCount(0, $handler->filter('print'));
        $sos = $handler->filter('sos');
        $pm  = $handler->filter('pm');
        $this->assertSame("qé", $sos[0]['detail']);
        $this->assertSame("r€", $pm[0]['detail']);
    }

    public function testHighRawByteInsideOscStillNeverEscapes(): void
    {
        // OSC already had the 0xFF extension — pin the neighbouring shape
        // so a future table edit cannot shrink OSC back into the defect.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]0;t中tle\x9c");

        $this->assertCount(0, $handler->filter('print'));
        $oscs = $handler->filter('osc');
        $this->assertSame("0;t中tle", $oscs[0]['detail']);
    }

    public function testC1ReintroducerPreservesStringPayload(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // The counterpart of the cancel-bleed pin above, guarding the fix
        // shape: a mid-string C1 re-introducer is NOT a cancellation — the
        // bytes collected before it ride through into the dispatch. A naive
        // start()-clears-buffer fix for the bleed regressed exactly this
        // (sugar-vterm pins the same payload-survival edge downstream).
        $parser->feed("\x1bXAB\x98CD\x9c");

        $sos = $handler->filter('sos');
        $this->assertCount(1, $sos, 'exactly one SOS dispatch expected');
        $this->assertSame('ABCD', $sos[0]['detail'], 'payload before the re-introducer must survive');
    }

    public function testEscAbortFromDcsStringClearsCollectedIntermediates(): void
    {
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        // ESC in DcsString dispatches the DCS and escapes to Escape, but the
        // table edge carries no Clear; the forced clear mirrors
        // charmbracelet/x/ansi Advance() so the aborting ESC \ reports a clean
        // intermediate. Before the fix ESC \ dispatched intermediate 47 ('/').
        $parser->feed("\x1bP1\x20/qXY\x1b\\");

        $escs = $handler->filter('esc');
        $this->assertNotEmpty($escs, 'ESC \\ (ST) should dispatch');
        $st = $escs[count($escs) - 1]['detail'];
        $this->assertSame(ord('\\'), $st['final']);
        $this->assertSame(0, $st['intermediate'], 'Aborted DCS intermediates must not bleed into the ESC dispatch');
    }

    public function testResetFlushesInFlightOscThenClearsToGround(): void
    {
        // reset() is NOT a silent clear — it delegates to flush(), so the
        // in-flight OSC payload dispatches first, then state and buffers
        // clear.
        $handler = new DebugHandler();
        $parser  = new Parser($handler);

        $parser->feed("\x1b]0;in-flight");
        $this->assertNotSame(State::Ground, $parser->currentState(), 'sanity: OSC is in flight');

        $parser->reset();

        $oscs = $handler->filter('osc');
        $this->assertNotEmpty($oscs, 'reset() must flush the in-flight OSC string');
        $this->assertSame('0;in-flight', $oscs[0]['detail'], 'the flush must carry the full collected payload');
        $this->assertSame(State::Ground, $parser->currentState(), 'reset() must land on Ground');

        // A post-reset sequence collects into a fresh buffer (the clear half
        // of the contract): this must dispatch exactly its own payload.
        $parser->feed("\x1b]2;after\x07");
        $oscs = $handler->filter('osc');
        $this->assertCount(2, $oscs, 'post-reset feed starts a clean string buffer');
        $this->assertSame('2;after', $oscs[1]['detail'], 'the new OSC must not inherit the flushed payload');
    }

    /**
     * sap-01 law pin: the per-byte advance() routes on raw int state/action
     * values, never hydrated enum cases (finding sugar-ansi-parser-001). The
     * int-vs-enum choice is invisible to dispatch logs (both paths are
     * behaviorally identical), so the only way to pin it is a source scan —
     * house precedent: sugar-spring SPR-13 pins hot/cold divergence the same
     * way. If a future refactor re-adds Action::from()/State::from() or an
     * in_array list scan inside advance(), the per-byte cost silently
     * returns; this test fails loudly instead.
     */
    public function testAdvanceBodyNeverHydratesEnumCasesOrScansLists(): void
    {
        $src = file_get_contents(__DIR__ . '/../src/Parser/Parser.php');
        $this->assertIsString($src);

        $start = strpos($src, 'private function advance(');
        $this->assertNotFalse($start, 'advance() must exist on the Parser');
        $end = strpos($src, "\n    private function perform(", $start);
        $this->assertNotFalse($end, 'perform() must follow advance() in the source');

        $body = substr($src, $start, $end - $start);
        $this->assertStringNotContainsString(
            'Action::from',
            $body,
            'advance() must route on raw int actions, not per-byte Action::from() hydrations',
        );
        $this->assertStringNotContainsString(
            'State::from',
            $body,
            'advance() must route on raw int states; State::from belongs at the currentState() boundary only',
        );
        $this->assertStringNotContainsString(
            'in_array(',
            $body,
            'string-state membership must stay the STRING_STATE_MASK bitmask, not a per-byte list scan',
        );
    }

    /**
     * sap-01 boundary pin: with the machine storing int state internally,
     * currentState() must still surface genuine State enum cases (identity
     * intact) across a hostile corpus that traverses every string state,
     * Utf8, and the C1/CAN edges.
     */
    public function testHostileCorpusStillSurfacesExactStateEnums(): void
    {
        $parser = new Parser(new DebugHandler());
        $corpus =
            "\x1b[1;2:3m"                 // CSI param/subparam dispatch leg
            . "\x1bP1;qabc\x18"           // DCS entry→param→string, CAN abort
            . "\x1b]0;t\xc3\xa9\x07"      // OSC with an in-payload rune (Put, not Utf8 escape)
            . "\x9e pm-payload\x9c"       // C1 PM introducer + ST
            . "\x1b_X sos/PM/APC edge \x1b\\" // ESC _ APC, ESC-backslash ST via Escape
            . "\xc3"                      // lone lead mid-Ground → Utf8
            . "\xa9\x1b\x1b[31m"          // completes é, then doubled ESC into CSI
            . "\xff\xfe";                 // invalid leads on the silent drop row
        $seen = [];
        foreach (str_split($corpus) as $byte) {
            $parser->feed($byte);
            $state = $parser->currentState();
            $this->assertInstanceOf(State::class, $state, 'currentState() must always return a State enum, never a raw int');
            $seen[$state->name] = true;
        }
        // Prove the pin exercised the int→enum boundary on many values (a
        // corpus that only ever sat in Ground would pin nothing):
        foreach (['DcsEntry', 'DcsParam', 'DcsString', 'OscString', 'PmString', 'ApcString', 'Utf8', 'CsiParam', 'Ground'] as $name) {
            $this->assertArrayHasKey($name, $seen, "corpus must traverse State::{$name}");
        }
    }

    /**
     * flush() dispatches an in-flight SOS/PM/APC payload exactly as the
     * terminator would — the end-of-stream leg of every ignored-group string
     * state, with the byte-exact accumulated payload. (Folded from the
     * retired CoverageMaximizerTest; DcsString's flush leg lives with the
     * sixel truncation pins in DcsTruncationTest, OscString's at
     * testFlushInOscStringDispatches.)
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('flushableIgnoredGroups')]
    public function testFlushDispatchesInFlightPayloadOfEveryIgnoredGroup(string $opener, string $payload, string $filterType): void
    {
        $handler = new DebugHandler();
        $parser = new Parser($handler);

        $parser->feed($opener . $payload);
        $parser->flush();

        $events = $handler->filter($filterType);
        $this->assertCount(1, $events, $filterType . ' should be dispatched on flush');
        $this->assertSame($payload, $events[0]['detail'], 'flushed payload is byte-exact');
    }

    /** @return array<string, array{string, string, string}> */
    public static function flushableIgnoredGroups(): array
    {
        return [
            'SOS' => ["\x1bX", 'sos data', 'sos'],
            'PM' => ["\x1b^", 'pm data', 'pm'],
            'APC' => ["\x1b_", 'apc data', 'apc'],
        ];
    }

    // ── Parser::forSinks() assembly helper (finding sugar-ansi-parser-010) ──

    public function testForSinksPlainShapeDispatchesThroughTheAdapter(): void
    {
        $csi = $this->createMock(CsiHandler::class);
        $osc = $this->createMock(OscHandler::class);
        $csi->expects($this->once())->method('sgr')->with($this->equalTo([31]));
        $csi->expects($this->once())->method('printable')->with('A');
        $osc->expects($this->once())->method('title')->with('t');

        Parser::forSinks($csi, $osc)->feed("\x1b[31mA\x1b]2;t\x07");
    }

    public function testForSinksWithFallbackBuildsTheWiredShape(): void
    {
        $csi = $this->createMock(CsiHandler::class);
        $osc = $this->createMock(OscHandler::class);
        $fallback = $this->createMock(Handler::class);
        // ESC M (RI) and the DCS payload are both sieve-unconsumed: a wired
        // adapter forwards them to the fallback. The DCS string is closed with
        // C1 ST so no extra ESC dispatch rides along on the escDispatch pin.
        $fallback->expects($this->once())->method('escDispatch')->with(ord('M'), 0);
        $fallback->expects($this->once())->method('dcsDispatch')
            ->with(ord('q'), $this->equalTo([1]), 0, 0, $this->equalTo('pl'));

        Parser::forSinks($csi, $osc, $fallback)->feed("\x1bM\x1bP1qpl\x9c");
    }

    public function testForSinksBridgesTheSubparamsPushToACapableFallback(): void
    {
        // The sink is the adapter, yet the flags still arrive: the adapter's
        // SubparamsAwareHandler bridge forwards the push to a capable
        // fallback — the leg sugar-vterm's RendererHandler composite depends
        // on to tell `CSI 4:3 m` (curly underline) from `CSI 4;3 m`.
        $csi = $this->createMock(CsiHandler::class);
        $csi->expects($this->once())->method('sgr')->with($this->equalTo([4, 3]));
        $osc = $this->createMock(OscHandler::class);
        $capable = new CapableDispatchRecorder();

        // `m` is mapped (routed to the csi side); `G` (HPA) is not, so the
        // recorder's timeline sees its push immediately before the fallback
        // dispatch the flags qualify.
        Parser::forSinks($csi, $osc, $capable)->feed("\x1b[4:3m\x1b[5G");

        $this->assertSame([[true, false], [false]], $capable->pushes);
        $this->assertSame(
            ['push:[true,false]', 'push:[false]', 'csi:G:[5]:0:0'],
            $capable->timeline,
            'the push must precede the dispatch it qualifies',
        );
    }

    public function testForSinksKeepsTheMaxStringBufferNamedArg(): void
    {
        $csi = $this->createMock(CsiHandler::class);
        $osc = $this->createMock(OscHandler::class);
        // The cap is live: it clips the raw accumulator, command prefix
        // included, so 3 bytes of "2;abcdef" leave "2;a" and the dispatched
        // title is the single 'a'. (The overflow latch itself belongs to the
        // dispatch window and is consumed there — the pull contract pinned in
        // ParserOverflowTest; the dispatched content is the post-window
        // proof.)
        $osc->expects($this->once())->method('title')->with($this->equalTo('a'));

        Parser::forSinks($csi, $osc, maxStringBuffer: 3)->feed("\x1b]2;abcdef\x07");
    }

    public function testForSinksRejectsAZeroStringBufferCap(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Parser::forSinks($this->createMock(CsiHandler::class), $this->createMock(OscHandler::class), maxStringBuffer: 0);
    }
}
