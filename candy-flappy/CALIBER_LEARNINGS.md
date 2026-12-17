# Caliber Learnings — candy-flappy

Accumulated patterns and gotchas from implementing this library.

---

[pattern:variable-pipe-gap] — Difficulty scaling via variable gap height: gap shrinks from 6→3 as score increases (1 cell per 5 points, floor at 3). Implemented in `PipeGenerator::gapHeightForScore()` — called by `PipeGenerator::pipe()` every time a new pipe spawns. This keeps the game challenging without becoming impossible.

[pattern:snapshot-testing-assert-golden] — Use `sugar-testing`'s `Assertions::assertGoldenAnsi` for ANSI playfield renders (`tests/fixtures/*.golden`). Comparison is byte-exact and CREATE-ONLY: a differing golden fails and is never rewritten — re-baseline by deleting the fixture and running once with `UPDATE_GOLDENS=1`. The old numeric `assertGolden` file-equality helper is retired; do not teach it in new docs.

[pattern:color-quantization-perf-consumer-evidence] — (2026-12-17, candy-flappy-063) Consumer evidence for the color-quantization seat, which is NOT in flappy: the plain-16 leg pays 21× truecolor→16 nearest-search per frame — every `Color::toFg(ColorProfile::Ansi)` on an RGB color runs the 16-entry linear scan in sugar-core `nearestAnsi16()`. Register-measured: 22.4 µs ANSI / 472.0 µs truecolor / 479.2 µs narrow-62 total = 1.44% of the 33.33 ms frame budget — SAFE today. Re-measured at this lane's hardware, same call shape (21 `toFg` calls/frame equivalent, tip `12fe4bd29c`): ≈133 µs/frame at the 16-color profile, ≈130 µs at 256, ≈57 µs truecolor (no search) — same order of magnitude, ≤0.4% of budget on this box. Fix seat verified at tip: `sugar-core/src/Util/Color.php:553-606` (the `toUnderline()`/`toSgr()` downsample legs), `:642` (`nearest256()`), `:676` (`nearestAnsi16()` linear search). The memoize-or-accept ruling is a SUGAR-CORE product call, handed off as a cross-target seam row — no Color-memoization row exists in the tracked tree's registers as of this date. No flappy-side change: the M23/flappy-85 cell and style memos already cap the per-frame remainder at the status-row chains.
