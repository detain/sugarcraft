<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Parser;

/**
 * Receives actions from the VT500 parser state machine.
 *
 * Implement this for the real terminal emulator (`ScreenHandler` in
 * sugar-vterm), a debug logger ({@see DebugHandler}), or a unit-test
 * mock for any sub-handler.
 *
 * The upstream antecedent — charmbracelet/x/ansi.Handler — is a STRUCT of
 * function fields, not an interface; this is the interface-ized shape
 * (finding sugar-ansi-parser-004, cite re-pointed).
 */
interface Handler
{
    /**
     * Print a single codepoint (one UTF-8 rune) to the current cursor cell.
     *
     * For ASCII printable bytes the string is one byte. For UTF-8 leads
     * the parser accumulates continuation bytes and calls printChar once
     * with the full multi-byte rune. This is a CODEPOINT, not a grapheme
     * cluster: an `e` followed by U+0301 arrives as two calls — keeping
     * combining sequences together is the handler's concern.
     *
     * Under the parser's DEFAULT configuration (no `$replaceMalformed`) the
     * rune is not validated UTF-8 — any structurally-completed byte sequence
     * arrives verbatim, so handlers that require well-formed text must pass
     * the flag or re-check (e.g. mb_check_encoding) themselves.
     */
    public function printChar(string $rune): void;

    /**
     * Execute a C0 or C1 control character (HT, LF, CR, BEL, BS, IND, RI, …).
     *
     * Bytes arriving here are never UTF-8 candidates: the C1 range 0x80-0x9F
     * executes (or introduces a string sequence) by table design, so a lone
     * continuation byte in that band is a control, not malformed text.
     */
    public function execute(int $byte): void;

    /**
     * Dispatch a completed CSI sequence.
     *
     * @param int        $final        Final command byte (e.g. ord('m')).
     * @param list<int>  $params       Numeric params; -1 marks a missing/default param.
     * @param int        $prefix       Private-marker byte 0x3C-0x3F (e.g. ord('?')); 0 if none.
     *                                 SINGLE-BYTE slot, FIRST-WINS: only the entry state accepts a
     *                                 prefix, and once it has routed the sequence into the param
     *                                 state, later 0x3C-0x3F bytes are ignored by the table — so
     *                                 `ESC [ ? < 25 h` reports ord('?') and the '<' vanishes.
     * @param int        $intermediate Intermediate byte 0x20-0x2F; 0 if none.
     *                                 SINGLE-BYTE slot, LAST-WINS: Collect re-runs on every
     *                                 0x20-0x2F byte, so a multi-intermediate CSI
     *                                 (`CSI 0x2F 0x21 m`) keeps only the last byte — a
     *                                 known, documented parity deviation of the original design.
     */
    public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void;

    /**
     * Dispatch a completed two-byte ESC sequence (e.g. ESC D = IND, ESC 7 = DECSC).
     *
     * @param int $final        Byte following ESC, in 0x30-0x7E.
     * @param int $intermediate Intermediate byte 0x20-0x2F; 0 if none.
     */
    public function escDispatch(int $final, int $intermediate): void;

    /**
     * Dispatch a completed OSC sequence; data is everything between
     * `ESC ]` and the terminator (BEL, ST, or ESC \).
     */
    public function oscDispatch(string $data): void;

    /**
     * Dispatch a completed DCS sequence.
     *
     * `$final === 0` means no final byte (0x40-0x7E) was ever seen.
     * The VT500 grammar lets DcsEntry hand the control bytes 0x08-0x0D (and a
     * tmux-quirk ESC) straight into the string payload, so such a sequence
     * dispatches with this sentinel. Zero is not a legal DCS final byte, so it
     * is unambiguous; see {@see \SugarCraft\AnsiParser\Codec\Dcs} for the
     * structured decoder. A DCS that HAS a final byte but no ST is not
     * truncated: `$data` carries the bytes that arrived and `$final` is the
     * real final byte (sixel detection works at end-of-stream). A DCS still
     * in its prelude at end-of-stream is aborted and dispatches nothing.
     *
     * @param int        $final        Final byte that ended the prelude (0x40-0x7E); 0 = truncated.
     * @param list<int>  $params       Numeric params; -1 marks a missing/default param.
     * @param int        $prefix       Private-marker byte; 0 if none.
     * @param int        $intermediate Intermediate byte; 0 if none.
     * @param string     $data         Passthrough string between final byte and terminator.
     */
    public function dcsDispatch(int $final, array $params, int $prefix, int $intermediate, string $data): void;

    /**
     * Dispatch a completed SOS, PM, or APC string.
     *
     * @param string|SosPmApcKind $kind 'sos' | 'pm' | 'apc', or the matching
     *                                  {@see SosPmApcKind} case; the parser
     *                                  mints the enum at its origin sites
     */
    public function sosPmApcDispatch(string|SosPmApcKind $kind, string $data): void;
}
