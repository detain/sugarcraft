<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Mode\MouseEncoding;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * Query→reply channel: DA1, DA2, DSR/CPR, DECRQM and XTWINOPS answers
 * produced from emulator state, delivered either through the optional
 * `feed($bytes, $respond)` callback or the `replies()` drain.
 *
 * Reply byte formats follow xterm (DA1/DA2/DECRPM/CPR/XTWINOPS) and the
 * same attribute lists charmbracelet/x/vt emits. Semantics are pinned to
 * what sugar-image/src/Detect.php probes: DA1 without `;4` (no sixel),
 * 16t `ESC [ 6 ; h ; w t` and 18t `ESC [ 8 ; rows ; cols t`.
 *
 * @see https://invisible-island.net/xterm/ctlseqs/ctlseqs.html
 * @see charmbracelet/x/ansi ctrl.go / status.go / winop.go / mode.go
 */
final class QueryReplyTest extends TestCase
{
    // ─── Backwards compatibility ───────────────────────────────────────────

    public function testFeedStillAcceptsSingleArgumentAndReturnsVoid(): void
    {
        // A single-argument call must still compile and run unchanged — the
        // optional $respond parameter is additive. (PHP cannot assert void at
        // runtime; the signature is the contract.)
        $t = Terminal::new(10, 3);
        $t->feed('abc');
        $this->assertSame('a', $t->screen()->cell(0, 0)->grapheme);
        $this->assertSame([], $t->replies(), 'plain text produces no replies');
    }

    public function testRepliesDrainOnce(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[c");
        $this->assertSame(["\x1b[?62;1;6;22c"], $t->replies());
        $this->assertSame([], $t->replies());
    }

    public function testQueueSurvivesUntilDrainedAcrossFeeds(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[5n");
        $t->feed("\x1b[6n");
        $this->assertSame(["\x1b[0n", "\x1b[1;1R"], $t->replies());
    }

    public function testRespondCallbackDeliversInRequestOrder(): void
    {
        $t = Terminal::new(10, 3);
        $seen = [];
        $t->feed("\x1b[c\x1b[>c\x1b[1;2H\x1b[6n", function (string $reply) use (&$seen): void {
            $seen[] = $reply;
        });
        $this->assertSame(["\x1b[?62;1;6;22c", "\x1b[>1;10;0c", "\x1b[1;2R"], $seen);
        // Everything went through the callback — queue is left empty.
        $this->assertSame([], $t->replies());
    }

    // ─── DA1 / DA2 ──────────────────────────────────────────────────────────

    public function testDa1AnswersVt220AttributeListWithoutSixel(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[c");
        $replies = $t->replies();
        $this->assertSame(["\x1b[?62;1;6;22c"], $replies);

        // sugar-image Detect::parseDa1Reply sixel heuristic — the ACTUAL
        // produced reply must NOT match any of its three sixel patterns.
        $reply = $replies[0];
        $this->assertFalse(str_contains($reply, ';4;'));
        $this->assertFalse(str_contains($reply, ';4c'));
        $this->assertFalse(str_contains($reply, '?4c'));
    }

    public function testDa1AlsoAnswersCsiZeroC(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[0c");
        $this->assertSame(["\x1b[?62;1;6;22c"], $t->replies());
    }

    public function testDa1VendorVariantsStaySilent(): void
    {
        // `CSI = c` (DA3) and `CSI 61 c` (DECVDI) must not be answered
        // with a DA1 report (mirrors upstream's first-param guard).
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[=c");
        $t->feed("\x1b[61c");
        $this->assertSame([], $t->replies());
    }

    public function testDa2AnswersSecondaryAttributes(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[>c");
        $this->assertSame(["\x1b[>1;10;0c"], $t->replies());
    }

    // ─── DSR / CPR ──────────────────────────────────────────────────────────

    public function testCprIsOneBasedAndTracksCursor(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[3;7H\x1b[6n");
        $this->assertSame(["\x1b[3;7R"], $t->replies());
    }

    public function testDsrFiveReportsTerminalReady(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[5n");
        $this->assertSame(["\x1b[0n"], $t->replies());
    }

    public function testUnknownDsrParamIsSilent(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[7n");
        $this->assertSame([], $t->replies());
    }

    // ─── DECRQM ─────────────────────────────────────────────────────────────

    public function testDecrqmReportsSetAndResetStates(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?7\$p");
        $t->feed("\x1b[?7l\x1b[?7\$p");
        $t->feed("\x1b[?7h\x1b[?25l\x1b[?25\$p");
        $this->assertSame(["\x1b[?7;1\$y", "\x1b[?7;2\$y", "\x1b[?25;2\$y"], $t->replies());
    }

    public function testDecrqmUnknownModeReportsNotRecognized(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?1\$p");
        $this->assertSame(["\x1b[?1;0\$y"], $t->replies());
    }

    public function testDecrqmAnsiModeReportsNotRecognized(): void
    {
        // This emulator routes only DEC private modes; ANSI modes are
        // honestly reported as unrecognized (DECRQM without '?').
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[4\$p");
        $this->assertSame(["\x1b[4;0\$y"], $t->replies());
    }

    public function testDecrqmAltScreenVariantsAndMouseModes(): void
    {
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?1049h\x1b[?1049\$p\x1b[?1000h\x1b[?1000\$p\x1b[?1049l");
        $this->assertSame(["\x1b[?1049;1\$y", "\x1b[?1000;1\$y"], $t->replies());
    }

    public function testDecrqmMouseEncodersAnswerIndependently(): void
    {
        // ESC-1: 1005/1006/1015 were merged onto one bit and all three
        // answered together; each DECRQM must now see only its own mode.
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?1005h");
        foreach ([1001, 1005, 1006, 1015] as $mode) {
            $t->feed("\x1b[?{$mode}\$p");
        }
        $this->assertSame(
            ["\x1b[?1001;2\$y", "\x1b[?1005;1\$y", "\x1b[?1006;2\$y", "\x1b[?1015;2\$y"],
            $t->replies(),
        );
    }

    public function testDecrqm1001AnswersAloneWhenTrackingOn(): void
    {
        // DEC 1001 tracking sets no encoder; DECRQM 1005 must answer reset.
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?1001h");
        $t->feed("\x1b[?1001\$p\x1b[?1005\$p");
        $this->assertSame(["\x1b[?1001;1\$y", "\x1b[?1005;2\$y"], $t->replies());
    }

    public function testDecrqmShadowedEncoderStillAnswersSet(): void
    {
        // vterm-12: 1006/1015 co-activate. DECRQM answers per-MODE truth —
        // the urxvt mode stays set even while SGR wins the report format,
        // and clearing SGR falls the encoder to urxvt (the retired slot
        // model answered DECRQM-1006 reset the moment 1015 overwrote it and
        // dropped to X10 on any reset).
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[?1006h\x1b[?1015h");
        $t->feed("\x1b[?1006\$p\x1b[?1015\$p");
        $t->feed("\x1b[?1006l");
        $t->feed("\x1b[?1006\$p\x1b[?1015\$p");
        $this->assertSame(
            ["\x1b[?1006;1\$y", "\x1b[?1015;1\$y", "\x1b[?1006;2\$y", "\x1b[?1015;1\$y"],
            $t->replies(),
        );
        $this->assertSame(
            MouseEncoding::Urxvt,
            $t->mode()->effectiveMouseEncoding(),
        );
    }

    // ─── DECRQSS setting replies (BO-L1 #39) ────────────────────────────────

    public function testDecrqssAnswersCursorShapeFromLiveState(): void
    {
        // DECSCUSR reports the live shape: 0 is the RESET default (state 2,
        // recognized), a set shape echoes the stored number verbatim —
        // including non-conformant values the SET path itself keeps.
        $t = Terminal::new(80, 24);
        $t->feed("\x1bP\$ q q\x1b\\");
        $this->assertSame(["\x1bP2\$r0 q\x1b\\"], $t->replies());

        $t->feed("\x1b[6 q");
        $t->feed("\x1bP\$ q6 q\x1b\\");
        $this->assertSame(["\x1bP1\$r6 q\x1b\\"], $t->replies());

        $t->feed("\x1b[9 q");
        $t->feed("\x1bP\$ q9 q\x1b\\");
        $this->assertSame(["\x1bP1\$r9 q\x1b\\"], $t->replies());
    }

    public function testDecrqssAnswersScrollRegionInOneIndexedForm(): void
    {
        // DECSTBM answers from the live region: full-screen is the reset
        // default (state 2); a set region answers 1-based exactly as set.
        $t = Terminal::new(80, 24);
        $t->feed("\x1bP\$ qr\x1b\\");
        $this->assertSame(["\x1bP2\$r1;24r\x1b\\"], $t->replies());

        $t->feed("\x1b[3;20r");
        $t->feed("\x1bP\$ q3;20r\x1b\\");
        $this->assertSame(["\x1bP1\$r3;20r\x1b\\"], $t->replies());
    }

    public function testDecrpassAnswersPrivateModesFromTheDecrqmTable(): void
    {
        // The legacy DECRPSS form reuses DECRQM's status table verbatim:
        // set answers 1, recognized-unset answers 2, unknown answers 0
        // with the request echoed; non-private numbers answer 0 like the
        // plain-ANSI DECRQM stance (no claim beyond what is tracked).
        $t = Terminal::new(80, 24);
        $t->feed("\x1bP\$ q?1049\$p\x1b\\");
        $this->assertSame(["\x1bP2\$r?1049\$p\x1b\\"], $t->replies());

        $t->feed("\x1b[?1049h");
        $t->replies(); // drain the alt-screen side effects, if any
        $t->feed("\x1bP\$ q?1049\$p\x1b\\");
        $this->assertSame(["\x1bP1\$r?1049\$p\x1b\\"], $t->replies());

        $t->feed("\x1bP\$ q?9999\$p\x1b\\");
        $this->assertSame(["\x1bP0\$r?9999\$p\x1b\\"], $t->replies());

        $t->feed("\x1bP\$ q4\$p\x1b\\");
        $this->assertSame(["\x1bP0\$r4\$p\x1b\\"], $t->replies());
    }

    public function testDecrqssEchoesUnknownSettingsInsteadOfGoingSilent(): void
    {
        // Every DECRQSS request gets exactly one answer. Settings with no
        // state to honestly serialize (SGR 'm' is the living example) ride
        // the 0-status echo rather than a fabricated 1-status reply.
        $t = Terminal::new(80, 24);
        $t->feed("\x1bP\$ qm\x1b\\\x1bP\$ qzz\x1b\\");
        $this->assertSame(
            ["\x1bP0\$rm\x1b\\", "\x1bP0\$rzz\x1b\\"],
            $t->replies(),
        );
    }

    public function testDecrqssEchoNeverCarriesFramingBytes(): void
    {
        // An echoed ESC or ST-lookalike could terminate the answer early
        // and forge an extra reply into the host stream — the sanitizer
        // strips everything outside printable ASCII from hostile echoes.
        // ESC itself cannot survive the parser's string collection (it
        // cancels the DCS), but DEL does, so DEL is the framing probe.
        $t = Terminal::new(80, 24);
        $t->feed("\x1bP\$ qz\x7f9q\x1b\\");
        $this->assertSame(["\x1bP0\$rz9q\x1b\\"], $t->replies());
    }

    public function testDecrqssWithSixelPayloadStaysSilent(): void
    {
        // The $ q guard only catches DECRQSS requests. Sixel shares the 'q'
        // final but never carries the '$' intermediate, so an install-no-sink
        // sixel drop stays byte-identical to history: no reply at all.
        $t = Terminal::new(80, 24);
        $t->feed("\x1bPq0;1;1;60;60;1q#0;2;0,0,0\x1b\\");
        $this->assertSame([], $t->replies());
    }

    public function testDecrqssRequestDrivesTheRespondCallbackToo(): void
    {
        // Setting answers join the same delivery paths as every other
        // reply: the feed callback and the drain see them identically.
        $t = Terminal::new(80, 24);
        $seen = [];
        $t->feed("\x1b[2 q\x1bP\$ q2 q\x1b\\", function (string $reply) use (&$seen): void {
            $seen[] = $reply;
        });
        $this->assertSame(["\x1bP1\$r2 q\x1b\\"], $seen);
    }

    public function testDcsSinkAnswersOwnDecrqssAndTheBuiltInAbstains(): void
    {
        // A host-installed sink that answers owns the reply byte for byte:
        // exactly one entry, the sink's, and the built-in responder stays
        // silent. A sink returning a non-answer (null / '' / wrong type)
        // abstains and the built-in fills in — one reply either way, never
        // a doubled channel.
        $t = Terminal::new(80, 24);
        $t->attachOnDcs(static fn (): string => 'MINE');
        $t->feed("\x1bP\$ qm\x1b\\");
        $this->assertSame(['MINE'], $t->replies());

        $t->attachOnDcs(static fn (): ?string => null);
        $t->feed("\x1bP\$ qm\x1b\\");
        $this->assertSame(["\x1bP0\$rm\x1b\\"], $t->replies());

        $t->attachOnDcs(static fn (): string => '');
        $t->feed("\x1bP\$ qm\x1b\\");
        $this->assertSame(["\x1bP0\$rm\x1b\\"], $t->replies());

        $t->attachOnDcs(static fn (): int => 0);
        $t->feed("\x1bP\$ qm\x1b\\");
        $this->assertSame(["\x1bP0\$rm\x1b\\"], $t->replies());
    }

    // ─── XTWINOPS ───────────────────────────────────────────────────────────

    public function testXtwinops18ReportsCellGeometry(): void
    {
        $t = Terminal::new(40, 12);
        $t->feed("\x1b[18t");
        $this->assertSame(["\x1b[8;12;40t"], $t->replies());
    }

    public function testXtwinops16ReportsCellPixels(): void
    {
        $t = Terminal::new(80, 24);
        $t->feed("\x1b[16t");
        $this->assertSame(["\x1b[6;16;8t"], $t->replies());

        $custom = Terminal::new(80, 24)->withCellPixels(9, 18);
        $custom->feed("\x1b[16t");
        $this->assertSame(["\x1b[6;18;9t"], $custom->replies());
    }

    public function testXtwinops14ReportsWindowPixels(): void
    {
        $t = Terminal::new(10, 4);
        $t->feed("\x1b[14t");
        $this->assertSame(["\x1b[4;64;80t"], $t->replies());
    }

    public function testXtwinopsUnknownOpIsSilent(): void
    {
        $t = Terminal::new(10, 4);
        $t->feed("\x1b[13t");
        $this->assertSame([], $t->replies());
    }

    /**
     * Field-order lock against sugar-image/src/Detect::parseXtwinoReply():
     * it maps reply parts [id, v1, v2] to CellSize(v2, v1), so 16t must
     * be `6;height;width` and 18t `8;rows;cols` — swapped fields would
     * silently give mosaic transposed cell geometry.
     */
    public function testXtwinopsFieldOrderMatchesMosaicParser(): void
    {
        $t = Terminal::new(132, 43)->withCellPixels(10, 20);
        $t->feed("\x1b[16t\x1b[18t");
        $replies = $t->replies();
        $this->assertCount(2, $replies);

        preg_match('/\x1b\[6;(\d+);(\d+)t/', $replies[0], $m16);
        $this->assertSame([20, 10], [(int) ($m16[1] ?? 0), (int) ($m16[2] ?? 0)], '16t = 6;height;width');

        preg_match('/\x1b\[8;(\d+);(\d+)t/', $replies[1], $m18);
        $this->assertSame([43, 132], [(int) ($m18[1] ?? 0), (int) ($m18[2] ?? 0)], '18t = 8;rows;cols');
    }

    public function testBareWindowOpStaysSilent(): void
    {
        // xterm defaults a missing Ps for `CSI t` to 1 (de-iconify, no
        // reply) — an unsolicited 4t could be mis-ingested mid-read.
        $t = Terminal::new(10, 3);
        $t->feed("\x1b[t");
        $this->assertSame([], $t->replies());
    }

    public function testReplyQueueIsBoundedAgainstQueryStorms(): void
    {
        // Hostile program output spamming CSI 6n at a terminal nobody
        // drains must not grow memory without bound (sugar-pty renders
        // exactly such untrusted streams). Drop-OLDEST at MAX_REPLIES:
        // queries rotate over 5 rows — 5 is coprime with the 1024-entry
        // window, so head (push 76) and tail (push 1099) answer distinct
        // rows and the assertions pin WHICH end the ring sheds
        // (drop-newest would put row 1's reply at the head).
        $t = Terminal::new(10, 6);
        $storm = '';
        for ($i = 0; $i < 1100; $i++) {
            $storm .= "\x1b[" . ($i % 5 + 1) . ";1H\x1b[6n";
        }
        $t->feed($storm);
        $replies = $t->replies();
        $this->assertCount(1024, $replies, 'queue capped, not unbounded');
        // Kept window is pushes 76..1099: 76 % 5 + 1 = row 2.
        $this->assertSame("\x1b[2;1R", $replies[0], 'oldest replies were shed');
        // 1099 % 5 + 1 = row 5 — head and tail genuinely differ.
        $this->assertSame("\x1b[5;1R", $replies[1023], 'newest reply kept');
    }

    public function testReplyOverflowCounterObservesEvictions(): void
    {
        // sugar-vterm-048: the drop-oldest design stays, but the count of
        // shed answers becomes observable so a lazily-draining host can
        // tell silence from saturation. 1030 pushes past a 1024 window =
        // exactly 6 evictions; draining does not reset the counter.
        $t = Terminal::new(10, 6);
        $this->assertSame(0, $t->replyOverflowCount(), 'no overflow before any eviction');

        $storm = '';
        for ($i = 0; $i < 1030; $i++) {
            $storm .= "\x1b[" . ($i % 5 + 1) . ";1H\x1b[6n";
        }
        $t->feed($storm);

        $this->assertSame(6, $t->replyOverflowCount());
        $this->assertCount(1024, $t->replies());
        $this->assertSame(6, $t->replyOverflowCount(), 'draining keeps the historical count');
    }
}
