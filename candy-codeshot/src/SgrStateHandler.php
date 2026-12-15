<?php

declare(strict_types=1);

// candy-codeshot-058: this directive used to sit ABOVE declare() — the lib's
// only first-line-rule breaker. A leading comment before declare is legal
// PHP but reads as a file-level annotation; the ignore belongs to the code
// below, so it lives below.
// codacy ignore UndefinedVariable

namespace SugarCraft\CodeShot;

use SugarCraft\AnsiParser\Parser\SubparamsAwareHandler;
use SugarCraft\Core\Util\Width;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Color\Palette;
use SugarCraft\Vterm\Sgr\MalformedPolicy;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * Handler implementation for SGR (Select Graphic Rendition) state parsing.
 *
 * The state machine itself is sugar-ansi-parser's (the port of
 * charmbracelet/x/ansi); the rendition pen is sugar-vterm's {@see Sgr}
 * (P3-1c): every attribute arm, 16-color paint and extended-color paint
 * walks through {@see Sgr::applyParams()}, and the 256-entry table resolves
 * through {@see Palette}. What stays here is the legacy malformed-parameter
 * READING this lib pins (flat cross-boundary color fallback, non-38/48
 * colon groups riding on as independent SGRs — findings/candy-codeshot.md
 * item 30), canonicalized before the library sees it. SGR meaning follows
 * ECMA-48 §14.1.1 and xterm's ctlseqs for the extended color spellings
 * (candy-codeshot-083 retired the phantom upstream cite years before the
 * real dependency landed). This is a plain token handler: it accumulates
 * SGR state and forwards styled segments through the callback given to its
 * constructor — it is not a renderer and not a TEA Program of its own.
 *
 * @internal
 */
final class SgrStateHandler implements SubparamsAwareHandler
{
    private SgrState $state;
    private string $textBuf;
    /** @var callable */
    private $flush;
    /** @var list<Segment> */
    private array $segments;

    /**
     * Running cell-count of the current line, decomposed so a tab needs no
     * re-measure (cs-05: the historic per-HT `Width::of($this->textBuf)` plus
     * a walk over EVERY flushed segment made a line of T tabs cost O(T·W) —
     * measured 16.4 s at 10k tabs, >230 s at 40k):
     *  - `$flushedCells` — width of every segment the flush callback has
     *    already passed over,
     *  - `$committedCells` — whole grapheme clusters closed in the pending
     *    buffer, plus folded tab padding (a space never continues a cluster),
     *  - `$lastCluster` — the still-open cluster at the buffer's end.
     *
     * The sum equals `Width::of()` over the line's plain text because both
     * sides walk the same splitter (`Width::nextCluster()`): the merge
     * decision is made once per incoming codepoint, at the same boundary the
     * whole-buffer scan makes it, so paint-side pads stay byte-identical to
     * the historic re-measure on every realistic cluster — combining marks,
     * regional-indicator pairs, emoji modifiers and ZWJ sequences. The merge
     * test is byte-capped (MAX_CLUSTER_MERGE_BYTES): a run past the cap
     * splits into chunks whose cell charges sum to the same column total,
     * and no single codepoint ever re-walks an unbounded tail.
     */
    private int $flushedCells = 0;
    private int $committedCells = 0;
    private string $lastCluster = '';

    /**
     * Upper bound (bytes) for a still-open merge candidate in advanceColumn().
     * The cluster test re-walks the joined tail per printed codepoint, so an
     * uncapped run of combining marks made every rune cost O(tail) — a mark
     * barrage was quadratic before this bound. Past the cap the run commits
     * and a fresh cluster opens; chunks after the first are mark-only and
     * charge zero-width cells, so column totals stay identical on every
     * realistic cluster (stacked diacritics, ZWJ families — all under the
     * cap) while the pathological shape degrades to linear.
     */
    private const MAX_CLUSTER_MERGE_BYTES = 256;

    /**
     * ECMA-48 colon continuation flags the parser PUSHED for the sequence
     * currently being dispatched ({@see SubparamsAwareHandler::setSubparams()}),
     * or the empty list when nothing has been pushed — in which case every
     * sequence is read in its flat `;` spelling.
     *
     * @var list<bool>
     */
    private array $subparams = [];

    /**
     * The rendition pen — sugar-vterm's state truth while a line parses
     * (P3-1c). The five {@see SgrState} fields segments read are a projection
     * of it, so a carried-over style seeds the pen before the first dispatch.
     */
    private Sgr $pen;

    /**
     * This app's 256-entry xterm table in vterm's resolution shape, built
     * once from {@see AnsiParser::xterm256ToHex()} (the data stays
     * consumer-owned; the lookup machinery is the library's).
     */
    private static ?Palette $table = null;

    /**
     * A parameter value both the historic opcode table and vterm's step()
     * match ignore (no arm in either; the default arm consumes one slot).
     * An omitted slot INSIDE a colon group is a skip marker the historic
     * walk ignored — it must not reach the pen as a malformed top-level -1,
     * which would repaint the pen instead of riding on unchanged.
     */
    private const INERT_PARAMETER = 999;

    private const COLOR_DEFAULT = 0;
    private const COLOR_INDEXED_16 = 1;
    private const COLOR_INDEXED_256 = 2;

    public function __construct(SgrState &$state, string &$textBuf, callable $flush, array &$segments)
    {
        $this->state = &$state;
        $this->textBuf = &$textBuf;
        $this->flush = $flush;
        $this->segments = &$segments;
        $this->pen = self::penForState($state);
    }

    /**
     * {@inheritDoc}
     *
     * @param list<bool> $subparams
     */
    public function setSubparams(array $subparams): void
    {
        $this->subparams = $subparams;
    }

    public function printChar(string $rune): void
    {
        $this->textBuf .= $rune;
        $this->advanceColumn($rune);
    }

    /**
     * Fold one printed codepoint into the running cell-count.
     *
     * The parser delivers single codepoints; a codepoint continues the open
     * cluster exactly when `Width::nextCluster()` over the joined tail spans
     * the whole tail. Continuations grow `$lastCluster` without charging (the
     * cluster's width is its first codepoint's, charged once on close); a new
     * cluster closes — and pays for — the previous one.
     */
    private function advanceColumn(string $rune): void
    {
        if ($this->lastCluster !== '') {
            if (strlen($this->lastCluster) <= self::MAX_CLUSTER_MERGE_BYTES) {
                $merged = $this->lastCluster . $rune;
                if (Width::nextCluster($merged, 0) === $merged) {
                    $this->lastCluster = $merged;
                    return;
                }
            }
            $this->committedCells += Width::of($this->lastCluster);
        }
        $this->lastCluster = $rune;
    }

    /**
     * Expand HT (0x09) to the next tab stop. The upstream parser routes every
     * Ground-state control byte here (its transition table sends 0x00-0x17 to
     * Execute); only HT has a visual meaning in a static render, so CR, BS,
     * DEL and friends stay dropped. The stop rule itself lives in
     * {@see TabStops} — shared with the budget-side walker.
     */
    public function execute(int $_byte): void
    {
        if ($_byte !== 0x09) {
            // Interface required; other control bytes carry no visual
            // meaning for an SGR-only handler.
            return;
        }

        // Count cells without flushing: the pad joins the pending text so
        // the run keeps one segment and the current SGR attributes (xterm
        // paints tabs in the color in force). The count itself is O(1) —
        // printChar has already advanced it rune by rune.
        $pad = TabStops::pad($this->currentColumn());
        $this->committedCells += $pad;
        $this->textBuf .= str_repeat(' ', $pad);
    }

    /** Whole cells painted or pending on the current line. */
    private function currentColumn(): int
    {
        return $this->flushedCells + $this->committedCells + Width::of($this->lastCluster);
    }

    public function csiDispatch(int $final, array $params, int $prefix, int $intermediate): void
    {
        if (chr($final) !== 'm') {
            return;
        }

        // The flush closes the pending run into one segment: pay its still
        // open cells into the flushed counter before the callback empties
        // the buffer (cs-05 running count).
        $this->flushedCells += $this->committedCells + Width::of($this->lastCluster);
        $this->committedCells = 0;
        $this->lastCluster = '';

        ($this->flush)();
        // The pen walk is sugar-vterm's; the ECMA-48 initial-value rule and
        // the pinned malformed readings live in canonicalRenditionForm().
        // Sgr::applyParams() turns an empty list into the full-reset [0]
        // itself, so `ESC[m` / `ESC[;m` / `ESC[0m` all stay one arm.
        $this->pen = Sgr::applyParams(
            self::canonicalRenditionForm($params, $this->subparams),
            $this->pen,
            malformed: MalformedPolicy::RepaintDefaults,
            indexedPalette: self::indexedTable(),
        );
        $this->state = self::penToState($this->pen);
    }

    public function escDispatch(int $_final, int $_intermediate): void
    {
        // Interface required; not needed for SGR-only handler.
    }

    public function oscDispatch(string $data): void
    {
    }

    public function dcsDispatch(int $final, array $params, int $prefix, int $intermediate, string $data): void
    {
    }

    public function sosPmApcDispatch(string $_kind, string $_data): void
    {
        // Interface required; SOS/PM/APC sequences not needed for SGR-only handler.
    }

    /**
     * Fold the dispatched parameter list into the canonical form the vterm
     * pen walk can apply without changing a byte.
     *
     * Every well-formed reading — attribute arms, 16-color paints, extended
     * color forms, the empty-list reset — is left to {@see Sgr::applyParams()}.
     * Two historic shapes this lib pins are malformed-parameter readings the
     * library deliberately does NOT reproduce (its docblock: `38;7` must not
     * replay 7 as an independent SGR), so they are translated here, before
     * the library sees them:
     *
     *  - ECMA-48 initial-value defaulting: an omitted TOP-LEVEL slot becomes
     *    0 — a repaint, exactly as csiDispatch has always normalized it
     *    (`ESC[m`/`ESC[;m` = `ESC[0m`; the walk itself turns `[]` into [0]);
     *  - a colon group is opaque to every code except a 38/48 introducer, so
     *    a `4:3` style digit and a 58 payload ride on as independent SGRs —
     *    the reading findings item 30 pins (`4:3` sets italic, `58;5;31`
     *    paints foreground red);
     *  - a 38/48 root resolves through the historic count rules and is
     *    re-emitted in vterm's canonical flat spelling (extendedForm()),
     *    including the pinned flat fallback that reaches across `;`
     *    boundaries (`38:2::;1;2;3` → #000001) and the consume-without-paint
     *    of an out-of-table index (`38;5;999`, cs-23/-066).
     *
     * @param list<int>  $params Flattened SGR parameters; -1 marks an omitted one.
     * @param list<bool> $flags  Colon continuation flags pushed by the parser.
     *
     * @return list<int>
     */
    private static function canonicalRenditionForm(array $params, array $flags): array
    {
        $normalized = [];
        foreach ($params as $index => $value) {
            $isTopLevel = $index === 0 || ($flags[$index - 1] ?? false) !== true;
            // Only TOP-LEVEL slots take the 0 default: -1 inside a `:` group
            // is the skip marker the historic count rule consumes (a clamped
            // `38:2:::5:6:7` would paint '#000506', and a clamped `38:2::1`
            // would repaint on the flat re-read — both pinned by
            // AnsiParserColonSubparametersTest).
            $normalized[$index] = ($value < 0 && $isTopLevel) ? 0 : $value;
        }

        $walk = [];
        $count = count($normalized);
        for ($i = 0; $i < $count; $i++) {
            $value = $normalized[$i];
            if ($value === 58 || $value === 59) {
                // The historic table has no 58/59 arm: the slot itself is
                // inert and EVERY later slot — colon tail included — rides on
                // through the same flat walk (the pinned matrix `58:2:1:2:3:4`
                // reads 2,1,2,3,4 as attributes; `58:48:3` reaches the 48 root).
                // vterm's 58 consumes its extended form and its 59 resets an
                // underline color the pen cannot carry here, so both
                // introducers are replaced by an inert parameter instead of
                // dropped.
                $walk[] = self::INERT_PARAMETER;
                continue;
            }
            if (($value === 38 || $value === 48) && isset($normalized[$i + 1])) {
                [$token, $reached] = self::extendedForm($normalized, $flags, $i);
                foreach ($token as $slot) {
                    $walk[] = $slot;
                }
                $i = $reached;
                continue;
            }
            $walk[] = $value < 0 ? self::INERT_PARAMETER : $value;
        }

        return $walk;
    }

    /**
     * Resolve a 38/48 root into vterm's canonical flat spelling plus the
     * index the historic scan reached. An empty token means "no color
     * change" — the walk resumes after $reached exactly as the historic loop
     * continued from the old scanner's reached index, so unconsumed tail
     * slots re-read as independent SGRs.
     *
     * @param list<int>  $params Normalized parameter list (-1 = in-group skip).
     * @param list<bool> $flags  Colon continuation flags.
     *
     * @return array{0: list<int>, 1: int}
     */
    private static function extendedForm(array $params, array $flags, int $start): array
    {
        $group = self::parameterGroup($params, $flags, $start);

        if (count($group) > 1) {
            $colour = self::groupColour($group);
            if ($colour !== null) {
                return [array_merge([$group[0]], $colour), $start + count($group) - 1];
            }
        }

        return self::flatColour($params, $start);
    }

    /**
     * The parameter starting at $start plus every value its own `:` separator
     * pulled along — i.e. one ECMA-48 §14.1.1 parameter group.
     *
     * @param list<int>  $params
     * @param list<bool> $flags
     *
     * @return list<int>
     */
    private static function parameterGroup(array $params, array $flags, int $start): array
    {
        $group = [$params[$start]];
        for ($index = $start; ($flags[$index] ?? false) === true; $index++) {
            $group[] = $params[$index + 1] ?? -1;
        }

        return $group;
    }

    /**
     * The canonical `5;N` / `2;R;G;B` tail a single colon group carries —
     * xterm's count rule, unchanged: four values mean `CS:R:G:B`, three mean
     * a bare `R:G:B`, and an index mode takes its first non-negative slot.
     * null falls through to the flat reading (the pinned cross-boundary
     * fallback), never to a guessed color.
     *
     * @param list<int> $group `38` (or `48`) followed by its sub-parameters
     *
     * @return ?list<int>
     */
    private static function groupColour(array $group): ?array
    {
        $mode = $group[1];
        $tail = array_slice($group, 2);

        if ($mode === 5) {
            foreach ($tail as $value) {
                if ($value >= 0) {
                    return $value <= Palette::MAX_INDEX ? [5, $value] : null;
                }
            }
            return null;
        }

        if ($mode !== 2) {
            return null;
        }

        // Skip the color-space id slot first; senders that leave it out
        // entirely still resolve, because the fallback reads the same tail.
        return self::triple(array_slice($tail, 1)) ?? self::triple($tail);
    }

    /**
     * The first three supplied components of a direct-color tail, each
     * coerced to 8 bits — the historic `rgbFrom()` + `hex()` pairing.
     *
     * @param list<int> $values
     *
     * @return ?list<int> `2;R;G;B`
     */
    private static function triple(array $values): ?array
    {
        $components = [];
        foreach ($values as $value) {
            if ($value < 0) {
                continue;
            }
            $components[] = self::clampByte($value);
            if (count($components) === 3) {
                return array_merge([2], $components);
            }
        }

        return null;
    }

    /**
     * The flat `38;5;N` / `38;2;R;G;B` reading, as it has always been applied.
     * Mode 5 consumes its index slot and paints nothing when the slot misses
     * the 0..255 table (xterm ignores the whole form rather than clamping to
     * a neighbour — cs-23/-066). Mode 2 consumes three components and coerces
     * each to 8 bits (the oversized `38;2;999;0;0` → #ff0000 pin). A
     * truncated group consumes nothing at all, so the walk re-reads the tail
     * as independent SGRs — historic behavior strict ECMA-48 would consume,
     * left untouched (the extendedColour docblock's honest exception).
     *
     * @param list<int> $params
     *
     * @return array{0: list<int>, 1: int}
     */
    private static function flatColour(array $params, int $start): array
    {
        $marker = $params[$start];

        if (($params[$start + 1] ?? null) === 5 && isset($params[$start + 2])) {
            $index = $params[$start + 2];
            if ($index < 0 || $index > Palette::MAX_INDEX) {
                // The form is dropped whole — but one inert placeholder
                // keeps the walk non-empty. An empty walk is
                // indistinguishable from a bare `ESC[m` to vterm's
                // full-reset rule, and the historic pen simply rode on
                // this index (cs-23/-066; the out-of-table `38;5;999`
                // keeps the previous color instead of repainting).
                return [[self::INERT_PARAMETER], $start + 2];
            }
            return [[$marker, 5, $index], $start + 2];
        }

        if (($params[$start + 1] ?? null) === 2 && isset($params[$start + 2], $params[$start + 3], $params[$start + 4])) {
            return [[
                $marker,
                2,
                self::clampByte($params[$start + 2]),
                self::clampByte($params[$start + 3]),
                self::clampByte($params[$start + 4]),
            ], $start + 4];
        }

        return [[], $start];
    }

    /** A color component is 8 bits; an omitted parameter defaults to 0. */
    private static function clampByte(int $value): int
    {
        return max(0, min(255, $value));
    }

    /**
     * This app's 256-entry xterm table, presented in vterm's resolution
     * shape: every `38;5;N` / `48;5;N` paint the walk performs resolves
     * THROUGH {@see Palette::tryColor()} onto the pen as truecolor, so the
     * table DATA stays consumer-owned (AnsiParser::xterm256ToHex(), public
     * and pinned) while the lookup is the library's (family iv of the
     * codeshot/vterm palette disagreement VT-PALETTE-1 documented).
     */
    private static function indexedTable(): Palette
    {
        if (self::$table !== null) {
            return self::$table;
        }

        $entries = [];
        for ($index = 0; $index <= Palette::MAX_INDEX; $index++) {
            $entries[$index] = (int) hexdec(substr(AnsiParser::xterm256ToHex($index), 1, 6));
        }

        return self::$table = Palette::new($entries);
    }

    /** Seed the pen from a carried-over (or fresh) projected state, P3-1c. */
    private static function penForState(SgrState $state): Sgr
    {
        return new Sgr(
            bold: $state->bold,
            italic: $state->italic,
            underline: $state->underline,
            foreground: self::colourForHex($state->fg),
            background: self::colourForHex($state->bg),
        );
    }

    /** Project the pen onto the five fields Segment and the paint sides read. */
    private static function penToState(Sgr $pen): SgrState
    {
        return new SgrState(
            fg: self::hexForColour($pen->foreground),
            bg: self::hexForColour($pen->background),
            bold: $pen->bold,
            italic: $pen->italic,
            underline: $pen->underline,
        );
    }

    /** Hex string → pen color; a carried `#rrggbb` becomes its truecolor. */
    private static function colourForHex(?string $hex): Color
    {
        if ($hex === null) {
            return Color::default();
        }

        return Color::truecolor(
            (int) hexdec(substr($hex, 1, 2)),
            (int) hexdec(substr($hex, 3, 2)),
            (int) hexdec(substr($hex, 5, 2)),
        );
    }

    /**
     * Pen color → the `#rrggbb` string the historic walk stored. Indexeds
     * resolve through THIS app's tables (ANSI16 for 0..15, the xterm cube for
     * 0..255) — never vterm's own Theme palette, whose index 1 is maroon
     * where codeshot's is #cd0000 (VT-PALETTE-1's documented disagreement).
     */
    private static function hexForColour(?Color $colour): ?string
    {
        if ($colour === null) {
            return null;
        }

        return match ($colour->kind) {
            self::COLOR_DEFAULT => null,
            self::COLOR_INDEXED_16 => AnsiParser::ANSI16[$colour->value] ?? null,
            self::COLOR_INDEXED_256 => AnsiParser::xterm256ToHex($colour->value),
            default => sprintf('#%02x%02x%02x', $colour->red(), $colour->green(), $colour->blue()),
        };
    }
}
