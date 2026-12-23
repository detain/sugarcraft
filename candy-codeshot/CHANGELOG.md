# Changelog

All notable changes to candy-codeshot are documented here. Dates are the day
the change landed in the monorepo.

**This is a human-readable companion, not a release record.** candy-codeshot
has no released version: Packagist serves `dev-master` only, the sole GitHub
release is the rolling `candy-codeshot/latest` prerelease, and no
`candy-codeshot/v*` tag has been cut — so every artifact on that channel is a
dev build and says so (`--version` prints the `dev-<short-sha>` stamp the
build carried, never a release number). The `0.1.0` in
`SugarCraft\CodeShot\Support\Version::CURRENT` is the checkout identity and
becomes a release identity only when the first `candy-codeshot/v0.1.0` tag
lands with it. Byte-level provenance for any given download stays what it
always was: the `.phar.commit` and `.phar.pins.json` sidecars beside the
asset. What this file adds is the consumer-visible summary those SHAs cannot
carry — which refusal boundary moved, which message changed language, and
what a newcomer arriving under the old name should know.

## 2026-12-21 — an untagged build prints its dev identity

### Changed

- `--version` no longer falls through to `0.1.0` inside an archive. A phar
  freezes `vendor/`, so Composer's `InstalledVersions` reports the build
  root's dev guess; the build stamp written beside it now wins, and a build
  that carried no stamp reports the `dev-build` sentinel instead of borrowing
  a release number that was never cut.
- `tools/build-phar.php` writes the two provenance sidecars the README's
  "Verify the phar" recipe checks — `candy-codeshot.phar.sha256` (GNU
  `sha256sum -c` shape) and `candy-codeshot.phar.commit`. The signature legs
  (`.sha256.sig`, `.minisig`) and the `.pins.json` sibling map stay the
  release workflow's: a local build ships only what it can honestly attest.

## 2026-12-17 — junk themes became unrepresentable

### Changed

- `Theme` validates its color, shadow, font and typography slots at
  construction: a malformed hex slot, a non-`rgba()` shadow, out-of-range
  shadow components or a non-positive size now throw at the door instead of
  riding into a render as broken output.

## 2026-12-16 — the pixel ceiling is both formats'

### Changed

- Documentation truth only: the 40,000,000-pixel `OutputTooLarge` ceiling
  belongs to SVG as well as PNG. The README's limits band had attributed it
  to the PNG leg alone.

## 2026-12-15 — the refusal-and-localization pass

Consumer-visible changes landed together in one review sweep; each is
cross-checked against `src/` and `lang/` on the same day.

### Added

- **Typed GD failures.** `Support\GdImageCreateFailed` (GD refused to
  allocate the canvas) and `Support\GdWriteFailed` (`imagepng()` emitted
  nothing) are thrown from `PngRenderer::render()` and localized by the CLI
  through their own catalog keys (`cli.gd_image_failed`,
  `cli.gd_write_failed`), instead of the raw engine line riding through the
  generic render-failure frame. A library caller now has four `Support\*`
  exceptions to catch — see the README API map.
- **Theme-file doors.** A theme path is routed by dialect *shape* (a flat
  palette announces itself through its top-level keys or token-named
  `colors`; a VS Code file through `tokenColors` or dotted `editor.*` color
  keys), so a flat file's `colors` block no longer mis-routes it into the VS
  Code reader. A parse that contributes zero colors says so on stderr, and a
  non-regular file, an unreadable file, a scalar top level or a file past the
  1 MB read cap each refuse with their own wording.

### Changed

- **The output leg never half-writes.** `FileOutputWriter` verifies the
  opened file against the CLI gate's dev:ino identity snapshot before
  truncating — a swapped or symlinked final component is refused
  non-destructively — and fails loud on a short write or a failed close.
- **Size-ceiling refusals read in human magnitude.** `OutputTooLarge` and
  the font-embed cap label their limits as people do ("40,000,000"), not as
  a bare wall of digits.
- **Exception messages sweep their interpolated paths** at build time, and
  XML escaping treats a null as loud, never empty.
- **User-visible copy is American English** (`color`, `behavior`), with the
  English catalog and the `cli.usage` text realigned to what the binary
  actually does.
- **`unknown_theme` names the JSON theme-file option** in its refusal, so
  the error teaches the door it just walked past.

## 2026-10-16 — renamed from candy-freeze

### Changed

- Package `sugarcraft/candy-freeze` → **`sugarcraft/candy-codeshot`**;
  namespace `SugarCraft\Freeze\` → `SugarCraft\CodeShot\`; the binary is
  `candy-codeshot`. The rename is disclosed at the top of the README, and
  `Version::TAG_PREFIX` (`candy-codeshot/`) is the release-tag prefix from
  here on.
- History before this date lives under the `candy-freeze/` directory name in
  the monorepo log; this file starts at the rename rather than reconstructing
  it.
