<img src=".assets/icon.png" alt="sugar-cli" width="160" align="right">

# SugarCli

> Formerly published as `sugarcraft/candy-kit` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Kit\` → `SugarCraft\Cli\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-cli)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-cli)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-cli?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-cli)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

```sh
composer require sugarcraft/sugar-cli "@dev"
```

> Install note: sibling `sugarcraft/*` packages track `dev-master` (the same
> constraint sugar-cli's own manifest uses for its deps), and the monorepo sets
> `minimum-stability: dev` with `prefer-stable: true`. A consumer pinning stable releases
> only should mirror that pair in its own root manifest or install fails to resolve.

Built on three siblings: `sugarcraft/sugar-core` (the ANSI-aware width
primitives and the `ColorProfile` detection ladder), `sugarcraft/sugar-style`
(`Style` and `Border` value objects), and `sugarcraft/sugar-colorprofile`
(terminal capability probing — the require is what makes the detection chain
answer color, per the `extra.deferred-wiring` note; see **Motion** below).
In this monorepo it is consumed in-tree
by `candy-code`'s help page (`candy-code/src/Cli/Help.php`, via `HelpText`)
and `candy-sql`'s terminal chrome (`candy-sql/src/Terminal/BorderFrame.php`,
via `Frame`).

sugar-cli is **opinionated about pixels, silent about process**: CLI
presentation helpers that turn ordinary command-line output into something
that matches the rest of the SugarCraft stack, for PHP 8.3+. sugar-cli is
library-only — drop it into any Composer project, no Symfony Console
requirement.

```php
<?php

use SugarCraft\Cli\StatusLine;
use SugarCraft\Cli\Banner;

echo Banner::title('MyApp', 'v0.1.0'), "\n\n";
echo StatusLine::info('connecting to https://example.com'), "\n";
echo StatusLine::success('done in 0.4s'), "\n";
echo StatusLine::warn('disk almost full'), "\n";
echo StatusLine::error('connection refused'), "\n";
```

## Presenters

- **`Theme`** — palette of `SugarCraft\Style\Style` objects keyed by status
  level (success / error / warn / info / prompt / accent / muted).
  `Theme::ansi()` ships the colourful palette; `Theme::plain()` strips all
  styling (a bare `Style::new()` in every slot, so bold and faint go too);
  `Theme::charm()`, `dracula()`, `nord()` and `catppuccin()` are
  fixed presets; `Theme::auto($bg)` adapts to the background colour only
  when the app passes the parsed OSC-11 reply it requested via
  `Cmd::requestBackgroundColor()` — without a message it is `ansi()`, so
  `Theme::byName('auto')` never adapts;
  `Theme::byName('nord')` resolves any of them case-insensitively
  (roster in `Theme::PRESET_NAMES`). Bring your own
  theme by passing styles to the constructor, or chain `Theme::build()` —
  the builder requires all seven slots before `build()` succeeds.
  `Theme::detect()` is the `ansi()` palette downgraded to what the output
  can show, via sugar-core's `ColorProfile::detectTerminal()` (`detect()`
  plus the dumb-terminal veto). Its ladder consults, in order:

  1. `CLICOLOR_FORCE` / `FORCE_COLOR` resolve first and outrank tty-ness,
     `TERM=dumb` and `NO_COLOR` alike: a forced stream keeps full colour
     even through a pipe.
  2. Otherwise a non-tty STDOUT (`myapp --help | less`) and `TERM=dumb`
     resolve the same way: no escape bytes at all. This downgrade drops
     the bold attribute along with the colour.
  3. `NO_COLOR` resolves to the Ascii profile: colour is dropped, bold
     is kept — the difference from the rung above.
  4. BSD `CLICOLOR=0` drops colour, unless a force variable was set.
  5. With none of the above in play, the sugar-core profile ladder picks
     the depth — `Ascii`, `Ansi`, `Ansi256` or `TrueColor` — from
     `TERM`, `COLORTERM` and the other conventions.

  The roster authority is sugar-core's `ColorProfile` docblock —
  sugar-cli never re-implements the order.

  **Every presenter called without a theme uses `Theme::detect()`**; an
  explicitly passed theme is rendered as given. Apply the same downgrade
  to any preset with
  `$theme->withColorProfile(\SugarCraft\Core\Util\ColorProfile::detectTerminal(null, STDOUT))`.
  `detect()` throws an `InvalidArgumentException` when a stream you pass
  explicitly is not an open resource; the implicit `STDOUT` substitute
  never errors. `Theme::detectFor($stream)` is that explicit-stream arm on
  its own: the same downgrade ladder for callers who already know their
  destination (a file handle, a pty master), with no `STDOUT` substitution
  behind it.

  Two seeded styles bypass the downgrade because they are rendered as
  given and emit SGR even through a pipe: `Frame::new()`'s slate border
  (`#64748b`) and the tint from `Logo::withColor()`. Both can opt in to
  honouring the theme instead: `Frame::withTheme($t)` routes the border
  through `$t->muted` (no argument uses `Theme::detect()`),
  `->withPlainBorder()` drops border styling entirely, and
  `Logo::render(ColorProfile::detectTerminal())` re-quantises the tint (`NoTty`
  removes it). The defaults stay the branded splash — slate seed and
  tint-as-given — so only callers that pass a theme or profile change.
  For fully plain output under every profile pass `Theme::plain()` and,
  for a colourless Frame border, `->withPlainBorder()`.
- **`StatusLine`** — `success` / `error` / `warn` / `info` / `prompt` static
  helpers returning a themed glyph + space + message. Only
  the glyph is styled; the space and the message itself stay plain. The severity
  glyphs (✓ ✗ ⚠ ℹ) are single-cell Unicode and the prompt is a plain
  `?` — they survive every degraded profile, because the downgrade ladder
  governs escape bytes only, never characters. A status line is therefore
  never color-only: screen readers and log greps still see them (the UTF-8
  assumption behind those characters is its own contract — see
  Output assumptions below). Every call takes a
  trailing `int|AutoWidth|null $width` budget: an over-long message is
  clipped with `…` to fit (the glyph is never clipped; `null` renders the
  full message). At a budget too small to fit glyph plus separator space,
  the line collapses to the styled glyph alone — the message is gone, but
  the status is still readable.
- **`Banner`** — render a bordered title block with optional subtitle,
  rounded by default (a sugar-style `Border`; `Border::ascii()` is the
  code-page-safe variant). Useful for app intros / `--version` output.
  Unlike the other width-aware presenters, `Banner::title()` hard-cuts
  its lines at the box edge — no `…` — because the border itself is the
  truncation marker.
- **`Logo`** — Unicode box-drawing text art: `Logo::sugarcraft()` (66
  cells wide, deliberately not clamped to the terminal),
  `Logo::sugarcraftNarrow()` — the same wordmark without the box border,
  no line over 40 cells, preferred under 66 columns — and
  `Logo::fromAscii($art)` for custom multi-line art. `fits($cols)` answers
  whether every art line stays inside the target width (measured in
  display cells), so a launcher can route between the presets instead of
  letting the art wrap. All escape bytes —
  SGR included — and control bytes are stripped on ingress; newlines are
  the layout;
  `->withColor($hex)` tints the art, and a second call replaces the tint.
- **`Section`** — one-line themed dividers: `header()` label + fill rule,
  bare `rule()`, and indented `subHeader()` for nesting under a parent.
  An explicit `width` is a hard cap: an over-long label is cut with `…`
  rather than overflowing the line. Omitted `width` defaults to the
  terminal width (exported `COLUMNS`, else 80 cells). `null` opts out of
  the cap and the fill, not of the line: `header()`/`subHeader()` render
  label plus a single trailing rune, and `rule()` renders two cells of
  the rule rune (default `─`, U+2500).
- **`Stage`** — per-line step renderers for progressive CLI output:
  `step()` (numbered), `subStep()`, and `subStepWithProgress()` (bar or
  spinner). Messages take the same width budget as `StatusLine` (tree
  glyphs and the progress bar are never clipped — the bar's cells are
  reserved before the message is measured). `subStepWithProgress()` also
  takes a `?int $frame` to pin the spinner glyph whenever bytes must be
  deterministic (goldens, recorded sessions); omitted, it walks the wall
  clock. Its last parameter is `int $segments` — the bar's cell count,
  defaulting to `Stage::BAR_SEGMENTS` (10). The stage glyphs are public constants — `Stage::GLYPH_ARROW`,
  `Stage::GLYPH_BULLET`, `Stage::GLYPH_HASH` — and the spinner walks
  `Stage::SPINNER_FRAMES` (ten braille frames); at a width too small to fit the
  prefix, bar and suffix together, the bar is dropped and the line degrades to
  the `subStep()` shape. Both counters are clamped before any drawing —
  negatives floor to 0 and `$current` never exceeds `$total` — so a corrupt
  counter yields a full bar, never a broken one: the presenter does not trust
  caller math.
- **`HelpText`** — `--help` page: `USAGE` (retitle via the `usageLabel`
  parameter), an optional description, and titled two-column
  `KEY  description` sections. `HelpText::render($usage, $sections,
  $description)` takes `$sections` as an `array<string, array<string,
  string>>` keyed by section title, then entry label, with the description
  as leaf value — a section title mapped to an empty array renders no
  block. Wraps to `width` (omitted = the terminal
  width via exported `COLUMNS`, else 80 cells; `null` = never wrap): long
  descriptions continue at the description column, and switch to a
  stacked layout (description under the key) when the key column leaves
  fewer than `HelpText::MIN_DESCRIPTION_WIDTH` (16) cells. Keys and
  section titles are never wrapped: in stacked mode a very long key
  overflows the width on its own line, and in grid mode the key column
  widens to fit them (pushing descriptions toward their one-cell wrap
  floor) — but it caps at `max(HelpText::KEY_COLUMN_CAP, intdiv(width,
  2))` cells (`KEY_COLUMN_CAP` = 24), and a key wider than that cap is
  ellipsized with a trailing `…` there; a `null` width leaves the cap
  and the ellipsize out of the path. So keep keys short either way; the
  stacked continuation indent is
  `HelpText::STACKED_INDENT` (6 cells). Section titles and the usage label are
  upper-cased with `mb_strtoupper` (a title can grow — `ß` → `SS`); pass
  `titleCase: false`, or a callable mapping, to `render()` to own the casing.
  `renderRows()` renders
  just the key/description grid, and `renderPage()` renders a complete
  pre-composed page without re-wrapping it by default (`null`); pass an
  `int`/`AutoWidth` to word-wrap over-long rows.
- **`Frame`** — full-screen application chrome: a double-line box that
  fills the terminal exactly (`Frame::new()->withTitle($bar)
  ->withStatus($bar)->render($body, $cols, $rows)`), with a centred title
  bar, dividers, and a status bar. Normalises the body to a constant line
  count and pads ANSI-width-aware so it never overflows the terminal —
  safe for a SugarCraft app whose frame-diff renderer owns the screen.
  Titles, status lines and body lines may carry inline SGR styling; every
  other escape and control byte is stripped on ingress (the SGR-preserving
  `SafeText::styledLine()` gate), and `withTitleText()` / `withBorderStyle()`
  let you style plain text without building escapes yourself. The stripping
  guarantee covers the strings; the border style from `withBorderStyle()`
  is rendered as given and a sugar-style `Style` may carry an OSC-8
  hyperlink envelope — pass only styles whose bytes you want on the
  terminal. An unclosed SGR on width-fitting content can bleed into the
  surrounding padding — close your styles or pass them through
  `withTitleText()`.
  Geometry floors are part of the contract: `render()` throws
  `InvalidArgumentException` below 6 rows for every frame, titled or
  not; the chrome itself costs 6 rows with a title and 5 without, so an
  untitled frame fits `rows - 5` body rows; widths under 4 are clamped
  up to 4, so a 1-3 column terminal sees wrapped lines; and body rows
  past the budget are dropped, never scrolled — when anything was cut,
  the last visible body row gets a trailing `…` stamped on it.
- **`AutoWidth`** — the `int|AutoWidth|null $width` sentinel shared by the
  presenters: `AutoWidth::Auto` resolves the terminal width (exported
  `COLUMNS`, else 80 cells; implausibly large advertised values are
  discarded as junk), an `int` means exactly that many cells, and `null`
  renders without a cap. The `Auto` resolution reads the exported
  `COLUMNS` only: bash keeps `COLUMNS` private and never re-exports it on
  resize, so under bash a stale (or absent) value is expected — zsh and
  fish export and refresh it. Most presenters default to `Auto`; two
  keep a `null` default and say so differently: `Banner::title()` is
  `int|AutoWidth|null` too — terminal sizing on request — but there `null`
  (the default) sizes the box to its content, because a banner is not
  terminal-sized unless asked; and `HelpText::renderPage()` defaults to
  `null`, which means never re-wrap an already-authored page.

## Command spec

`CommandSpec` declares a command once — options, subcommands and the rules
between them — and `parse()` turns argv into a `ParsedArgs` or a
`UsageError`. Help, completions and man pages are generated from the same
object (see [Generated from the spec](#generated-from-the-spec)). Every
builder call returns a new instance.

```php
use SugarCraft\Cli\{CommandSpec, Option, ParsedArgs, UsageError, ValueType};

$spec = CommandSpec::new('candy-code')
    ->withOption(Option::value('model')->withShort('m')->withEnv('CANDY_CODE_MODEL')->withGroup('Model')->withPersistent())
    ->withOption(Option::value('effort')->withChoices(['low', 'high'])->withDefault('low')->withPersistent())
    ->withOption(Option::flag('verbose')->withShort('v')->withRepeatable()->withPersistent())
    ->withOption(Option::flag('json'))
    ->withOption(Option::flag('plain'))
    ->conflicts('json', 'plain')
    ->withSubcommand(
        CommandSpec::new('run')
            ->withOption(Option::value('max-turns')->withType(ValueType::Int))
            ->withMinArguments(1),
    );

$result = $spec->parse(array_slice($argv, 1));
if ($result instanceof UsageError) {
    fwrite(STDERR, $result->message() . "\n");   // unknown option "--modle" (did you mean "--model"?)
    exit(2);
}
$result->command();          // ['candy-code', 'run']
$result->value('model');     // from argv, else CANDY_CODE_MODEL, else null
$result->value('verbose');   // -vv => 2
$result->arguments();        // positionals, including everything after --
$result->argumentPositions(); // argv index of each positional
$result->verbPosition();     // argv index of the subcommand, or null at the root
$result->optionPositions();  // [['index' => 0, 'name' => 'verbose', 'token' => '-v'], ...]
```

Parse rules:

- **Spellings.** `--name value`, `--name=value`, `-x value`, `-xvalue`,
  `-x=value`, grouped short flags `-abc` (a value option ends the group and
  takes the rest), `--` ends options, and a lone `-` or a negative number
  is a positional, unless a declared short option uses that digit (then
  `-5` is that option). A value option followed by another option has no value;
  pass a dash-leading value as `--name=-x`.
- **Typed and enum values.** `withType(ValueType::Int|Float)` converts;
  `withChoices([...])` restricts to fixed strings; `withEnum(Backed::class)`
  restricts to the backing values and yields the enum case.
- **Repeatables.** A repeatable value option collects a list, a repeatable
  flag counts (`-vvv` is 3); otherwise the last occurrence wins.
- **Environment fallback.** `withEnv()` is read only when argv lacks the
  option; an empty variable counts as unset, and a flag accepts
  `1/true/yes/on` and `0/false/no/off`. `withDefault()` applies after both,
  except that a falsy flag variable switches the flag off over its default.
  `ParsedArgs::source($name)` names the origin of a resolved value — a
  `ValueSource` case (`Argv`, `Env`, or `Default`) — and returns null when
  nothing, not even a default, supplied one.
- **Requires and conflicts.** `requires('key', 'cert')` and `conflicts('json',
  'plain')` count argv and env, never a default. An option given on argv
  silences the env fallback of the others in its conflict set, and a
  silenced variable does not satisfy `withRequired()`.
- **Subcommands.** The first positional selects a subcommand. A command
  with subcommands takes no positionals unless `withMaxArguments()` says
  so, which is what turns a typo into `unknown command "rnu" for
  "candy-code" (did you mean "run"?)`. Only `withPersistent()` options carry into subcommands.
- **Option scope.** `value()`/`has()` accept only options declared on the
  resolved command (plus persistent ancestors'); asking for another throws
  `InvalidArgumentException`.
- **Argv positions.** Every result records where argv placed each
  positional (`ParsedArgs::argumentPositions()`, parallel to `arguments()`)
  and each subcommand (`commandPositions()`, one per command after the
  root; `verbPosition()` is the last, or null at the root). Indexes count
  every argv element, option values and `--` included, so a caller can tell
  `foo doctor bar` from `foo bar doctor`, or a positional typed before an
  option from one typed after it. `ParsedArgs::optionPositions()` lists every
  accepted option occurrence in argv order as `index` (the argv index of the
  option's own token, not of a value after it), `name` (the long name,
  whatever the spelling) and `token` (the whole token as typed, so both
  letters of `-vm` name `-vm`). It covers every command level, an ancestor
  option before the subcommand included, so `-p --version` is told from
  `--version -p` and `-p x doctor` from `doctor -p x`. Every `UsageError`
  carries `position()` too: the argv index of the token it is about (an
  option's own token, an unknown command's positional, a conflict's or
  requirement's first argv occurrence), or null when no single token is (an
  environment value, a missing required option, too few positionals; too
  many points at the first extra positional). Each
  entry of `errors()` has its own, so a caller can merge them with its own
  errors in argv order. The positions are additive: every other accessor,
  `params()` included, answers as before.
- **Groups.** `withGroup('Model')` sorts options into help sections;
  `CommandSpec::groups()` returns them in first-appearance order.

A `UsageError` carries `kind()` (a `UsageErrorKind`), `params()` and an
English `message()`; a localized CLI renders its own text from the kind and
params. Typed readers answer the same questions without digging through
`params()`: `command()` is the command path the error was raised in (root
first), `option()` is the option the error is about as `--name` (an unknown
short keeps its `-x` spelling; null for a command or argument error), and
`suggestion()` is the did-you-mean candidate, or null when nothing was
close enough. A malformed spec (duplicate names, a rule naming an undeclared
option, a required option with a default) throws instead, since it is a
programmer error.

### Parse modes

The rules above are the default. A CLI that already has its own argv
contract opts into other behaviors, one mode at a time; with none turned on
(no third argument, or `ParseOptions::new()`) nothing changes.

```php
use SugarCraft\Cli\{ParseOptions, UsageError};

$result = $spec->parse(array_slice($argv, 1), null, ParseOptions::new()
    ->withCollectErrors()
    ->withTypedErrors());
if ($result instanceof UsageError) {
    foreach ($result->errors() as $error) {      // every error, not just the first
        render($error->kind(), $error->optionName(), $error->spelling(), $error->params());
    }
    $partial = $result->partial();               // what parsed despite the errors
}
```

Parser modes on `ParseOptions`, passed as `parse()`'s third argument:

- **Collect errors** — `withCollectErrors()`. Parsing goes on after an
  error. The returned `UsageError` is the first; `errors()` lists every one
  (argv tokens left to right, then the rule checks) and `partial()` is the
  `ParsedArgs` of what did parse. A short group is judged to its end, so
  `-xz` reports both unknown letters.
  An option-shaped token in a missing value's place is skipped as the
  value's stand-in, not judged: `--model --bogus` reports only the missing
  value, not the unknown `--bogus`, unless continue after a missing value
  (below) is on too.
- **Option-like values are not values** — `withDashValuesAsOptions()`. A
  dash-leading token is never taken as a value, negative numbers included:
  `--max-cost -5` is a missing value and `-5` is never a positional.
  `--max-cost=-5` still passes one. A lone `-` (stdin by convention) is the
  exception: it is still taken as a value.
- **Verbs anywhere** — `withVerbsAnywhere()`. A subcommand is recognized
  after other positionals: `foo doctor` selects `doctor` with the positional
  `foo`. A positional belongs to the command it follows: the command before
  the verb must accept it and its `withMaxArguments()` caps how many, while
  the subcommand's minimum and maximum count only the positionals after the
  verb. `arguments()` still lists them all in argv order.
- **Short grouping off** — `withShortGroupingOff()`. A short option stands
  alone as `-x`: `-pv` is one unknown option, not `-p -v`. A value option
  still takes an attached value: `-mgpt` and `-m=gpt` set `model`.
- **Short spelling kept** — `withKeptSpellings()`. `ParsedArgs::spellings()`
  maps each spelling argv typed to its values, so `-n` and `--dry-run` stay
  distinct keys though both set `dry-run`.
- **Typed error kinds** — `withTypedErrors()`. Every error's params also
  carry `name` (the long name, `optionName()`) and `spelling` (as typed,
  `spelling()`), and a missing value carries `next`, the token in its place,
  so a caller renders its own message per `UsageErrorKind`.
- **Continue after a missing value** — `withContinueAfterMissingValue()`.
  With collect errors, the option-shaped token after a missing value is
  judged on its own instead of skipped as the value's stand-in.
- **Attached short values off** — `withAttachedShortValuesOff()`. A short
  value option takes its value only from the next token: `-mgpt`, `-m=gpt`
  and a group such as `-vmgpt` are each one unknown option, named as the
  whole token. `-m gpt` and a group ending in the value option (`-vm gpt`)
  still pass `gpt`.
- **Raw unknown tokens** — `withRawUnknownTokens()`. An unknown option's
  params also carry `token`, the whole argv token as typed
  (`UsageError::token()`): `--bogus=1` keeps its `=1`, and an unknown letter
  of a short group names the group's token. `option()` and `message()` are
  unchanged.
- **Lone dash unknown** — `withLoneDashUnknown()`. A lone `-` on its own is
  an unknown option instead of a positional. It is still taken as an
  option's value (`--input -`), and after `--` it is a positional.
- **Short flag values unexpected** — `withShortFlagValuesUnexpected()`. A
  short flag directly followed by `=` is a `UsageErrorKind::UnexpectedValue`
  error for that flag, with the text after `=` as its value, as
  `--force=x` is: `candy-code -f=x` reports that `--force` takes no value, the
  error naming the long flag as every option error does (`spelling()` gives
  `-f` under typed errors). In a group,
  `-vf=x` records `-v` first. A switch word is rejected too (`-f=yes`), as
  `withSwitchValues()` covers the long spelling only. Without the mode, a
  group reads the `=` as an unknown option `-=`, and short grouping off
  reports the whole `-f=x` as unknown.

Per-option modes on `Option`:

- **Optional value** — `Option::value('resume')->withOptionalValue()`. Bare,
  or followed by another option, the option is given (`has()` is true) with
  a null value; `--resume abc` still takes `abc`. Help, usage and the
  manpage show it as `--resume[=<RESUME>]`.
- **Value placeholder** — `withValueName('FILE')` sets the name help, usage
  and the manpage show for the value (`--model <MODEL>`); the default is
  the option's name uppercased with `-` spelled `_` — which is where the
  `RESUME` in `--resume[=<RESUME>]` comes from.
- **Reject empty values** — `withNonEmpty()`. `--model=` or `--model ''` is
  a `UsageErrorKind::EmptyValue` error instead of the empty string.
- **Boolean switch values** — `Option::flag('safe-mode')->withSwitchValues()`.
  `--safe-mode=true|yes|1` and `=false|no|0` (any case) are accepted as a
  bool; any other word is an invalid value. An explicit off is still given
  (`has()` is true), but it is off for the rules: it triggers no `requires()`
  and joins no conflict.

### Generated from the spec

```php
use SugarCraft\Cli\{Completion, HelpText, Manpage, Shell, Terminal};

echo HelpText::fromSpec($spec)->render();          // help for candy-code
echo HelpText::fromSpec($spec, 'run')->render();   // help for candy-code run
echo Completion::script($spec, Shell::Zsh);        // Shell::Bash, Shell::Zsh, Shell::Fish
file_put_contents('candy-code.1', Manpage::render($spec));
```

- **Help.** `HelpText::fromSpec()` returns a `HelpPage` laid out by
  `HelpText::render()`: the usage synopsis (required options spelled out),
  the description, subcommands, ungrouped options, one section per group,
  and the persistent options inherited from ancestors. Option rows carry
  `[required]`, `[env: …]`, `[default: …]` and `[possible values: …]`
  notes. `withTheme()`, `withWidth()` and `withTitleCase()` match
  `render()`'s arguments; `withLabels()` replaces every English word the
  page adds (keys in `HelpPage::DEFAULT_LABELS`), so a localized CLI passes
  its own.
- **Completions.** Each script follows the parse rules: subcommands
  descend, value options take the next word, `--` ends options. It offers
  allowed values after a value option (files when free-form), the options
  the command accepts when the word starts with `-`, and subcommands
  otherwise. Every name and value is a quoted literal, so a spec cannot
  inject shell code.
- **Man page.** roff with NAME, SYNOPSIS, OPTIONS, one section per group,
  COMMANDS (every subcommand at any depth, with its own options) and
  ENVIRONMENT. The section number and footer date are optional
  arguments of `render()`.
- **Terminal width.** `Terminal::columns(mixed $stream = null): ?int`
  takes a stream resource or null (anything else throws
  `InvalidArgumentException`) and answers the exported `COLUMNS` first, then — only for a terminal stream
  (STDOUT by default) — the live window size; a pipe or file without
  `COLUMNS` is null. The presenters never call it: pass its answer as
  `$width` where a measured width is wanted.

## Output assumptions

**Charset.** The color ladder (see `Theme::detect()` above) governs escape
bytes only — it says nothing about the character set. sugar-cli emits hard
UTF-8: the severity glyphs (`✓ ✗ ⚠ ℹ`, plus the plain `?` prompt), the
`─`/`▸`/`•`/`#` rules and stage glyphs, the braille spinner frames, and
`Logo`'s box-drawing art are fixed bytes. WHEN THIS BITES: on a legacy
code-page sink — CP437/CP850 consoles, or `LANG=C`/POSIX locales — those
bytes corrupt no matter which profile the ladder chose. Remedies: pass a
custom `$rune` to `Section`, pass `Border::ascii()` to `Banner`, or hand
`Logo::fromAscii()` plain art. `Frame` and `StatusLine` carry no ASCII
substitution: `Frame`'s box chrome and the status glyphs stay as emitted, so
on such a terminal the degraded answer is `Theme::plain()` plus plain
dash-ruled `Section` lines instead of a frame.

**Motion.** sugar-cli never owns a redraw loop — the caller animates. To
honor a user's reduced-motion preference, check
`\SugarCraft\ColorProfile\Probe::reducedMotion()` (sugar-colorprofile) before
scheduling spinner frames, and prefer the determinate progress bar, or pin
`$frame` to keep output byte-stable without animation.

**Overflow.** The cut policy is split by design. Budgeted text that gets
wide — `Section` labels, `StatusLine`/`Stage` messages, `Frame` titles and
body rows — is clipped with a trailing `…`. `Banner::title()` is the named
exception: it hard-cuts at the box edge with no ellipsis, because the closed
border *is* the truncation marker.

## What this is not

sugar-cli is the **presentation half** of a CLI: it renders strings and
leaves every other decision to you.

- **No exit codes or output routing.** Argument parsing is in scope
  through the declarative `CommandSpec` (see [Command spec](#command-spec)),
  but `parse()` only returns `ParsedArgs` or a `UsageError` value; whether
  a message goes to STDOUT or STDERR and what the process exits with is
  still the application's call.
- **No interaction machinery.** Line editing and prompts live in
  `sugar-readline`; scripted TUI shells in `candy-scriptui`. This library
  only decorates the text you already decided to print.
- **No bundled translations.** sugar-cli ships no language catalog: every
  visible string is caller text, and the library's own characters (glyphs,
  rules) are structure, not words. Localize in the app and pass translated
  arguments in.
- **No user configuration.** sugar-cli reads no config file and writes no
  state — fang's `fang.json` user-theme loading is the application's job.
  `Theme` is the persistence boundary: your chosen palette arrives as an
  argument and never from disk.
- **Rendering never touches a device.** A presenter's width comes from
  the environment or an explicit parameter — see `AutoWidth` above; no
  render issues a terminal ioctl to measure one. (Theme detection does ask
  whether the stream is a tty via PHP's `stream_isatty()`, which an ioctl
  backs inside PHP itself — still no subprocess, and no size-probing.)
  `Terminal::columns()` is the one call that measures a window, and only
  when you make it: it goes through sugar-core's `Tty`, whose last-resort
  arm can run `stty`.
- The charmbracelet/fang label describes the *shape* of the output, not a
  parity promise: sugar-cli renders the same kind of status and help
  pages. `HelpText::render()` lays out whatever key strings you pass;
  the required/default markers come from the spec only through
  `HelpText::fromSpec()`.

## Demos

### CLI page

![cli-page](.vhs/cli-page.gif)

## Examples

- `examples/cli-page.php` — one page wiring together every presenter:
  `Banner`, `Section`, `Stage`, `StatusLine` and `HelpText`. It is exactly
  what the `cli-page` demo above records.
- `examples/logo.php` — the `Logo` wordmark and tint flow.

Run either with `php examples/<name>.php` from this directory; both need no
arguments and exit 0. They are the quickest whole-program check of the
drop-into-your-app path.

## Tests

```sh
cd sugar-cli && composer install && vendor/bin/phpunit
```

In a monorepo checkout, run `php scripts/refresh-deps.php --mode=linked` from the
repo root after the install — otherwise the bare install above resolves sibling
`sugarcraft/*` packages from their (stale) Packagist snapshots instead of the
working tree you are actually testing.

## Snapshot tests

Presenter output is pinned via `sugar-testing`'s `assertGoldenAnsi`
golden-file snapshots under `tests/fixtures/`. The comparison is
byte-exact and the fixtures are **create-only**: an existing golden is
never rewritten by a test run, so an intended change to a render must be
re-recorded deliberately — delete the fixture, run once with
`SUGAR_TESTING_UPDATE_GOLDENS=1 vendor/bin/phpunit` to mint the new
canonical bytes (the bare `UPDATE_GOLDENS` is a deprecated legacy alias,
honored through v1), then re-run plain to confirm it holds.
Review the diff before committing: golden churn means every user sees a
different render.

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
