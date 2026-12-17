# SugarAnsiParser — Caliber Learnings

> What the team learned while building sugar-ansi-parser. Accumulated across
> sessions; each entry is time-stamped, tagged, and attributed.

## 2026-05-28 — step-01: extracted from sugar-vterm

**sugar-ansi-parser** was extracted from `sugar-vterm/src/Parser/` in step-01 as the
shared ANSI state machine. The upstream is `charmbracelet/x/ansi` — a
Paul-Williams VT500 state machine that maps byte → action → next state.
`sugar-vterm` still carries its own copy of the parser classes (CsiHandlerImpl
specifically) until step-12, when the terminal-state coupling is resolved.

## 2026-05-30 — step-20 ansi-consumers: Parser state machine — don't clear buffers in start() before dispatch

**Bug:** `start()` cleared `$this->stringBuffer` before `dispatch` was called for
DCS/OSC/SOS/PM sequences, causing the lead-through byte that opened the
sequence to be lost before the handler could receive it.

**Fix:** Removed `$this->stringBuffer = ''` from `start()` in `Parser.php`.
Buffer clearing (or any stateful reset) must happen **after** dispatch, not
before. State machine actions in `start()` should only set up transitional
state, not discard data that arrived earlier in the same logical sequence.

**Impact:** candy-ansi-inspect Inspector now passes all 147 tests; also fixed
sugar-quickpick and candy-codeshot consumers.

## 2026-07-10 — W1 defork-prep: grow CsiHandler, route CR/LF, fix OSC-8, configurable buffer cap

Prepared sugar-ansi-parser to become the single parser sugar-vterm implements (instead of
forking its own copy). Four changes, all inside sugar-ansi-parser:

- **`CsiHandler` interface grown.** Added `cr()`, `lf()`, `hvp(int,int)`,
  `gridCols(): int`, and the emulator CSI finals `su`/`sd` (SU `S` / SD `T`),
  `il`/`dl` (IL `L` / DL `M`), `ich`/`dch` (ICH `@` / DCH `P`), `rep` (REP `b`),
  and `scosc`/`scorc` (SCO save/restore `s`/`u`). Signatures match sugar-vterm's
  `CsiHandlerImpl` (count methods take `int $count = 1`) so the later sugar-vterm
  reimplementation is a drop-in. **BC-critical:** growing an interface breaks
  every implementer — the only in-repo implementer of `SugarCraft\AnsiParser\Parser\CsiHandler`
  is `CsiHandlerImpl` (all dependents — sugar-pty, candy-ansi-inspect, candy-codeshot —
  implement the `Handler` interface, NOT `CsiHandler`), so only `CsiHandlerImpl`
  needed new (no-op / return-0) method bodies.

- **HandlerAdapter routing.** `execute()` routes C0 `0x0A`→`lf()` and
  `0x0D`→`cr()` (were `null`). `csiDispatch()` splits `f` (HVP) onto `hvp()`
  distinct from `H` (CUP), and adds the new finals above. Only sugar-ansi-parser's own
  tests consume `HandlerAdapter`, so no dependent goldens shift.

- **OSC-8 gap fixed.** `oscDispatch()` never called `OscHandler::hyperlink()` and
  `OscHandlerImpl::hyperlink()` was a no-op — hyperlinks were silently dropped.
  Now `oscDispatch()` parses `8;params;uri` (params is a `:`-separated key=value
  list, only `id=` is defined; uri may be empty = close link) and calls
  `hyperlink($uri, $id)`. `OscHandlerImpl` now records the active hyperlink,
  exposed via `hyperlinkUri()` / `hyperlinkId()`.

- **String-buffer cap is now a ctor param.** `Parser::__construct(..., int $maxStringBuffer = 65536)`
  defaults to 64 KiB (unchanged behaviour) but lets emulator front-ends raise it
  (sugar-vterm historically used 1 MiB) for large DCS/OSC/SOS/PM/APC passthrough
  payloads. `put()` now checks `$this->maxStringBuffer` instead of the const.

**Gotcha:** CSI final bytes are `0x40`–`0x7E`, so `@` (0x40), `s`, `u`, `b` are
all valid finals the state machine dispatches — no Transitions-table change
needed to reach the new handler methods.

## 2026-07-12 — deadcode: deleted inert `CsiHandlerImpl` stub (step-12 never landed)

The de-fork (W1, PRs #1262/#1263) put the REAL grid-mutating CSI impl in
`sugar-vterm` (`SugarCraft\Vterm\Parser\CsiHandlerImpl`), wired through sugar-ansi-parser's
`HandlerAdapter`. sugar-ansi-parser's own `SugarCraft\AnsiParser\Parser\CsiHandlerImpl` was
only ever the "step-12 pending" placeholder: **all 30 methods no-op**,
`gridRows()`/`gridCols()` return `0`, and its test was 30 `assertTrue(true)`
smoke assertions. Grep confirmed **zero real consumers** — the only references
were the class's own file + its own test, and every dependent (sugar-pty,
candy-ansi-inspect, candy-codeshot) implements the `Handler` interface, while sugar-vterm
supplies its own `CsiHandler` implementation. So both files were deleted.

- **The `CsiHandler` interface stays** — it is the contract `HandlerAdapter`
  type-hints (`__construct(private CsiHandler $csi, ...)`) and that
  `HandlerAdapterTest` exercises via `createMock(CsiHandler::class)`. sugar-ansi-parser
  intentionally ships the interface + adapter with **no concrete in-repo
  implementer**; emulator front-ends (sugar-vterm) provide the real one. This
  supersedes the W1 note above that called `CsiHandlerImpl` "the only in-repo
  implementer".
- **`OscHandlerImpl` was NOT deleted** — unlike the CSI stub it is *not* inert:
  #1262 gave `hyperlink()` real storage behaviour (records the active OSC-8
  link, exposed via `hyperlinkUri()`/`hyperlinkId()`), and `OscHandlerImplTest`
  asserts that behaviour for real. Precision matters here: the two `*Impl`
  files diverged in #1262 — CSI stayed inert, OSC gained behaviour.
## 2026-10-23 — docs-fix-1023/N7: CAN/SUB inside a string state dispatches, never vanishes

The transition table mapped CAN/SUB (0x18/0x1A) in OscString, DcsString and
the SOS/PM/APC states to `None → Ground`; combined with the abort-clear leg
in `Parser::advance()` this **dropped the whole in-flight sequence** — no
segment, no C0 echo, consumer sees nothing. That broke the fidelity contract
(`candy-ansi-inspect` builds its closed-list re-emission on every byte
landing in exactly one listed segment) and contradicted the lib's own docs.

Fix: those rows now carry `Dispatch → Ground`. Cancel is a **terminator
like ST/BEL** — `dispatch()` is unconditional, so an empty payload dispatches
`''` exactly as `ESC ] 0x9C` does today; the CAN/SUB byte itself is consumed
(never echoed — unlike CAN inside a CSI, which executes and echoes). The
abort-clear leg in `advance()` stays as defense-in-depth with a truth-rewritten
comment. No new truncated-flag channel was invented for OSC/SOS/PM/APC;
`Dcs::$isTruncated` remains only the `final === 0` sentinel. Pins:
`StringCancelFidelityTest`, flipped `DcsTruncationTest` CAN leg, flipped
`ParserTest` cancelled-OSC bleed test (now asserts truncated-then-clean,
anti-bleed intent preserved). This is a deliberate, documented deviation
from charmbracelet/x — recorded in the `Transitions` class docblock tweak list.

## 2026-12-17 — sap-S06: the porting ledger moved out of the README

The README's "Migration map" (~170 lines of P1-14a/P1-14b/P4-9e step tags,
register finding cites, and `UPSTREAM-PLAN.md`/`reviews/UPSTREAM-TRACE.tsv`
pointers) was a campaign ledger on a Packagist surface — a consumer cannot
resolve any of it. It moved to `docs/PORTING.md`; the C0C1 (P4-9e) block
flipped to a dated COMPLETED record (the class was deleted 2026-12-10 in
`b878cf55f3`, and the live cites are `ControlNames::c0Name`/`c1Name` at
`candy-ansi-inspect/src/AnsiHandler.php:465`/`:515`, re-verified 2026-12-17 —
the README's old :453/:503 numbers had already drifted, which is why the
ledger now spells cross-package rows as search hints, not line numbers).

**Pattern:** `JargonCensusTest` grew a second tier. `PATTERNS` walks every
maintained surface (src, tests, examples, README); `LEDGER_PATTERNS` walks
the PUBLISHED surface (README + examples) only — src/ and tests/ still carry
register cites as maintenance provenance until their own audit steps retire
them, so one flat roster would redden the suite on files the step does not
lock. The exclusion list grows with the walk: `docs/PORTING.md` and
`CALIBER_LEARNINGS.md` are the ledger's sanctioned homes and the census
skips both on purpose; a `testThePortingLedgerLivesWhereTheReadmePoints`
pin keeps the README pointer and the file's existence from rotting apart.
