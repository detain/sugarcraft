<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiParser\AnsiTokenizer;
use SugarCraft\AnsiParser\Token;

/**
 * Behavior of the flat stream tokenizer. Cases port sugar-core's Util\Parser
 * suite (tests/Util/ParserTest.php in sugar-core). Util\Parser is not removed
 * until P1-14b, so until then both suites cover the same behavior. The cases
 * also add the edges that suite left unpinned (DEL, 8-bit C1 bytes, invalid CSI
 * finals, the flush contract, the held-bytes cap).
 */
final class AnsiTokenizerTest extends TestCase
{
    public function testNewReturnsAFreshInstance(): void
    {
        $this->assertNotSame(AnsiTokenizer::new(), AnsiTokenizer::new());
    }

    public function testPlainText(): void
    {
        $tokens = AnsiTokenizer::new()->parse('hello');
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame('hello', $tokens[0]->data);
    }

    public function testEmptyChunkYieldsNoTokens(): void
    {
        $this->assertSame([], AnsiTokenizer::new()->parse(''));
    }

    public function testControlBytesAreEmittedIndividually(): void
    {
        $tokens = AnsiTokenizer::new()->parse("a\nb\tc");
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame('a', $tokens[0]->data);
        $this->assertSame(Token::CONTROL, $tokens[1]->type);
        $this->assertSame("\n", $tokens[1]->data);
        $this->assertSame('b', $tokens[2]->data);
        $this->assertSame(Token::CONTROL, $tokens[3]->type);
        $this->assertSame("\t", $tokens[3]->data);
        $this->assertSame('c', $tokens[4]->data);
    }

    public function testDelIsAControlToken(): void
    {
        $tokens = AnsiTokenizer::new()->parse("x\x7fy");
        $this->assertSame(Token::CONTROL, $tokens[1]->type);
        $this->assertSame("\x7f", $tokens[1]->data);
    }

    public function testEightBitC1BytesAreTextNotSequences(): void
    {
        // 0x9B is the 8-bit CSI introducer; only the 7-bit ESC [ opens a sequence here.
        $tokens = AnsiTokenizer::new()->parse("\x9b31m");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame("\x9b31m", $tokens[0]->data);
    }

    public function testCsiBasic(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b[31m");
        $this->assertCount(1, $tokens);
        $t = $tokens[0];
        $this->assertSame(Token::CSI, $t->type);
        $this->assertSame('', $t->intermediate);
        $this->assertSame('31', $t->params);
        $this->assertSame('m', $t->final);
    }

    public function testCsiWithPrivateMarker(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b[?2026h");
        $this->assertCount(1, $tokens);
        $t = $tokens[0];
        $this->assertSame(Token::CSI, $t->type);
        $this->assertSame('?', $t->intermediate);
        $this->assertSame('2026', $t->params);
        $this->assertSame('h', $t->final);
    }

    public function testCsiWithMultipleParams(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b[1;2;3H");
        $this->assertSame('1;2;3', $tokens[0]->params);
        $this->assertSame([1, 2, 3], $tokens[0]->paramInts());
    }

    public function testCsiWithEmptyParam(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b[;5H");
        $this->assertSame([0, 5], $tokens[0]->paramInts());
    }

    public function testCsiWithIntermediate(): void
    {
        // DECRQM private mode 2026: "CSI ?2026$p"
        $tokens = AnsiTokenizer::new()->parse("\x1b[?2026\$p");
        $this->assertSame('?$', $tokens[0]->intermediate);
        $this->assertSame('2026', $tokens[0]->params);
        $this->assertSame('p', $tokens[0]->final);
    }

    public function testInvalidCsiFinalEmitsBareEscAndResynchronizes(): void
    {
        // 0x80 is above the 0x40-0x7E final range and is not an in-place
        // control, so the ESC [ pair is emitted as an ESC token and the byte
        // that follows is still seen as text. (A C0 such as 0x01 executes in
        // place instead, and the CSI stays open for its final.)
        $tokens = AnsiTokenizer::new()->parse("\x1b[\x80");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('[', $tokens[0]->data);
        $this->assertSame(Token::TEXT, $tokens[1]->type);
        $this->assertSame("\x80", $tokens[1]->data);
    }

    public function testDelInsideCsiIsIgnoredAndTheSequenceContinues(): void
    {
        // The VT500 CsiEntry, CsiParam and CsiIntermediate states ignore DEL,
        // so the SGR is dispatched intact and no DEL token is emitted.
        $tokens = AnsiTokenizer::new()->parse("\x1b[3\x7f1m");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('31', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);

        $tokens = AnsiTokenizer::new()->parse("\x1b[\x7f31m");
        $this->assertCount(1, $tokens);
        $this->assertSame('31', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);

        $tokens = AnsiTokenizer::new()->parse("\x1b[1\x7f;2m");
        $this->assertCount(1, $tokens);
        $this->assertSame('1;2', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);
    }

    public function testDelAfterEscIsIgnoredAndTheNextByteDispatches(): void
    {
        // The VT500 Escape state ignores DEL, so ESC DEL c is still ESC c.
        $tokens = AnsiTokenizer::new()->parse("\x1b\x7fc");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('c', $tokens[0]->data);
    }

    public function testCanAndSubEndAnOscBodyAndTheTextAfterThemSurfaces(): void
    {
        // Regression: CAN and SUB were body bytes in the string states, so the
        // text after them was swallowed into the OSC token.
        $tokens = AnsiTokenizer::new()->parse("\x1b]0;title\x18hello\x07");
        $this->assertCount(4, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('0;title', $tokens[0]->data);
        $this->assertSame('', $tokens[0]->terminator);
        $this->assertSame(Token::CONTROL, $tokens[1]->type);
        $this->assertSame("\x18", $tokens[1]->data);
        $this->assertSame(Token::TEXT, $tokens[2]->type);
        $this->assertSame('hello', $tokens[2]->data);
        $this->assertSame(Token::CONTROL, $tokens[3]->type);
        $this->assertSame("\x07", $tokens[3]->data);
    }

    public function testCanAndSubEndDcsApcSosAndPmBodies(): void
    {
        foreach (["\x1bPabc\x1ahello\x1b\\", "\x1b_abc\x18hello\x1b\\", "\x1bXabc\x1ahello\x1b\\", "\x1b^abc\x18hello\x1b\\"] as $input) {
            $tokens = AnsiTokenizer::new()->parse($input);
            $this->assertGreaterThanOrEqual(3, count($tokens), $input);
            $this->assertSame('', $tokens[0]->terminator, $input);
            $this->assertSame(Token::CONTROL, $tokens[1]->type, $input);
            $this->assertSame(Token::TEXT, $tokens[2]->type, $input);
            $this->assertSame('hello', $tokens[2]->data, $input);
        }
    }

    public function testOscWithBel(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b]0;hello\x07");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('0;hello', $tokens[0]->data);
        $this->assertSame("\x07", $tokens[0]->terminator);
    }

    public function testOscWithSt(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b]52;c;dGVzdA==\x1b\\");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('52;c;dGVzdA==', $tokens[0]->data);
        $this->assertSame("\x1b\\", $tokens[0]->terminator);
    }

    public function testNonStringTokensCarryNoTerminator(): void
    {
        foreach (AnsiTokenizer::new()->parse("ab\x1b[1m\x1b7\r") as $token) {
            $this->assertSame('', $token->terminator, $token->type);
        }
    }

    public function testDcs(): void
    {
        // XTVERSION reply: ESC P > | xterm(367) ESC \
        $tokens = AnsiTokenizer::new()->parse("\x1bP>|xterm(367)\x1b\\");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::DCS, $tokens[0]->type);
        $this->assertSame('>|xterm(367)', $tokens[0]->data);
    }

    public function testApc(): void
    {
        // CandyZone marker: ESC _ candyzone:S:foo ESC \ @rename-keep legacy wire token / historical log
        $tokens = AnsiTokenizer::new()->parse("\x1b_candyzone:S:foo\x1b\\");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::APC, $tokens[0]->type);
        $this->assertSame('candyzone:S:foo', $tokens[0]->data); // @rename-keep legacy wire token / historical log
    }

    public function testSosAndPmEnvelopes(): void
    {
        $sos = AnsiTokenizer::new()->parse("\x1bXabc\x1b\\");
        $this->assertSame(Token::SOS, $sos[0]->type);
        $this->assertSame('abc', $sos[0]->data);

        $pm = AnsiTokenizer::new()->parse("\x1b^msg\x07");
        $this->assertSame(Token::PM, $pm[0]->type);
        $this->assertSame('msg', $pm[0]->data);
        $this->assertSame("\x07", $pm[0]->terminator);
    }

    public function testShortEscSequence(): void
    {
        $tokens = AnsiTokenizer::new()->parse("\x1b7");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('7', $tokens[0]->data);
    }

    public function testMixedStream(): void
    {
        $tokens = AnsiTokenizer::new()->parse("hello\x1b[31mworld\x1b[0m\n");
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame('hello', $tokens[0]->data);
        $this->assertSame(Token::CSI, $tokens[1]->type);
        $this->assertSame('m', $tokens[1]->final);
        $this->assertSame(Token::TEXT, $tokens[2]->type);
        $this->assertSame('world', $tokens[2]->data);
        $this->assertSame(Token::CSI, $tokens[3]->type);
        $this->assertSame(Token::CONTROL, $tokens[4]->type);
    }

    public function testIncompleteCsiBuffersUntilNextCall(): void
    {
        $p = AnsiTokenizer::new();
        $tokens = $p->parse("a\x1b[3");
        $this->assertCount(1, $tokens);
        $this->assertSame('a', $tokens[0]->data);

        $tokens = $p->parse('1m');
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('31', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);
    }

    public function testLoneTrailingEscIsHeldForNextChunk(): void
    {
        $p = AnsiTokenizer::new();
        $this->assertSame([], $p->parse("\x1b"));
        $tokens = $p->parse('7');
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('7', $tokens[0]->data);
    }

    public function testIncompleteOscBuffers(): void
    {
        $p = AnsiTokenizer::new();
        $this->assertSame([], $p->parse("\x1b]0;tit"));
        $tokens = $p->parse("le\x07after");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('0;title', $tokens[0]->data);
        $this->assertSame('after', $tokens[1]->data);
    }

    public function testUnterminatedSequenceBeyondTheCapIsRecoveredAsText(): void
    {
        $p = AnsiTokenizer::new();
        // An OSC opener that never meets BEL or ST: buffered while the partial
        // fits MAX_PENDING_BYTES, recovered as text the moment the backlog would
        // outgrow it. This bounds the buffer, and the scan work per feed (see the
        // MAX_PENDING_BYTES docblock for what it does not bound).
        $prefix = "\x1b]0;" . str_repeat('x', AnsiTokenizer::MAX_PENDING_BYTES - 5);
        $this->assertSame([], $p->parse($prefix));   // within the cap: still buffered
        $tokens = $p->parse('yy');                   // pushes the backlog one past it
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame($prefix . 'yy', $tokens[0]->data);
        $this->assertSame([], $p->flush());          // nothing left buffered

        // Resynchronized: the next chunk parses normally.
        $tokens = $p->parse("\x1b[31m");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('m', $tokens[0]->final);
    }

    public function testShortPartialAfterALargeChunkIsStillHeld(): void
    {
        // The cap judges the held partial, not the whole buffer: a chunk
        // larger than MAX_PENDING_BYTES whose tail is a short unfinished CSI
        // must keep that tail for the next call, not emit it as text.
        $p = AnsiTokenizer::new();
        $backlog = str_repeat('a', AnsiTokenizer::MAX_PENDING_BYTES + 4464);
        $tokens = $p->parse($backlog . "\x1b[38;5;");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame($backlog, $tokens[0]->data);

        $tokens = $p->parse('196m');
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('38;5;196', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);
        $this->assertSame([], $p->flush());
    }

    public function testPendingBytesReportsTheHeldPartial(): void
    {
        $p = AnsiTokenizer::new();
        $this->assertSame(0, $p->pendingBytes());
        $p->parse("ab\x1b[38;5");
        $this->assertSame(6, $p->pendingBytes());
        $p->parse('m');
        $this->assertSame(0, $p->pendingBytes());
        $p->parse("\x1b[3");
        $p->flush();
        $this->assertSame(0, $p->pendingBytes());
    }

    public function testOscFedOneByteAtATimeMatchesSingleFeed(): void
    {
        // Both BEL and ST terminators, so every resume point sees a different
        // kind of byte. An ESC inside the body is not tested here: it aborts
        // the string (testEscInsideOscAbortsTheStringAndKeepsTheNextKey).
        $stream = "\x1b]0;tit\x07after\x1b]2;a\x1b\\end";
        $single = AnsiTokenizer::new()->parse($stream);
        $this->assertSame(
            [Token::OSC, Token::TEXT, Token::OSC, Token::TEXT],
            array_map(static fn (Token $t): string => $t->type, $single),
        );
        $this->assertEquals(self::coalesceText($single), self::coalesceText(self::feedOneByteAtATime($stream)));
    }

    public function testDcsFedOneByteAtATimeMatchesSingleFeed(): void
    {
        $stream = "\x1bPqabc\x1b\\x\x1b_hi\x07z";
        $single = AnsiTokenizer::new()->parse($stream);
        $this->assertSame(
            [Token::DCS, Token::TEXT, Token::APC, Token::TEXT],
            array_map(static fn (Token $t): string => $t->type, $single),
        );
        $this->assertEquals(self::coalesceText($single), self::coalesceText(self::feedOneByteAtATime($stream)));
    }

    public function testHeldStringResumedAcrossFeedsStillHitsTheCap(): void
    {
        $p = AnsiTokenizer::new();
        $cap = AnsiTokenizer::MAX_PENDING_BYTES;
        // Held partial of exactly cap-1 bytes, then two single-byte feeds that
        // resume the body scan. The cap is judged on the whole held partial.
        $prefix = "\x1b]0;" . str_repeat('x', $cap - 5);
        $this->assertSame([], $p->parse($prefix));
        $this->assertSame([], $p->parse('y'));      // exactly MAX_PENDING_BYTES held
        $tokens = $p->parse('y');                   // one past the cap
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame($prefix . 'yy', $tokens[0]->data);
        $this->assertSame([], $p->flush());

        $tokens = $p->parse("\x1b[31m");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
    }

    public function testResumeStateIsClearedByTerminationAndByFlush(): void
    {
        // A finished envelope must not leave a resume offset behind for the
        // next one to inherit.
        $p = AnsiTokenizer::new();
        $this->assertSame([], $p->parse("\x1b]0;a"));
        $this->assertSame([Token::OSC], array_map(
            static fn (Token $t): string => $t->type,
            $p->parse("b\x07"),
        ));
        $this->assertSame([], $p->parse("\x1b]1;c"));
        $tokens = $p->parse("\x07");
        $this->assertCount(1, $tokens);
        $this->assertSame('1;c', $tokens[0]->data);

        // A flushed partial must not leave one either.
        $this->assertSame([], $p->parse("\x1b]2;d"));
        $this->assertSame("\x1b]2;d", $p->flush()[0]->data);
        $this->assertSame([], $p->parse("\x1b]3;e"));
        $tokens = $p->parse("\x07");
        $this->assertSame('3;e', $tokens[0]->data);
    }

    public function testEscInsideCsiAbortsTheSequenceAndRestarts(): void
    {
        // The VT500 machine clears on ESC from any CSI state, so the partial
        // "ESC [ 31" is dropped with no token and the SGR after it survives.
        $tokens = AnsiTokenizer::new()->parse("\x1b[31\x1b[32mX");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('32', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);
        $this->assertSame(Token::TEXT, $tokens[1]->type);
        $this->assertSame('X', $tokens[1]->data);
    }

    public function testCsiSplitAtEveryByteMatchesSingleFeed(): void
    {
        // A held CSI resumes its body walk where it stopped. Every split, and the
        // byte-wise feed, must agree with the one-shot tokens, including the
        // controls, DEL, private markers and intermediates the walk steps over.
        $streams = [
            "\x1b[31m",
            "\x1b[?25l",
            "\x1b[>0;1;2c",
            "\x1b[=3c",
            "\x1b[1 q",
            "\x1b[1;\x0a2H",
            "\x1b[1\x7f;2m",
            "\x1b[\x01?5h",
            "\x1b[1\x18x",
            "\x1b[1\x1b[2m",
            "\x1b[1\x80x",
            "\x1b[12\x0f ;3~",
            "\x1b[1;\x0a2",
        ];
        foreach ($streams as $stream) {
            $one = AnsiTokenizer::new();
            $expected = self::coalesceText(array_merge($one->parse($stream), $one->flush()));
            $this->assertEquals(
                $expected,
                self::coalesceText(self::feedOneByteAtATime($stream)),
                bin2hex($stream) . ' byte-wise',
            );
            for ($cut = 1, $n = strlen($stream); $cut < $n; $cut++) {
                $p = AnsiTokenizer::new();
                $split = array_merge($p->parse(substr($stream, 0, $cut)), $p->parse(substr($stream, $cut)), $p->flush());
                $this->assertEquals($expected, self::coalesceText($split), bin2hex($stream) . " cut at $cut");
            }
        }
    }

    public function testHeldCsiBodyIsNotRescannedOnEveryFeed(): void
    {
        // Regression: a held CSI was rescanned from its ESC on every feed, so a
        // long body fed a byte at a time cost quadratic work. Resuming the walk
        // keeps it linear. The bound is far above the linear cost, so only a
        // return to the rescan fails it.
        $body = str_repeat('1', 16384);
        $stream = "\x1b[" . $body . 'm';
        $p = AnsiTokenizer::new();
        $tokens = [];
        $start = hrtime(true);
        for ($i = 0, $n = strlen($stream); $i < $n; $i++) {
            foreach ($p->parse($stream[$i]) as $token) {
                $tokens[] = $token;
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame($body, $tokens[0]->params);
        $this->assertLessThan(5.0, $elapsed, 'held CSI body was rescanned per feed');
    }

    public function testAHeldEnvelopeDoesNotReConcatenateUntilAnEndByteArrives(): void
    {
        // Regression: while a string envelope was held, every feed
        // re-materialized `pending . chunk`, so dribbling a cap-sized OSC one
        // byte per parse() copied O(n^2) bytes. The held tail now accumulates
        // as untouched parts and joins once, on the feed whose end byte lands
        // or whose size forces the cap resync. The copy-count leg is the
        // deterministic proof: a feed that re-joined would grow $pending past
        // the opener and reset the part list, reddening a sampled assert. The
        // wall leg follows the sibling timing pins' 5 s idiom at ~10x the
        // measured cost, so it cannot false-fail on a loaded machine.
        $cap = AnsiTokenizer::MAX_PENDING_BYTES;
        $body = str_repeat('x', $cap - 8);
        $stream = "\x1b]0;" . $body . "\x07";
        $heldPrefix = new \ReflectionProperty(AnsiTokenizer::class, 'pending');
        $parts = new \ReflectionProperty(AnsiTokenizer::class, 'pendingParts');

        $p = AnsiTokenizer::new();
        $n = strlen($stream);
        for ($i = 0; $i < $n - 1; $i++) {
            $p->parse($stream[$i]);
            if ($i >= 2 && ($i % 8192 === 0 || $i === $n - 2)) {
                $this->assertSame("\x1b]", $heldPrefix->getValue($p), "feed $i re-joined the held prefix");
                $this->assertSame($i - 1, count($parts->getValue($p)), "feed $i re-concatenated");
                $this->assertSame($i + 1, $p->pendingBytes());
            }
        }

        $tokens = $p->parse($stream[$n - 1]);
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('0;' . $body, $tokens[0]->data);
        $this->assertSame("\x07", $tokens[0]->terminator);
        $this->assertSame([], $parts->getValue($p));
        $this->assertSame(0, $p->pendingBytes());
        $this->assertEquals(AnsiTokenizer::new()->parse($stream), $tokens);

        $start = hrtime(true);
        for ($e = 0; $e < 8; $e++) {
            $q = AnsiTokenizer::new();
            for ($i = 0; $i < $n; $i++) {
                $q->parse($stream[$i]);
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e9;
        $this->assertLessThan(5.0, $elapsed, 'held envelope was re-concatenated on every feed');
    }

    public function testHeldEscIntermediatesAreNotRescannedOnEveryFeed(): void
    {
        // Regression: a held ESC prefix of intermediates was rescanned from its
        // ESC on every feed, so a stream fed a byte at a time cost quadratic
        // work. The walk now resumes where it stopped; only a return to the
        // rescan can fail the bound below.
        $n = 16384;
        $stream = "\x1b" . str_repeat(' ', $n) . 'm';
        $p = AnsiTokenizer::new();
        $tokens = [];
        $start = hrtime(true);
        for ($i = 0, $len = strlen($stream); $i < $len; $i++) {
            foreach ($p->parse($stream[$i]) as $token) {
                $tokens[] = $token;
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertCount(1, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('m', $tokens[0]->data);
        $this->assertSame(str_repeat(' ', $n), $tokens[0]->intermediate);
        $this->assertLessThan(5.0, $elapsed, 'held ESC intermediates were rescanned per feed');
    }

    public function testHeldEscControlsAreNotRescannedOnEveryFeed(): void
    {
        // Regression: the C0 controls after a held ESC were rescanned from the
        // ESC on every feed. Resuming the walk keeps the cost linear.
        $n = 16384;
        $stream = "\x1b" . str_repeat("\x01", $n) . 'c';
        $p = AnsiTokenizer::new();
        $tokens = [];
        $start = hrtime(true);
        for ($i = 0, $len = strlen($stream); $i < $len; $i++) {
            foreach ($p->parse($stream[$i]) as $token) {
                $tokens[] = $token;
            }
        }
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertCount($n + 1, $tokens);
        for ($i = 0; $i < $n; $i++) {
            $this->assertSame(Token::CONTROL, $tokens[$i]->type);
            $this->assertSame("\x01", $tokens[$i]->data);
        }
        $this->assertSame(Token::ESC, $tokens[$n]->type);
        $this->assertSame('c', $tokens[$n]->data);
        $this->assertLessThan(5.0, $elapsed, 'held ESC controls were rescanned per feed');
    }

    public function testEscPrefixSplitAtEveryByteMatchesSingleFeed(): void
    {
        // The resume walk over a held ESC prefix must agree with the one-shot
        // pass at every cut: the controls are emitted once, in order, and the
        // intermediates and DEL the walk steps over never leak as text.
        $streams = [
            "\x1b\x01 \x7f(0",
            "\x1b \x01(\x0a0x",
            "\x1b\x01\x01c",
            "\x1b\x01 \x18x",
            "\x1b \x1bc",
            "\x1b\x0a[1;2H",
            "\x1b\x0a \x0a[A",
            "\x1b#\x01 8z",
        ];
        foreach ($streams as $stream) {
            $one = AnsiTokenizer::new();
            $expected = self::coalesceText(array_merge($one->parse($stream), $one->flush()));
            $this->assertEquals(
                $expected,
                self::coalesceText(self::feedOneByteAtATime($stream)),
                bin2hex($stream) . ' byte-wise',
            );
            for ($cut = 1, $n = strlen($stream); $cut < $n; $cut++) {
                $p = AnsiTokenizer::new();
                $split = array_merge($p->parse(substr($stream, 0, $cut)), $p->parse(substr($stream, $cut)), $p->flush());
                $this->assertEquals($expected, self::coalesceText($split), bin2hex($stream) . " cut at $cut");
            }
        }
    }

    public function testEscEscRestartsTheSequence(): void
    {
        // The first ESC of "ESC ESC [" is abandoned silently; the bare ESC
        // token of the old behavior stranded "[31mX" as text.
        $tokens = AnsiTokenizer::new()->parse("\x1b\x1b[31mX");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('31', $tokens[0]->params);
        $this->assertSame('m', $tokens[0]->final);
        $this->assertSame('X', $tokens[1]->data);

        $tokenizer = AnsiTokenizer::new();
        $this->assertSame([], $tokenizer->parse("\x1b\x1b"));
        $rest = $tokenizer->flush();
        $this->assertCount(1, $rest);
        $this->assertSame("\x1b", $rest[0]->data);
    }

    public function testEscInsideOscAbortsTheStringAndKeepsTheNextKey(): void
    {
        // The body stops at the ESC: the CSI A after it is a key press, not
        // part of the OSC body. The OSC carries no terminator because ESC
        // closed it, which a byte-offset consumer relies on.
        $tokens = AnsiTokenizer::new()->parse("\x1b]0;t\x1b[A");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame('0;t', $tokens[0]->data);
        $this->assertSame('', $tokens[0]->terminator);
        $this->assertSame(Token::CSI, $tokens[1]->type);
        $this->assertSame('A', $tokens[1]->final);
    }

    public function testEscInsideDcsAndApcAbortTheString(): void
    {
        $dcs = AnsiTokenizer::new()->parse("\x1bPq1\x1b[2J");
        $this->assertCount(2, $dcs);
        $this->assertSame(Token::DCS, $dcs[0]->type);
        $this->assertSame('q1', $dcs[0]->data);
        $this->assertSame('J', $dcs[1]->final);

        $apc = AnsiTokenizer::new()->parse("\x1b_hi\x1b7");
        $this->assertCount(2, $apc);
        $this->assertSame(Token::APC, $apc[0]->type);
        $this->assertSame('hi', $apc[0]->data);
        $this->assertSame(Token::ESC, $apc[1]->type);
        $this->assertSame('7', $apc[1]->data);
    }

    public function testStEscapeStillClosesAStringAfterAnAbortCandidate(): void
    {
        // ESC \ is ST, not an abort: a body with no inner ESC keeps its
        // terminator, so the ESC-abort branch does not steal real closers.
        $tokens = AnsiTokenizer::new()->parse("\x1b]0;t\x1b\\");
        $this->assertCount(1, $tokens);
        $this->assertSame('0;t', $tokens[0]->data);
        $this->assertSame("\x1b\\", $tokens[0]->terminator);
    }

    public function testEscInsideStringOrCsiSplitAcrossFeedsMatchesOneShot(): void
    {
        // A trailing ESC inside a body is held until the next byte decides
        // ST or abort; every split and the byte-wise feed must agree with
        // the one-shot tokens.
        foreach (["\x1b]0;t\x1b[A", "\x1b[31\x1b[32mX", "\x1bPq1\x1b\x1b[2J"] as $seq) {
            $oneShot = AnsiTokenizer::new()->parse($seq);
            $n = strlen($seq);
            for ($cut = 1; $cut < $n; $cut++) {
                $tokenizer = AnsiTokenizer::new();
                $fed = array_merge(
                    $tokenizer->parse(substr($seq, 0, $cut)),
                    $tokenizer->parse(substr($seq, $cut)),
                );
                $this->assertEquals($oneShot, $fed, bin2hex($seq) . " cut at $cut");
            }

            $tokenizer = AnsiTokenizer::new();
            $bytewise = [];
            for ($k = 0; $k < $n; $k++) {
                foreach ($tokenizer->parse($seq[$k]) as $token) {
                    $bytewise[] = $token;
                }
            }
            $this->assertEquals($oneShot, $bytewise, bin2hex($seq) . ' byte-wise');
        }
    }

    public function testFlushReturnsBufferedAsText(): void
    {
        $p = AnsiTokenizer::new();
        $this->assertSame([], $p->parse("\x1b[31"));
        $flushed = $p->flush();
        $this->assertCount(1, $flushed);
        $this->assertSame(Token::TEXT, $flushed[0]->type);
        $this->assertSame("\x1b[31", $flushed[0]->data);
    }

    public function testFlushOnEmptyBufferIsEmpty(): void
    {
        $this->assertSame([], AnsiTokenizer::new()->flush());
    }

    public function testFlushClearsTheBuffer(): void
    {
        $p = AnsiTokenizer::new();
        $p->parse("\x1b[31");
        $p->flush();
        $this->assertSame([], $p->flush());
    }

    public function testMaxPendingBytesIsTheDocumentedCap(): void
    {
        $this->assertSame(65536, AnsiTokenizer::MAX_PENDING_BYTES);
    }

    public function testEscIntermediateDesignationIsOneEscTokenWithNoTextLeak(): void
    {
        // ESC ( 0 switches to the DEC graphics set. Its final `0` is part of
        // the designation, not text, and the VT500 Parser agrees: it dispatches
        // final '0' with intermediate '(' and prints only "lqk".
        $tokens = AnsiTokenizer::new()->parse("\x1b(0lqk\x1b(B");
        $this->assertCount(3, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('0', $tokens[0]->data);
        $this->assertSame('(', $tokens[0]->intermediate);
        $this->assertSame(Token::TEXT, $tokens[1]->type);
        $this->assertSame('lqk', $tokens[1]->data);
        $this->assertSame(Token::ESC, $tokens[2]->type);
        $this->assertSame('B', $tokens[2]->data);
        $this->assertSame('(', $tokens[2]->intermediate);
    }

    public function testEscDecalnAndS7c1tCarryTheirIntermediates(): void
    {
        // DECALN (ESC # 8) and S7C1T (ESC SP F) are two-byte intermediate
        // forms; neither final may come back as text.
        $decaln = AnsiTokenizer::new()->parse("\x1b#8");
        $this->assertCount(1, $decaln);
        $this->assertSame(Token::ESC, $decaln[0]->type);
        $this->assertSame('8', $decaln[0]->data);
        $this->assertSame('#', $decaln[0]->intermediate);

        $s7c1t = AnsiTokenizer::new()->parse("\x1b F");
        $this->assertCount(1, $s7c1t);
        $this->assertSame('F', $s7c1t[0]->data);
        $this->assertSame(' ', $s7c1t[0]->intermediate);
    }

    public function testEscIntermediateSplitAcrossChunksIsHeldUntilItsFinal(): void
    {
        $tokenizer = AnsiTokenizer::new();
        $this->assertSame([], $tokenizer->parse("\x1b("));
        $tokens = $tokenizer->parse('0x');
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::ESC, $tokens[0]->type);
        $this->assertSame('0', $tokens[0]->data);
        $this->assertSame('(', $tokens[0]->intermediate);
        $this->assertSame('x', $tokens[1]->data);
    }

    public function testEscIntermediateAbandonedByEscOrControlResyncs(): void
    {
        // A non-final byte ends the intermediate sequence without a token, the
        // way ESC does, and the byte after it is handled as usual.
        $tokens = AnsiTokenizer::new()->parse("\x1b(\x1b[A");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::CSI, $tokens[0]->type);
        $this->assertSame('A', $tokens[0]->final);

        // A C0 control executes in the EscapeIntermediate state without leaving
        // it, so the CR surfaces first and `q` still dispatches the ESC ( designation.
        $tokens = AnsiTokenizer::new()->parse("\x1b(\rq");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame("\r", $tokens[0]->data);
        $this->assertSame(Token::ESC, $tokens[1]->type);
        $this->assertSame('q', $tokens[1]->data);
        $this->assertSame('(', $tokens[1]->intermediate);
    }

    public function testC0AfterEscExecutesAndTheEscapeGoesOn(): void
    {
        // VT500: LF executes in the Escape state, and the `b` after it is the
        // final of ESC b. Swallowing the LF as the ESC's final loses the control.
        $tokens = AnsiTokenizer::new()->parse("a\x1b\nb");
        $this->assertCount(3, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame('a', $tokens[0]->data);
        $this->assertSame(Token::CONTROL, $tokens[1]->type);
        $this->assertSame("\n", $tokens[1]->data);
        $this->assertSame(Token::ESC, $tokens[2]->type);
        $this->assertSame('b', $tokens[2]->data);
    }

    public function testC0InsideCsiExecutesBeforeTheCsiIsDispatched(): void
    {
        // The erase-display CSI survives the CR: it is dispatched whole, with
        // the CR emitted ahead of it, and no `;2J` leaks out as printable text.
        $tokens = AnsiTokenizer::new()->parse("\x1b[1\r;2J");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame("\r", $tokens[0]->data);
        $this->assertSame(Token::CSI, $tokens[1]->type);
        $this->assertSame('1;2', $tokens[1]->params);
        $this->assertSame('J', $tokens[1]->final);
    }

    public function testCanAndSubAbandonAnEscapeOrCsiAndAreReadAsControls(): void
    {
        // CAN and SUB are "anywhere" transitions: they end the sequence rather
        // than execute inside it, so the byte after them is plain text.
        $tokens = AnsiTokenizer::new()->parse("\x1b\x18x");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame("\x18", $tokens[0]->data);
        $this->assertSame('x', $tokens[1]->data);

        $tokens = AnsiTokenizer::new()->parse("\x1b[1\x1ax");
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame("\x1a", $tokens[0]->data);
        $this->assertSame(Token::TEXT, $tokens[1]->type);
        $this->assertSame('x', $tokens[1]->data);
    }

    public function testHeldEscapeWithControlsEmitsEachControlOnce(): void
    {
        // The controls of a sequence that is still incomplete are held with it,
        // not emitted: emitting them now and again on the next feed would
        // duplicate them.
        $tokenizer = AnsiTokenizer::new();
        $this->assertSame([], $tokenizer->parse("\x1b[1\r"));
        $tokens = $tokenizer->parse(';2J');
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame(Token::CSI, $tokens[1]->type);
        $this->assertSame('J', $tokens[1]->final);

        $tokenizer = AnsiTokenizer::new();
        $this->assertSame([], $tokenizer->parse("\x1b\n"));
        $tokens = $tokenizer->parse('[A');
        $this->assertCount(2, $tokens);
        $this->assertSame(Token::CONTROL, $tokens[0]->type);
        $this->assertSame("\n", $tokens[0]->data);
        $this->assertSame('A', $tokens[1]->final);
    }

    public function testEscBeforeAHighByteDoesNotSplitTheRune(): void
    {
        // ESC then U+00E9 (C3 A9): the ESC is abandoned without a token, so the
        // rune reads whole as one TEXT token. An ESC token would take the lead
        // byte and strand the continuation as an invalid TEXT token.
        $tokens = AnsiTokenizer::new()->parse("\x1b\xc3\xa9");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame("\xc3\xa9", $tokens[0]->data);
    }

    public function testEscBeforeAHighByteSplitAcrossChunksKeepsTheRune(): void
    {
        $tokenizer = AnsiTokenizer::new();
        $this->assertSame([], $tokenizer->parse("\x1b"));
        $tokens = $tokenizer->parse("\xc3\xa9");
        $this->assertCount(1, $tokens);
        $this->assertSame(Token::TEXT, $tokens[0]->type);
        $this->assertSame("\xc3\xa9", $tokens[0]->data);
    }

    public function testTokenIsImmutable(): void
    {
        $t = new Token(Token::TEXT, 'x');
        $this->expectException(\Error::class);
        $t->data = 'y';
    }

    public function testStTerminatedSweepKeepsLargeEnvelopeTokensByteIdentical(): void
    {
        // Pin for the strcspn sweep (finding sugar-ansi-parser-004): the
        // embedded corpus — 200 terminated 64 KiB OSC envelopes — tokenizes
        // byte-for-byte the same as the pre-sweep walk did. The digest is that
        // pre-change corpus fingerprint, so a future change to the body walk
        // cannot silently shift token bytes.
        $tokens = AnsiTokenizer::new()->parse(self::envelopeCorpus());
        $this->assertCount(200, $tokens);
        $this->assertSame(Token::OSC, $tokens[0]->type);
        $this->assertSame("\x07", $tokens[0]->terminator);
        $this->assertSame("\x1b\\", $tokens[199]->terminator);
        $this->assertSame(
            '2d80e1b2bdae7e2a0d624b5e78f16a5ef758095e1f7af7b0ae27e5874b564f43',
            self::tokenStreamDigest($tokens),
        );
    }

    public function testStTerminatedSweepStaysInsideTheWallBudget(): void
    {
        // The per-byte walk ran this corpus at ~8.4 MB/s (~1.5 s); the sweep
        // measured ~45 ms here. The 1.0 s bound sits far above the sweep cost
        // (CI-safe slack) and below the byte-per-byte cost, so only a return
        // to the per-byte walk can redden it.
        $corpus = self::envelopeCorpus();
        $start = hrtime(true);
        $tokens = AnsiTokenizer::new()->parse($corpus);
        $elapsed = (hrtime(true) - $start) / 1e9;
        $this->assertCount(200, $tokens);
        $this->assertLessThan(1.0, $elapsed, 'envelope bodies were scanned byte-per-byte again');
    }

    /**
     * 200 terminated 64 KiB OSC envelopes with deterministic hex bodies — no
     * body byte can end an envelope, so the sweep crosses each at full stride.
     * Even envelopes end in BEL, odd ones in ST.
     */
    private static function envelopeCorpus(): string
    {
        $out = '';
        for ($n = 0; $n < 200; $n++) {
            $out .= "\x1b]" . $n . ';' . str_repeat(md5('sap-004-' . $n), 2048)
                . ($n % 2 === 0 ? "\x07" : "\x1b\\");
        }
        return $out;
    }

    /**
     * sha256 over every field of every token, NUL-separated — the byte-exact
     * shape of a token stream.
     *
     * @param list<Token> $tokens
     */
    private static function tokenStreamDigest(array $tokens): string
    {
        $h = hash_init('sha256');
        foreach ($tokens as $t) {
            hash_update($h, $t->type . "\0" . $t->data . "\0" . $t->intermediate . "\0"
                . $t->params . "\0" . $t->final . "\0" . $t->terminator . "\0");
        }
        return hash_final($h);
    }
    /**
     * Joins adjacent TEXT tokens. A text run is cut at every feed boundary, so
     * one-byte feeds split runs that a single feed keeps whole; the stream's
     * tokens are the same once those cuts are removed.
     *
     * @param list<Token> $tokens
     * @return list<Token>
     */
    private static function coalesceText(array $tokens): array
    {
        $out = [];
        foreach ($tokens as $token) {
            $n = count($out);
            if ($token->type === Token::TEXT && $n > 0 && $out[$n - 1]->type === Token::TEXT) {
                $out[$n - 1] = new Token(Token::TEXT, $out[$n - 1]->data . $token->data);
            } else {
                $out[] = $token;
            }
        }
        return $out;
    }

    /** @return list<Token> */
    private static function feedOneByteAtATime(string $stream): array
    {
        $p = AnsiTokenizer::new();
        $tokens = [];
        for ($i = 0, $n = strlen($stream); $i < $n; $i++) {
            foreach ($p->parse($stream[$i]) as $token) {
                $tokens[] = $token;
            }
        }
        foreach ($p->flush() as $token) {
            $tokens[] = $token;
        }
        return $tokens;
    }
}
