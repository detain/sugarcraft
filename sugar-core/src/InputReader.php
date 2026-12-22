<?php

declare(strict_types=1);

namespace SugarCraft\Core;

use SugarCraft\Core\Exception\TerminalException;
use SugarCraft\Core\Msg\BackgroundColorMsg;
use SugarCraft\Core\Msg\BlurMsg;
use SugarCraft\Core\Msg\ClipboardMsg;
use SugarCraft\Core\Msg\CursorColorMsg;
use SugarCraft\Core\Msg\CursorPositionMsg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\FocusGainedMsg;
use SugarCraft\Core\Msg\ForegroundColorMsg;
use SugarCraft\Core\Msg\KeyboardEnhancementsMsg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\LineFeedMsg;
use SugarCraft\Core\Msg\KeyPressMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\Core\Msg\ModeReportMsg;
use SugarCraft\Core\Msg\TerminalVersionMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseMotionMsg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\PasteEndMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\PasteStartMsg;
use SugarCraft\Core\Util\Sanitize;

/**
 * Stateful byte-stream parser. Feed it raw bytes via {@see parse()};
 * it returns zero or more typed {@see Msg} values per call. Partial escape
 * sequences are buffered across calls so split reads (common with stdin)
 * still produce correct keys.
 *
 * Coverage: printable ASCII, control characters
 * (Ctrl+A‒Z, Tab, Enter, Backspace, Escape, Space), Alt-prefixed keys
 * (ESC + char), the arrow and tilde function CSIs (Insert, Delete, F1–F24),
 * the SS3 arrow, F1–F4 and application-keypad forms (plain and modified),
 * xterm modifyOtherKeys reports, SGR mouse reports, and the Kitty keyboard
 * protocol (CSI-u plus its PUA function-key encodings).
 */
final class InputReader
{
    private const PASTE_END   = "\x1b[201~";

    /**
     * Ceiling on paste bytes held between two surfaced {@see PasteMsg}s.
     *
     * A `CSI 200~` whose `CSI 201~` never arrives (a terminal that dropped
     * the tail, or hostile input) would otherwise park every later byte in
     * the paste buffer for the life of the process. Past this size the
     * collected bytes are surfaced as a PasteMsg and collection continues
     * in a fresh buffer — the envelope is NOT abandoned: treating the rest
     * of a large but legitimate paste as keystrokes (where a pasted newline
     * is Enter) is exactly what bracketed paste exists to prevent.
     */
    public const MAX_PASTE_BYTES = 1 << 20;

    /**
     * Read silence, in seconds, after which an open paste envelope is judged
     * stale: its end marker was lost, so it is closed by
     * {@see flushStalePaste()} and the keyboard comes back.
     *
     * {@see MAX_PASTE_BYTES} bounds memory but not liveness — a short paste
     * whose `CSI 201~` was dropped never nears the cap, and every key typed
     * afterwards would vanish into it. A real paste is one back-to-back burst
     * from the terminal; typing after a lost marker comes after a human pause.
     * This sits well above any intra-paste gap (a split write over a slow
     * link) yet short enough that a dead keyboard is barely noticed.
     */
    public const PASTE_IDLE_TIMEOUT = 1.0;

    /**
     * Ceiling on bytes a single INCOMPLETE escape sequence may park in the
     * read buffer (sugar-core-001).
     *
     * Without it a hostile (or truncating) stream — e.g. a `CSI …` or
     * `OSC …` whose terminator never arrives — parks every later byte for
     * the life of the process: unbounded memory, and the parked prefix
     * re-walks on every feed. Sized to the paste envelope: both bound one
     * burst of terminal data, and a legitimate OSC-52 clipboard reply that
     * outgrows a megabyte is indistinguishable from a never-terminated
     * stream. The parked bytes are then refused with a named
     * {@see ExceptionMsg} warning (never silent) and the stream restarts.
     */
    public const MAX_INCOMPLETE_BYTES = self::MAX_PASTE_BYTES;

    private string $buf = '';
    private bool $pasting = false;
    private string $pasteBuf = '';

    /**
     * Bytes of the parked head sequence already scanned for a terminator
     * (sugar-core-001 linearization). Only the CSI/OSC/DCS park sites set
     * it; it is cleared whenever a sequence completes, a bare ESC resets
     * the machine mid-sequence, or the parked head is gone.
     */
    private int $scanResume = 0;

    /**
     * Whether the parked digit-led SS3 span (`ESC O <digits>[;<digits>]`)
     * has already consumed its `;`. Without it a resumed scan cannot tell
     * the first digit run from the modifier run, since both are digits.
     * Only meaningful while {@see $scanResume} is set by that park site.
     */
    private bool $ss3Semicolon = false;

    /**
     * Whether the parked head is a malformed digit-led SS3 span whose
     * printable tail is still being dropped (`ESC O 1;5;` then `3A` in the
     * next feed). The drop must survive the read boundary: resuming it as a
     * fresh span would print the tail as typed keys, and dropping at the
     * buffer end would leak the tail the same way. Only meaningful while
     * {@see $scanResume} is set by that park site.
     */
    private bool $ss3Dropping = false;

    /**
     * @param bool $sanitizePaste When true (default), bracketed-paste payloads
     *                            are run through
     *                            {@see Sanitize::untrustedForMarkedFrames()}
     *                            before being surfaced as a {@see PasteMsg},
     *                            so the FULL escape forgery surface a hostile
     *                            clipboard can carry is neutralized before it
     *                            reaches the model or the terminal: OSC-52
     *                            clipboard writes, OSC 1337 / kitty graphics
     *                            escapes, CSI SGR + cursor-motion + erase,
     *                            DEC private-mode switches (alt screen, mouse
     *                            tracking, re-armed bracketed paste), the
     *                            audible BEL, 8-bit C1 introducers and DEL —
     *                            and neither can a pasted sugar-mouse zone
     *                            sentinel (U+E000/U+E001), which survives a
     *                            plain ANSI sweep as well-formed text, forge
     *                            click/frame markup once the paste is echoed
     *                            into a zone-marked frame. Wired from
     *                            {@see ProgramOptions::$sanitizePaste}.
     *
     *                            When false the channel is BYTE-FAITHFUL by
     *                            design: even ESC and BEL pass verbatim. There
     *                            is deliberately NO always-strip ESC/BEL floor
     *                            on the opt-out path (the sugar-core-STEP-30
     *                            decision) — the flag is set by the program
     *                            author, never by the paste, and silently
     *                            rewriting opted-in raw bytes would betray the
     *                            byte-faithful raw contract the sugar-core-029
     *                            policy exists to serve. Callers wanting a
     *                            lighter sweep on an opted-out paste compose
     *                            {@see Sanitize::untrusted()} or
     *                            {@see Sanitize::controlChars()} themselves.
     */
    public function __construct(private readonly bool $sanitizePaste = true)
    {
    }

    /**
     * @return list<Msg>
     */
    public function parse(string $bytes): array
    {
        $this->buf .= $bytes;
        // A stale resume offset can only belong to the sequence that was
        // parked at the buffer head; if the head is gone (consumed,
        // flushed, or never an ESC) the scan restarts honestly from 0.
        if ($this->scanResume > 0
            && ($this->buf === '' || $this->buf[0] !== "\x1b" || $this->scanResume > strlen($this->buf))
        ) {
            $this->scanResume  = 0;
            $this->ss3Dropping = false;
        }
        $msgs = [];
        $i = 0;
        $len = strlen($this->buf);

        while ($i < $len) {
            // Inside a bracketed-paste envelope: collect raw bytes until
            // the CSI 201~ end marker is seen.
            if ($this->pasting) {
                $end = strpos($this->buf, self::PASTE_END, $i);
                if ($end === false) {
                    // Hold back a tail that could be the START of the end
                    // marker (`ESC [ 2 0` here, `1 ~` on the next read):
                    // moving it into pasteBuf meant the next strpos() could
                    // never see the whole marker, so a paste whose end marker
                    // straddled a read boundary never closed.
                    $keep = self::pasteEndPrefixAtTail($this->buf, $i, $len);
                    $this->pasteBuf .= substr($this->buf, $i, $len - $keep - $i);
                    $i = $len - $keep;
                    $this->surfaceOversizePaste($msgs);
                    break;
                }
                $this->pasteBuf .= substr($this->buf, $i, $end - $i);
                $msgs[]         = new PasteEndMsg();
                $msgs[]         = new PasteMsg($this->pastePayload($this->pasteBuf));
                $this->pasteBuf = '';
                $this->pasting  = false;
                $i = $end + strlen(self::PASTE_END);
                continue;
            }

            $b = $this->buf[$i];
            $code = ord($b);

            // ESC: maybe a CSI sequence, an SS3 sequence, an alt-prefixed
            // key, or a bare Escape.
            if ($code === 0x1b) {
                $remain = $len - $i;
                if ($remain === 1) {
                    break;
                }
                $next = $this->buf[$i + 1];
                if ($next === '[') {
                    if ($remain < 3) {
                        break;
                    }
                    // Resume at the saved scan offset when re-walking a
                    // parked incomplete CSI; fresh starts begin at the
                    // first parameter byte (sugar-core-001 linearization).
                    $j = $this->scanResume > 0 ? $i + $this->scanResume : $i + 2;
                    if ($j < $i + 2) {
                        $j = $i + 2;
                    }
                    while ($j < $len) {
                        $c = ord($this->buf[$j]);
                        $j++;
                        // sugar-core-029: a bare ESC mid-sequence resets the
                        // machine and the ESC re-reads as a NEW start — the
                        // abandoned parameters are dropped, the bytes after
                        // the ESC are never silently absorbed as params.
                        if ($c === 0x1b) {
                            $this->scanResume = 0;
                            $i = $j - 1;
                            continue 2;
                        }
                        if ($c >= 0x40 && $c <= 0x7e) {
                            $params = substr($this->buf, $i + 2, $j - $i - 3);
                            $final  = chr($c);
                            // Bracketed paste: switch into paste mode and
                            // consume the start marker. Subsequent bytes
                            // (including the eventual 201~) are handled
                            // by the pasting branch above.
                            if ($final === '~' && $params === '200') {
                                $this->pasting    = true;
                                $this->scanResume = 0;
                                $this->pasteBuf = '';
                                $msgs[]         = new PasteStartMsg();
                                $i = $j;
                                continue 2;
                            }
                            $msg = $this->decodeCsi($params, $final);
                            if ($msg !== null) {
                                $msgs[] = $msg;
                            }
                            $this->scanResume = 0;
                            $i = $j;
                            continue 2;
                        }
                    }
                    // Parked: no terminator in this buffer yet. Record how
                    // far the scan reached (offset from the sequence start
                    // = buffer head after the tail trim) so the next feed
                    // resumes here instead of re-walking the parked bytes.
                    $this->scanResume = $len - $i;
                    break;
                }
                if ($next === 'O') {
                    // A malformed digit-led span parked mid-drop resumes its
                    // printable tail here, so the drop covers the whole span
                    // across feeds exactly as a one-shot parse would.
                    if ($this->ss3Dropping && $this->scanResume > 0) {
                        $end = $this->skipMalformedSs3Tail($i + $this->scanResume, $len);
                        if ($end === null) {
                            $this->scanResume = $len - $i;
                            break;
                        }
                        $this->ss3Dropping = false;
                        $this->scanResume  = 0;
                        $i = $end;
                        continue;
                    }
                    // Digit-led SS3 (xterm legacy modified keys): ESC O
                    // <digits> [; <digits>] <final>. The first run is the
                    // key's own parameter (xterm sends "1") and the optional
                    // second run is the modifier. Any digit span is accepted,
                    // as sugar-input's EscapeDecoder does, so "ESC O 2;5A"
                    // is Ctrl+Up rather than a leaked ";5A". A span split
                    // across feeds parks until its final byte arrives.
                    if ($remain >= 3 && $this->buf[$i + 2] >= '0' && $this->buf[$i + 2] <= '9') {
                        // Resume at the parked offset when re-walking a span
                        // that was cut by the buffer end; fresh spans start
                        // at the first digit. A resumed offset is never below
                        // the first digit (a park needs >= 1 digit), so the
                        // walk never starts inside the ESC O prefix.
                        $resumed = $this->scanResume > 0;
                        $j       = $resumed ? $i + $this->scanResume : $i + 2;
                        $semi    = $resumed && $this->ss3Semicolon;
                        while ($j < $len) {
                            $d = $this->buf[$j];
                            if ($d >= '0' && $d <= '9') {
                                $j++;
                            } elseif (!$semi && $d === ';') {
                                $semi = true;
                                $j++;
                            } else {
                                break;
                            }
                        }
                        if ($j >= $len) {
                            // Parked mid-span: record how far the walk got so
                            // the next feed resumes at the first unscanned
                            // byte. The `;` flag rides alongside because the
                            // offset alone cannot tell the two digit runs apart.
                            $this->scanResume    = $len - $i;
                            $this->ss3Semicolon  = $semi;
                            $this->ss3Dropping   = false;
                            break;
                        }
                        // The span is complete (final byte, or a malformed
                        // non-final byte): the parked cursor is spent.
                        $this->scanResume = 0;
                        $c = ord($this->buf[$j]);
                        if ($c < 0x40 || $c > 0x7e) {
                            // Not a final byte: the span is malformed and is
                            // dropped. Only a span that has opened its `;`
                            // modifier is an attempted modified key, so only
                            // that span keeps a printable byte open, as CSI
                            // parameters do, and drops the tail to its real
                            // final byte. A bare `ESC O <digits>` followed by
                            // ordinary text is consumed alone, so the text is
                            // typed. ESC, a control byte or a high byte ends
                            // the drop and resyncs on itself.
                            if ($c >= 0x20 && $c < 0x40 && $semi) {
                                $end = $this->skipMalformedSs3Tail($j + 1, $len);
                                if ($end === null) {
                                    // The tail reaches the buffer end before
                                    // its final byte: park the drop at the
                                    // first unscanned byte, with the head ESC
                                    // kept so the next feed resumes it.
                                    $this->scanResume  = $len - $i;
                                    $this->ss3Dropping = true;
                                    break;
                                }
                                $i = $end;
                                continue;
                            }
                            if (!$semi) {
                                // Without a `;` only the SS3 key byte is
                                // consumed: the rest of the digit run is typed,
                                // as the pre-P1-3 single-byte SS3 read did.
                                $i += 3;
                                continue;
                            }
                            $i = $j;
                            continue;
                        }
                        // A bare digit run with no `;` cannot be a modified
                        // key, so its final is typed when it is not an SS3
                        // key final: `ESC O 1` then `x` types the `x` (not
                        // keypad 8), and `ESC O 2` then `Zx` types `Z` and `x`.
                        // Only a final that names a non-keypad SS3 key (`ESC O
                        // 1 P` is F1) is decoded as a key.
                        $final = chr($c);
                        if (!$semi && (strpos(self::SS3_KEYPAD_FINALS, $final) !== false
                            || $this->decodeSs3($final) === null)) {
                            // Only the SS3 key byte is consumed; the rest of
                            // the run is typed, so `ESC O 2024y` types `024y`.
                            $i += 3;
                            continue;
                        }
                        $msg = $this->decodeModifiedSs3(substr($this->buf, $i + 2, $j - $i - 2), chr($c));
                        if ($msg !== null) {
                            $msgs[] = $msg;
                        }
                        $i = $j + 1;
                        continue;
                    }
                    // SS3: ESC O <single byte>. Used for F1-F4 on most
                    // terminals (xterm sends "ESC O P" for F1, etc.).
                    if ($remain < 3) {
                        break;
                    }
                    // A C0 control or DEL cannot be an SS3 final: the SS3 state
                    // ends there, so only `ESC O` is dropped and the byte
                    // resumes the parse. Consuming it would lose the ESC that
                    // starts the next sequence (`ESC O ESC [ A` is Up, not `[A`).
                    $ss3Byte = ord($this->buf[$i + 2]);
                    if ($ss3Byte < 0x20 || $ss3Byte === 0x7f) {
                        $i += 2;
                        continue;
                    }
                    $msg = $this->decodeSs3($this->buf[$i + 2]);
                    if ($msg !== null) {
                        $msgs[] = $msg;
                    }
                    $i += 3;
                    continue;
                }
                if ($next === ']') {
                    // OSC: ESC ] payload (ST | BEL). Used for terminal
                    // queries (OSC 10/11/12 colour replies, OSC 52
                    // clipboard, OSC 0/2 title, etc.).
                    $scan = $this->scanStringTerminator(
                        $i + 2,
                        $this->scanResume > 0 ? max($i + 2, $i + $this->scanResume) : $i + 2,
                        $len,
                    );
                    if ($scan[0] === 'abort') {
                        // sugar-core-029: bare ESC mid-string resets the
                        // machine; the ESC re-reads as a new start.
                        $this->scanResume = 0;
                        $i = $scan[2];
                        continue;
                    }
                    if ($scan[0] === 'park') {
                        $this->scanResume = $scan[2] - $i;
                        break;
                    }
                    $this->scanResume = 0;
                    $msg = $this->decodeOsc($scan[1]);
                    if ($msg !== null) {
                        $msgs[] = $msg;
                    }
                    $i = $scan[2];
                    continue;
                }
                // DCS: ESC P payload ESC \ . Narrowly triggered when
                // the next byte is `>` (the XTVERSION reply marker)
                // so we don't shadow Alt-P keypresses (`ESC P` from
                // the user) for the general case.
                // A lone `ESC P` at the buffer end may be the head of that
                // reply split across reads, so it parks until the next byte
                // says whether it is `>` or an Alt+P key. If no byte follows
                // within the escape timeout, flushPending() promotes it to
                // Alt+Shift+P, the same as a lone ESC.
                if ($next === 'P' && $remain === 2) {
                    break;
                }
                if ($next === 'P' && $remain >= 3 && $this->buf[$i + 2] === '>') {
                    $scan = $this->scanStringTerminator(
                        $i + 2,
                        $this->scanResume > 0 ? max($i + 2, $i + $this->scanResume) : $i + 2,
                        $len,
                    );
                    if ($scan[0] === 'abort') {
                        $this->scanResume = 0;
                        $i = $scan[2];
                        continue;
                    }
                    if ($scan[0] === 'park') {
                        $this->scanResume = $scan[2] - $i;
                        break;
                    }
                    $this->scanResume = 0;
                    $msg = $this->decodeDcs($scan[1]);
                    if ($msg !== null) {
                        $msgs[] = $msg;
                    }
                    $i = $scan[2];
                    continue;
                }
                // Alt-prefixed key. The printable range (0x20-0x7e) covers
                // ordinary Alt+letter/digit/punctuation; DEL (0x7f, most
                // terminals' Backspace byte), Tab (0x09), and CR/LF
                // (0x0d/0x0a, Enter) are also valid decodeChar() inputs and
                // must be accepted here too - excluding them meant
                // Alt+Backspace/Alt+Enter/Alt+Tab decoded as a bare,
                // un-alt-flagged Escape (dropping just this ESC byte) plus a
                // second, unrelated non-alt KeyMsg from the leftover byte on
                // the next loop iteration - e.g. Alt+Backspace fired Escape
                // (which callers often bind to quit) immediately followed by
                // a plain Backspace, rather than one Alt+Backspace event.
                $code2 = ord($next);
                if (($code2 >= 0x20 && $code2 < 0x7f) || $code2 === 0x7f || $code2 === 0x09 || $code2 === 0x0d || $code2 === 0x0a || $code2 === 0x08) {
                    $msgs[] = $this->decodeChar($code2, alt: true);
                    $i += 2;
                    continue;
                }
                // Alt + non-ASCII rune (sugar-core audit C3): terminals send
                // Meta as ESC <bytes>, so Alt+é arrives as ESC C3 A9. The
                // printable set above is ASCII-only, and falling through to
                // the bare-Escape branch below silently dropped the alt flag
                // for EVERY non-ASCII keypress (Escape, then a plain rune
                // from the leftover bytes on the next pass). Mirror the
                // bubbletea rune-assembly law of the non-alt block: assemble
                // the full cluster after the ESC, park only a genuine
                // plausible partial, and degrade provably-broken or
                // overlong-encoded sequences exactly like the old branch did
                // (Escape, then the stray byte re-parses as non-alt garbage).
                // Single-codepoint framing keeps bubbletea parity: a combining
                // sequence after Alt+base still yields one alt-flagged Char
                // for the base plus plain Chars for the marks.
                if ($code2 >= 0xc0 && $code2 <= 0xf7) {
                    $seqLen = match (true) {
                        $code2 >= 0xf0 => 4,
                        $code2 >= 0xe0 => 3,
                        default => 2,   // 0xC0-0xDF: 2-byte sequences
                    };
                    $available = min($seqLen, $len - $i - 1);

                    $provenBroken = false;
                    for ($j = 1; $j < $available; $j++) {
                        $cb = ord($this->buf[$i + 1 + $j]);
                        if ($cb < 0x80 || $cb > 0xbf) {
                            $provenBroken = true;
                            break;
                        }
                    }
                    if ($provenBroken) {
                        $msgs[] = new KeyMsg(KeyType::Escape);
                        $i += 1;
                        continue;
                    }
                    if ($available < $seqLen) {
                        // Split read mid-rune: ESC + plausible lead parks in
                        // the buffer. Safe — hasPendingEscape()/flushPending()
                        // promote only a LONE ESC, never ESC + lead.
                        break;
                    }
                    $rune = substr($this->buf, $i + 1, $seqLen);
                    // Strict decode catches what the range scan cannot:
                    // overlong forms (C0/C1 leads) and out-of-range lead +
                    // continuation combinations.
                    if (!mb_check_encoding($rune, 'UTF-8')) {
                        $msgs[] = new KeyMsg(KeyType::Escape);
                        $i += 1;
                        continue;
                    }
                    $msgs[] = new KeyMsg(KeyType::Char, rune: $rune, alt: true);
                    $i += 1 + $seqLen;
                    continue;
                }
                $msgs[] = new KeyMsg(KeyType::Escape);
                $i += 1;
                continue;
            }

            // Follows charmbracelet/bubbletea rune assembly (no single
            // upstream symbol carries the name, so this stays narrative).
            // Detect UTF-8 lead bytes and assemble the full codepoint
            // before emitting — C0-0x7f bytes are single-byte ASCII.
            //
            // Cited fix (candy-tetris audit finding #2, 2026-09-30): this
            // block used to reuse the name `$len` for the sequence length,
            // clobbering the buffer-length that drives the `while ($i < $len)`
            // walk. Every multi-byte rune truncated the parse at its own
            // boundary and deferred the rest of the read to the NEXT read —
            // so the last bytes of a glyph burst (typically the `q` typed
            // right after) sat parked until further input arrived, soft-locking
            // the app. It also parked a lead byte unconditionally whenever the
            // buffer was shorter than the promised sequence, even when the few
            // bytes actually present already proved the sequence malformed
            // (e.g. `\xe2` followed by `q`) — a split read then poisoned the
            // buffer head forever: every later parse() broke at $i = 0 before
            // reaching any key. Fail-open law: only a *plausible* partial
            // (all bytes present so far are real continuations) may park;
            // anything undecodable is dropped one byte at a time and the
            // stream keeps draining.
            if ($code >= 0x80) {
                // Expected sequence length from the lead byte. A 1 here means
                // the byte cannot start a rune at all: a stray continuation
                // byte (0x80-0xBF) or an invalid lead (0xF8-0xFF).
                $seqLen = match (true) {
                    $code >= 0xf0 => 4,  // 0xF0-0xF7: 4-byte sequences
                    $code >= 0xe0 => 3,  // 0xE0-0xEF: 3-byte sequences (CJK)
                    $code >= 0xc0 => 2,  // 0xC0-0xDF: 2-byte sequences (Latin extend)
                    default       => 1,
                };
                $available = min($seqLen, $len - $i);

                // Any present byte after the lead that is not a continuation
                // (0x80-0xBF) disproves the sequence right now — never wait
                // for bytes that would contradict what is already in hand.
                $provenBroken = false;
                for ($j = 1; $j < $available; $j++) {
                    $cb = ord($this->buf[$i + $j]);
                    if ($cb < 0x80 || $cb > 0xbf) {
                        $provenBroken = true;
                        break;
                    }
                }
                if ($provenBroken) {
                    $i += 1;
                    continue;
                }
                // Genuine split mid-rune: every byte so far is a plausible
                // continuation and more are owed. Park until the next read —
                // same contract as the ESC/OSC branches.
                if ($available < $seqLen) {
                    break;
                }
                $rune = substr($this->buf, $i, $seqLen);
                // Strict decode catches what the range scan cannot: stray
                // single bytes ($seqLen 1), overlong forms (0xC0/0xC1 leads)
                // and out-of-range lead/continuation combinations. Dropping a
                // byte and re-walking is bounded — each pass advances $i.
                if ($seqLen === 1 || !mb_check_encoding($rune, 'UTF-8')) {
                    $i += 1;
                    continue;
                }
                $msgs[] = new KeyMsg(KeyType::Char, rune: $rune);
                $i += $seqLen;
                continue;
            }

            // sugar-core-029 documented policy: NUL never surfaces as
            // decoded text. A typed 0x00 (Ctrl+Space on old keyboards) is
            // meaningless as a Char rune and the default arm used to hand
            // callers a "\x00" text message; structured channels (paste,
            // raw) keep their bytes as documented instead.
            if ($code === 0x00) {
                $i += 1;
                continue;
            }

            $msgs[] = $this->decodeChar($code);
            $i += 1;
        }

        $this->buf = substr($this->buf, $i);

        // sugar-core-001 bounded refusal: an incomplete sequence that grew
        // past the envelope is dropped with a NAMED warning — never silent,
        // never unbounded. RawMsg is deliberately NOT the channel: Program
        // writes an input RawMsg's bytes back to the terminal verbatim, so
        // flushing attacker-chosen bytes there would be self-injection.
        if (!$this->pasting && strlen($this->buf) > self::MAX_INCOMPLETE_BYTES) {
            $msgs[] = new ExceptionMsg(new TerminalException(Lang::t('input.incomplete_overflow', [
                'limit' => self::MAX_INCOMPLETE_BYTES,
            ])));
            $this->buf         = '';
            $this->scanResume  = 0;
            $this->ss3Dropping = false;
        }

        return $msgs;
    }

    /**
     * Promotes a parked key once the escape timeout has passed with no
     * follow-up byte: a lone ESC is the Escape key, and a lone `ESC P` (held
     * for a possible XTVERSION reply) is Alt+Shift+P, as it decodes when the
     * next byte is not `>`.
     */
    public function flushPending(): ?Msg
    {
        // Inside a paste, a buffered ESC is the head of the end marker (or a
        // pasted byte), never an Escape key: promoting it would both inject a
        // keystroke into the paste and eat the byte the marker needs.
        if ($this->buf === '' || $this->pasting) {
            return null;
        }
        if ($this->buf === "\x1b") {
            $this->buf = '';
            return new KeyMsg(KeyType::Escape);
        }
        if ($this->buf === "\x1bP") {
            $this->buf = '';
            return $this->decodeChar(0x50, true);
        }
        return null;
    }

    /**
     * True when the parser is holding a lone ESC, or a lone `ESC P`, awaiting
     * disambiguation. {@see \SugarCraft\Core\Program} polls this so it can
     * promote the held key after a short timeout via {@see flushPending()}.
     */
    public function hasPendingEscape(): bool
    {
        return !$this->pasting && ($this->buf === "\x1b" || $this->buf === "\x1bP");
    }

    /**
     * True while inside a bracketed-paste envelope whose end marker has not
     * arrived yet. {@see \SugarCraft\Core\Program} polls this after each
     * read to arm the {@see PASTE_IDLE_TIMEOUT} stale-paste recovery.
     */
    public function isPasting(): bool
    {
        return $this->pasting;
    }

    /**
     * Close a paste envelope whose `CSI 201~` never came, exactly as the
     * marker would have: a {@see PasteEndMsg} followed by a {@see PasteMsg}
     * with whatever was collected — including a held-back tail that looked
     * like the start of the marker, since with the marker gone it was pasted
     * text. Afterwards the reader is back in key mode, so the next byte is a
     * keystroke again. Returns an empty list when no paste is open.
     *
     * @return list<Msg>
     */
    public function flushStalePaste(): array
    {
        if (!$this->pasting) {
            return [];
        }
        $raw = $this->pasteBuf . $this->buf;
        $this->pasteBuf = '';
        $this->buf      = '';
        $this->pasting  = false;
        return [new PasteEndMsg(), new PasteMsg($this->pastePayload($raw))];
    }

    /**
     * Paste content is attacker-influenced (whatever was on the clipboard);
     * neutralize embedded escapes/control bytes AND the sugar-mouse zone
     * sentinels (U+E000/U+E001) by default — sentinels survive a plain ANSI
     * sweep as well-formed text and would forge click/frame markup once
     * echoed into a marked frame. Opt out via ProgramOptions::$sanitizePaste;
     * the opt-out is BYTE-FAITHFUL by design — deliberately NO always-strip
     * ESC/BEL floor is applied to opted-out raw bytes (the sugar-core-STEP-30
     * decision; see the constructor docblock for the full rationale).
     */
    private function pastePayload(string $raw): string
    {
        if (!$this->sanitizePaste) {
            // Documented raw channel (constructor docblock): pasted
            // NUL/0x1C-0x1F bytes pass through verbatim. This is the
            // sugar-core-029 policy choice — structured channels keep raw
            // when explicitly opted, decoded TEXT never carries NUL (the
            // text path drops it, see parse()).
            return $raw;
        }
        // Sanitize::untrustedForMarkedFrames already drops NUL and the
        // file/group/record/unit separators along with the ANSI sweep —
        // the paste-strip policy is pinned in tests/InputReaderTest.php
        // against exactly this call.
        return Sanitize::untrustedForMarkedFrames($raw);
    }

    /**
     * Length of the longest proper prefix of {@see PASTE_END} that `$buf`
     * ends with, looking no further back than `$from`.
     */
    private static function pasteEndPrefixAtTail(string $buf, int $from, int $len): int
    {
        for ($k = min(strlen(self::PASTE_END) - 1, $len - $from); $k > 0; $k--) {
            if (substr_compare($buf, substr(self::PASTE_END, 0, $k), $len - $k, $k) === 0) {
                return $k;
            }
        }
        return 0;
    }

    /**
     * Surface the collected paste bytes as a {@see PasteMsg} once they pass
     * {@see MAX_PASTE_BYTES}, staying inside the envelope. The cut backs off
     * an incomplete trailing UTF-8 sequence so a multibyte character is never
     * split between two messages (which the sanitizer would mangle).
     *
     * @param list<Msg> $msgs
     */
    private function surfaceOversizePaste(array &$msgs): void
    {
        $size = strlen($this->pasteBuf);
        if ($size < self::MAX_PASTE_BYTES) {
            return;
        }
        $cut = $size;
        // WHY no `$back <= $size` bound: the guard above proves $size >=
        // MAX_PASTE_BYTES, so the 3-byte walk-back can never index below
        // zero; the bound was provably dead.
        for ($back = 1; $back <= 3; $back++) {
            $b = ord($this->pasteBuf[$size - $back]);
            if (($b & 0xc0) === 0x80) {
                continue; // continuation byte — keep looking for its lead
            }
            $need = match (true) {
                ($b & 0xe0) === 0xc0 => 2,
                ($b & 0xf0) === 0xe0 => 3,
                ($b & 0xf8) === 0xf0 => 4,
                default              => 1,
            };
            if ($need > $back) {
                $cut = $size - $back; // lead byte whose sequence is not complete yet
            }
            break;
        }
        $msgs[] = new PasteMsg($this->pastePayload(substr($this->pasteBuf, 0, $cut)));
        $this->pasteBuf = substr($this->pasteBuf, $cut);
    }

    /**
     * Bytes typed before the terminal was in raw mode, as the user typed them:
     * until then the terminal driver turns the carriage return of the Enter key
     * into a line feed (ICRNL), which here would read as a typed Ctrl+J.
     */
    public static function typedAhead(string $bytes): string
    {
        return strtr($bytes, "\n", "\r");
    }

    private function decodeChar(int $code, bool $alt = false): KeyMsg
    {
        return match (true) {
            $code === 0x09 => new KeyMsg(KeyType::Tab, alt: $alt),
            $code === 0x0d => new KeyMsg(KeyType::Enter, alt: $alt),
            $code === 0x0a => new LineFeedMsg(alt: $alt),
            $code === 0x7f, $code === 0x08
                          => new KeyMsg(KeyType::Backspace, alt: $alt),
            $code === 0x20 => new KeyMsg(KeyType::Space, rune: ' ', alt: $alt),
            $code === 0x1b => new KeyMsg(KeyType::Escape, alt: $alt),
            $code >= 1 && $code <= 26
                          => new KeyMsg(KeyType::Char, rune: chr(0x60 + $code), alt: $alt, ctrl: true),
            $code >= 0x20 && $code < 0x7f
                          => new KeyMsg(KeyType::Char, rune: chr($code), alt: $alt),
            default        => new KeyMsg(KeyType::Char, rune: chr($code), alt: $alt),
        };
    }

    private function decodeCsi(string $params, string $final): ?Msg
    {
        // Focus reporting (CSI ?1004h): ESC[I → focus in, ESC[O → focus out.
        if ($params === '') {
            if ($final === 'I') {
                return new FocusGainedMsg();
            }
            if ($final === 'O') {
                return new BlurMsg();
            }
        }

        // SGR-encoded mouse (CSI ?1006h): ESC[< b ; x ; y M|m
        if (($final === 'M' || $final === 'm') && isset($params[0]) && $params[0] === '<') {
            return $this->decodeSgrMouse(substr($params, 1), $final === 'M');
        }

        // DSR cursor-position report (reply to CSI 6n): CSI <row> ; <col> R.
        // F3 also sends `CSI R` but with no params, so the digit prefix
        // tells the two apart.
        if ($final === 'R' && $params !== '' && preg_match('/^(\d+);(\d+)$/', $params, $m) === 1) {
            return new CursorPositionMsg((int) $m[1], (int) $m[2]);
        }

        // Kitty keyboard flag report (reply to `CSI ? u`): CSI ? <flags> u.
        if ($final === 'u' && isset($params[0]) && $params[0] === '?'
            && preg_match('/^\?(\d+)$/', $params, $m) === 1) {
            return new KeyboardEnhancementsMsg((int) $m[1]);
        }

        // Kitty per-key event format: CSI <code>[;<mod>[:<event>]][;<text>] u.
        // Press is the default; event 2 = repeat, 3 = release. We dispatch
        // to KeyPressMsg / KeyRepeatMsg / KeyReleaseMsg so handlers can
        // pattern match on instanceof, while still satisfying the
        // existing `instanceof KeyMsg` checks.
        if ($final === 'u' && $params !== '' && ctype_digit($params[0])) {
            return $this->decodeKittyKey($params);
        }

        // DECRPM mode report (reply to DECRQM): CSI [?] <mode> ; <state> $ y.
        // The intermediate `$` is collected into params by the CSI loop,
        // so params ends in `$` and final is `y`.
        if ($final === 'y' && str_ends_with($params, '$')) {
            $body    = substr($params, 0, -1);
            $private = isset($body[0]) && $body[0] === '?';
            $core    = $private ? substr($body, 1) : $body;
            if (preg_match('/^(\d+);(\d+)$/', $core, $m) === 1) {
                $state = ModeState::tryFrom((int) $m[2]);
                if ($state !== null) {
                    return new ModeReportMsg((int) $m[1], $private, $state);
                }
            }
        }

        // xterm modifyOtherKeys report: CSI 27 ; <mods> ; <keysym> ~. A key
        // with no dedicated CSI form arrives wrapped this way under
        // modifyOtherKeys=1/2, so the keysym names the key. Ordinary keystrokes
        // never produce this shape, so decoding it is always safe.
        if ($final === '~' && preg_match('/^27;(\d{1,9});(\d{1,9})$/', $params, $mk) === 1) {
            return $this->decodeModifyOtherKeys((int) $mk[1], (int) $mk[2]);
        }

        // Modified key sequences carry a `;<mod>` suffix on the params,
        // e.g. `CSI 1;5A` (ctrl-Up) or `CSI 15;3~` (alt-F5). Strip the
        // modifier off here so the key-lookup match below stays simple.
        $mods = null;
        $keyParams = $params;
        if (preg_match('/^(\d*);(\d+)$/', $params, $mm) === 1) {
            $mods = Modifiers::fromXtermMod((int) $mm[2]);
            $keyParams = $mm[1]; // may be '' (for `;<mod>`) or a digit string
        }

        $key = match ($final) {
            'A' => new KeyMsg(KeyType::Up),
            'B' => new KeyMsg(KeyType::Down),
            'C' => new KeyMsg(KeyType::Right),
            'D' => new KeyMsg(KeyType::Left),
            'H' => new KeyMsg(KeyType::Home),
            'F' => new KeyMsg(KeyType::End),
            'P' => new KeyMsg(KeyType::F1),
            'Q' => new KeyMsg(KeyType::F2),
            'R' => new KeyMsg(KeyType::F3),
            'S' => new KeyMsg(KeyType::F4),
            // Modified Tab. The raw 0x09 byte has no room to carry a
            // modifier, so xterm-family terminals report Ctrl+Tab as
            // `CSI 1;5I` and Ctrl+Shift+Tab as `CSI 1;6I`. Unmodified
            // `CSI I` (empty params) is the focus-in report and is
            // already returned above, so reaching here always means a
            // parameterised — i.e. modified — Tab.
            'I' => new KeyMsg(KeyType::Tab),
            // Shift+Tab, the one modified Tab that does NOT use the `CSI 1;<mod>I`
            // form. Every xterm-family terminal spells backtab `CSI Z` instead,
            // carrying the modifier in the final byte rather than in a
            // parameter — so the `;<mod>` strip above finds nothing and $mods
            // stays null. Set shift here rather than leaving it to that block.
            //
            // Without this arm `CSI Z` fell straight through to `default =>
            // null` and was dropped by the reader, which meant no application
            // on sugar-core could bind Shift+Tab at all: a handler could be
            // written and would simply never fire.
            //
            // A terminal that sends the parameterised `CSI 1;2Z` still works —
            // $mods is then non-null and the rebuild below merges shift in
            // from it, landing on the same message.
            //
            // WHAT THIS COMMENT USED TO SAY, and why the code changed: the
            // rebuild below was *total*, so it held only where the parameter
            // already encoded shift. Every parameter whose xterm modifier has
            // the shift bit CLEAR — `1;3Z` (alt), `1;5Z` (ctrl), `1;7Z`
            // (ctrl+alt) — was rebuilt from $mods alone and came back without
            // the shift this final byte is the whole meaning of. The comment
            // named only `1;5Z` and declined the fix on the grounds that no
            // xterm-family terminal emits it. That reasoning was right about
            // the emitter and wrong about the size: it is a three-member
            // family, not one shape, so a fix scoped to `1;5` would have been
            // wrong. The rebuild now ORs rather than replaces, which fixes the
            // whole family at once and is a no-op for every other arm — `'Z'`
            // is the only entry in this table that sets a modifier flag of its
            // own.
            'Z' => new KeyMsg(KeyType::Tab, shift: true),
            '~' => match ($keyParams) {
                '1', '7' => new KeyMsg(KeyType::Home),
                '2'      => new KeyMsg(KeyType::Insert),
                '4', '8' => new KeyMsg(KeyType::End),
                '3'      => new KeyMsg(KeyType::Delete),
                '5'      => new KeyMsg(KeyType::PageUp),
                '6'      => new KeyMsg(KeyType::PageDown),
                '11'     => new KeyMsg(KeyType::F1),
                '12'     => new KeyMsg(KeyType::F2),
                '13'     => new KeyMsg(KeyType::F3),
                '14'     => new KeyMsg(KeyType::F4),
                '15'     => new KeyMsg(KeyType::F5),
                '17'     => new KeyMsg(KeyType::F6),
                '18'     => new KeyMsg(KeyType::F7),
                '19'     => new KeyMsg(KeyType::F8),
                '20'     => new KeyMsg(KeyType::F9),
                '21'     => new KeyMsg(KeyType::F10),
                '23'     => new KeyMsg(KeyType::F11),
                '24'     => new KeyMsg(KeyType::F12),
                // F13-F20 use the VT220 numbering, which skips 27 and 30:
                // those codes are unassigned and fall through to null.
                '25'     => new KeyMsg(KeyType::F13),
                '26'     => new KeyMsg(KeyType::F14),
                '28'     => new KeyMsg(KeyType::F15),
                '29'     => new KeyMsg(KeyType::F16),
                '31'     => new KeyMsg(KeyType::F17),
                '32'     => new KeyMsg(KeyType::F18),
                '33'     => new KeyMsg(KeyType::F19),
                '34'     => new KeyMsg(KeyType::F20),
                // F21-F24 continue the same numbering (35..38), as sugar-input's
                // TILDE_FUNCTION_KEYS does. Menu and Pause have no tilde code:
                // 29~ is F16 in this numbering, and xterm defines no sequence
                // for Pause. They surface only through the Kitty path (57363,
                // 57362).
                '35'     => new KeyMsg(KeyType::F21),
                '36'     => new KeyMsg(KeyType::F22),
                '37'     => new KeyMsg(KeyType::F23),
                '38'     => new KeyMsg(KeyType::F24),
                default  => null,
            },
            default => null,
        };

        if ($key !== null && $mods !== null) {
            // MERGE, do not replace. A `;<mod>` parameter and a final byte are
            // two independent modifier channels, and a key can arrive carrying
            // both: `CSI 1;5Z` spells ctrl in the parameter and shift in the
            // `Z`. Overwriting with $mods alone dropped whichever half the
            // arm above had set, so ORing is what makes the two channels
            // additive. Every arm other than `'Z'` builds its KeyMsg with all
            // three flags false, so for them this is exactly the old
            // assignment.
            $key = new KeyMsg(
                $key->type,
                $key->rune,
                alt:   $mods->alt   || $key->alt,
                ctrl:  $mods->ctrl  || $key->ctrl,
                shift: $mods->shift || $key->shift,
            );
        }
        return $key;
    }

    /**
     * Locate an OSC terminator starting at byte $start in the buffer.
     * Returns `[payload, next_i]` or null if the terminator hasn't
     * arrived yet. OSC strings end with either `\x07` (BEL) or the
     * two-byte ST sequence `ESC \`.
     *
     * @return array{0:string,1:int}|null
     */
    /**
     * Scan a string-sequence payload (OSC / DCS share the grammar:
     * terminated by BEL or ST = ESC-backslash) from a resume offset.
     *
     * Returns one of:
     *  - ['done',  payload, index-after-terminator]
     *  - ['park',  '',      offset-to-resume-from]   (incomplete; a lone
     *    trailing ESC is held back so its ESC/ST lookahead re-evaluates
     *    when the next feed arrives)
     *  - ['abort', '',      index-of-bare-ESC]       (sugar-core-029: an
     *    ESC that is not the head of an ST resets the machine; the caller
     *    re-reads from that ESC instead of absorbing the tail as payload)
     *
     * @return array{0:'done'|'park'|'abort', 1:string, 2:int}
     */
    private function scanStringTerminator(int $payloadStart, int $scanFrom, int $len): array
    {
        for ($k = max($payloadStart, $scanFrom); $k < $len; $k++) {
            $c = $this->buf[$k];
            if ($c === self::BEL) {
                return ['done', substr($this->buf, $payloadStart, $k - $payloadStart), $k + 1];
            }
            if ($c === "\x1b") {
                if ($k + 1 >= $len) {
                    return ['park', '', $k];
                }
                if ($this->buf[$k + 1] === '\\') {
                    return ['done', substr($this->buf, $payloadStart, $k - $payloadStart), $k + 2];
                }
                return ['abort', '', $k];
            }
        }
        return ['park', '', $len];
    }

    /**
     * Decode a Kitty progressive-keyboard per-key event payload (the
     * params of a `CSI ... u` sequence). Format:
     *
     *     <code>[:<alt-code>:<base-code>][;<modifiers>[:<event>]][;<text>...]
     *
     * `<event>`: 1 (press, default), 2 (repeat), 3 (release).
     * Returns one of {@see KeyPressMsg} / {@see KeyRepeatMsg} /
     * {@see KeyReleaseMsg}.
     */
    private function decodeKittyKey(string $params): KeyMsg
    {
        // Split into the three semicolon-separated sections; each
        // section may contain colon sub-fields.
        $sections = explode(';', $params);
        $sectionCount = count($sections);
        $codePart = $sections[0];
        $modPart  = $sectionCount > 1 ? $sections[1] : '1';
        $textPart = $sectionCount > 2 ? $sections[2] : '';

        // Primary code is the first colon-sub-field of section 0.
        $code = (int) explode(':', $codePart)[0];

        // Section 1 carries `<modifiers>:<event>`; both default to 1.
        $modBits = explode(':', $modPart);
        $modByte = (int) ($modBits[0] === '' ? '1' : $modBits[0]);
        $event   = (int) ($modBits[1] ?? '1');
        $mods    = Modifiers::fromXtermMod($modByte);

        // Optional text section is colon-separated decimal codepoints.
        $text = '';
        if ($textPart !== '') {
            foreach (explode(':', $textPart) as $cp) {
                if ($cp !== '' && ctype_digit($cp)) {
                    $text .= mb_chr((int) $cp, 'UTF-8');
                }
            }
        }

        // Kitty progressive keyboard protocol routes named functional
        // keys (arrows, F-keys, keypad, media, locks, modifier-as-key)
        // through the Private Use Area (0xE000+).
        $kittyMap = KeyType::kittyFunctionalKeys();

        // Map well-known codepoints to KeyType; otherwise treat as
        // printable Char with the rune from `$text` (preferred) or the
        // codepoint itself.
        [$type, $rune] = match (true) {
            $code === 9              => [KeyType::Tab,       ''],
            $code === 13             => [KeyType::Enter,     ''],
            $code === 27             => [KeyType::Escape,    ''],
            $code === 32             => [KeyType::Space,     ' '],
            $code === 127            => [KeyType::Backspace, ''],
            isset($kittyMap[$code])  => [$kittyMap[$code],   ''],
            default                  => [KeyType::Char, $text !== '' ? $text : mb_chr($code, 'UTF-8')],
        };

        $cls = match ($event) {
            3       => KeyReleaseMsg::class,
            2       => KeyRepeatMsg::class,
            default => KeyPressMsg::class,
        };

        return new $cls(
            $type,
            (string) $rune,
            alt:   $mods->alt,
            ctrl:  $mods->ctrl,
            shift: $mods->shift,
        );
    }

    /**
     * Decode a DCS payload the caller already located and stripped of
     * its terminator. Only the XTVERSION reply (`>|<name version>`)
     * carries meaning for us today; every other DCS answer decodes to
     * null. Callers treat null as "nothing to dispatch", so unknown
     * replies are absorbed silently like unsolicited bytes elsewhere.
     */
    private function decodeDcs(string $payload): ?Msg
    {
        // XTVERSION reply: `> | <terminal name and version>`. The
        // leading `>` is the request-marker (we filter on it before
        // calling) and `|` is the response separator.
        if (str_starts_with($payload, '>|')) {
            return new TerminalVersionMsg(substr($payload, 2));
        }
        return null;
    }

    private function decodeOsc(string $payload): ?Msg
    {
        // OSC 10 / 11 / 12: foreground / background / cursor colour
        // reports. Format is `<num>;rgb:RRRR/GGGG/BBBB` — each channel
        // is 1-4 hex digits and we squash to 8-bit.
        if (preg_match('/^(10|11|12);rgb:([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})$/', $payload, $m) === 1) {
            $r = self::scaleHex($m[2]);
            $g = self::scaleHex($m[3]);
            $b = self::scaleHex($m[4]);
            return match ($m[1]) {
                '10'    => new ForegroundColorMsg($r, $g, $b),
                '11'    => new BackgroundColorMsg($r, $g, $b),
                default => new CursorColorMsg($r, $g, $b),
            };
        }

        // OSC 52: clipboard reply. Format is `52;<selection-bytes>;<base64>`.
        // The selection token is normally a single character (c/p/s/0-7)
        // but spec allows multiple, so we accept anything non-`;`.
        if (preg_match('/^52;([^;]*);([A-Za-z0-9+\/=]*)$/', $payload, $m) === 1) {
            $selection = $m[1] === '' ? 'c' : $m[1][0];
            $decoded = base64_decode($m[2], true);
            if ($decoded === false) {
                return null;
            }
            return new ClipboardMsg($decoded, $selection);
        }

        return null;
    }

    /**
     * Convert a 1-4 digit hex string into an 8-bit channel value. The
     * terminal reports channels at the resolution it has available
     * (xterm uses 4 hex digits = 16 bits per channel) so we scale down
     * proportionally to the [0, 255] range we expose.
     */
    private static function scaleHex(string $hex): int
    {
        $maxFor = (1 << (4 * strlen($hex))) - 1;
        $value = (int) hexdec($hex);
        return (int) round(($value / $maxFor) * 255);
    }

    private const BEL = "\x07";

    /**
     * The SS3 finals that decodeSs3() maps to keypad keys and Enter (DECKPAM):
     * `l m p-y` and `M`. A digit-led span without a modifier cannot end on one
     * of these as a keypad key, so the byte reads as typed text.
     */
    private const SS3_KEYPAD_FINALS = 'lmMpqrstuvwxy';

    /**
     * Walk the printable tail of a malformed digit-led SS3 span from `$from`
     * and return the offset just past it: past the real final byte (0x40-0x7E),
     * or at the first ESC, control or high byte that ends the drop and resyncs.
     * Returns null when the buffer ends first, so the caller parks the drop.
     */
    private function skipMalformedSs3Tail(int $from, int $len): ?int
    {
        $k = $from;
        while ($k < $len) {
            $e = ord($this->buf[$k]);
            if ($e < 0x20 || $e > 0x7e) {
                return $k;
            }
            $k++;
            if ($e >= 0x40) {
                return $k;
            }
        }
        return null;
    }

    /**
     * Decode a digit-led SS3 span, `ESC O <digits>[;<mod>] <final>`.
     *
     * The span is resolved against the SS3 final table only, never the CSI
     * table: a CSI reading would take `ESC O 1;5R` for a cursor-position
     * report, and `ESC O 1;5~` for a tilde key. A malformed span (oversized
     * run, empty or zero modifier, unknown final) yields null, so it is
     * consumed without an event.
     *
     * Mirrors sugar-input's EscapeDecoder::handleSS3 digit branch.
     */
    private function decodeModifiedSs3(string $span, string $final): ?Msg
    {
        $runs = explode(';', $span);
        foreach ($runs as $run) {
            if (strlen($run) > 9) {
                return null;
            }
        }
        $mods = null;
        if (count($runs) === 2) {
            // The modifier is 1 + bitmask; an empty or zero modifier is
            // malformed and would otherwise de-base to a fabricated mask.
            if ($runs[1] === '' || (int) $runs[1] < 1) {
                return null;
            }
            $mods = Modifiers::fromXtermMod((int) $runs[1]);
        }
        $key = $this->decodeSs3($final);
        if (!$key instanceof KeyMsg || $mods === null) {
            return $key;
        }
        return new KeyMsg(
            $key->type,
            $key->rune,
            alt:   $mods->alt   || $key->alt,
            ctrl:  $mods->ctrl  || $key->ctrl,
            shift: $mods->shift || $key->shift,
        );
    }

    /**
     * Decode an xterm modifyOtherKeys report, `CSI 27 ; <mods> ; <keysym> ~`.
     *
     * The keysym is an X11 keysym, not a Kitty functional codepoint, so the
     * two ranges are read separately: printable ASCII, the Latin-1 and BMP
     * characters below the surrogates, and the control keysyms by value, the
     * X11 function block through {@see X11_KEYSYM_MAP}
     * (consulted before the Kitty range, since 0xFF00 outranks 0xE000), and
     * the rest of 0xE000 and up through the Kitty functional table. Anything
     * unnamed yields null and is consumed without an event.
     *
     * This shares its keysym layout with sugar-input's
     * EscapeDecoder::modifyOtherKeysName but is not a copy of it. Two
     * keysyms read differently here, and both are pinned by InputReaderTest:
     * 0xFFFF (X11 Delete) is named as Delete, where sugar-input drops it as
     * unknown, and the Latin-1 and BMP keysyms 0xA0-0xD7FF are characters,
     * where sugar-input drops them. Until the P1-3 façade makes sugar-input a
     * core adapter, the two decoders disagree on those bytes.
     */
    private function decodeModifyOtherKeys(int $mods, int $keysym): ?KeyMsg
    {
        // The modifier field is 1 + bitmask. Zero is malformed, and would
        // fabricate every modifier bit if it reached the bitmask.
        if ($mods < 1) {
            return null;
        }
        $m = Modifiers::fromXtermMod($mods);

        if ($keysym === 32) {
            $type = KeyType::Space;
            $rune = ' ';
        } elseif ($keysym >= 33 && $keysym <= 126) {
            $type = KeyType::Char;
            $rune = chr($keysym);
        } elseif ($keysym >= 0xA0 && $keysym <= 0xD7FF) {
            // Latin-1 and BMP keysyms below the surrogates are the code point
            // itself, so Alt+é (233) and Ctrl+α (945) arrive as characters.
            $type = KeyType::Char;
            $rune = mb_chr($keysym, 'UTF-8');
        } elseif ($keysym === 9|| $keysym === 13 || $keysym === 27 || $keysym === 127) {
            $type = match ($keysym) {
                9       => KeyType::Tab,
                13      => KeyType::Enter,
                27      => KeyType::Escape,
                default => KeyType::Backspace,
            };
            $rune = '';
        } elseif ($keysym >= 0xFF00 && $keysym <= 0xFFFF) {
            $type = self::X11_KEYSYM_MAP[$keysym] ?? null;
            $rune = '';
        } elseif ($keysym >= 0xE000) {
            $type = KeyType::kittyFunctionalKeys()[$keysym] ?? null;
            $rune = '';
        } else {
            $type = null;
            $rune = '';
        }
        if ($type === null) {
            return null;
        }
        return new KeyMsg($type, $rune, alt: $m->alt, ctrl: $m->ctrl, shift: $m->shift);
    }

    /**
     * X11 function-keysym block (0xFF00-0xFFFF) names for modifyOtherKeys
     * reports. Only keysyms with a KeyType of their own appear; Pause (0xFF13),
     * Select (0xFF60) and KP_Space stay unmapped rather than inventing names.
     */
    private const X11_KEYSYM_MAP = [
        0xFF08 => KeyType::Backspace,
        0xFF09 => KeyType::Tab,
        0xFF0D => KeyType::Enter,
        0xFF1B => KeyType::Escape,
        0xFF50 => KeyType::Home,
        0xFF51 => KeyType::Left,
        0xFF52 => KeyType::Up,
        0xFF53 => KeyType::Right,
        0xFF54 => KeyType::Down,
        0xFF55 => KeyType::PageUp,
        0xFF56 => KeyType::PageDown,
        0xFF57 => KeyType::End,
        0xFF63 => KeyType::Insert,
        0xFFFF => KeyType::Delete,
        0xFFBE => KeyType::F1,  0xFFBF => KeyType::F2,  0xFFC0 => KeyType::F3,  0xFFC1 => KeyType::F4,
        0xFFC2 => KeyType::F5,  0xFFC3 => KeyType::F6,  0xFFC4 => KeyType::F7,  0xFFC5 => KeyType::F8,
        0xFFC6 => KeyType::F9,  0xFFC7 => KeyType::F10, 0xFFC8 => KeyType::F11, 0xFFC9 => KeyType::F12,
        0xFFCA => KeyType::F13, 0xFFCB => KeyType::F14, 0xFFCC => KeyType::F15, 0xFFCD => KeyType::F16,
        0xFFCE => KeyType::F17, 0xFFCF => KeyType::F18, 0xFFD0 => KeyType::F19, 0xFFD1 => KeyType::F20,
        0xFFD2 => KeyType::F21, 0xFFD3 => KeyType::F22, 0xFFD4 => KeyType::F23, 0xFFD5 => KeyType::F24,
        0xFF8D => KeyType::KpEnter,
        0xFF95 => KeyType::KpHome,
        0xFF96 => KeyType::KpLeft,
        0xFF97 => KeyType::KpUp,
        0xFF98 => KeyType::KpRight,
        0xFF99 => KeyType::KpDown,
        0xFF9A => KeyType::KpPageUp,
        0xFF9B => KeyType::KpPageDown,
        0xFF9C => KeyType::KpEnd,
        0xFF9D => KeyType::KpBegin,
        0xFF9E => KeyType::KpInsert,
        0xFF9F => KeyType::KpDelete,
        0xFFAA => KeyType::KpMultiply,
        0xFFAB => KeyType::KpAdd,
        0xFFAC => KeyType::KpSeparator,
        0xFFAD => KeyType::KpSubtract,
        0xFFAE => KeyType::KpDecimal,
        0xFFAF => KeyType::KpDivide,
        0xFFB0 => KeyType::Kp0, 0xFFB1 => KeyType::Kp1, 0xFFB2 => KeyType::Kp2, 0xFFB3 => KeyType::Kp3,
        0xFFB4 => KeyType::Kp4, 0xFFB5 => KeyType::Kp5, 0xFFB6 => KeyType::Kp6, 0xFFB7 => KeyType::Kp7,
        0xFFB8 => KeyType::Kp8, 0xFFB9 => KeyType::Kp9,
        0xFFBD => KeyType::KpEqual,
    ];

    /**
     * Decode an SS3 final byte (the byte after `ESC O`). Most terminals
     * use SS3 for F1-F4 — F5+ generally come back as CSI ~ sequences.
     */
    private function decodeSs3(string $final): ?Msg
    {
        return match ($final) {
            'P' => new KeyMsg(KeyType::F1),
            'Q' => new KeyMsg(KeyType::F2),
            'R' => new KeyMsg(KeyType::F3),
            'S' => new KeyMsg(KeyType::F4),
            'A' => new KeyMsg(KeyType::Up),
            'B' => new KeyMsg(KeyType::Down),
            'C' => new KeyMsg(KeyType::Right),
            'D' => new KeyMsg(KeyType::Left),
            'H' => new KeyMsg(KeyType::Home),
            'F' => new KeyMsg(KeyType::End),
            // Application keypad (DECKPAM, ESC =): Op..Oy are keypad 0..9,
            // Ol the decimal separator and Om minus. ESC O M is keypad Enter
            // and surfaces as plain Enter, not KpEnter: DECKPAM predates the
            // KP* names. Kitty 57414 is the one that reports KpEnter.
            'p' => new KeyMsg(KeyType::Kp0),
            'q' => new KeyMsg(KeyType::Kp1),
            'r' => new KeyMsg(KeyType::Kp2),
            's' => new KeyMsg(KeyType::Kp3),
            't' => new KeyMsg(KeyType::Kp4),
            'u' => new KeyMsg(KeyType::Kp5),
            'v' => new KeyMsg(KeyType::Kp6),
            'w' => new KeyMsg(KeyType::Kp7),
            'x' => new KeyMsg(KeyType::Kp8),
            'y' => new KeyMsg(KeyType::Kp9),
            'l' => new KeyMsg(KeyType::KpDecimal),
            'm' => new KeyMsg(KeyType::KpSubtract),
            // Om is minus; the remaining operator keys are Oj multiply, Ok add,
            // On decimal and Oo divide.
            'j' => new KeyMsg(KeyType::KpMultiply),
            'k' => new KeyMsg(KeyType::KpAdd),
            'n' => new KeyMsg(KeyType::KpDecimal),
            'o' => new KeyMsg(KeyType::KpDivide),
            'M' => new KeyMsg(KeyType::Enter),
            default => null,
        };
    }

    private function decodeSgrMouse(string $params, bool $press): ?MouseMsg
    {
        $parts = explode(';', $params);
        if (count($parts) !== 3) {
            return null;
        }
        $b = (int) $parts[0];
        $x = (int) $parts[1];
        $y = (int) $parts[2];

        $shift = ($b & 0x04) !== 0;
        $alt   = ($b & 0x08) !== 0;
        $ctrl  = ($b & 0x10) !== 0;

        $isMotion = ($b & 0x20) !== 0;
        $isWheel  = ($b & 0x40) !== 0;
        $isExtra  = ($b & 0x80) !== 0;
        $btnBits  = $b & 0x03;

        if ($isWheel) {
            /* Direction is the LOW bit alone (xterm SGR: 64/66/68 = up,
             * 65/67/69 = down).  The old `$btnBits === 0` test read two
             * bits, so a wheel-up release sent as 66 (bits == 2) decoded
             * as WheelDown — every scroll-up emitted a phantom Press
             * (the forced action below) plus an INVERTED release.
             * Release is the terminator's business (`m` ⇒ Release), not a
             * hard-coded Press. */
            $button = ($b & 0x01) === 0 ? MouseButton::WheelUp : MouseButton::WheelDown;
            $action = $press ? MouseAction::Press : MouseAction::Release;
        } elseif ($isExtra) {
            $button = $btnBits === 0 ? MouseButton::Backward : MouseButton::Forward;
            $action = $isMotion ? MouseAction::Motion : ($press ? MouseAction::Press : MouseAction::Release);
        } else {
            $button = match ($btnBits) {
                0       => MouseButton::Left,
                1       => MouseButton::Middle,
                2       => MouseButton::Right,
                default => MouseButton::None,
            };
            $action = $isMotion
                ? MouseAction::Motion
                : ($press ? MouseAction::Press : MouseAction::Release);
        }

        // Pick the v2-style concrete subclass so callers can pattern-
        // match on event kind via instanceof. All four subclasses still
        // satisfy `instanceof MouseMsg`, so existing handlers keep
        // working unchanged.
        $class = match (true) {
            $isWheel                          => MouseWheelMsg::class,
            $action === MouseAction::Motion   => MouseMotionMsg::class,
            $action === MouseAction::Release  => MouseReleaseMsg::class,
            default                           => MouseClickMsg::class,
        };
        return new $class($x, $y, $button, $action, $shift, $alt, $ctrl);
    }
}
