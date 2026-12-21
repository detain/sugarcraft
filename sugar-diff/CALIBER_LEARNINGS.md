# Caliber Learnings — sugar-diff

<!--
  Accumulated lessons from implementing and maintaining sugar-diff.
  Add entries as they are discovered — do not delete anything.
-->

## Provenance (2026-09-30)

Ported from candy-code: `src/Tools/Concerns/BuildsUnifiedDiff.php` (LCS →
unified `diff -u` engine) and the pure region/numbering model of
`src/Tui/DiffGutter.php` (`number()` / `isFileHeader()` / `numberable()` →
`Reader\UnifiedScan`). The gutter's fixed-width ANSI formatting is VIEW code
and deliberately stays downstream in candy-code.

## Key Insights

- **Defaults are the contract.** `DiffOptions::new()` must reproduce the
  candy-code trait byte-for-byte — every downstream pin (EditTest, WriteTest)
  is an implicit golden file. New GNU affordances (`\ No newline` markers,
  `/dev/null` labels) ship opt-in only.
- **Tie-break direction matters.** The LCS walk prefers `>=` at the backtrack
  fork, which deletes the old-side line first; flipping to `>` swaps every
  del/ins pair's order and silently breaks diff consumers.
- **`maxLcsCells` fallback is behavioural, not cosmetic.** Over budget the
  middle collapses to delete-all-then-reinsert-all; candy-code relies on it
  to bound memory on huge files. Test fixtures trip it with a tiny budget.
- **Empty hunk sides anchor at 0** (`@@ -1,1 +0,0 @@`, git's shape) —
  inherited from the source, NOT GNU's mid-file zero-length convention.
  SUPERSEDED 2026-11-03: the docs-fix era made headers GNU-faithful — a
  zero-length mid-file side now anchors at the line the hunk sits AFTER
  (`@@ -1,0 +2 @@`, oracle-verified vs `/usr/bin/diff -U0`, pinned by
  `tests/GnuHunkHeaderParityTest.php`), GNU never drops a `,0`, and single-line
  ranges elide their count (so even the old example string would print
  `@@ -1 +0,0 @@` today). The quoted 0-anchor/always-`,1` shape must never be
  restored: it is the pre-GNU-faithfulness ported rule, inverted from current
  behaviour.
- **Newline termination is invisible** to the line diff (git `splitLines`
  semantics): `"a\n"` vs `"a"` is empty; the final-newline facts are exposed
  separately as `beforeHasFinalNewline`/`afterHasFinalNewline` for writers
  that want markers.
- **UnifiedScan honours declared counts.** Each `@@` header's `,b`/`,d` are
  budgets (elided means 1); a hunk closes when both are spent and any row
  that would consume an exhausted side — or carries an out-of-vocabulary
  marker — ends the walk fail-closed as `OutsideHunk` rather than being
  numbered. Counters still reset on file headers (`diff `/`index `/
  out-of-hunk `--- `/`+++ `); `--- `/`+++ ` read as content INSIDE an open
  hunk (deleted `-- comment` lines) — the marker column protects every real
  header, in any diff flavour, from being mistaken for content.
- **Myers' backtrack must reuse the forward pass's tie condition verbatim.**
  The greedy pass records only the per-d frontier snapshot, so the only
  guarantee that the reconstructed path is the recorded one is that the
  backtrack picks the predecessor diagonal with the same `V[k-1] < V[k+1]`
  comparison the forward pass made (boundary cases short-circuit on the
  same `k === ±d` tests). A "reasonable" tie flip there silently yields a
  longer non-path — `tests/MyersOptimalityTest.php` is the guard (seeded
  brute-force LCS oracle on both engines). The delete-first bias is chosen
  so the two engines agree on every shape where minimal placement is
  forced, and the algorithm trade is budget vs distance: the table costs
  (n+1)*(m+1) cells regardless of edit distance (hence the degraded cap),
  the Myers trace costs O(D²) frontier cells (hence no cap — pathological
  whole-file churn is exactly the case the bounded default still answers
  cheaply).

## House Notes

- Pure engine: zero user-facing strings → no `lang/` directory (sugar-fuzzy
  precedent). Non-visual → exempt from `.vhs/` demos; README/docs promise none.
- Zero sibling deps (not even sugar-core) — the lib is standalone PHP +
  ext-mbstring, so its composer.json carries no `repositories[]` block.

## Model-facing copy (declared 2026-12-21, sugar-diff-040)

- **Model-facing English is ruled design here, not a missing `lang/`.** The
  `Edit\*` chain authors complete sentences: `EditMatch::$note` tells the model
  what was adjusted about its `old_string`, and `EditMatch::$refusal` /
  `MatchCandidate::$detail` ARE the whole error text a host interpolates
  byte-for-byte into a tool result (`candy-code/src/Tools/BuiltIn/Edit.php`).
  That narrows the "zero user-facing strings → no `lang/`" premise in House
  Notes above: the strings are real, and they are deliberately NOT localized in
  this library. They are model-facing tool-output content — the model reads the
  sentence that explains why an edit was refused, so the bytes must be stable
  and self-describing, not locale-resolved. This lib owns no catalog and no
  locale; UI-chrome localization stays with the host, which renders its own
  chrome and owns its own keyspace. Future i18n audits read this row plus the
  README's "Model-facing copy" bullet as the written exemption.
