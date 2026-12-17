<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use SugarCraft\Core\Util\Proc\WindowsPipes;
use SugarCraft\ColorProfile\Probe\Capability as ProbeCapability;
use SugarCraft\ColorProfile\Probe\TerminalProbe;
use SugarCraft\Core\Util\TtyDetect;
use SugarCraft\Image\Support\SttyBinary;
use SugarCraft\Image\Support\TmuxBinary;

/**
 * Terminal image-protocol capability detection.
 *
 * The env stage is a {@see TermDb} consult — a declarative port of
 * chafa's 1338-line built-in terminal table — and a table claim is only
 * ever UPGRADED by a live DA1 reply, never downgraded through it.
 *
 * The OSC 10/11 default fg/bg query is a DETECTION surface only —
 * the answers ride {@see Capability::$defaultFg}/{@see Capability::$defaultBg}
 * and no renderer consumes them yet (consumer wiring is a recorded seam).
 *
 * Probes environment variables and sends DA1 queries to determine
 * which image-rendering protocols the current terminal supports.
 * {@see probe()} resolves in full on every call; {@see cached()} memoizes
 * the answer per-process and {@see reset()} drops the memo.
 *
 * Precedence: Kitty → iTerm2 → Sixel → HalfBlock (always available).
 *
 * The query phase runs with the tty briefly in non-canonical, echo-off
 * mode — in cooked mode the queries echo, the replies sit
 * behind Enter, and leftovers ride into the next reader.
 *
 * Mirrors no upstream — SugarCraft addition. Neither chafa nor x/mosaic
 * runs a live DA1/XTWINOPS round trip: chafa derives the canvas from the
 * environment, mosaic queries once at startup. This is the library's own
 * question, asked of the terminal itself.
 */
final class Detect
{
    private const DA1_QUERY    = "\x1b[c";           // DA1 "who are you?"

    /**
     * Kitty graphics capability query (P1-13b): a 1x1 RGB pixel under image
     * id 31, action `a=q` (query, store nothing). A Kitty-speaking terminal
     * answers `ESC _ G i=31;OK ESC \`; one that does not answers nothing or
     * an error code.
     */
    private const KITTY_APC_QUERY = "\x1b_Gi=31,s=1,v=1,a=q,t=d,f=24;AAAA\x1b\\";

    /** The OK reply to {@see KITTY_APC_QUERY}, ST- or BEL-terminated. */
    public const KITTY_APC_REPLY = '/\e_Gi=31;OK(?:\e\\\\|\x07)/';

    /**
     * The window terminator for the Kitty query: the DA1 answer, with the
     * Kitty reply before it when one arrived. One pattern, so the reply is
     * removed from the buffer and never reaches the stray-input store.
     */
    private const KITTY_APC_THEN_DA1 = '/(?:\e_Gi=31;[^\e]*(?:\e\\\\|\x07))?\e\[\?[\d;]*c/';
    private const XTWINOP_14  = "\x1b[14t";          // window pixel size
    private const XTWINOP_16  = "\x1b[16t";          // cell pixel size
    private const XTWINOP_18  = "\x1b[18t";          // terminal cell count
    private const TIMEOUT_MS  = 100;

    /**
     * Wall budget for the Kitty window: the APC reply and the DA1 answer that
     * closes it. A remote session pays a network round trip (ssh to a Kitty
     * terminal, about 150 ms), and {@see TIMEOUT_MS} dropped every reply that
     * landed after 100 ms, so a real Kitty user was downgraded with no sign
     * of it. The read returns as soon as the DA1 answer arrives, so a local
     * terminal pays nothing extra; only a silent window waits the whole budget.
     */
    private const KITTY_WINDOW_MS = 300;

    /**
     * The OSC 10/11 default fg/bg query pair, emitted as ONE write so
     * the terminal can pipeline both replies inside one read window. The
     * bytes are chafa's exactly (chafa-term-db.c:249/253): ``ESC ] 10 ; ? ST``
     * and ``ESC ] 11 ; ? ST`` — note the ``;`` BEFORE the ``?`` (a pre-port note's
     * ``\e]10?\e\\`` spelling was wrong; disk bytes win).
     */
    private const OSC_COLOR_QUERIES = "\x1b]10;?\x1b\\\x1b]11;?\x1b\\";

    /**
     * Total wall budget for the colour window. Chafa's sync probe runs
     * the whole query batch against ONE caller-passed deadline (every
     * in_sync_pull waits only what remains — chafa-term.c:1013-1020; the
     * chicle caller feeds min(probe_duration×1000, G_MAXINT) ms, default
     * probe_duration 5 s — chicle-options.c:2138-2139, .h:64). We keep that
     * single-shared-deadline shape at a fixed budget: this many
     * milliseconds, {@see OSC_WINDOW_SLICES} reads' worth of patience.
     */
    private const OSC_WINDOW_MS = 300;

    /** Read attempts inside {@see OSC_WINDOW_MS}; bounds a slow dribbler. */
    private const OSC_WINDOW_SLICES = 3;

    /**
     * Hard cap on captured bytes for the pair. Chafa's READ_BUF_MAX
     * (chafa-term.c:58) is a PER-READ buffer size; ours is per-window
     * because the terminator check runs on the accumulated buffer. A real
     * reply pair is a few dozen bytes — anything past this cap is typed
     * noise or a corrupt stream, and the read gives up rather than ride it.
     */
    private const OSC_REPLY_MAX_BYTES = 4096;

    /**
     * The tmux format string carrying the OUTER terminal's negotiated
     * feature list, asked the way chafa asks it
     * (mirrors chafa `tools/chafa/chicle-options.c:1766-1796`
     * `query_tmux_client_sixels()` → `tmux display-message -p
     * '#{client_termfeatures}'`). Measured on tmux next-3.6 the answer is a
     * comma list ("bpaste,ccolour,clipboard,cstyle,focus,title"); other builds
     * of the 3.3+ feature list use ';'. {@see parseTermFeatures()} splits on
     * both, so neither spelling can hide the sixel token.
     */
    private const CLIENT_FEATURES_FORMAT = '#{client_termfeatures}';

    /** Wall bound for one feature query — a socket round-trip, not a job. */
    private const TERMFEATURES_DEADLINE_MS = 100;

    /** Hard cap on captured stdout before the child is killed (answers are short). */
    private const TERMFEATURES_MAX_BYTES = 65536;

    /** Grace between SIGTERM and SIGKILL while escalating a runaway child. */
    private const TERMFEATURES_TERM_GRACE_SECONDS = 0.25;

    /**
     * Terminator for a DA1 reply: `` ESC [ ? <attrs> c ``.
     *
     * It deliberately requires the ``?`` flag byte, which no real reply
     * omits and the query itself (`` ESC [ c ``) never carries — echoed
     * query bytes therefore cannot terminate a read. Public so
     * tests pin its polarity.
     */
    public const DA1_REPLY_TERMINATOR = '/\e\[\?[\d;]*c/';

    /**
     * Terminator for an XTWINOPS 14/16/18 reply: every real answer carries
     * the mode id and at least one ``;`` parameter before the ``t``
     * (``ESC [ 6 ; h ; w t``), which the queries (``ESC [ 16t`` …) never
     * do — echo-safe by the same argument as the DA1 pattern.
     */
    public const XTWINOPS_REPLY_TERMINATOR = '/\e\[[468];[\d;]*t/';

    /**
     * Terminator for an OSC 10 (default foreground) reply, one of two
     * spellings: `` ESC ] 10 ; rgb:x/y/z (ST|BEL) `` with 1-4 hex digits
     * per component, or `` ESC ] 10 ; #hhh... (ST|BEL) `` with three or
     * six hex digits (the compact XTerm form).
     *
     * Either branch demands the full reply shape the query (`` ESC ] 10 ;
     * ? ST ``) never carries and typed text cannot fabricate, so echoed
     * query bytes and stray user keystrokes can neither terminate the
     * read nor fake a reply (the same echo-safety argument, applied to
     * the OSC reply space). BEL is accepted alongside ST because
     * xterm-class terminals close string sequences either way. Public so
     * tests pin its polarity. Scope: XTerm replies ``rgb:``, and chafa's
     * reply parser is triplet-only (probe_color_to_packed_rgb) — but the
     * ``#rrggbb``/``#rgb`` spelling is what several real emulators put
     * on the wire (this file's own corpus notes say so), and a reply we
     * cannot read is a lost probe. Finding 106: the compact form is
     * modelled alongside the triplet, both branches share the capture
     * numbering through a branch-reset group, so {@see parseOscColor()}
     * scales every component by the same XTerm/Xcms digit rule; the
     * ``rgb:`` prefix stays case-strict (chafa sscanf literal), and a
     * ``#`` reply of neither 3 nor 6 digits stays a non-reply.
     */
    public const OSC10_REPLY_TERMINATOR
        = '/\e\]10;(?|rgb:([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})|#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})|#([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F]))(?:\e\\\\|\x07)/';

    /** OSC 11 (default background) twin of {@see OSC10_REPLY_TERMINATOR}. */
    public const OSC11_REPLY_TERMINATOR
        = '/\e\]11;(?|rgb:([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})\/([0-9a-fA-F]{1,4})|#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})|#([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F]))(?:\e\\\\|\x07)/';

    /**
     * Plausibility ceilings for an XTWINOPS reply. Chafa's real
     * bounds (chafa-term.c:54-55) are per-TYPE: PIXEL_EXTENT_MAX (8192*3
     * = 24576) caps BOTH axes of a pixel reply (:476-477) and
     * CELL_EXTENT_PX_MAX 8192 caps BOTH axes of a cell reply (:498-499) —
     * the cure added after issue #62, when a hostile reply drove pixel
     * budgets into gigabyte territory. Detect ships one per-AXIS pair
     * instead: every 4/6/8;t reply must satisfy `0 < x < 8192` /
     * `0 < y < 24576` (exclusive). Disclosed divergences: a pixel reply
     * wider than 8192 is falsely rejected (fail-safe — the ladder falls
     * back to font-estimated sizes), and a cell reply claiming more than
     * 8192 rows is accepted where chafa would refuse (harmless — cell
     * counts are display-bound, not pixel-bound). Per-type parity is a
     * candidate alongside the TermDb probe rework; the exclusive
     * lower bound (zero extents are non-answers) is chafa-faithful
     * either way.
     */
    private const MAX_REPLY_X = 8192;
    private const MAX_REPLY_Y = 24576;

    /** @var resource|null */
    private static $probeStdin = null;

    /**
     * Capture channel for the query bytes the probe writes (finding 031).
     *
     * Before this seam existed, injecting only stdin left the WRITERS
     * pointing at the process's real STDOUT: an injected-stdin test on a
     * runner whose stdout is not a tty still sprayed raw ESC[c/16t/14t/18t
     * and OSC-10/11 queries into the test harness's byte stream, which
     * downstream tooling (golden capture, TUI hosts sharing the pipe)
     * has no way to filter. With a capture stream injected, the bytes
     * land where the test that caused them can assert on them instead.
     *
     * @var resource|null
     */
    private static $probeStdout = null;

    /**
     * Stray input: bytes the probe readers pulled off the tty that were NOT
     * part of any reply — the user's own keystrokes, typed while the boot
     * queries were in flight. A slurp takes whatever the kernel queued,
     * and the parser only ever looks at the reply shape, so without this
     * store the surplus would be consumed AND discarded before the
     * program's input pump exists to see it. Take-once via
     * {@see takeStrayInputBytes()}; replaying it is the launcher's job.
     */
    private static string $strayInputBytes = '';

    /**
     * Opt-out: when false, {@see TmuxPassthrough::ensure()} refuses to
     * touch the tmux `allow-passthrough` option at all. Library politeness
     * for embedders that own their tmux configuration — chafa gates the
     * same way CLI-side before ever calling the applier
     * (chicle-options.c:2412-2418 "only if both detected and desired, and
     * a graphics protocol is desired").
     */
    private static bool $autoPassthrough = true;

    /**
     * Test seam: forced tri-state for {@see probeTmuxTermFeatures()}.
     * null means "no override — ask (or fail-soft AUTO)"; when set, the
     * wrapped state is the whole answer and NO tmux process is spawned.
     * The array wrapper is what keeps "override with AUTO" (['state'=>null])
     * distinct from "no override" (null) — the same sentinel-pair idea the
     * lib's XSet law uses, one level up.
     *
     * @var array{state:bool|null}|null
     */
    private static ?array $tmuxFeaturesOverride = null;

    /**
     * Test seam: forced terminfo answer for {@see probeTerminfoSixel()}.
     * null means "no override — run a live TerminalProbe". Unlike the
     * feature list this stage has no AUTO polarity to preserve: a false
     * answer falls through to the DA1 arm (exactly the pre-terminfo world), so a
     * plain ?bool suffices where the feature list needed the sentinel wrapper.
     */
    private static ?bool $terminfoSixelOverride = null;

    /**
     * Seam: the probe object the live arm consults; null constructs a
     * default TerminalProbe on each need — the terminfo arm memoizes
     * nothing, so it runs whenever capability resolution runs. Tests inject a
     * subclass faking the protected runCommand/infocmpAvailable arms — the
     * override contract sugar-colorprofile documents for exactly that.
     */
    private static ?TerminalProbe $terminfoProbe = null;

    /** Raw bytes of the last DA1 reply, for debugging / testing. */
    private static ?string $lastDa1Reply = null;

    private static ?Capability $cached = null;

    /**
     * Test seam: forced answer for {@see supportsRepeat()}.
     * null means "no override — consult the env truth table".
     */
    private static ?bool $repeatOverride = null;

    /**
     * Probe once and cache the result for the lifetime of this process.
     */
    public static function cached(): Capability
    {
        return self::$cached ??= self::probe();
    }

    /**
     * Classify the terminal from environment variables alone: no tty, no
     * query bytes, no timeout, no tmux process. Pure, so it can run in a
     * test, in a pipeline, or before the program has a tty at all.
     *
     * `$env` is an explicit name => value map; null reads the process
     * environment (the same keys {@see TermDb::snapshotEnv()} reads). A
     * `TMUX` key, even an empty one, marks the session as inside tmux, as
     * {@see probe()} does with getenv().
     *
     * The answer is the env stage of {@see probe()} with one deliberate
     * difference: a Kitty env claim comes back UNCONFIRMED (kitty false),
     * because the APC `a=q` reply that confirms it needs the tty. probe()'s
     * env stage still reports the claim and drops it only when no reply
     * comes back. A DA1 sixel promotion, a tmux feature veto and the OSC
     * colour queries all need the tty, so they are absent here by design.
     *
     * @param array<string,string>|null $env
     */
    public static function fromEnv(?array $env = null): Capability
    {
        $env ??= TermDb::snapshotEnv();
        $inTmux = isset($env['TMUX']);
        $cap = self::envLadder($env, $inTmux);

        // A Kitty claim is a hypothesis until an APC `a=q` reply confirms it
        // (P1-13b, no exception). This entry point never asks, so it reports the
        // claim unconfirmed: a caller that writes Kitty bytes from it would
        // otherwise paint APC sequences into a terminal that does not speak them.
        if ($cap->kitty) {
            return Capability::unknown(null, $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode);
        }

        return $cap;
    }

    /**
     * Probe the terminal: env vars first, then optional DA1 query.
     *
     * If env vars already give a definite protocol (iTerm2), DA1 is skipped.
     * A Kitty env claim is confirmed by an APC `a=q` reply instead, and is
     * dropped without one (P1-13b). DA1 only fills gaps — primarily detecting
     * sixel on xterm-compatible terminals that have no identifying env var.
     */
    public static function probe(): Capability
    {
        // Cooked-mode hazard (class docblock): every path below writes query bytes and waits a bounded window for
        // a reply. In the terminal's default COOKED mode that exchange is
        // broken three ways: the query echoes to the screen, the reply only
        // becomes readable after Enter, and any bytes left unread when we
        // stop waiting ride into the next reader — for candy-code, out of
        // the launcher and into the user's bash. Put the tty in
        // non-canonical, echo-off mode for exactly the query phase, and
        // restore whatever settings it had even if a probe throws.
        $restore = self::enterQueryMode();
        try {
            return self::probeQueries();
        } finally {
            self::exitQueryMode($restore);
        }
    }

    private static function probeQueries(): Capability
    {
        $inTmux = getenv('TMUX') !== false;

        $cap = self::probeEnv($inTmux);

        // A Kitty claim from the environment is a hypothesis until the terminal
        // answers an APC `a=q` query (P1-13b). Capability::kitty() is true only
        // on that reply: no reply, or no tty to ask on, drops the claim and the
        // ladder below decides as it would for any other terminal. The query
        // also asked DA1, so the sixel arm reads that window instead of asking a
        // second time: a silent terminal costs one window, not two.
        $kittyWindow = null;
        if ($cap->kitty) {
            if (self::probeKittyApc($kittyWindow) !== true) {
                $cap = Capability::unknown(null, $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode);
            }
        }

        // Env vars (or the Kitty reply) gave a definite answer — no DA1 needed.
        if ($cap->kitty || $cap->iterm2) {
            return self::finishProbe($cap->withCellSize(self::probeFontSize()));
        }

        // Inside tmux the pane's DA1 reply answers FOR TMUX, not for
        // the outer terminal — chicle-options.c:1755-1764: "tmux claims sixel
        // support in its own DA1 response regardless, so probing the pane
        // can't tell us" (it includes the sixel bit to enable passthrough).
        // Ask the server what the attached client's terminal really features;
        // a definite answer outranks any pane-side claim, and AUTO (tmux
        // absent/old, no client, dead socket, over-budget reply) leaves the
        // original ladder exactly as it was — fail-soft, never a veto by
        // silence.
        $features = $inTmux ? self::probeTmuxTermFeatures() : null;

        if ($features === true) {
            // The outer terminal does sixel and a sixel-capable tmux (3.3+)
            // renders it in-pane; the DA1 round-trip could only agree — skip
            // it, like chicle short-circuits on its TRUE tristate.
            return self::finishProbe(Capability::sixel(self::probeFontSize(), $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode));
        }

        // Run DA1 sixel probing BEFORE font-size probing so that in tests
        // using a preloaded socket pair, DA1 reply bytes are not consumed
        // by probeFontSize() before probeDa1() gets to read them. A definite
        // feature-list NO (below) skips the round-trip outright: its answer
        // is already known and the query is the thing the veto distrusts.
        if ($features !== false) {
            // Consult the terminal database BEFORE the DA1 round-trip
            // (same ordering logic as chafa: a local fact costs nothing, a
            // live query costs a timeout). A sixl/Sixel/Ss1 capability in
            // the entry is a definite published fact about $TERM, so
            // TERM-only sixel terminals are recognised without waiting on
            // any reply at all. Only TRUE promotes; "no sixl" and "cannot
            // ask" both leave the DA1 arm exactly as before. Under a
            // definite feature-list VETO the stage is skipped: terminfo
            // describes the emulator $TERM names, not tmux's display
            // policy — a veto must not be laundered back into a sixel
            // claim through the database.
            if (!$cap->sixel && self::probeTerminfoSixel()) {
                return self::finishProbe(Capability::sixel(self::probeFontSize(), $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode));
            }

            // The Kitty query already asked DA1 on a tty: its window is parsed,
            // not asked again. A silent window reads as no sixel.
            $sixelViaDa1 = $kittyWindow !== null ? self::parseDa1Reply($kittyWindow) : self::probeDa1();
            if ($sixelViaDa1 === true) {
                return self::finishProbe(Capability::sixel(self::probeFontSize(), $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode));
            }
        }

        if ($features === false && $cap->sixel) {
            // Chicle turns the sixel pixel mode OFF on exactly this answer
            // (chicle-options.c:2180-2191). The same override demotes a
            // sixel claim the ENV ladder seeded (a leaked $XTERM_VERSION or
            // $TERM survives into some panes): inside a pane, graphics never
            // reach an outer terminal the server says cannot display them.
            $cap = Capability::unknown(null, $inTmux)->withTerminalFacts($cap->quirks, $cap->passthroughMode);
        }

        // Drain any remaining probe-response bytes so they don't appear
        // as stray output before the image render.
        return self::finishProbe($cap->withCellSize(self::probeFontSize()));
    }

    /**
     * The single exit of every probe path — attach the OSC 10/11
     * default-colour answers, then drain leftover bytes.
     *
     * WHY THE COLOUR STAGE RUNS LAST (disclosed divergence from chafa):
     * chicle's sync_probe batches FG/BG/geometry/DA1 in ONE write and
     * multiplexes every reply in a single event loop (chafa-term.c:969+),
     * so there its colour queries go FIRST. Our ladder reads the query
     * socket stage by stage with per-stage reads; a colour read placed
     * earlier would swallow the DA1/font reply bytes still buffered for
     * the later stages (the ordering hazard documented above probeDa1()'s
     * call site). As the last reader it can only consume bytes no earlier
     * stage claimed, and a terminal that answers nothing costs the one
     * shared window exactly once.
     */
    private static function finishProbe(Capability $result): Capability
    {
        [$defaultFg, $defaultBg] = self::probeDefaultColors();
        $result = $result->withDefaultColors($defaultFg, $defaultBg);

        self::drainStdin(50, self::stdinFd());

        return $result;
    }

    /**
     * Clear the cached capability, the last DA1 reply and the memoised
     * {@see Mosaic::auto()} answer (for testing).
     *
     * The auto memo is dropped here because it is a memo of this probe: a
     * caller that resets the probe (after changing the environment, say)
     * must get a fresh auto() answer, not the one from before the change.
     *
     * Deliberately does NOT clear the override seams ($repeatOverride,
     * $tmuxTermFeatures, $terminfoSixel) — tests that armed one must call
     * the matching {@see clearSupportsRepeatOverride()}-style clear
     * explicitly. The stray input store is cleared: it is probe output,
     * not a seam.
     */
    public static function reset(): void
    {
        self::$cached           = null;
        self::$lastDa1Reply     = null;
        self::$strayInputBytes  = '';
        Mosaic::resetAutoMemo();
    }

    /**
     * Return the raw bytes of the last DA1 reply, or null if no query
     * was made or it timed out.
     */
    public static function lastDa1Reply(): ?string
    {
        return self::$lastDa1Reply;
    }

    /**
     * Take the keystrokes the probe readers swallowed alongside their
     * replies, clearing the store so a second take cannot
     * double-replay. Empty string when every read was reply-pure.
     */
    public static function takeStrayInputBytes(): string
    {
        $bytes                = self::$strayInputBytes;
        self::$strayInputBytes = '';

        return $bytes;
    }

    /**
     * Override the stdin source used during DA1 probing.
     * Use this in tests to inject canned responses.
     *
     * Pass null to restore the real stdin.
     *
     * @param resource|null $fd
     */
    public static function setProbeStdin($fd): void
    {
        self::$probeStdin = $fd;
    }

    /**
     * Override the stdout sink used for writing the queries.
     * Use this in tests to capture the query bytes the probe sends
     * instead of spraying them onto the process's real STDOUT (finding
     * 031); production code leaves this null. Pass null to restore the
     * real STDOUT. Like {@see setProbeStdin()}, a test seam, not a knob.
     *
     * @param resource|null $stream
     */
    public static function setProbeStdout($stream): void
    {
        self::$probeStdout = $stream;
    }

    /**
     * Opt the automatic tmux `allow-passthrough` transaction on or off
     *. Default on; {@see TmuxPassthrough::ensure()} consults this
     * on every call. Takes effect immediately for future probes — an
     * already-open transaction is NOT rolled back here; retire it via
     * {@see TmuxPassthrough::retire()}.
     */
    public static function setAutoPassthrough(bool $enabled): void
    {
        self::$autoPassthrough = $enabled;
    }

    /** Whether {@see setAutoPassthrough()} currently permits the auto-toggle transaction. */
    public static function autoPassthrough(): bool
    {
        return self::$autoPassthrough;
    }

    /**
     * Capability gate: does the current terminal interpret
     * `ESC[count b` (REP — repeat the preceding graphic character)?
     *
     * chafa models this per-emulator in its term.c tables
     * (CHAFA_TERM_SEQ_REPEAT_CHAR set only for the emulators audited to
     * implement REP); a mosaic emitter must AND this fact with the
     * {@see \SugarCraft\CellBuffer\Support\RepeatGate} byte arithmetic before
     * compressing a run.
     *
     * This is the env-only truth table that lives until the audited
     * per-terminal REP axis lands on the TermDb table (which shipped
     * that table pixel-only, deliberately) — the seam is exactly one
     * method body, mirroring how {@see probeTerminfoSixel()} names its own
     * swap point. Conservative rows (ECMA-48 REP is a core
     * sequence; only two shapes are refused here):
     *  - no $TERM / TERM=dumb  → false (no escape-sequence guarantees);
     *  - TERM=screen*          → false (GNU screen keeps its own screen
     *    buffer and is the one mainstream multiplexer not documented to
     *    honour client REP);
     *  - everything else       → true (xterm-class: xterm, rxvt, vte/foot,
     *    kitty, alacritty, wezterm, mlterm, tmux). Per-emulator vetoes
     *    beyond these rows are the TermDb table's REP-axis follow-up, not
     *    a guess the env ladder should make.
     *
     * TODO: supportsRepeat REP-axis chicle parity remains an open follow-up
     * (never claim parity now).
     */
    public static function supportsRepeat(): bool
    {
        if (self::$repeatOverride !== null) {
            return self::$repeatOverride;
        }

        $term = (string) getenv('TERM');
        if ($term === '' || $term === 'dumb') {
            return false;
        }

        return !str_starts_with($term, 'screen');
    }

    /**
     * Force the REP answer for tests (null restores the env table).
     * Same shape as the other Detect tri-states: while overridden, the
     * table below is never consulted.
     */
    public static function setSupportsRepeatOverride(?bool $supported): void
    {
        self::$repeatOverride = $supported;
    }

    /** Remove the override; {@see supportsRepeat()} goes back to the env table. */
    public static function clearSupportsRepeatOverride(): void
    {
        self::$repeatOverride = null;
    }

    /**
     * Force the tmux termfeatures answer for tests: true = outer terminal
     * has sixel, false = definite no (veto), null = AUTO (the fail-soft
     * verdict — while overridden, NO tmux process is ever spawned).
     */
    public static function setTmuxTermFeaturesOverride(?bool $state): void
    {
        self::$tmuxFeaturesOverride = ['state' => $state];
    }

    /** Remove the override; {@see probeTmuxTermFeatures()} goes back to asking tmux. */
    public static function clearTmuxTermFeaturesOverride(): void
    {
        self::$tmuxFeaturesOverride = null;
    }

    /**
     * Test seam: pin the terminfo sixl answer without touching a real
     * terminal database. true = short-circuit the ladder to sixel; false =
     * "terminfo says nothing", fall through to the DA1 arm. While overridden
     * no infocmp process is ever spawned.
     */
    public static function setTerminfoSixelOverride(bool $present): void
    {
        self::$terminfoSixelOverride = $present;
    }

    /** Remove the override; {@see probeTerminfoSixel()} consults the live probe again. */
    public static function clearTerminfoSixelOverride(): void
    {
        self::$terminfoSixelOverride = null;
    }

    /**
     * Seam: substitute the {@see TerminalProbe} the live arm runs
     * (null restores default construction). The capability table itself
     * stays in sugar-colorprofile — this is wiring, not a second lookup.
     */
    public static function setTerminfoProbe(?TerminalProbe $probe): void
    {
        self::$terminfoProbe = $probe;
    }

    /**
     * Tri-state answer to "can the terminal OUTSIDE this tmux pane
     * display sixels?", mirroring {@see chafa}'s `ChicleTristate`
     * (chicle-options.c:1760-1796).
     *
     *  - true  — the feature list names sixel;
     *  - false — the feature list came back definite and sixel is NOT in it
     *            (this is the ONLY shape that vetoes; per chicle, "no answer"
     *            is not an answer);
     *  - null  — AUTO: outside tmux, tmux older than 3.3 (the format did not
     *            exist and the command errors), no attached client, dead
     *            socket, unparseable or empty reply, or the 100 ms budget
     *            expired. Callers must treat this as "no information".
     */
    private static function probeTmuxTermFeatures(): ?bool
    {
        if (self::$tmuxFeaturesOverride !== null) {
            return self::$tmuxFeaturesOverride['state'];
        }
        if (getenv('TMUX') === false) {
            return null; // the guard clause IS the zero-process cost outside tmux
        }

        $reply = self::runTmuxFeatureQuery();

        return $reply === null ? null : self::parseTermFeatures($reply);
    }

    /**
     * Whether the terminfo entry for $TERM declares a Sixel graphics
     * capability, consulted through sugar-colorprofile's TerminalProbe
     * (its Phase 2, sugar-colorprofile/src/Probe/TerminalProbe.php:247-259
     * and the name-position matcher at :297-324). The SIXEL_TERMCAPS table
     * lives THERE on purpose; this call site owns only the wiring.
     *
     * Terminfo is a LOCAL database read (`infocmp -1 $TERM` parses termcap
     * files; no bytes touch the tty), which is why this answer can outrank
     * a missing DA1 round-trip but not a live one under tmux veto. The arm
     * is a SugarCraft extension: chicle reads NO terminfo at all (zero
     * tgetent/infocmp/setupterm call sites in chafa/) — its sixl answer is
     * the built-in env-keyed table (chafa-term-db.c:1142-1161) plus the
     * live DA1 (chafa-term.c:509-522).
     *
     * Returns false — never throws, never blocks on a terminal — for an
     * absent/dumb $TERM, an absent infocmp, or NO_COLOR/CLICOLOR=0
     * suppression (the probe's own ladder rules, which terminate its
     * capability phases). Only TRUE promotes here: a terminfo NO is never
     * a veto, it leaves the DA1 arm byte-unchanged — the database is an
     * accelerator, not an authority. The planned swap seam
     * ("the whole stage the TermDb rework replaces in one move") landed
     * as a COMPLEMENT, not a replacement — the declarative table
     * {@see TermDb} took over the env stage ahead of this arm, and the live
     * infocmp consult stays as the long tail for $TERM entries the table
     * does not name. Chicle has no terminfo half — its detection is the
     * term-db.c table plus the live DA1 only; this arm is ours
     * alone, a strict superset beside the table, and collapsing it into
     * the table would be a behavior regression the DetectTest suite pins
     * forbid.
     */
    private static function probeTerminfoSixel(): bool
    {
        if (self::$terminfoSixelOverride !== null) {
            return self::$terminfoSixelOverride;
        }

        $probe = self::$terminfoProbe ?? new TerminalProbe();

        // interactive=false: this stage is the terminal DATABASE question,
        // never an escape-query round-trip — pinning it false also keeps a
        // production call from writing probe bytes to a tty the caller has
        // not entered query mode on.
        return $probe->runProbe([], false)->has(ProbeCapability::Sixel);
    }

    /**
     * Parse a `#{client_termfeatures}` reply into the tri-state verdict.
     *
     * Separator alphabet: chicle splits the comma list on `, \t\r\n`; tmux
     * builds that are 'us;suspend;...' style carry ';'. Split on both plus
     * whitespace so no list spelling hides a token. Match is on WHOLE tokens
     * only — an unrelated feature name containing the letters sixel (or a
     * `desc=` string, which this command never emits but a future format
     * might) must not fake a claim the way the old DA1 substring match faked
     * one from tmux's own reply.
     *
     * tmux 3.4+ additionally spells refusals as `no-<feature>`; a `no-sixel`
     * token is the DEFINITE no. Every token is collected before any verdict
     * is taken — the answer is the RANK of what the list contains
     * (negative > unknown > positive > "no sixel among the features"),
     * never the ORDER it arrives in. The old early-returns meant
     * `sixel,unknown` claimed yes while `unknown,sixel` fell through to the
     * DA1 probe: the same list two ways was a coin-flip. Now a stray
     * `unknown` marker (tmux never asked the outer terminal) poisons a
     * positive sixel claim and lands on the live DA1 confirmation
     * regardless of position.
     */
    private static function parseTermFeatures(string $output): ?bool
    {
        $tokens = preg_split('/[,;\s]+/', trim($output), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $sawSixel = false;
        $sawNoSixel = false;
        $sawUnknown = false;
        $sawFeature = false;
        foreach ($tokens as $token) {
            if (str_starts_with($token, 'no-')) {
                if (substr($token, 3) === 'sixel') {
                    $sawNoSixel = true; // explicit negative outranks everything else
                }
                continue;
            }
            if ($token === 'unknown') {
                // tmux's own "I never asked the outer terminal" marker —
                // features were reported, but not trustworthily. AUTO.
                $sawUnknown = true;
                continue;
            }
            if ($token === 'sixel') {
                $sawSixel = true;
                continue;
            }
            $sawFeature = true;
        }

        if ($sawNoSixel) {
            return false;
        }
        if ($sawUnknown) {
            return null;
        }
        if ($sawSixel) {
            return true;
        }

        // A list came back, sixel was simply not in it: chicle's exact
        // "features were reported, but sixel isn't among them" FALSE.
        return $sawFeature ? false : null;
    }

    /**
     * Run `tmux display-message -p '#{client_termfeatures}'` and return its
     * stdout, or null on ANY failure (missing binary, dead socket, non-zero
     * exit, over-budget reply) — every null path reads back as AUTO upstream.
     *
     * Child-lifetime discipline is the house shape copied from
     * {@see TmuxPassthrough::runTmux}: argv-array proc_open (no shell in
     * between), stdin and stderr both /dev/null (a reader-less stderr pipe
     * would SIGPIPE the child mid-command), a deadline-bounded read, and a
     * TERM→grace-poll→KILL escalation that ends in proc_close() on EVERY
     * path so no child or zombie outlives this call.
     *
     * The command carries NO -S socket argument on purpose: tmux client
     * commands take their server from $TMUX, which probeTmuxTermFeatures()
     * has just checked — chicle's model command, same reason.
     */
    private static function runTmuxFeatureQuery(): ?string
    {
        $binary = TmuxBinary::path();
        if ($binary === null) {
            // No gate-passing tmux: the tri-state answer is AUTO (null)
            // — the same degrade a dead spawn produced, minus the PATH
            // search this resolution exists to close.
            return null;
        }
        $descriptorSpec = [
            // NUL on Windows, which has no /dev/null.
            0 => ['file', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w'],
        ];
        $pipes = [];
        $proc = @proc_open(
            [$binary, 'display-message', '-p', self::CLIENT_FEATURES_FORMAT],
            $descriptorSpec,
            $pipes
        );
        if (!is_resource($proc)) {
            // sugar-image-003: a failed spawn can leave already-created
            // pipe handles behind on some platforms; the runTmux twin
            // (TmuxPassthrough::runTmux) closes whatever $pipes holds
            // before returning, and this arm must not be the one site in
            // the file that skips the sweep.
            foreach ($pipes ?? [] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            return null;
        }

        $stdout    = '';
        $completed = false;
        $deadline  = Deadline::in(self::TERMFEATURES_DEADLINE_MS);
        if (WindowsPipes::runtimeNeedsIt()) {
            // A Windows pipe defeats the select loop below (ready while
            // empty, then a parked fread); read what fstat reports waiting
            // until the child exits, under the same deadline.
            $drained = WindowsPipes::drainUntilExit([1 => $pipes[1]], WindowsPipes::runningProbe($proc), microtime(true) + self::TERMFEATURES_DEADLINE_MS / 1000, self::TERMFEATURES_MAX_BYTES + 1);
            $stdout = $drained['buffers'][1];
            $completed = !$drained['timedOut'] && strlen($stdout) <= self::TERMFEATURES_MAX_BYTES;
        }
        while (!WindowsPipes::runtimeNeedsIt()) {
            $remaining = $deadline->remainingMs();
            if ($remaining <= 0) {
                break;
            }
            $read  = [$pipes[1]];
            $write = $except = null;
            [$sec, $usec] = self::selectTimeout($remaining);
            /** @var int|false */
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready === false) {
                break; // signal-interrupted select: the query is blown
            }
            if ($ready === 0) {
                continue; // slice spent: the deadline bounds the loop
            }
            $chunk = fread($pipes[1], 8192);
            if ($chunk === false) {
                $completed = true; // read error reads as end-of-stream; exit judges
                break;
            }
            $stdout .= $chunk;
            if (strlen($stdout) > self::TERMFEATURES_MAX_BYTES) {
                break; // an answer this long is not a feature list; kill and bail
            }
            if (feof($pipes[1])) {
                $completed = true; // stdout closed: the answer (or its absence) is complete
                break;
            }
        }
        fclose($pipes[1]);

        if (!$completed) {
            self::terminateBoundedChild($proc);
            proc_close($proc);
            return null;
        }

        $status = proc_get_status($proc);
        if ($status['running']) {
            // EOF arrived but the child lingers (issue #62 lesson generalized:
            // a still-running writer never yields a stable exit code).
            self::terminateBoundedChild($proc);
        }

        $exit = proc_close($proc);
        if ($exit !== 0) {
            return null; // old tmux rejects the unknown format with exit != 0 → AUTO
        }

        return $stdout;
    }

    /**
     * SIGTERM, poll through the grace window, SIGKILL, poll for the reap —
     * the integer-literal signals (15, 9) are the same no-ext-pcntl choice
     * {@see TmuxPassthrough::terminateBounded()} documents.
     *
     * @param resource $proc
     */
    private static function terminateBoundedChild($proc): void
    {
        if (!proc_get_status($proc)['running']) {
            return;
        }

        proc_terminate($proc, 15);
        if (self::awaitChildExit($proc, self::TERMFEATURES_TERM_GRACE_SECONDS)) {
            return;
        }

        proc_terminate($proc, 9);
        self::awaitChildExit($proc, self::TERMFEATURES_TERM_GRACE_SECONDS);
    }

    /**
     * Poll the child's status until it reports not-running or the budget
     * expires — one poll before the first sleep and one after the last, so
     * the return is measured liveness, not hope.
     *
     * @param resource $proc
     */
    private static function awaitChildExit($proc, float $budgetSeconds): bool
    {
        $end = hrtime(true) / 1_000_000_000 + $budgetSeconds;
        do {
            if (!proc_get_status($proc)['running']) {
                return true;
            }
            usleep(10_000);
        } while (hrtime(true) / 1_000_000_000 < $end);

        return !proc_get_status($proc)['running'];
    }

    /**
     * Split a whole-millisecond budget into the (sec, usec) pair
     * `stream_select()` demands (sugar-image-086).
     *
     * The four select loops here used to pass zero seconds and a raw
     * millisecond count widened by one thousand as the microsecond
     * argument:
     * correct only while the slice is under one second, and select(2)
     * rejects a tv_usec of 1,000,000 or more outright (EINVAL) on the
     * platforms that do not normalize it. No budget constant in this
     * class reaches that width today, which makes the raw form a latent
     * contract violation rather than a live hang — every caller of
     * `Deadline::remainingMs()` that could grow its budget (a host
     * raising a window, a future constant) would trip it. The split is
     * the POSIX shape itself: intdiv for whole seconds, the modulo for
     * the sub-second remainder.
     *
     * @return array{0: int, 1: int} [sec, usec] with usec < 1_000_000
     */
    private static function selectTimeout(int $remainingMs): array
    {
        $ms = max(0, $remainingMs);

        return [intdiv($ms, 1000), ($ms % 1000) * 1000];
    }

    /**
     * Send a DA1 query to the terminal and parse the reply.
     *
     * Writes `` \\x1b[c `` to stdout and reads the response from stdin
     * with a 100 ms timeout.  Returns null when stdin/out is not a TTY
     * or the reply times out.
     *
     * @return bool|null  true = sixel supported, false = not supported,
     *                    null = could not query (not a TTY or timeout)
     */
    private static function probeDa1(): ?bool
    {
        if (!self::isInteractiveTty()) {
            return null;
        }

        $fd = self::stdinFd();

        // Note: we intentionally skip a pre-read drain here.  In a real
        // interactive terminal any stale bytes before our query are
        // unlikely (we're the only thing writing), and even if some
        // arrive they can't be confused for a valid DA1 reply: the
        // reply shape requires the '?' flag byte the query never carries,
        // and the read only stops on it.  In tests, pre-loading
        // the reply avoids any drain-then-read race condition.

        // Write DA1 query to the stdout sink (terminal receives it as input).
        $out     = self::stdoutFd();
        $written = @fwrite($out, self::DA1_QUERY);
        if ($written === false || $written !== strlen(self::DA1_QUERY)) {
            return null;
        }
        fflush($out);

        // Read the reply from stdin (terminal echoes it back).
        $reply = self::readStdinTimed(self::TIMEOUT_MS, $fd, self::DA1_REPLY_TERMINATOR);
        self::$lastDa1Reply = $reply;

        if ($reply === '') {
            return null;
        }

        return self::parseDa1Reply($reply);
    }

    /**
     * Ask whether the terminal really speaks the Kitty graphics protocol: an
     * APC `a=q` query for one 1x1 RGB pixel (image id 31), followed by DA1 so
     * the reply window closes even when the terminal ignores APC, since every
     * terminal answers DA1. Terminals answer in order, so the OK reply, when
     * there is one, precedes the DA1 answer. The window is {@see KITTY_WINDOW_MS},
     * not {@see TIMEOUT_MS}: a remote Kitty terminal answers after a round trip.
     *
     * @param string|null $window  set to the reply window read from the tty
     *                             (the DA1 answer, when one came back) once the
     *                             query has been written; left null when no
     *                             query was asked (no tty, or a failed write)
     * @return bool|null  true = the `i=31;OK` reply came back; false = DA1 came
     *                    back without it (the terminal parsed the query and
     *                    declined it, or ignored it); null = no tty, a failed
     *                    write, or no answer within the window
     */
    private static function probeKittyApc(?string &$window): ?bool
    {
        if (!self::isInteractiveTty()) {
            return null;
        }
        $fd    = self::stdinFd();
        $out   = self::stdoutFd();
        $query = self::KITTY_APC_QUERY . self::DA1_QUERY;
        $written = @fwrite($out, $query);
        if ($written === false || $written !== strlen($query)) {
            return null;
        }
        fflush($out);

        // The terminator consumes the APC reply together with the DA1 answer:
        // stashSurplus() removes one match per pattern, so an APC reply left
        // out of it would be replayed to the input parser as a stray keystroke.
        $reply  = self::readStdinTimed(self::KITTY_WINDOW_MS, $fd, self::KITTY_APC_THEN_DA1);
        $window = $reply;
        // The DA1 answer alone is the diagnostic: the OK reply shares the window
        // but is not a DA1 answer, and lastDa1Reply() reports the DA1 answer.
        $answered = preg_match(self::DA1_REPLY_TERMINATOR, $reply, $da1) === 1;
        // Overwritten on every asked window, as probeDa1() does: a silent or
        // unanswered window must not leave an earlier probe's DA1 answer behind.
        self::$lastDa1Reply = $answered ? $da1[0] : '';

        if (preg_match(self::KITTY_APC_REPLY, $reply) === 1) {
            return true;
        }

        return $answered ? false : null;
    }

    /**
     * Drain up to $limitMs milliseconds of already-available stdin data.
     * This suppresses spurious replies from earlier queries.
     *
     * Deliberate, kept discarding: in this last window a late spurious
     * reply and a fresh keystroke are byte-indistinguishable, and replaying
     * an answer to a query the program never made is a worse failure than
     * the ≤50 ms tail it can still cost the user. Keystrokes eaten by the
     * REPLY readers before this drain are preserved via
     * {@see takeStrayInputBytes()} instead.
     *
     * Null means {@see stdinFd()} found no usable descriptor 0, and there is
     * then nothing to drain. This is the site a past closed-handle fatal came out of:
     * {@see probe()} drains UNCONDITIONALLY on all three of its exits, with no
     * isInteractiveTty() ahead of it, so it is reached with a closed handle
     * where the two read paths are not.
     *
     * @param resource|null $fd
     */
    private static function drainStdin(int $limitMs, $fd): void
    {
        if (!\is_resource($fd)) {
            return;
        }

        // (008) Drain ONLY a terminal. Reaching this site with a pipe on
        // fd 0 means probe() ran under piped stdin — a real terminal
        // answers queries on the descriptor, a pipe answers nothing, so
        // the bytes here are not late replies but the input the caller's
        // own reader is waiting for. The 50 ms window used to steal
        // whichever front bytes arrived; a pre-seeded pipe descriptor
        // must survive probe() unread.
        if (!\stream_isatty($fd)) {
            return;
        }

        $read    = [$fd];
        $deadline = Deadline::in($limitMs);
        while (true) {
            $remaining = $deadline->remaining();
            if ($remaining <= 0) {
                break;
            }
            $w = $e = null;
            [$sec, $usec] = self::selectTimeout($remaining);
            /** @var int|false */
            $changed = @stream_select($read, $w, $e, $sec, $usec);
            if ($changed === false || $changed === 0) {
                break;
            }
            $chunk = @fread($read[0], 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
        }
    }

    /**
     * Read available bytes from stdin until $timeoutMs elapses or the
     * buffer matches $replyTerminator (a PCRE pattern naming the reply's
     * shape).  Returns '' on timeout.
     *
     * Null means {@see stdinFd()} found no usable descriptor 0. '' is already
     * this method's no-answer value and every caller handles it, so a dead
     * descriptor degrades exactly the way a terminal that did not reply does.
     *
     * @param resource|null $fd
     */
    private static function readStdinTimed(int $timeoutMs, $fd, string $replyTerminator): string
    {
        if (!\is_resource($fd)) {
            return '';
        }

        $buf      = '';
        $deadline = Deadline::in($timeoutMs);

        while (true) {
            $remaining = $deadline->remaining();
            if ($remaining <= 0) {
                break;
            }
            $r = [$fd];
            $w = $e = null;
            [$sec, $usec] = self::selectTimeout($remaining);
            /** @var int|false */
            $changed = @stream_select($r, $w, $e, $sec, $usec);
            if ($changed === false || $changed === 0) {
                break; // timeout
            }
            $chunk = @fread($r[0], 8192);
            if ($chunk === false) {
                break;
            }
            $buf .= $chunk;

            // Break on the REPLY's shape (see the class docblock). This used to scan for
            // the QUERY bytes "\x1b[c", which a reply never contains — the
            // read then always ran the full 100 ms budget.
            if (preg_match($replyTerminator, $buf) === 1) {
                // The buffer is a slurp — whatever the kernel had
                // queued, not just the reply. Subtract the reply shape and
                // keep the rest.
                self::stashSurplus($buf, $replyTerminator);
                break;
            }
        }

        // The window expired with the reply absent or truncated. The buffer
        // is still parser material, but its leading run before any ESC
        // cannot be reply at all — every answer opens with ESC — so those
        // bytes are the user's own keystrokes and join the stray store too
        // (on a terminal that answers late, or a harness that never
        // answers, the plain-text prefix is exactly what typed input looks
        // like here).
        if ($buf !== '' && \preg_match($replyTerminator, $buf) !== 1) {
            self::stashUserPrefix($buf);
        }

        return $buf;
    }

    /**
     * Remove one occurrence of every terminator's match from the buffer
     * and append what remains to the stray input store. Emitters are
     * gated once per query, so a completed buffer carries at most one
     * reply per shape; any further duplicate would ride into the replay
     * and the input parser treats a stray reply as noise, same as it
     * does today when an answer arrives after the pump is installed.
     */
    private static function stashSurplus(string $buf, string ...$terminators): void
    {
        $rest = $buf;
        foreach ($terminators as $pattern) {
            if (preg_match($pattern, $rest, $hit, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }
            $rest = \substr_replace($rest, '', $hit[0][1], \strlen($hit[0][0]));
        }

        if ($rest !== '') {
            self::$strayInputBytes .= $rest;
        }
    }

    /**
     * Keep the leading run of an unanswered buffer that cannot be the
     * start of a reply: every answer opens with ESC, so everything before
     * the first ESC — or the whole buffer when it holds none — is plain
     * user keystrokes, present even when the terminal answered late or
     * never. From the first ESC onward the bytes are a split reply
     * fragment or a bare Escape keypress, byte-indistinguishable, so
     * they stay with the parser.
     */
    private static function stashUserPrefix(string $buf): void
    {
        $cut   = \strpos($buf, "\x1b");
        $bytes = $cut === false ? $buf : \substr($buf, 0, $cut);

        if ($bytes !== '') {
            self::$strayInputBytes .= $bytes;
        }
    }

    /**
     * The stream this class probes descriptor 0 through, or null when there
     * is not a usable one.
     *
     * WHAT THIS DOC-BLOCK SAID: "Whether stdin and stdout are connected to an
     * interactive TTY." WHAT IS TRUE: that sentence belongs to
     * {@see isInteractiveTty()} directly below and was copied onto the wrong
     * method; this one resolves a STREAM. WHY THE CORRECTION EARNS ITS PLACE
     * rather than a silent rewrite: the wrong sentence is what made the missing
     * guard below read as already handled — a method documented as returning a
     * boolean predicate is not one a reader checks for a closed resource.
     *
     * NULL IS A REAL ANSWER, NOT A DEFENSIVE ONE. A closed
     * descriptor 0 is a legitimate state for a process to be in — a daemon, a
     * git hook, `candy-code 0<&-`, or a test harness that replaced its own fd 0
     * — and `defined('STDIN')` stays true after `fclose(STDIN)` while
     * `is_resource()` goes false. Handing that on unguarded is what this used
     * to do, and the failure is NOT the suppressed warning it looks like:
     * MEASURED, PHP 8.3.6, `@stream_select()` drops the closed handle out of
     * the read array and then throws `ValueError: No stream arrays were
     * passed`, which `@` cannot suppress because it is thrown rather than
     * raised. Driving `Detect::probe()` in a process that had done
     * `fclose(\STDIN)`: `ValueError: No stream arrays were passed` from
     * {@see drainStdin()}, every call, before this guard existed.
     *
     * The callers below therefore treat null as "no probe is possible" and
     * return their own no-answer value, which is the same thing they already
     * return on a timeout.
     *
     * THIS IS ONE MEMBER OF A FAMILY, AND THE FAMILY LIVES AT sugar-core.
     * sugar-core and sugar-image were both written when descriptor 0 was
     * always a live terminal; the through-line, the other members, and the
     * measurements for each of the three standard-library calls that THROW
     * rather than degrade on a closed handle are on
     * {@see \SugarCraft\Core\Util\TtyDetect}'s class doc-block. Read it
     * before adding a caller here.
     *
     * The one detail that belongs on this side of the package boundary:
     * {@see isInteractiveTty()} below passes this method's result straight
     * into `TtyDetect::isAtty()`, and that method's `@param` reads
     * `resource|null` for exactly this reason. The null is a real
     * answer crossing a package boundary, not defensive padding — the kind
     * of contract no single package's suite is positioned to catch.
     *
     * @return resource|null
     */
    private static function stdinFd()
    {
        $fd = self::$probeStdin ?? STDIN;

        return \is_resource($fd) ? $fd : null;
    }

    /**
     * The sink the query writers use: the {@see setProbeStdout()} capture
     * channel when one is injected, the real STDOUT otherwise. Always a
     * resource — STDOUT is one even when it is not a tty, and the
     * interactivity gate in {@see isInteractiveTty()} is what keeps a
     * non-tty run from writing at all (finding 031: exactly that gate is
     * why injection cannot skip it).
     *
     * @return resource
     */
    private static function stdoutFd()
    {
        return self::$probeStdout ?? STDOUT;
    }

    private static function isInteractiveTty(): bool
    {
        // Test override: when setProbeStdin() injects a mock stdin, the
        // real-stdin tty check is replaced by the seam's usability — but
        // the STDOUT leg still has to pass: injected OR captured.
        // (031) Skipping the real TTY check on STDOUT the way this arm
        // used to lets an injected-stdin run write its queries to a
        // non-tty: bytes no terminal will ever answer, sprayed straight
        // into whatever consumes the process's stdout (a PHPUnit
        // harness, a golden capture, a parent TUI). An injected capture
        // stream stands in for the tty exactly as an injected stream
        // stands in for stdin; the is_resource() legs are not redundant
        // with the null checks either way — a closed-but-non-null handle
        // answering "interactive" is what carries a dead descriptor into
        // readStdinTimed(), the shape the closed-stdin guards were born
        // for.
        if (self::$probeStdin !== null) {
            $stdoutReady = self::$probeStdout !== null
                ? \is_resource(self::$probeStdout)
                : TtyDetect::isAtty(STDOUT);

            return \is_resource(self::$probeStdin) && $stdoutReady;
        }

        // Explicitly disabled for testing daemon/CGI environments — still
        // answered BEFORE any tty arithmetic, so a lone stdout capture
        // (a plumbing choice, not a claim of interactivity) cannot
        // override an explicit refusal.
        if (isset($GLOBALS['__candy_non_interactive'])) {
            return !$GLOBALS['__candy_non_interactive'];
        }

        return TtyDetect::isAtty(self::stdinFd())
            && (self::$probeStdout !== null
                ? \is_resource(self::$probeStdout)
                : TtyDetect::isAtty(STDOUT));
    }

    /**
     * Switch the controlling tty to non-canonical, echo-off mode for the
     * query phase, returning the `stty -g` snapshot that undoes it — or
     * null when this process must not touch a terminal at all.
     *
     * WHY IT CAN BE NULL, in order:
     *  - a probe stdin was injected (tests, harnesses): the real tty is
     *    not the stream under test, and re-setting it would be a side
     *    effect on the developer's own terminal for an exchange that
     *    never happens;
     *  - not an interactive tty: nothing echoes, nothing canonicalises,
     *    so there is nothing to fix;
     *  - no gate-passing `stty` binary resolves (see {@see SttyBinary}):
     *    the snapshot cannot even be taken;
     *  - `stty -g` answered empty (exotic terminal):
     *    restoring would then be impossible, and a probe stuck in
     *    raw mode is worse than one that echoes.
     *
     * `shell_exec` inherits our fd 0, so stty operates on exactly the
     * descriptor the probes read from.
     */
    private static function enterQueryMode(): ?string
    {
        if (self::$probeStdin !== null || !self::isInteractiveTty()) {
            return null;
        }

        $stty = SttyBinary::path();
        if ($stty === null) {
            // No gate-passing stty: the snapshot is impossible, so the
            // probe stays out of raw mode (the same outcome a bare
            // `stty -g` miss produced, without the PATH search).
            return null;
        }

        $saved = trim((string) shell_exec(escapeshellarg($stty) . ' -g 2>/dev/null'));
        if ($saved === '') {
            return null;
        }
        shell_exec(escapeshellarg($stty) . ' -icanon -echo min 1 time 0 2>/dev/null');

        return $saved;
    }

    /** Put back what {@see enterQueryMode()} snapshot; null means it never took anything off. */
    private static function exitQueryMode(?string $saved): void
    {
        if ($saved === null) {
            return;
        }
        $stty = SttyBinary::path();
        if ($stty === null) {
            return;
        }

        // Verified restore (finding 011): a fire-and-forget write could
        // strand the user's terminal in raw mode — echo dead, lines
        // unpasteable — and nobody downstream would ever know. `stty -g`
        // output is designed to round-trip (coreutils: what -g prints is
        // what re-applies), so a re-read that differs means the restore
        // genuinely failed. Retry once, and if it still disagrees fall
        // back to `stty sane` — defaults beat a wedged tty — announcing
        // the retreat once, on stderr, never on the stream graphics
        // share.
        if (self::restoreStty($stty, $saved)) {
            return;
        }
        if (self::restoreStty($stty, $saved)) {
            return;
        }

        shell_exec(escapeshellarg($stty) . ' sane 2>/dev/null');
        fwrite(STDERR, Lang::t('detect.stty_not_restored') . "\n");
    }

    /**
     * One restore write plus its verification re-read.
     *
     * @return bool true when the re-read confirms the snapshot
     */
    private static function restoreStty(string $stty, string $saved): bool
    {
        shell_exec(escapeshellarg($stty) . ' ' . escapeshellarg($saved) . ' 2>/dev/null');

        return trim((string) shell_exec(escapeshellarg($stty) . ' -g 2>/dev/null')) === $saved;
    }

    /**
     * Parse a raw DA1 reply string.
     *
     * The reply format is `` ESC [ <primary> ; <secondary> ; ... c ``.
     * Sixel graphics support is indicated by bit 2 (value 4) in the
     * secondary attributes field, e.g. `` \\x1b[?62;4;0c ``.
     *
     * @return bool  true if `` ;4; `` appears in the reply
     */
    private static function parseDa1Reply(string $reply): bool
    {
        // DA1 reply format: ESC [ <attrs> c
        // Sixel support indicated by bit 4 in the SECONDARY or TERTIARY
        // attribute field.  The '4' appears as one of the semicolon-
        // separated values.  We accept:
        //   ;4;    sixel as secondary attr (most common: ?62;4;0c)
        //   ;4c    sixel as terminal attr in tertiary position (?62;0;4c)
        //   ?4c    sixel-only reply (mlterm sends this)
        // We scan for either ";4" or "?4" to cover all known formats.
        return (str_contains($reply, ';4;') || str_contains($reply, ';4c')
            || str_contains($reply, '?4c'));
    }

    /**
     * Ask the terminal for its default foreground and background
     * colours (OSC 10;? / OSC 11;?) and narrow the replies to 'rrggbb'.
     *
     * The shape mirrors {@see probeDa1()}: the same interactive-tty gate,
     * one write of both query bytes to STDOUT, reads from {@see stdinFd()}
     * (the setProbeStdin seam is what makes this hermetically testable),
     * and a fail-soft return of [null, null] on every non-answer — a
     * terminal that does not know OSC colour simply spends the window.
     *
     * The window is {@see OSC_WINDOW_MS} TOTAL, not per slice: the select
     * waits the deadline's full remaining time, so a silent terminal costs
     * one 300 ms wait (a fresh budget per slice would run to 900 ms — the
     * absent-reply pins in DetectQueryTest hold both bounds and die on that
     * mutation), and the slice count only bounds an emulator that dribbles
     * bytes without ever completing a reply pair.
     *
     * @return array{0: ?string, 1: ?string} [defaultFg, defaultBg], 'rrggbb'
     */
    private static function probeDefaultColors(): array
    {
        if (!self::isInteractiveTty()) {
            return [null, null];
        }

        $fd = self::stdinFd();
        if ($fd === null) {
            return [null, null]; // no usable descriptor 0, nothing to read
        }

        $out     = self::stdoutFd();
        $written = @fwrite($out, self::OSC_COLOR_QUERIES);
        if ($written === false || $written !== strlen(self::OSC_COLOR_QUERIES)) {
            return [null, null];
        }
        fflush($out);

        $buf      = '';
        $deadline = Deadline::in(self::OSC_WINDOW_MS);
        for ($slice = 0; $slice < self::OSC_WINDOW_SLICES; $slice++) {
            $remaining = $deadline->remainingMs();
            if ($remaining <= 0) {
                break; // window spent
            }
            $r = [$fd];
            $w = $e = null;
            [$sec, $usec] = self::selectTimeout($remaining);
            /** @var int|false */
            $changed = @stream_select($r, $w, $e, $sec, $usec);
            if ($changed === false) {
                break; // signal-interrupted select: no safe window left (probeDa1 law)
            }
            if ($changed === 0) {
                continue; // silent wait: the loop-head deadline judges what remains
            }
            $chunk = @fread($fd, 8192);
            if ($chunk === false) {
                break; // a read error reads as end-of-stream
            }
            if ($chunk === '') {
                continue; // EOF-ready descriptor: the slice count bounds it
            }
            $buf .= $chunk;
            if (strlen($buf) > self::OSC_REPLY_MAX_BYTES) {
                break; // past the cap this is not a reply pair; bail loud-silent
            }
            if (preg_match(self::OSC10_REPLY_TERMINATOR, $buf) === 1
                && preg_match(self::OSC11_REPLY_TERMINATOR, $buf) === 1
            ) {
                break; // the complete pair is in hand — stop early
            }
        }

        // Once the pair is complete the buffer's non-reply bytes
        // are the user's keystrokes, not protocol noise — preserve them
        // for the launcher's replay. An incomplete window has no complete
        // pair to subtract, but its plain-text prefix before any ESC still
        // cannot be reply material, so that run survives too; from the
        // first ESC onward only parser material remains.
        if (preg_match(self::OSC10_REPLY_TERMINATOR, $buf) === 1
            && preg_match(self::OSC11_REPLY_TERMINATOR, $buf) === 1
        ) {
            self::stashSurplus($buf, self::OSC10_REPLY_TERMINATOR, self::OSC11_REPLY_TERMINATOR);
        } else {
            self::stashUserPrefix($buf);
        }

        return [
            self::parseOscColor($buf, self::OSC10_REPLY_TERMINATOR),
            self::parseOscColor($buf, self::OSC11_REPLY_TERMINATOR),
        ];
    }

    /**
     * Narrow a reply buffer to 'rrggbb' for one OSC colour slot.
     *
     * Every component is scaled by the XTerm/Xcms rule: fewer than four
     * hex digits are cyclically replicated to a 16-bit word and the 8-bit
     * answer is its high byte. For the shapes chafa models — 16-bit
     * replies narrowed by /256 in probe_color_to_packed_rgb
     * (chafa-term.c:403-409) — this is the same result; the rule also
     * places 1- and 3-digit replies on the intensity scale the XTerm
     * spec puts them on (digit counts beyond chafa's own parser are not
     * observable in this legacy snapshot, which carries no OSC parser).
     * Because the narrowing never rounds up, 0xffff maps to 255 and
     * full-intensity replies stay full-intensity. A buffer the terminator
     * did not match is 'unknown' → null — the sentinel the ?string field
     * carries where chafa keeps -1.
     */
    private static function parseOscColor(string $reply, string $terminator): ?string
    {
        if (preg_match($terminator, $reply, $m) !== 1) {
            return null;
        }

        $hex = '';
        for ($i = 1; $i <= 3; $i++) {
            // XTerm/Xcms scaling: a component of fewer than four digits is
            // cyclically replicated to 16 bits ('f' → 'ffff', '123' →
            // '1231') and the 8-bit answer is that word's high byte. For the
            // 4- and 2-digit reply shapes this is byte-identical to chafa's
            // /256 narrowing (chafa-term.c:403-409); it additionally keeps
            // 1- and 3-digit replies on the intensity scale the XTerm spec
            // puts them on — the salvage round measured the earlier len<=2
            // direct branch answering '0f' for 'f' and '01' for '123', and
            // this legacy chafa snapshot carries no OSC parser to parity-
            // check those legs against, so the spec rule is the authority.
            $hex .= substr(substr(str_repeat($m[$i], 4), 0, 4), 0, 2);
        }

        return strtolower($hex);
    }

    /**
     * Probe font / cell size via XTWINOPS queries.
     *
     * Probes in order: 16t (cell pixels), 14t (window px) + 18t
     * (cell count) as fallback.  Returns null when stdin/out is not
     * a TTY or all queries time out.
     */
    private static function probeFontSize(): ?CellSize
    {
        if (!self::isInteractiveTty()) {
            return null;
        }

        // Try 16t first — it gives cell pixels directly.
        $cellSize = self::probeXtwino(self::XTWINOP_16);
        if ($cellSize !== null) {
            return $cellSize;
        }

        // Fall back: 14t (window px) + 18t (cell count).
        $windowPx = self::probeXtwino(self::XTWINOP_14);
        $cellCount = self::probeXtwinoCellCount();
        if ($windowPx !== null && $cellCount !== null
            && $cellCount->cellWidth > 0 && $cellCount->cellHeight > 0
        ) {
            $cellW = (int) round($windowPx->cellWidth / $cellCount->cellWidth);
            $cellH = (int) round($windowPx->cellHeight / $cellCount->cellHeight);
            if ($cellW > 0 && $cellH > 0) {
                return new CellSize($cellW, $cellH);
            }
        }

        return null;
    }

    /**
     * Send a single XTWINOPS query and parse the numeric reply.
     *
     * Replies are `` ESC [ <val1> ; <val2> t `` for 16t, and
     * `` ESC [ <rows> ; <cols> t `` for 14t.
     *
     * @return CellSize|null  parsed cell size, or null on timeout/parse error
     */
    private static function probeXtwino(string $query): ?CellSize
    {
        // Write the query to the stdout sink.
        $out     = self::stdoutFd();
        $written = @fwrite($out, $query);
        if ($written === false || $written !== strlen($query)) {
            return null;
        }
        fflush($out);

        // Read the response with a tight timeout (terminal responds fast).
        $reply = self::readStdinTimed(self::TIMEOUT_MS, self::stdinFd(), self::XTWINOPS_REPLY_TERMINATOR);

        return self::parseXtwinoReply($reply, $query);
    }

    /**
     * Probe terminal cell count via XTWINOPS 18t.
     *
     * Returns a CellSize where cellWidth = columns, cellHeight = rows.
     */
    private static function probeXtwinoCellCount(): ?CellSize
    {
        $out     = self::stdoutFd();
        $written = @fwrite($out, self::XTWINOP_18);
        if ($written === false || $written !== strlen(self::XTWINOP_18)) {
            return null;
        }
        fflush($out);

        $reply = self::readStdinTimed(self::TIMEOUT_MS, self::stdinFd(), self::XTWINOPS_REPLY_TERMINATOR);

        return self::parseXtwinoReply($reply, self::XTWINOP_18);
    }

    /**
     * Parse an XTWINOPS reply into a CellSize.
     *
     * - 16t: `` ESC [ 6 ; <cellHeight> ; <cellWidth> t ``
     * - 14t: `` ESC [ 4 ; <windowHeight> ; <windowWidth> t ``
     *
     * @return CellSize|null
     */
    private static function parseXtwinoReply(string $reply, string $query): ?CellSize
    {
        if (!str_contains($reply, "\x1b[")) {
            return null;
        }

        $inner = substr($reply, strpos($reply, "\x1b[") + 2);
        if (!str_ends_with($inner, 't')) {
            return null;
        }
        $inner = rtrim(substr($inner, 0, -1)); // strip trailing 't'
        $parts = array_map('intval', explode(';', $inner));

        // 16t: format is 6;<cellHeight>;<cellWidth>t
        // 14t: format is 4;<windowHeight>;<windowWidth>t
        if (count($parts) < 3) {
            return null;
        }
        [$id, $v1, $v2] = $parts;

        // A well-formed reply can still lie about its size. Chafa
        // learned this the hard way (issue #62: a hostile emulator/host can
        // answer 16t with absurd extents, and every pixel-budget arithmetic
        // downstream trusts the numbers). Reject out-of-range extents here —
        // the single parse chokepoint all three queries flow through — so a
        // fabricated reply is indistinguishable from "no reply" and the
        // caller falls back to font-estimated sizes. The bound also rejects
        // ZERO extents: a terminal that answers "0 rows" did not answer
        // (before the zero-extent guard, CellSize(0, n) rode through into division arithmetic).
        if ($v1 < 1 || $v1 >= self::MAX_REPLY_Y || $v2 < 1 || $v2 >= self::MAX_REPLY_X) {
            return null;
        }

        if ($id === 6 && $query === self::XTWINOP_16) {
            return new CellSize($v2, $v1); // w, h
        }
        if ($id === 4 && $query === self::XTWINOP_14) {
            return new CellSize($v2, $v1); // w, h
        }
        if ($id === 8 && $query === self::XTWINOP_18) {
            return new CellSize($v2, $v1); // cols, rows
        }

        return null;
    }

    /**
     * The environment stage is now a terminal-database consult.
     *
     * Snapshots the env vars {@see TermDb} knows about, resolves the chained
     * {@see TermInfo}, and maps it to a Capability under SugarCraft's family
     * precedence (Kitty > iTerm2 > Sixel) — the same order the old
     * hardcoded ladder checked its three `if` blocks in, so realistic env
     * shapes answer as the old ladder did. Three synthetic edges diverge
     * (measured, disclosed): an EMPTY-string KITTY_WINDOW_ID counted by the
     * old getenv()!==false test but refused by the table's set-AND-non-empty
     * ISSET; TERM_PROGRAM case handling — 'WezTerm' now also answers iterm2
     * via the ORIGTERM row; and the old /xterm-kitty/i matched ANYWHERE in
     * $TERM where the dot-head split does not (TERM=xterm-kitty-foo loses
     * kitty, keeps sixel). What changed is that terminals the
     * ladder never named (konsole ≥ 22.03.70, foot via its prefix rule, warp,
     * contour, yaft, rio, mintty-as-$TERM, the tmux ≥ 3.4 native-sixel row)
     * are now recognized, and terminals chicle proves color-only (alacritty,
     * st, linux, plain xterm/vte) can be *listed* as known-nothing instead of
     * silently falling through.
     */
    private static function probeEnv(bool $inTmux = false): Capability
    {
        return self::envLadder(TermDb::snapshotEnv(), $inTmux);
    }

    /**
     * The env-only ladder over an explicit environment map. Pure: it reads
     * nothing but $env, so {@see fromEnv()} and the live {@see probeEnv()}
     * share one answer for one environment.
     *
     * @param array<string,string> $env
     */
    private static function envLadder(array $env, bool $inTmux): Capability
    {
        $info = TermDb::matchChain($env);

        // Family precedence: the old ladder's block order is now the table's
        // resolution order (wezterm/mintty/rio claim several protocols at
        // once; the first hit wins exactly as before — pinned by
        // testWezTermIsKittyOnlyNotIterm2 and testIterm2ViaTermProgramMintty).
        if ($info->supports(TermInfo::PROTOCOL_KITTY)) {
            return Capability::kitty(null, $inTmux)->withTerminalFacts($info->quirks, $info->passthroughMode());
        }
        if ($info->supports(TermInfo::PROTOCOL_ITERM2)) {
            return Capability::iterm2(null, $inTmux)->withTerminalFacts($info->quirks, $info->passthroughMode());
        }
        if ($info->supports(TermInfo::PROTOCOL_SIXEL)) {
            return Capability::sixel(null, $inTmux)->withTerminalFacts($info->quirks, $info->passthroughMode());
        }

        // Half-block: always available.
        return Capability::unknown(null, $inTmux)->withTerminalFacts($info->quirks, $info->passthroughMode());
    }
}
