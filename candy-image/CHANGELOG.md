# Changelog

All notable changes to candy-image are documented here. Dates are the day the
change landed in the monorepo.

**This is a human-readable companion, not a release record.** candy-image has
no released version: Packagist serves `dev-master` only, the only candy-image
GitHub release is the rolling `candy-image/latest` prerelease, and the tags
are that non-semver channel anchor plus `candy-image/v0.1.0` — a 2026-12-15
release attempt that failed and published nothing (recorded below). CI
rebuilds and republishes the rolling prerelease phar on every push to master
that touches this package or its dependency closure (see the Install section
of [README.md](README.md)). The byte-level provenance for any given download
stays what it always was — the
`.phar.commit` and `.phar.pins.json` sidecars beside the asset, and the
`dev-<shortsha>` stamp `--version` prints. What this file adds is the
consumer-visible summary those SHAs do not carry: when a flag, an exit
contract, or a refusal boundary moved, and to what.

## 2026-12-16 — Oversized-box refusals bound on every size leg

- **The product ceiling now covers single-leg and env boxes.** Previously the
  guard fired only when *both* dimensions came from argv, so
  `--format=ascii --width=6000` (height riding the viewport) could run past
  any wall-clock budget. A box reaching `MAX_CELL_PRODUCT` (5,000,000 cells)
  now exits **1** with the localized `box too large` refusal on every leg —
  argv pair, single `--width`/`--height`, the `--size` spelling, the sixel
  and `--animate` derivations alike.
- **Env rungs are bounded too.** `COLUMNS`/`LINES` values beyond
  `MAX_CELL_DIM` (100,000) answer as unset and fall to the next rung instead
  of feeding an unbounded box into the render; the chosen-or-env pair is
  checked against the product ceiling, not the argv pair alone.
- The README exit-code table's cell-ceiling row re-pinned to the measured
  5,000,000 figure, with the refused-at polarity (`>=`: reaching the ceiling
  already refuses) and the minus-one-row rule stated for both viewport rungs.

## 2026-12-16 — Documentation corrected to the shipped contract

- **Parser paragraph rewritten to live behavior.** The "Long options only"
  paragraph documented retired semantics (single-dash flags as values). The
  shipped parser refuses any dash token as grammar: `unknown option --x`
  exits **1** (the lone `-` remains a filename spelling; a bare `--` is
  refused).
- **`--scale` compatibility row states the vocabulary split.** The flag
  spelling is shared with chicle but the value sets are disjoint: chicle's
  scale knob is numeric (`max`/`fill`/positive real), this CLI names six
  fit-policy arms (`fit|shrink|fill|stretch|none|crop`) and refuses numbers.
- **Format roster mirrored.** The 15-entry `FORMATS` list now reads the same
  in the README compatibility row and the `--help` usage alternation.
- **`--format=auto` tty dependency documented.** The auto ladder is gated on
  the output stream: a non-tty run resolves to the symbols text tier without
  probing.
- **`--dump-detect` never exits 255.** The three bare detection legs ride the
  guarded catch shape, so a throwing layer exits **2** with a stderr line.
- Viewport sizing and Windows codepage arming follow the injected output
  stream rather than process-global `STDOUT` (behavior-neutral for CLI
  callers; the seam is what testability and redirect correctness need).
- In-archive locale loading proven against a real minted phar: the bundled
  catalogue answers `--help` from inside the archive.

## 2026-12-15 — v0.1.0 release attempt failed and published nothing

- `candy-image/v0.1.0` — an annotated tag (tagged 2026-12-15 17:54:10 -0500,
  peeling to `a46aedc18c`) — exists in the tree and on origin. Its push
  triggered four `release-app-phar.yml` runs, all completed in failure, and
  no GitHub release was created for the tag: the attempt published no
  versioned artifact anywhere. Recorded here as the release-history event it
  is — an attempt that produced nothing. The rolling `candy-image/latest`
  prerelease remains the only published build.

## 2026-12-15 — Rolling channel anchor named in the release row

- README no longer says "there is no tag" without qualification: there is no
  *release* tag, and `candy-image/latest` — the only tag at that landing — is
  named as the rolling phar's channel anchor. (`candy-image/v0.1.0` was
  tagged later the same day; see the entry above.)
