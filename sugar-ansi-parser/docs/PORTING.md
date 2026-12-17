# Porting ledger — sugar-ansi-parser

> Maintenance provenance for the extraction series that built this library:
> the behavior maps, declared deviations and consumer rosters that used to
> live in README.md. Moved out of the README on 2026-12-17 — the README is
> the Packagist consumer's entry point, and internal series names, audit
> premises and cross-package consumer rosters are maintainer records, not
> user documentation. This file is the sanctioned home of that vocabulary:
> `tests/JargonCensusTest.php` polices every other maintained surface and
> excludes this one (and `CALIBER_LEARNINGS.md`) on purpose.
>
> Cross-package line cites drift silently and no test here can guard a
> foreign package's file layout — prefer the search hint over the number.

## Migration map (P1-14a)

What each replaced copy does, and where that behavior lives now. Nothing is
deleted in this change. Each copy is removed in the series step named below,
and its callers move in that step.

**Behavior map: sugar-core `Util\Parser`** (kept as a deprecated shim until the follow-up consumer step; the copy is not deleted in P1-14b)

| Behavior of the copy | Where it lives now |
|---|---|
| Printable and 8-bit bytes accumulate into one TEXT token | `AnsiTokenizer::parse()`, same |
| C0 controls and DEL: one CONTROL token per byte | `AnsiTokenizer::parse()`, same |
| `ESC` plus a byte: two-byte ESC token | `AnsiTokenizer::consumeEsc()`, same for two-byte finals. ESC intermediates (`ESC ( 0`, `ESC # 8`) are a declared change (below). An ESC followed by a C0 byte or a UTF-8 lead is a declared change too (below) |
| CSI: private marker, parameter bytes, intermediate bytes, final 0x40–0x7E | `AnsiTokenizer::consumeCsi()`, same, except an ESC inside the CSI and a C0 byte inside the CSI (declared changes below) |
| CSI with an invalid final: bare `ESC [` token, then resynchronize | `consumeCsi()`, same |
| OSC, DCS, APC, SOS, PM closed by BEL or ST, with `terminator` | `AnsiTokenizer::consumeStTerminated()`, same, except an ESC inside the body (declared change below) |
| Incomplete sequence held across `parse()` calls | `AnsiTokenizer::$pending`, same |
| `MAX_PENDING_BYTES` = 65536 | `AnsiTokenizer::MAX_PENDING_BYTES`, same value. `AnsiTokenizer` judges it on the held partial, not the buffer (declared change below). The `Util\Parser` shim still judges the whole buffer, as the copy did |
| `flush()` returns held bytes as one TEXT token and clears them | `AnsiTokenizer::flush()`, same |
| Token type constants and field names | `SugarCraft\AnsiParser\Token`, same values |
| `Token::paramInts()` | `SugarCraft\AnsiParser\Token::paramInts()`, same |
| Construction `new Parser()` | The `Util\Parser` shim keeps `new Parser()` and delegates to `AnsiTokenizer::new()`. Call sites move in the follow-up consumer step |
| Cap check on the whole buffer (held bytes plus the chunk) | `Util\Parser::parse()` with `AnsiTokenizer::pendingBytes()` (new, read-only), so the shim keeps the copy's rule |

**Declared behavior change (ESC inside a body).** An `ESC` inside a CSI or a
string body now ends that sequence, as the VT500 `Parser` does. A CSI cut short by
an ESC is dropped with no token, and the ESC opens the next sequence. A string cut
short by an ESC (not `ESC \`) is dispatched with an empty `terminator`, and the ESC
opens the next token. `ESC ESC` drops the first ESC. The copy in `Util\Parser`
swallowed the ESC into the body, so `ESC ] 0 ; t ESC [ A` gave one OSC token and
lost the key press. Pinned by `AnsiTokenizerTest::testEscInsideCsiAbortsTheSequenceAndRestarts`,
`testEscEscRestartsTheSequence`, `testEscInsideOscAbortsTheStringAndKeepsTheNextKey` and
`testEscInsideDcsAndApcAbortTheString`.

**Declared behavior change (ESC intermediates).** `ESC` followed by 0x20–0x2F
bytes and then a final 0x30–0x7E is one ESC token: the final goes in `data` and
the intermediates in `intermediate`, as the VT500 `Parser` dispatches it. So
`ESC ( 0` is `data` `0`, intermediate `(`, and `ESC # 8` is `data` `8`,
intermediate `#`. The copy in `Util\Parser` split these after the first byte, so
the final came back as TEXT and a DEC graphics switch printed as literal
characters. A sequence cut short by ESC or a non-final byte is dropped with no
token, as a CSI is. Pinned by `AnsiTokenizerTest::testEscIntermediateDesignationIsOneEscTokenWithNoTextLeak`,
`testEscDecalnAndS7c1tCarryTheirIntermediates` and `testEscIntermediateAbandonedByEscOrControlResyncs`.

**Declared behavior change (C0 and UTF-8 after ESC, C0 inside CSI).** The copy
treated the byte after an `ESC` as the ESC's final, and it read a C0 byte inside a
CSI as part of the CSI body. `AnsiTokenizer` does neither. A C0 byte after `ESC`
(`ESC 0x00 x`, `ESC 0x18 [ A`) is a CONTROL token that executes, and the ESC carries
on to the next byte. For `ESC 0x18`, the ESC is dropped. `ESC` followed by a UTF-8
lead (`ESC é`, bytes `1B C3 A9`) is dropped, and the rune after it is one TEXT token
with no ESC token, so an Alt+é arrives as the character rather than as an ESC with a
stray lead byte. A C0 byte inside a CSI (`ESC [ 3 BEL m`) executes first, and the
CSI is then dispatched with its parameters. The C0 byte is not inside the
parameters. DEL inside a CSI is ignored and the sequence continues. Copy output:
`ESC 0x00 x` gave ESC(0x00) + TEXT `x` and now gives CONTROL(0x00) + ESC `x`.
`ESC 0x18 [ A` gave ESC(0x18) + TEXT `[A` and now gives CONTROL(0x18) + TEXT `[A`.
`ESC 0xC3 0xA9` gave ESC(0xC3) + TEXT(0xA9) and now gives TEXT(0xC3A9). `ESC [ 3 BEL m`
gave ESC `[` + TEXT `3` + CONTROL BEL + TEXT `m` and now gives CONTROL BEL + CSI with
parameter `3` and final `m`. Pinned by `AnsiTokenizerTest::testC0AfterEscExecutesAndTheEscapeGoesOn`,
`testC0InsideCsiExecutesBeforeTheCsiIsDispatched`, `testEscBeforeAHighByteDoesNotSplitTheRune`
and `testDelInsideCsiIsIgnoredAndTheSequenceContinues`.

**Declared behavior change.** A chunk longer than 64 KiB whose tail is a short
unfinished sequence now holds that tail, as a short chunk does. The copy
judged the cap on the whole buffer, so it emitted the tail as text and
resynchronized. Checked on the copy and on this class with a chunk of 70,000 bytes
followed by `ESC [ 38;5;` (the first call), then a chunk `196m` (the second). `Util\Parser` gives TEXT
(70,000 bytes), then TEXT (`ESC [ 38;5;`), then TEXT (`196m`). `AnsiTokenizer`
gives TEXT (70,000 bytes) on the first call, then CSI with params `38;5;196`
and final `m` on the second. Pinned by
`AnsiTokenizerTest::testShortPartialAfterALargeChunkIsStillHeld`.

**Declared behavior change (`AnsiTokenizer` only).** A chunk longer than 64 KiB
whose tail is a short unfinished sequence now holds that tail on
`AnsiTokenizer`, as a short chunk does. The copy judged the cap on the whole
buffer, so it emitted the tail as text and resynchronized. `Util\Parser` keeps
the copy's rule: it judges the cap on the whole buffer and returns the held
tail as TEXT, so its callers see no change. Checked on the copy, on the shim,
and on `AnsiTokenizer` with a chunk of 70,000 bytes followed by `ESC [ 38;5;`
(the first call), then a chunk `196m` (the second). The copy and the shim give
TEXT (70,000 bytes), then TEXT (`ESC [ 38;5;`), then TEXT (`196m`).
`AnsiTokenizer` gives TEXT (70,000 bytes) on the first call, then CSI with
params `38;5;196` and final `m` on the second. The `AnsiTokenizer` behavior is
pinned by `AnsiTokenizerTest::testShortPartialAfterALargeChunkIsStillHeld`;
the shim behavior by `ParserTest::testOversizedChunkReturnsShortHeldTailAsTextLikeTheLegacyParser`
and `ParserTest::testOversizedBacklogCountsBytesHeldFromEarlierFeeds`.

**Behavior map: candy-ansi-inspect `C0C1.php` — COMPLETED (deleted 2026-12-10,
`b878cf55f3`).**

- `C0C1::C0`, `C0C1::C1` tables, `c0Name()` and `c1Name()`, including the
  `C0 0x..` and `C1 0x..` fallbacks → `Codec\ControlNames::C0`, `C1`,
  `c0Name()`, `c1Name()`. The strings are identical. `ControlNamesTest` pins
  every label byte for byte.
- The inspector's live call sites are `ControlNames::c0Name($byte)` and
  `ControlNames::c1Name($byte)` in `candy-ansi-inspect/src/AnsiHandler.php`,
  one call each — re-verified 2026-12-17; search those two strings in that
  file rather than trusting any line number.
- `candy-ansi-inspect/tests/C0C1Test.php` no longer exists — its label pins
  live on as `ControlNamesTest` here, and `SosPmTest.php` imports
  `ControlNames` directly.
- **Divergence, deliberately not migrated:** the inspector's
  `Inspector::sanitizeLabelBytes()` default arm renders 19 C1 bytes as
  `\xNN`: 0x80–0x83, 0x86, 0x87, 0x89–0x8C, 0x91–0x97, 0x99, 0x9A.
  `ControlNames::mnemonic()` names all of them (`mnemonic(0x80) === 'PAD'`).
  Migrating the Inspector would change its output for these bytes; it stays
  as-is. Pinned by `ControlNamesTest::testC1BytesTheInspectorLeavesAsHexHaveMnemonicsHere`,
  and the 46 reproduced mnemonic arms by `testInspectorMnemonicsAreReproduced`.

**Unmapped extras (new here, no copy behind them).** `ControlNames::mnemonic()`
for the 19 C1 bytes listed above, and the public `ControlNames::C0` and
`ControlNames::C1` tables. Both exist only in this package.

## Consumers the follow-up steps must move (Util\Parser, Util\Token)

Found by `grep -rnF 'Util\Parser'` over the whole repo (excluding `vendor/`).
The census was re-run 2026-12-17 at tip `3352dfcc38` and the roster below is
what it returned. `sugar-core/src/Renderer.php` does not appear: it moved onto
`AnsiTokenizer` in P1-14b and imports `Util\Token` only. Rows carry no line
numbers — no test here can guard a foreign package's layout, and a bare
`:NNN` is the one form of cite that rots silently: five of the fourteen the
roster carried had drifted by this re-run, and no test here could have said so.
Search the quoted string in the named file instead. A line listed as "use" is
an import; "new" is a construction; "doc" is a comment or a `{@see}` link with
no code use.

Util\Parser (P1-14b):

- Production:
  - `sugar-widgets/src/Help/Help.php` — search `use SugarCraft\Core\Util\Parser`
    (one import) and `new Parser()` (one construction, in the help-text walk).
  - `candy-code/src/Renderer.php` — search `use SugarCraft\Core\Util\Parser`
    (one import) and `new Parser()` (two constructions).
  - `candy-code/src/Tui/Transcript/TranscriptLayout.php` — search
    `use SugarCraft\Core\Util\Parser` (one import) and `exitParsers` (the
    `array<int, Parser>` typed property, which puts the shim's type on that
    struct's public surface). New here: the P1-14b census missed this caller.
  - `sugar-core/src/SgrState.php` — search `Util\Parser` (doc only: the
    `{@see}` in the `apply*()` BEL-inside-a-frame comment, no code use).
- Tests:
  - `sugar-core/tests/RendererTest.php` — search
    `new \SugarCraft\Core\Util\Parser` (one FQN construction).
  - `sugar-core/tests/SgrStateTest.php` — search `use SugarCraft\Core\Util\Parser`
    (one import) and `new Parser()` (26 constructions; the count is the figure
    a follow-up step has to satisfy, the lines are not).
  - `sugar-core/tests/Util/ParserTest.php` — search `use SugarCraft\Core\Util\Parser`
    (one import) and `new Parser()` (the shim's own suite; it retires with the
    shim).
  - `sugar-widgets/tests/Help/HelpTest.php` — search
    `new \SugarCraft\Core\Util\Parser` (one FQN construction).
  - `sugar-widgets/tests/Help/HelpReviewPinsTest.php` — search
    `use SugarCraft\Core\Util\Parser` (one import).
  - `candy-code/tests/Renderer/RenderMemoTest.php` — search
    `use SugarCraft\Core\Util\Parser` (one import).
- Docs naming the class: root `SECURITY.md` (search `Util\Parser` — the "Input
  parsing" attack-surface bullet) and this package's `README.md` (search
  `Util\Parser` — the Consumers paragraph).

**Token types (sugar-core `Util\Token` → this package's `Token`).**
`Util\Token` is not aliased in P1-14b. It stays a separate class, because
`SgrState::apply*()` is public and typed to `Util\Token`. `Renderer` copies each
`SugarCraft\AnsiParser\Token` into a `Util\Token` at the boundary
(`Renderer::legacyToken()`). The alias, and the cut-over of the typed
callers, wait for the follow-up consumer step. sugar-core already requires
`sugarcraft/sugar-ansi-parser`, which has no dependencies, so there is no cycle.
The two classes are still not interchangeable. Files that name `Util\Token` and
must be checked when the alias lands — re-derived 2026-12-17 with
`grep -rnE 'Core\\Util\\Token\b'` over the repo excluding `vendor/`, and
complete at that tip:
`sugar-core/src/Renderer.php`, `sugar-core/src/SgrState.php`,
`sugar-core/tests/SgrStateTest.php`, `sugar-core/tests/Util/ParserTest.php`,
`candy-code/src/Renderer.php`, and `sugar-flexbox/tests/SgrStateDifferentialTest.php`.

## Audit premises corrected by this map

- `candy-ansi-inspect` `C0C1.php` and `Inspector.php`'s `sanitizeLabelBytes()`
  (search that name in the file) were not a duplicate of
  `Codec\LabelSanitizer`. `LabelSanitizer::clip()` escapes as
  `\xHH` and clips to a byte limit, and it stays. The duplicate target was
  `Codec\ControlNames` — that cutover completed 2026-12-10 (above).
- `sugar-core` `Util/Parser.php` has callers beyond `Renderer.php`. The list
  above names every one: production callers in sugar-widgets and candy-code,
  and the tests.
- The C0C1.php deletion was P4-9e, not P1-14a, and it landed: the class is
  gone from `candy-ansi-inspect` and every live call site reads
  `ControlNames` (re-verified 2026-12-17). The planning-tree pointers this
  record used to cite (`UPSTREAM-PLAN.md` and the trace TSV under `reviews/`)
  do not ship with the Packagist package and were struck from the ledger on
  2026-12-17; the series names P1-14a/P1-14b/P4-9e are kept here as the
  ledger's own vocabulary.
