<img src=".assets/icon.png" alt="candy-codeshot" width="160" align="right">

# CandyCodeshot

> Formerly published as `sugarcraft/candy-freeze` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Freeze\` → `SugarCraft\CodeShot\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-codeshot)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-codeshot)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-codeshot?label=packagist)](https://packagist.org/packages/sugarcraft/candy-codeshot)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-8.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

candy-codeshot — turn code or terminal output into an SVG (or PNG) screenshot,
for PHP 8.3+. SVG output needs **no `ext-gd` / Imagick**; the SVG is plain text
suitable for git diffs and CI artifacts. PNG output is also available and
requires `ext-gd`.

```sh
composer require sugarcraft/candy-codeshot:dev-master
```

> **Stability:** this package requires its `sugarcraft/` siblings
> (`sugarcraft/sugar-ansi-parser`, `sugarcraft/sugar-core` and
> `sugarcraft/sugar-vterm`, which supplies the SGR/color state behind the
> syntax highlighter) at `dev-master`.
> A Composer project left on the default `stable` minimum-stability cannot
> resolve them — add `"minimum-stability": "dev", "prefer-stable": true` to the
> consuming root (or pin the released `sugarcraft/*` tags once cut). The
> monorepo publishes all libs together, so sibling versions always line up.

A rolling standalone binary is also published on GitHub Releases under
[`candy-codeshot/latest`](https://github.com/detain/sugarcraft/releases/tag/candy-codeshot/latest)
as `candy-codeshot.phar`; stable `candy-codeshot/v*` tags are reserved for
maintainers — and **none has been cut yet**, so every artifact on that channel
is a dev build and says so: `--version` prints the `dev-<short-sha>` stamp the
build carried, never a release number. The `0.1.0` in
`SugarCraft\CodeShot\Support\Version::CURRENT` is what a source checkout
prints; it becomes a release identity only when the first `candy-codeshot/v0.1.0`
tag lands and CURRENT moves in lockstep with it. A GitHub release download
lands as a non-executable regular file, so run the phar through PHP:
`php candy-codeshot.phar`. The phar needs PHP 8.3+ with `mbstring`;
`--format png` additionally needs `ext-gd`. Dated notes on
consumer-visible changes (the 2026-10 rename, refusal boundaries,
localized failures) live in [CHANGELOG.md](CHANGELOG.md); the sidecars
stay the byte-level provenance.

### Verify the phar

The release carries the sidecars `candy-codeshot.phar.sha256`,
`candy-codeshot.phar.sha256.sig`, `candy-codeshot.phar.minisig`,
`candy-codeshot.phar.commit`, and `candy-codeshot.phar.pins.json`.
Check a download with:

```bash
curl -LO https://github.com/detain/sugarcraft/releases/download/candy-codeshot/latest/candy-codeshot.phar
curl -LO https://github.com/detain/sugarcraft/releases/download/candy-codeshot/latest/candy-codeshot.phar.sha256
sha256sum -c candy-codeshot.phar.sha256   # integrity
grep -m1 . candy-codeshot.phar.commit     # which build you actually hold
```

`php -d phar.readonly=0 tools/build-phar.php` writes those two honest legs
beside the artifact it builds (`dist/candy-codeshot.phar.sha256` and
`dist/candy-codeshot.phar.commit`), so the same recipe checks a local build —
run `sha256sum -c` from the artifact's directory, since the sidecar names the
phar by basename. The signing legs (`.sha256.sig`, `.minisig`) and the
`.pins.json` sibling map are written by the release workflow rather than the
build script: the fleet signing key is owner key material, and the pin map is
the workflow's own inject step.

The `.sig` / `.minisig` sidecars carry a minisign signature over the
`.sha256` body made with the sugarcraft-wide fleet keypair (one keypair
signs every app's phar, owner ruling 2026-10-21); signing is optional per
workflow, so a build can ship unsigned, and verification should follow the
fleet's published signature procedure rather than trusting the sidecars
blind. Until an anchored public key ships for this app, treat `.sha256` +
`.phar.commit` as a disclosure of what you hold, not a cryptographic
attestation of who built it.

## CLI

### Run it

Inside a checkout, run `./bin/candy-codeshot` directly. When installed via
Composer, the executable lands at `vendor/bin/candy-codeshot` — put
`vendor/bin` on your `PATH` or call the full path. The examples below assume
it is on `PATH`.

```sh
echo "function hello() { return 'world'; }" \
    | candy-codeshot --theme dracula --line-numbers > out.svg

candy-codeshot input.php \
    --theme tokyo-night --no-window --output screenshot.svg

candy-codeshot notes.md --format png -o notes.png
```

(That last one renders **without** syntax color: detection names
`notes.md` as Markdown, the lexer has no Markdown grammar, and a name
with no grammar renders plain — see [Language detection](#language-detection).)

### Flags

These are all the flags the parser accepts. Flag values are **separate arguments** —
`--theme dracula`, not `--theme=dracula` (the `=` form is rejected as an
unrecognized flag). A lone `-` names stdin; a lone `--` ends option parsing, so
every token after it is an operand (a second file argument is refused as an
unexpected argument).

- `--theme <name|file>` — color palette: `dark` (default), `light`, `dracula`, `tokyo-night`, `nord` — or a path to a JSON theme file (VS Code or flat-palette; see [Themes](#themes)). Names match case-insensitively with `_` read as `-`, so `tokyo_night`, `Tokyo-Night` and `DARK` are all accepted. A value that looks like a path (contains a separator, or ends in `.json`) goes through the file route — confined like every other path argument — and refuses with exit 2 if it cannot be read or parsed.
- `--padding <n>` — content padding inside the frame (default 24).
- `--no-window` — drop the window chrome entirely (traffic lights, title bar).
- `--no-shadow` — drop the drop-shadow.
- `--no-border` — drop the frame outline.
- `--line-numbers` — render a left-gutter line counter.
- `--border-radius <n>` — corner radius of the frame (default 8). **SVG only.**
- `--window-style <style>` — chrome style: `macos` (default), `windows-terminal`, `iterm`, `hyper`, `none` (names fold case and `_`→`-` exactly like `--theme`). `none` collapses the title-bar band (no empty 36 px strip).
- `--ligatures` — enable ligatures (`font-variant-ligatures: normal`). **SVG only.** Freeze's spelling of this flag is renamed here; see [Ligatures](#ligatures).
- `--font <path>` — embed a TTF/OTF/WOFF/WOFF2 font in the SVG. **SVG only.** The CLI validates the file's signature; the library-level `SvgRenderer::withFont()` only checks existence and falls back to `font/ttf` for unknown MIME at render time.
- `--unsafe-paths` — allow input / `--font` / `--output` / `--theme` paths outside the CWD (see Path confinement).
- `--highlight <start:end[:color]>` — highlight lines `start:end` with an optional color (default: the theme's own highlight color). Ranges are validated at parse time, whichever output format you chose: `start >= 1`, `end >= start`, else a friendly refusal, exit 2. The color slot must be a `#rgb`, `#rrggbb` or `#rrggbbaa` hex literal; decimal line numbers run up to 9 digits — other spellings refuse with exit 2. The highlight itself is **SVG only.**
- `--format <svg|png>` — output format (default `svg`; `png` requires `ext-gd`). Upstream freeze also exports WebP; codeshot deliberately does not — the format vocabulary stays two deep.
- `-t`, `--type <lang>` — force the syntax-highlighting language (default: filename, then shebang, then content detection). The value is not validated: any string is accepted, and a name with no grammar renders as plain text rather than erroring.
- `-o`, `--output <path>` — write the screenshot to a file instead of stdout.
- `-h`, `--help` — show the help message.
- `-v`, `--version` — print the version and exit.

### Exit codes

- `0` — success.
- `1` — I/O failure: unreadable input, unwritable output, or a missing composer `autoload.php` (installation problem — the message is prefixed with `candy-codeshot:` and says to run `composer install`).
- `2` — usage or input error. Three families:
  - **Flags and values:** unknown or malformed flag, missing flag value, an
    unexpected second positional argument, non-numeric `--padding` /
    `--border-radius`, refused `--highlight` range.
  - **Names, paths and input:** unknown theme name, an unreadable,
    unparseable or non-array `--theme` file, a refused `--format` or
    `--window-style` name, path refused by confinement (input, `--font`,
    `--output` or `--theme`), refused font (not a file, or not a
    TTF/OTF/WOFF/WOFF2 signature), directory as input, or oversized input beyond
    the 32 MiB read cap.
  - **Output and mid-render refusals:** missing `ext-gd` for PNG, PNG output
    refused to a terminal, or a render the engine refuses mid-flight — the
    pixel ceiling (either format) or a font read failure.

### Path confinement

For security, the input path, `--font` path, `--output` path and `--theme` path must resolve
inside the current working directory; anything outside (including `..`
traversal) is refused with exit 2. A path that does not exist yet (a new
`--output` file) is confined through its nearest existing ancestor, so a
traversal-laden destination is refused before anything is written. This keeps
an untrusted command line — or a scripted caller feeding paths from outside
data — from reading arbitrary files (embedding a font or reading input) or
writing outside the project. Pass `--unsafe-paths` to lift the restriction
deliberately. The terminal counts as a protected destination too: `--format
png` with no `--output` file on an interactive terminal is refused with exit 2
rather than spewing raw PNG bytes into the shell.

### PNG output

`--format png` renders the same screenshot through `PngRenderer` using the GD
bitmap fonts:

```sh
candy-codeshot script.php --theme dracula --format png -o shot.png
```

PNG mode is more limited than SVG (see [Known limitations](#known-limitations)):
theme `fontSize`/`lineHeight` are not honored (GD's built-in bitmap font is
fixed-size) and fonts cannot be embedded. The SVG-only options `--ligatures`,
`--font`, `--highlight` and `--border-radius` are dropped; when you pass any of
them together with `--format png`, the CLI **announces each dropped option on
stderr** instead of failing silently. If `ext-gd` is missing, PNG requests exit
2 with a clear message; likewise `--format png` without an `--output` file is
refused (exit 2) when stdout is a terminal, because raw high-bit PNG bytes
belong in a file and not on your shell. `--font` is dropped like the other
SVG-only options, but its validation is not skipped: the confinement,
existence and signature checks run before the format branch decides to
discard the option, so `--format png --font <bad-path>` exits 2 on the
refused font even though a valid font would merely have been dropped. Writing `--format svg` (or omitting it)
to a `*.png` filename — or `--format png` to a `*.svg` filename — still writes
the bytes of the requested format but warns on stderr that the extension and
format disagree.

### Languages (CLI messages)

The CLI speaks 16 languages for its messages: the catalogs live under
`lang/` — the English baseline `en.php` plus 15 translations (Arabic,
Czech, German, Spanish, French, Italian, Japanese, Korean, Dutch,
Polish, Portuguese, Brazilian Portuguese — forked from `pt` on
2026-10-16 and revised independently since (it is no longer a copy) —
Russian, Turkish, Simplified Chinese). Which catalog is chosen
is decided once at startup by `T::detect()` (sugar-core): it probes
`LC_ALL`, then `LC_MESSAGES`, then `LANG`, in that order, skipping values
that are empty or `C` / `POSIX`; the winning value has its encoding
suffix stripped (`de_DE.UTF-8` → `de`), and `en` is the fallback when no
variable names a shipped locale. The traditional GNU `LANGUAGE` variable
is **not** consulted — this is the sugar-core house chain, not
gettext-full.

```sh
LANG=de_DE.UTF-8 candy-codeshot --help             # usage in German
LC_ALL=fr candy-codeshot --padding abc script.php  # refusal in French
```

Only messages localise. Flag names (`--padding`), format and theme
identifiers, file paths and line content always appear exactly as typed,
inside the translated sentences around them.

## Library

```php
use SugarCraft\CodeShot\SvgRenderer;

$code = <<<'PHP'
<?php
echo "hello, world\n";
PHP;

$svg = SvgRenderer::dracula()
    ->withLineNumbers(true)
    ->withWindow(true)
    ->withPadding(24)
    ->withLigatures(true)
    ->render($code);

file_put_contents('out.svg', $svg);
```

ANSI input is honored — SGR foreground **and background** colors (16 / 256 /
24-bit truecolor) plus **bold / italic / underline** become per-segment `<text>`
elements (carrying `fill`, `font-weight`, `font-style` and `text-decoration`
attributes) plus per-segment `<rect>` background fills. SVG honors these
attributes; PNG paints only the foreground color and background bands — bold /
italic / underline are silently dropped there (see [Known
limitations](#known-limitations)). SGR state carries across lines: an
unterminated color sequence keeps painting the following lines, as in a
terminal. Colors are read in both spellings xterm allows — the flat
`38;2;R;G;B` and the grouped `38:2::R:G:B` (ECMA-48 sub-parameters, where the
slot after the mode is a color-space id and not the red component) — for
foreground **and** background alike: `48;5;N` / `48:2::R:G:B` share the same
reader and resolve the same way, and both spellings land on the same
`#rrggbb`. The SGR codes the renderers deliberately do not map — `reverse` (7),
`hidden` (8), `strikethrough` (9), `dim` (2), `blink` (5), `rapid blink` (6),
`double underline` (21), `overlined` (53), among others — are parsed and
ignored. The same doctrine covers an out-of-range palette index:
`38;5;N` / `48;5;N` with N outside 0..255 changes no color, matching xterm —
and the public table helper `AnsiParser::xterm256ToHex()` refuses such an
index with `InvalidArgumentException` rather than clamping or guessing.

```php
$svg = SvgRenderer::dark()->render("\x1b[31merror:\x1b[0m something broke");

// With background color
$svg = SvgRenderer::dark()->render("\x1b[44m\x1b[37malert:\x1b[0m background highlight");
```

`PngRenderer` is the GD-backed sibling with the same fluent surface except four genuinely SVG-only setters — `withLigatures()`, `withFont()`, `withHighlight()` and `withTitle()` have no PNG counterpart. `withBorderRadius()` does exist on PNG and is accepted, but it is inert there: PNG corners stay square.

```php
use SugarCraft\CodeShot\PngRenderer;

$png = PngRenderer::dracula()
    ->withLineNumbers(true)
    ->render($code); // requires ext-gd
```

### API map

The table lists the public render and theme surface. The SGR-parsing
machinery behind `AnsiParser` (`SgrState`, `SgrStateHandler`, `TabStops`) is
`@internal` and omitted. Four `Support\*` exceptions stay named because a
library caller must catch them: `OutputTooLarge` (a render over the pixel
ceiling), `FontTooLarge` (a font too big to embed), and the two PNG/GD
refusals `GdImageCreateFailed` (GD would not allocate the canvas) and
`GdWriteFailed` (`imagepng()` emitted nothing) — see [Known
limitations](#known-limitations). `Support\Version` is the single source of
the printed version string.

| Class | Role |
|---|---|
| `SvgRenderer` | Immutable fluent renderer producing SVG; factories `dark()/light()/dracula()/tokyoNight()/nord()`, fluent `with*()`. |
| `PngRenderer` | GD-backed renderer producing PNG bytes; same theme, fixed bitmap fonts. |
| `AnsiParser` | Turns SGR-annotated input into `Segment` runs (`parse()`); exposes the classic palette `ANSI16` and `xterm256ToHex()`, which refuses indices outside 0..255. |
| `Theme` | Immutable palette + font config shared by both renderers (window-chrome style lives on the renderers). |
| `WindowStyle` | Enum of chrome styles: `Macos`, `WindowsTerminal`, `ITerm2`, `Hyper`, `None`. |
| `WindowChromeGeometry` | Per-style traffic-light / title-bar geometry (used by both renderers). |
| `CodeHighlighter` | Keyword/string/number/comment highlighting for a detected language under a theme. |
| `LanguageDetector` | Heuristic language detection from filename, shebang and content. |
| `LayoutCalculator` | Canvas maths: content box, header band, shadow margin, totals. |
| `Segment` | One styled run of text (text + fg/bg/style flags) produced by the parser/highlighter. |
| `Theme\VsCodeThemeLoader` | Import a VS Code `themes/*.json` color scheme into a `Theme`. |
| `Theme\FlatPaletteThemeLoader` | Import this library's flat JSON palette file into a `Theme`. |
| `OutputWriter` (+ `StringOutputWriter`, `FileOutputWriter`) | Helpers that buffer or forward text handed to them chunk by chunk. The renderers return one complete string; the CLI routes its `--output` leg through `FileOutputWriter`, which verifies the opened file against the CLI gate's dev:ino identity snapshot before truncating (a swapped or symlinked final component is refused non-destructively) and fails loud on a short write or a failed close. |
| `Lang` | i18n lookup wrapper (16 locales shipped under `lang/`). |

## Ligatures

Code editors render ligatures (→, >=, !==, etc.) when `font-variant-ligatures: normal` is set. Enable it explicitly (**SVG only**):

```php
$svg = SvgRenderer::dracula()
    ->withLigatures(true)
    ->render($code);
```

The CLI flag is `--ligatures`; upstream freeze spells the same option
`--font-ligatures`, and codeshot dropped the redundant word at rename.

## Language detection

`LanguageDetector` provides heuristic detection from filename, shebang or content:

```php
use SugarCraft\CodeShot\LanguageDetector;

// From filename extension (first choice for file input)
$lang = LanguageDetector::detectFromFilename('script.py');  // "python"
$lang = LanguageDetector::detectFromFilename('foo.php');    // "php"

// From content (shebang, then content signatures)
$lang = LanguageDetector::detect($code);        // "php", "bash", "python", ...
```

The CLI applies these sources in this order for a file argument: **filename
extension first** (so a Python file whose body has no distinctive markers still
highlights as Python), then shebang, then content signatures for stdin or when
the extension is unknown. Force a language explicitly with `-t/--type`. Input that already carries ANSI color wins: the highlighter is skipped, and `-t/--type` cannot override embedded color.

What the lexer actually knows is a narrower set than what detection can
name: **PHP, JavaScript, TypeScript, JSON, Python, Go, Bash, SQL, Rust,
Java, C, C++, Ruby, YAML, HTML and CSS** — sixteen grammars, each a
keyword list plus per-language comment/string rules, lexed by one linear
combined regex (sugar-core's shared `RegexHighlighter`). Every other
detectable name — Markdown, XML, PowerShell, Perl, Lua, Swift, Kotlin,
Scala, R, Tcl, Elixir, Erlang, Haskell among them — tokenizes to a single
Plain span and renders exactly as if no language had been named: color
safe, highlight free. The research notes weighed bundling real TextMate
grammars, and shelling out to a shiki/highlight.js process, and set both
aside — grammar maintenance weight, and a mandatory external process for
a screenshot tool; the keyword lexer is the accepted tradeoff, recorded
in `docs/research/libraries/candy-codeshot-research.md` §6.2 and §6.4.

Source details:
- **Filename extension** — the richest source (`detectFromFilename`): `.php`, `.py`/`.pyw`, `.js`/`.mjs`/`.cjs`, `.ts`/`.tsx`, `.rb`, `.sh`, `.go`, `.rs`, `.c`, `.cpp`, `.java`, `.cs`, `.swift`, `.kt`, `.scala`, `.sql`, `.html`, `.css`/`.scss`/`.sass`, `.json`, `.yaml`/`.yml`, `.md`, `.xml`, and more.
- **Shebang** — `#!/bin/bash`, `#!/usr/bin/env node`, `#!/usr/bin/env php`, etc.
- **Content signatures** — a deliberately small list matched by `detect()`: php, javascript, python, ruby, bash, sql, html, css, json, yaml, markdown (TypeScript/Go/Rust are recognized **by extension only**, not by content).

`detect()` returns `"text"` when no source matches.

## Themes

```php
SvgRenderer::dark();        // charm-ish #0d1117
SvgRenderer::light();       // #f6f8fa
SvgRenderer::dracula();     // #282a36
SvgRenderer::tokyoNight();  // #1a1b26
SvgRenderer::nord();        // #2e3440
```

Build a custom theme via the `Theme` constructor — set background / foreground
/ border / shadow / line-number color / window-control colors / font family
/ size / line height / highlight band color (the `Theme` `$highlight`
property — `->highlight` — a nullable string and the default `--highlight`
color; all five bundled presets set their own). VS Code theme JSON and the library's flat-palette JSON can be
imported straight from the CLI with `--theme <path.json>`: the path rides
the same CWD confinement as every other file argument, and the dialect is
chosen by shape — a flat palette announces itself through its top-level
keys or token-named `colors`, a VS Code file through `tokenColors` or
dotted `editor.*` color keys — so a flat file's `colors` block no longer
mis-routes it into the VS Code reader. A file in neither dialect falls to
the VS Code reader with built-in defaults and says so on stderr.
An imported VS Code theme repaints the *code* too:
its `tokenColors` fill the theme's keyword / string / number / comment
slots, which `CodeHighlighter::forTheme()` reads (the loaders also accept a
fifth `type` slot — filled from the VS Code scopes and flat-palette
tokens whose root name is `type`, `class`, `function` or `attribute`; a
scope like `entity.name.type` resolves by its first dot-component
(`entity`, unmapped) and falls through to the foreground, as do
`support.type` and `meta.attribute` — that is currently inert: no
painter reads it, because sugar-core's `TokenKind` has no `Type` case, so
an imported type color never paints anything), and slots
the file
leaves empty fall back to accents chosen for the theme's brightness (the
Dracula set on dark backgrounds, a GitHub-Light-ish set on pale ones).
The five names remain the whole bundled roster — file import is the only
extension door, and window-chrome tinting still follows the preset, not
the imported palette (`windows-terminal` is hard-coded by design; see
Known limitations). Library-side doors:
`Theme\VsCodeThemeLoader::load()` and `Theme\FlatPaletteThemeLoader::load()`.

## Differences from upstream freeze

This library started life as a port of `charmbracelet/freeze` and has
since diverged deliberately. Where freeze and candy-codeshot differ
today:

- **Highlighting engine** — freeze drives chroma's 100+ TextMate-adjacent
  lexers; codeshot lexes sixteen keyword grammars in pure PHP (see
  Language detection above). No external process, no grammar bundles.
- **No config file** — freeze reads a persisted config; codeshot takes
  every option from the command line or the library call. A `--config`
  route has been considered and deliberately not shipped: a static
  renderer's behavior should be reproducible from the invocation alone.
- **No `--execute`** — freeze can run a command and screenshot its
  output; codeshot renders text it is handed (file, stdin, string).
  Spawning a caller-named process is a surface this tool chooses not to
  carry.
- **No TUI** — freeze's companion interactive mode (and the glamour
  markdown rendering around it) has no counterpart here; codeshot is a
  one-shot renderer by design.
- **Export formats** — freeze offers SVG, PNG (via resvg/librsvg) and
  WebP; codeshot emits SVG natively and PNG through `ext-gd`'s bitmap
  fonts. WebP is not on the roadmap.
- **Fonts** — freeze embeds via fontlib and rasterises with real glyph
  metrics everywhere; codeshot embeds the font file into the SVG (CSS
  `@font-face`, the viewer does the shaping) and PNG falls back to GD's
  built-in bitmap font.

Matching the upstream surface: the five window styles (`macos`,
`windows-terminal`, `iterm`, `hyper`, `none`) mirror freeze's chrome set.

## Known limitations

- **PNG / GD bitmap fonts** — `PngRenderer` uses GD's built-in bitmap font: no
  Unicode beyond Latin-1, and the theme's `fontSize` / `lineHeight` are not
  honored. Font embedding, ligatures, `--highlight` and `--border-radius` (PNG corners
  stay square) are SVG-only (the CLI announces what PNG drops). SGR background
  bands are honored in both formats; bold / italic / underline attributes are
  dropped in PNG — they ride inside the input text, so no drop-announcement
  can name them.
- **Shadow technique differs by format** — SVG uses an `feDropShadow` filter;
  PNG draws a flat offset rectangle. Expect slightly different shadows.
- **`windows-terminal` chrome is deliberately dark** — its title bar uses the
  hard-coded `#1e1e1e` / `#303030` / `#444444` of the real Windows Terminal
  default theme and is not re-tinted by `--theme` (planned future work:
  theme-derived chrome colors).
- **Rounded title-bar clip** — the `windows-terminal` title-bar rects are
  clipped to the rounded frame, so a non-zero `--border-radius` shows rounded
  top corners; the `hyper` chrome receives the same rounded-frame clip.
- **Accessible SVG output** — every render emits `<title>`, `<desc>` and
  `role="img"`; the CLI names the document after the input basename (or
  `stdin`), the library via `withTitle()`. The accessible name comes from the
  child `<title>` alone — renders carry no `aria-labelledby` anchors, so any
  number of them can be embedded inline in one document without name
  collisions. PNG bitmaps carry no text metadata.
- **Terminal-accurate cell math** — layout width uses `SugarCraft\Core\Util\Width`
  (East-Asian widths) and tabs expand to 8-cell stops, matching a terminal.
  The advance is terminal-cell arithmetic, never a measured glyph width:
  SVG cells are estimated at `fontSize × 0.6`, so a viewer whose font
  substitution carries different metrics drifts the columns.
  PNG still *draws* with GD's Latin-1 bitmap font, so non-Latin-1 text can
  overrun its computed advance in PNG output.
- **No cursor model** — input is read as text, never replayed as a
  terminal: only TAB (expanded to 8-cell stops) and LF (line breaks) act
  on the layout. Carriage return, backspace and the other C0 control
  bytes are dropped as the SGR stream is parsed — `progress\rdone`
  renders as the single line `progressdone`, and `a\b` as `ab`: nothing
  overwrites, nothing erases, and progress-bar spam collapses to one
  line. DEL and the C1 controls never reach an artifact either — the
  escape sweep drops them because XML 1.0 cannot encode them.
- **Theme JSON truncation** — theme loaders read at most 1 MB; for larger
  files the truncated JSON almost certainly surfaces as a `JsonException` at
  parse time.
- **Numeric ceilings** — the CLI refuses `--padding` above 512 and
  `--border-radius` above 64; engine constructors clamp to 0..4096 /
  0..256, and SVG or PNG output above 40,000,000 pixels
  (`SvgRenderer::MAX_SVG_PIXELS` / `PngRenderer::MAX_PNG_PIXELS`) is refused,
  not allocated.
  Language detection bails out above 1 MB of content (`LanguageDetector::detect()`
  answers `"text"`): a multi-megabyte paste loses the shebang/signature tiers
  and renders unhighlighted, though file input with a known extension is
  unaffected — the filename tier never looks inside.
- **Input read cap** — the CLI refuses input larger than 32 MiB (33,554,432 bytes)
  before reading a byte — both the file and stdin legs — with exit 2.
- **Font embedding caps at 32 MiB** (a separate limit from the input read cap
  above) — unreadable or oversized font files
  raise a loud `RuntimeException` (CLI exit 2); SVG never silently drops
  the `@font-face`. The CLI verifies the font's signature before reading it;
  a font deleted between that check and the read is caught by the same loud
  refusal — the check→read window is accepted and fail-closed, not chased
  with locks.
- **Classic ANSI palette** — `AnsiParser::ANSI16` follows classic terminal
  values — regular blue is xterm's `#0000ee`, bright black is the Linux-console
  `#7f7f7f` (xterm classic spells it `#808080`) — so contrast on dark themes
  is low by design.

## Security

- **Invisible formatting characters pass through by design** — the
  renderers escape and sanitize *markup* but never rewrite *text*, so
  bidi overrides (RIGHT-TO-LEFT OVERRIDE U+202E and friends), bidi
  isolates (U+2066..U+2069) and zero-width characters (U+200B..U+200D,
  U+FEFF) survive into SVG/PNG artifacts unmarked. A screenshot tool
  that altered source bytes would misrepresent the code it shows, so
  fidelity wins; the cost is the "Trojan Source" window: a rendered line
  can *appear* to read differently from what its bytes contain. When
  showing untrusted input, pre-sweep it library-side with
  `SugarCraft\Core\Util\Sanitize::markInvisibleFormatting()` (renders
  those codepoints as visible `<U+XXXX>` markers) or use
  `Sanitize::untrustedForDisplay()`, which marks them as part of its
  display policy. The CLI itself never alters subject text; the
  pass-through is pinned by
  `tests/SvgInjectionTest::testInvisibleBidiOverridesSurviveUnmarkedAsDocumented`.

## Demos

### Code screenshot

![screenshot](.vhs/screenshot.gif)

### ANSI input

![ansi-input](.vhs/ansi-input.gif)

### Example gallery

[`examples/out/`](examples/out/) holds a 16-artifact gallery: every theme as
SVG, plus every theme and window style as PNG, and an ANSI-input demo
(`ansi_demo.png`). Both scripts in `examples/`
generate it — `php examples/screenshot.php` and `php examples/codeshot_to_png.php`
from the library root (after `composer install`) regenerate the set.

## Testing

```sh
cd candy-codeshot && composer install && vendor/bin/phpunit
```

The options roster guard (`tests/OptionsRosterTest.php`) fails when the parser,
`cli.usage`, or the README flag list drift apart.

## Accessors

`StringOutputWriter::result()` returns the accumulated output. Accessors use
bare names with no `get` prefix, so `result()` is the only accessor for the
buffer. The bare name deliberately stays off the `OutputWriter` interface:
`FileOutputWriter` has no accumulated string to hand back, so `result()` is
this implementation's surface.

`tests/AccessorDeprecationTest.php` fails if any public `get*()` accessor
appears under `src/`.

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
