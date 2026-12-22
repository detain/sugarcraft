<img src=".assets/icon.png" alt="sugar-markdown" width="160" align="right">

# SugarMarkdown

> Formerly published as `sugarcraft/candy-shine` (renamed 2026-10);
> namespace `SugarCraft\Shine\` → `SugarCraft\Markdown\`.

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-markdown)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-markdown)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-markdown?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-markdown)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![demo](.vhs/render.gif)

sugar-markdown — a Markdown → ANSI renderer for PHP 8.3+, built on
`league/commonmark`, sugar-style and sugar-core.

```sh
composer require sugarcraft/sugar-markdown
```

> Every `with*()` builder on the `Renderer` has a short-form method
> alias. One option carries three names — the public readonly property
> you read after construction, the `with*()` builder, and the short
> alias — and they do not always spell alike:
>
> | readonly property | `with*()` builder | short alias |
> | --- | --- | --- |
> | `$theme` | `withTheme()` / `withStandardStyle()` | `theme()` / `standardStyle()` |
> | `$wrapWidth` | `withWordWrap()` | `wordWrap()` |
> | `$emitHyperlinks` | `withHyperlinks()` | `hyperlinks()` |
> | `$baseUrl` | `withBaseURL()` | `baseURL()` |
> | `$tableWrap` | `withTableWrap()` | `tableWrap()` |
> | `$inlineTableLinks` | `withInlineTableLinks()` | `inlineTableLinks()` |
> | `$tableColumnBudget` | `withTableColumnBudget()` | `tableColumnBudget()` |
> | `$tableColumnWrap` | `withTableColumnWrap()` | `tableColumnWrap()` |
> | `$preservedNewLines` | `withPreservedNewLines()` | `preservedNewLines()` |
> | `$expandEmoji` | `withEmoji()` | `emoji()` |
> | `$sanitize` | `withRawControlChars()` — canonical door; `withSanitize()` — documented alias | `rawControlChars()` / `sanitize()` |
> | `$fenceColumnBudget` | `withFenceColumnBudget()` | `fenceColumnBudget()` |
> | — (private, no readback) | `withStyleSheet()` | `styleSheet()` |
> | `$lineNumbers` | `withLineNumbers()` | `lineNumbers()` |
> | `$folds` | `withFolds()` | `folds()` |
>
> The long-form `with*` names still work — pick whichever reads better
> at the call site. These are builder-method names, not constructor
> spellings: positional construction takes the parameter names listed
> under “API at a glance” below.

## Quickstart

The example below embeds a backtick-fenced code block inside its
Markdown sample, so the snippet itself is fenced with tildes — a
marker different from the inner fence it contains, which is what
makes the nesting legal under CommonMark.

> Note: `render()`'s output deliberately carries no trailing newline — a
> one-chunk document renders through `stream()` to exactly the bytes
> `render()` returns. The example below still ends with a newline
> because its `echo` passes its own `"\n"` alongside the rendered
> string — `echo` itself appends nothing. `write()` and `Writer`
> follow the same law.

~~~php
use SugarCraft\Markdown\Renderer;

echo (new Renderer())->render(<<<MD
# Welcome

A few **bold** and _italic_ words, with `inline code` and a
[link](https://example.com).

- one
- two
- three

```php
echo "hello world";
```
MD), "\n";
~~~

## Themes

Stock presets:

```php
use SugarCraft\Markdown\{Renderer, Theme};

new Renderer(Theme::ansi());        // default colourful
new Renderer(Theme::plain());       // no SGR
new Renderer(Theme::notty());       // alias for plain — non-TTY fallback
new Renderer(Theme::ascii());       // monochrome bold/italic/underline/strikethrough, no colour
new Renderer(Theme::dark());        // dark-bg optimised
new Renderer(Theme::light());       // light-bg optimised
new Renderer(Theme::dracula());     // #282a36 / #ff79c6 palette
new Renderer(Theme::tokyoNight());  // #1a1b26 / #7aa2f7
new Renderer(Theme::pink());        // playful sweet palette
```

A dated divergence to know (2026-11, sugar-markdown-028): glamour's
`NewTermRenderer` defaults to its `dark` style, while `new Renderer()`
with no theme lands on `ansi()`. One-line parity path:
`new Renderer(Theme::dark())`.

Custom JSON theme (`Theme::fromFile($path)` reads the same JSON from a
file under a byte ceiling — `StyleGuide::MAX_CONFIG_BYTES` (1 MB) by
default, `null` to lift it; `fromJsonString()` takes it inline):

```php
use SugarCraft\Markdown\{Renderer, Theme};

$theme = Theme::fromJsonString('{"heading1":{"foreground":"#ff5f87","bold":true}}');
echo (new Renderer($theme))->render("# Styled\n");
```

**Two schemas.** The one above is this library's FLAT schema — the flat
reader decodes the listed style slots and leaves the rest (document
margins and indent, affixes, heading prefixes, glyphs) at defaults. A
payload that carries a `document` block follows glamour's `styles.json`
schema and routes through `StyleGuide`, which decodes the full element
(`h1`, `block_quote`, `code_block`, …) and `chroma` token vocabulary.
`StyleGuide`'s whole surface is public — the statics `isGlamourSchema()`
/ `fromFile()` / `fromJsonString()` / `fromDecoded()` and the readers
`element()` / `chroma()` / `indentToken()` / `theme()` — so you can
drive the guide itself, not just the `Theme::fromJsonString()` door.

**Projection.** `theme()` projects twenty element names and four chroma
slots (keyword, string, number, comment). The twenty: sixteen styled
names (`h1`–`h6`, `paragraph`, `strong`, `emph`, `codespan`,
`code_block`, `link`, `block_quote`, `list`, `hr`, `strikethrough`), the
two fallback aliases (`heading` feeds every `h1`–`h6` whose own block is
absent, `blockquote` is an alternate spelling of `block_quote`), and the
`inline_image` / `block_image` pair, which lands on the alt-text slot.
Heading casing carries across too: `"uppercase": true` /
`"lowercase": true` on any `h1`–`h6` block feeds the Theme's
`headingCase` selector, and a document spelling both lands on upper —
a house tie-break, since glamour's own corpora never do. Everything
else stays addressable through `element()` / `chroma()`, nothing is
silently lost.

**Exceptions — lenient keys, strict values.** `Theme::fromFile($path,
?int $maxBytes = StyleGuide::MAX_CONFIG_BYTES)` throws `RuntimeException`
on an unreadable file or one exceeding the byte ceiling — the cap applies
by default, exactly as in `StyleGuide::fromFile`, and only an explicit
`null` lifts it; `Theme::fromJsonString($json)`
throws `InvalidArgumentException` on malformed JSON or a non-object
payload. Inside a well-formed object the reader is lenient about what
it does not understand: unknown keys are ignored, slots the document
omits keep their plain defaults, and a bare colour word matching no
spec (`"crimson"`) yields no colour. But a spec whose shape parses and
whose contents are wrong is refused outright: bad hex (`"#ff5f"`),
non-numeric or out-of-range `ansi:` / `ansi256:` (`"ansi:99"`) all
throw `InvalidArgumentException`.

JSON shape (flat): an object keyed by element name (`heading1`–`heading6`, `paragraph`,
`bold`, `italic`, `code`, `codeBlock`, `link`, `blockquote`,
`listMarker`, `rule`, `keyword`, `string`, `number`, `comment`,
`strike`, `linkText`, `image`, `htmlBlock`, `htmlSpan`,
`definitionTerm`, `definitionDescription`, `text`, `autolink`); each
value carries `foreground` / `background` (hex / `ansi:N` /
`ansi256:N`) plus the SGR flags (`bold`, `italic`, `underline`,
`strike`, `faint`, `blink`, `reverse`). The `strike`, `faint` and
`blink` flags are parity-supported but discouraged — see
Accessibility.

## Word-wrap + OSC 8 hyperlinks

Wrapping is **off** unless you call `withWordWrap($cols)` — rendered
lines follow the source (glamour's `NewTermRenderer` defaults to 80;
this port deliberately does not, dated 2026-11: consumers that manage
width downstream would otherwise get double-wrapped).

```php
use SugarCraft\Markdown\{Renderer, Theme};

$renderer = (new Renderer(Theme::dark()))
    ->withWordWrap(80)
    ->withHyperlinks(true);

echo $renderer->render("# Word wrap\n");
```

`withHyperlinks(true)` (default) wraps every `[text](url)` in an OSC-8
hyperlink: the escape is framed `ESC ] 8 ; <params> ; <URI> ESC \` and
this renderer emits it with empty params (`ESC ] 8 ; ; <URI> ESC \`)
before the text, then closes with an empty reset (`ESC ] 8 ; ; ESC \`),
so terminals that support it render real clickable links. The visible
text is `text (url)` in both modes — the toggle adds or removes only
the OSC-8 envelope around it.

### Link safety

Only the OSC-8 envelope is actionable; the `(url)` suffix is plain
text. A refused scheme — `javascript:`, `data:`, `vbscript:` — never
opens an OSC-8 target, so a hostile document cannot execute code
through a click: the link text and its `(url)` suffix still render,
visible and inert. Every other scheme passes the scheme gate
**untouched** — the only universal transformation is the control-byte
strip below — and reaches the terminal's opener as-is: treat
non-`http(s)` / `mailto` targets the way you would treat a raw terminal.
Control bytes (C0, DEL, ESC, BEL) are
stripped from every URL unconditionally, and so are the invisible
formatting characters (soft hyphen, Mongolian vowel separator, zero
width space, word joiner, BOM, right-to-left override) before the
scheme comparison — probes run over the raw, percent-decoded and
HTML-entity-decoded spellings, so a refused scheme split by invisibles
(`java&#8203;script:`) never becomes a target either. A link with an
empty destination renders its text and nothing more — no `()` noise.

`withRawControlChars()` is the loud opt-out of the control-character
sweep: passing `true` (or `withSanitize(false)`, kept as its documented
alias) re-opens the raw ESC / CSI / OSC path for every text byte, so a
code span can carry an OSC-8 bait or a window-title escape straight
through to the terminal — hostile corpora probe exactly this (FUZZ-03).
Use it only for trusted input where control characters are the payload.
Everything else holds regardless of the flag: encoding repair
(malformed UTF-8, stray C1 bytes) runs before parsing unconditionally,
raw HTML blocks and inline HTML stay control-stripped, and URL
stripping is likewise always on. See the fleet-wide trust model in
[docs/TRUST-BOUNDARY.md](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md).

## Accessibility

The posture this library takes, consolidated (each point expands the
region it cross-references):

- **Colour is the first thing to go.** `Theme::fromEnvironment()` lets
  `NO_COLOR` win over every other input, and the stock `plain()` /
  `ascii()` themes drop SGR colour by construction — emphasis in
  `ascii()` survives on bold/italic/underline/strikethrough alone
  (`Theme::ascii()` gives the `strike` slot a plain
  `Style::strikethrough()`). `examples/stdin-stdout.php` rides
  this ladder: with no `--theme` it takes `NO_COLOR`, then
  `GLAMOUR_STYLE`, else `ansi`; `--theme` overrides the whole
  environment (sugar-markdown-021).
- **Contrast is a `mapStyles()` away.** `Theme::mapStyles()` rewrites
  every `Style` slot through one callback — the door a forced
  high-contrast mode projects through: candy-code pushes its
  markdown palette through the same 4.5:1 minimum-contrast
  resolver as its chrome tokens with it (the `Theme::pair` bridge
  under API at a glance), nudging each foreground over the floor
  instead of swapping the theme.
- **`auto` trusts `isatty` and nothing else.** It never reads `TERM`,
  so a `TERM=dumb` terminal or a screen-reader pipe sitting behind a
  PTY still receives full SGR from `GLAMOUR_STYLE=auto`. Pin
  `GLAMOUR_STYLE=notty` (or `ascii` when structure-emphasis matters)
  explicitly for those pipelines.
- **Link text stays visible.** The OSC-8 envelope wraps visible
  `text (url)` — a non-clicking terminal loses nothing (Word-wrap +
  OSC 8 hyperlinks). To do without the envelope itself, set
  `withHyperlinks(false)`: it removes only the OSC-8 escape, never
  the visible `text (url)`. The one exception: `withInlineTableLinks(false)`
  discards table-cell destinations entirely (no `(url)` fallback), so
  avoid it for accessible output.
- **Alt text always renders.** `![alt](src)` keeps `alt`
  unconditionally — the same screen-reader and print fallback posture
  the refused-scheme link text gets via its visible `(url)` suffix
  ("images (alt + url)" under What it renders).
- **Colour-free is not glyph-free.** `plain()` and `notty()` no-op the
  Style slots but still draw the decorative glyphs (▎ ─ ☐ • …);
  screen readers voice them inconsistently, and every glyph is a
  constructor-settable string (the slot roster under Authoring a
  custom theme) if you need pure-ASCII output.
- **`blink` is accepted, discouraged.** It lives in the theme-JSON
  flag vocabulary for glamour parity; WCAG 2.2.2 asks you not to ship
  it.

The what-you-can-trust boundary (refused schemes as a deny-list, raw
control characters behind the loud flag) is documented fleet-wide in
[docs/TRUST-BOUNDARY.md](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md).

## Streaming

`Renderer::stream()` consumes Markdown chunk by chunk and yields
styled ANSI as each top-level section is proven complete — so bytes
can reach the terminal while the tail of the document is still
arriving. Chunk boundaries never influence output: for every split of
the same input bytes into string chunks, `implode('', iterator_to_array($renderer->stream($chunks)))`
equals `$renderer->render($bytes)` byte for byte.

```php
use SugarCraft\Markdown\{Renderer, Theme};

$renderer = (new Renderer(Theme::dark()))->withWordWrap(80);
foreach ($renderer->stream(["# Heading\n\n", "body prose\n\n## Next heading\n"]) as $chunk) {
    echo $chunk; // finished sections land as soon as the next heading proves them closed
}
```

A section is proven complete when the next top-level ATX heading
arrives in column one, after a blank line. One edge case: a heading on
the line directly after a closing code fence proves the split with no
blank line at all. Three refusals run the other way: a heading directly
after a blockquote, an indented code block, or a table row is not a
boundary. (The authority is `src/Render/SectionScanner.php`.)
And the tail rule: after the final heading the input ending is what
proves the last section — the tail never emits before the stream
finishes. A
section that still holds an unresolved `[label]` pair is held (its
source and first render both kept) and re-rendered only when a later
definition names one of the labels it left unresolved, so
definition-first documents stream correctly at the cost of that hold,
and a definition unrelated to a held section costs it nothing. Seeding
across sections is per-section priced too: a section is seeded only
with the definitions its own bracket spans could look up, so the
document's definition count is not a per-section cost.

`Writer` is the push-side twin: `Writer::toPath($renderer, $path)` or
`Writer::toStream($renderer, $resource)` accept chunks through
`feed()` and write every completed section through the sink
immediately, one flush per section. `close()` renders the final
section and finishes; the writer is single-use and `feed()` after
`close()` throws. Renderers whose theme configures document-scope
post-processing (`documentMargin`, `documentIndent`, block
prefix/suffix) or that run `withPreservedNewLines(true)` buffer the
whole document and emit once at the end — `$renderer->defersStreaming()`
reports which regime applies. `Renderer::writer($sink)`,
`Renderer::renderSection()` and `StreamSink` are the same family's
lower-level parts.

```php
use SugarCraft\Markdown\{Renderer, Writer};

$writer = Writer::toStream(new Renderer(), STDOUT);
$writer->feed("# Live\n\n");
$writer->feed("first section proven\n");
$writer->close();
```

### Reflow: re-wrap without re-parse

`Reflow` is the streaming family's parse-once pair — `parseSection()`
then `renderParsedSection()` — packaged for the resize case: parse
a document once, then render the held tree at any wrap width. The parsed
`Document` is re-read on every render (the renderer is immutable, so each
width is a `withWordWrap()` clone), and the output is byte-identical to a
fresh full-pipeline `renderSection()` at the same width — no
re-tokenisation, no second scrub.

```php
use SugarCraft\Markdown\{Reflow, Renderer};

$reflow = Reflow::parse("# Resizing\n\nprose that re-wraps on demand", new Renderer());
echo $reflow->renderAt(80);
echo $reflow->renderAt(40); // same tree, narrower wrap, nothing re-parsed
```

## Resource limits (hostile input)

- Block nesting is capped at `Renderer::MAX_NESTED_BLOCK_DEPTH` (32).
  Past the ceiling a blockquote or list still renders its content, but
  stops adding decoration — no extra bar, no markers, no re-wrap. Quote
  bodies stop re-wrapping below 4 usable cells, and at a 1-cell floor
  text letter-wraps; bytes are never dropped, and output grows linearly
  with the document, never per level.
- Sanitisation is **on** by default (`$sanitize = true` in the
  `Renderer` constructor): it gates the control-character sweep over
  rendered text, code spans, and indented and fenced code. Raw-HTML
  and URL control-stripping run regardless of the flag; see
  Link safety above. The opt-out carries a loud name:
  `withRawControlChars(true)` (alias `withSanitize(false)`).
- Theme files are code. A style/theme JSON drives colours, affixes and
  indent tokens straight into the terminal, so do not auto-load
  workspace-adjacent style files — pin the path from operator config.
  The decoders (`Theme::fromJsonString()`, `StyleGuide::fromJsonString()`)
  sweep every decoded string slot through `Sanitize::untrusted()`, so a
  hostile prefix cannot smuggle a raw OSC/CSI sequence; stock glamour
  `"\n"`-and-space affixes survive byte-identical.
- Delimiter floods are **refused, not crashed**: a long enough matched
  `*`/`_` emphasis run kills the whole PHP process with an uncatchable
  SIGSEGV (rc=139) inside league/commonmark 2.10.12's delimiter/emphasis
  stack — a `'*'×50000 + 'x' + '*'×50000` sandwich (~100 KB) segfaults the
  bare upstream converter with zero sugar-markdown code in the frame, so
  every sanitizer guard is moot on that path (sugar-markdown-001). Both
  parse doors — `render()`, and the `parseSection()` door under
  `stream()` — now scan the scrubbed bytes before the parser starts and
  throw `InvalidArgumentException` on any delimiter run above
  `Renderer::MAX_DELIMITER_RUN` = 32,000: eight times the candy-mdview
  host gate (4,096), inside the measured safe envelope at this tip (a
  32,000-run sandwich renders, 32,768 crashes), and far outside any
  legitimate document's reach. The refusal is a backstop, not a fix —
  the upstream crash stands — so **render hostile input in an isolated
  child process**: no in-process guard can promise to outrun a class of
  input it does not name.
- Beyond that refusal there is no source-size cap: rendering cost is
  roughly proportional to the input — see the streaming hold-back bound
  under Streaming, above. Only syntax highlighting refuses to try — a fenced body over
  `SyntaxHighlighter`'s `MAX_HIGHLIGHT_BYTES` = 1,000,000 bytes
  (≈ 0.95 MiB) degrades to the plain code-block style instead of
  tokenising. Proportional is not instantaneous though: a
  pathologically nested corpus still spends seconds inside the
  league/commonmark parse before any section can be proven, with
  no progress signal — a sub-1 MiB craft stalls any pipeline on
  that path. The shipped demo bounds its own intake: past
  `MAX_INPUT_BYTES` = 1,048,576 bytes,
  `cat evil.md | php examples/stdin-stdout.php` refuses on stderr
  with exit 2 before parsing, so a 4 MB corpus is refused there,
  never stalled mid-parse (sugar-markdown-067). The library doors
  carry no such cap — the caps above bound the output, not the
  intake — so put the size guard on hostile stdin yourself; the
  example shows one shape of it.
- Word-wrapping takes a fast path around pathological tokens: a
  whitespace-free run longer than four times the wrap width is packed
  into hard-break rows before the ANSI-aware wrapper sees it, so a
  400 KB base64 blob costs the same as its row count, not a
  per-cluster walk. The output is byte-identical to the plain wrap,
  including runs the fast path declines (tokens carrying escape
  sequences or control bytes).
- The thematic break draws `horizontalRuleLength` cells (default 40)
  while word wrapping is off; once a wrap width is set the rule clamps
  to the current block's available width, so nested breaks never
  overshoot the frame (2026-11, SM-S47). `withTableWrap(true)` wraps each
  cell at the *full* wrap width, so it does not bound the table. Two
  options do: `withTableColumnWrap()` wraps each cell inside its own
  column and keeps all of the text (a table with more columns than the
  width can hold lists each row as `label: value` lines instead),
  `withTableColumnBudget()` clips it.
- The shared stock themes are kept per ambient color profile
  (`Style::setDefaultProfile()`), so a theme looked up after the profile
  is known never carries colors from before it.
- The streaming channel keeps a section that waits on a link-reference
  definition in memory (source plus first render) until the definition
  or the end of input arrives; see Streaming above. A held section
  stores the normalized labels it left unresolved: it is re-rendered
  only when a later definition names one of them, and an unrelated
  definition event just moves a watermark, so a definition costs O(1)
  for every held section it cannot resolve. Only a pair whose `[` and
  `]` sit in different text runs — its raw label contains markup the
  parsed tree no longer shows — keeps the pessimistic bound:
  re-rendered on each later definition event.

## Throughput

A render costs its parse, not its styling. On a 2 MB mixed document —
headings, styled inline prose, nested lists, quotes, a highlighted fence,
a table — `Renderer::ansi()` takes about 6.4 s and peaks at 85 MB:
roughly 320 KB/s, 41× the input bytes. The audit that opened this row
recorded ~172 KB/s, a 177 MB peak and ~126 µs per line of a highlighted
fence; the same fence now costs ~52 µs a line, and a plain paragraph
~26 µs against the 76 µs recorded. Most of that gap is reuse that landed
before this note: one `StyleSheet::base()` per session, one
`ParserBundle` shared by a whole `with*()` family, `cached()` handing out
a renderer per theme and width. The cascade memo added here takes the
merged `Style` allocations on that document from 72,674 to 15,578 and
about a tenth of the wall clock with them.

What the memo does not reach, largest cost first:

- The CommonMark AST. Parsing 2 MB retains ~79 MB of nodes and the render
  walks the tree it just built, so the parse is ~93% of the peak and no
  style cache touches it. Size a caller's `memory_limit` to the input,
  not to the output — `tests/MixedDocumentPeakMemoryTest.php` pins the
  ceiling at 60× the input bytes.
- The AST outlives the render. league/commonmark's `MarkdownParser` keeps
  the block parsers of the parse it just finished, so a reused renderer
  holds the previous document's tree — the same ~79 MB — until its next
  `render()` replaces it. A child process per document keeps that out of
  a resident set (dated 2026-12, sugar-markdown-007).
- One entry per (block kind, depth), revalidated against the parent
  style. Consecutive siblings share one parent object, so on the
  benchmark document the memo takes the block path from 57,101 merges to
  5, and the fresh-parent miss rate measured 0 over those lookups. The
  limit the memo does not reach is the highlighter: 15,573 of the 15,578
  merges that remain are the per-span `StyleCascade::merge` calls in
  `SyntaxHighlighter::renderSpans()` (src/SyntaxHighlighter.php:118), a
  call site this memo never covered and never claims to. The memo lives
  on the renderer instance, so a `with*()` clone starts cold, and a
  parent that alternates at one pair thrashes that entry rather than
  growing the memo.
- Structural units still cost 3–12× a paragraph: a list item ~96 µs, a
  link ~88 µs, a table ~270 µs at this tip. The audit measured stream and
  one-shot at parity, so this is the shared node path rather than the
  channel — the 23-arm `instanceof` dispatch in `renderNode()` and the
  per-section highlight are where the rest of it sits.

An interactive consumer should budget ~300 KB/s: a document a few hundred
kilobytes across is already a frame of synchronous work.


## What it renders

- Headings 1–6, paragraphs, `**bold**`, `_italic_`, `~~strike~~`.
  Headings keep their literal `#` prefix under every stock theme —
  `headingPrefix` is opt-in and no shipped theme sets it — a dated
  divergence from glamour, which renders styled heading text without
  the source hashes (2026-12, sugar-markdown-011).
- Inline code, fenced code blocks, indented code. Fenced blocks carry
  regex syntax highlighting for PHP / JS / TS / JSON / Python / Go /
  Bash / SQL / Rust / Java / C / C++ / Ruby / YAML / HTML / CSS — a
  curated subset: 16 languages and four token kinds against chroma's
  full lexer catalogue. A fence naming anything else degrades to the
  plain code-block style (dated 2026-11).
- Bullet, ordered and nested lists. Items always render tight:
  loose-list spacing (blank lines between items) is not honoured,
  unlike CommonMark and glamour — a dated port decision (see the
  `renderList()` docblock).
- Block quotes (▎-prefixed).
- GFM tables (rounded border, via the sugar-style table renderer
  `SugarCraft\Style\Table\Table`).
- Task lists (`☑` / `☐`).
- Definition lists — emitted as a `term` line followed by a
  flush-left description line; the parser consumes the `:` marker,
  so input indentation is optional.
- Links (with OSC 8 hyperlinks), autolinks, images (alt + url).
  Images are text-fallback only: glamour ≥ 0.8 embeds sixel/kitty
  graphics, this port mirrors its pre-0.8 alt+URL rendering; embedding
  is candy-mosaic / candy-flip territory, not a markdown-layer
  capability (dated 2026-11).
- HTML blocks + inline HTML — pass through with theme styling.
- Thematic breaks.

## Authoring a custom theme

A `Theme` is a value object — every slot is a `Style` (or scalar).
Every element slot defaults to a no-op `Style`, so a custom theme from
scratch lists only the slots it actually styles; feed it to
`new Renderer($theme)`:

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Markdown\{Renderer, Theme};
use SugarCraft\Style\Style;

$theme = new Theme(
    heading1:  Style::new()->bold()->underline()->foreground(Color::hex('#ff5f87')),
    heading2:  Style::new()->bold()->foreground(Color::hex('#ffd700')),
    heading3:  Style::new()->bold()->foreground(Color::ansi(14)),
    heading4:  Style::new()->bold()->foreground(Color::ansi(12)),
    heading5:  Style::new()->bold()->foreground(Color::ansi(13)),
    heading6:  Style::new()->bold()->foreground(Color::ansi(10)),
    paragraph: Style::new(),
    bold:      Style::new()->bold(),
    italic:    Style::new()->italic(),
    code:      Style::new()->foreground(Color::hex('#ffd700')),
    codeBlock: Style::new()->faint(),
    link:      Style::new()->underline()->foreground(Color::ansi(12)),
    blockquote: Style::new()->italic()->foreground(Color::ansi(8)),
    listMarker: Style::new()->foreground(Color::hex('#ff5f87')),
    rule:      Style::new()->foreground(Color::ansi(8)),

    // Element extensions:
    headingPrefix:    '❯ ',
    headingCase:      'upper',
    paragraphPrefix:  '  ',
    documentMargin:   1,
    listLevelIndent:  4,
    taskTickedGlyph:  '✓',
    taskUntickedGlyph:'·',
    horizontalRuleGlyph: '═',
    horizontalRuleLength: 60,
);

echo (new Renderer($theme))->render("# Custom\n");
```

The full slot reference (read the constructor left to right):

| Block | Slots |
|---|---|
| Headings | `heading1` … `heading6` (with `headingPrefix`, `headingSuffix`, `headingCase`) |
| Paragraphs | `paragraph` (+ `paragraphPrefix` / `paragraphSuffix`) |
| Inline | `bold` · `italic` · `strike` · `code` · `link` · `linkText` · `autolink` · `image` · `imageText` · `text` |
| Block | `codeBlock` · `blockquote` · `blockquoteGlyph` · `rule` · `listMarker` · `htmlBlock` · `htmlSpan` |
| Document | `documentMargin` · `documentIndent` · `documentBlockPrefix` · `documentBlockSuffix` |
| Lists | `orderedListMarker` · `unorderedListMarker` · `orderedListMarkerFormat` · `unorderedListMarkerGlyph` · `listLevelIndent` |
| Task list | `taskTickedGlyph` · `taskUntickedGlyph` |
| Horizontal rule | `horizontalRuleGlyph` · `horizontalRuleLength` |
| Tables | `tableHeader` · `tableCell` · `tableSeparator` · `tableCenterSeparator` · `tableColumnSeparator` · `tableRowSeparator` |
| Definition lists | `definitionTerm` · `definitionDescription` · `definitionList` |
| Syntax highlighting | `keyword` · `string` · `number` · `comment` |

`tableHeader` is `null` by default, meaning no header styling (set it
explicitly for bold headers). `tableSeparator` is reserved: borders draw their
glyphs from `tableColumnSeparator` / `tableCenterSeparator` /
`tableRowSeparator`, and the style slot is not applied to them yet.

Stock themes (`Theme::ansi()`, `Theme::dark()`, `Theme::dracula()`,
`Theme::tokyoNight()`, `Theme::pink()`, `Theme::light()`, `Theme::ascii()`,
`Theme::notty()`, `Theme::plain()`) are good starting points — swap one
Style slot at a time with `Theme::with(string $slot, Style $style)`
(it returns a copy, throwing `InvalidArgumentException` on a name that
is not a Style slot; the table above is the roster, and
`Theme::slotNames()` returns it as a `list<string>` — the Style-typed
constructor slots in order, derived from the same reflection the
`with()` / `mapStyles()` cascade applies, so the message and the
roster cannot drift), or pass a full
constructor call as in the example. Scalar decorations such as
`headingPrefix` / `headingCase` stay constructor parameters, and the
decoration integers (`documentMargin`, `documentIndent`,
`listLevelIndent`, `horizontalRuleLength`) saturate at
`Theme::MAX_DOCUMENT_DECORATION` (256) at construction — a forgetful
producer clamps instead of exhausting memory, while `StyleGuide`
refuses an over-limit value by name.

`Theme::resolve($name)` is the one public name door over the whole set:
the stock roster plus the bundled catalog slugs (`solarized`, `monokai`,
`github`), loose spelling (case, hyphens, underscores and spaces
ignored), `null` for anything unknown. `auto` is deliberately not a
`resolve()` name — it stays a `fromEnvironment()` channel.

`Theme::isStock($theme)` answers whether a theme is one of the memoised
stock instances — identity, not value equality: a custom theme that
happens to match a stock theme's bytes deliberately stays outside the
render-bundle cache.

`Theme::fromEnvironment(?Theme $default = null)` (also
`Renderer::fromEnvironment()`)
resolves the theme from the environment without code changes: a
non-empty `NO_COLOR` wins first and returns `plain()`; otherwise
`GLAMOUR_STYLE` names a theme — resolved through `Theme::resolve()`, so
a catalog slug like `solarized` selects the bundled theme, not just a
stock preset (case-insensitive, hyphen / underscore tolerant) — the
literal `auto` picks `dark()` when stdout is a TTY and
`notty()` when it is not, and an unknown name is announced once per
process on stderr (raw English — an operator's shell typo, not
user-facing copy) before falling back to `$default`, which itself
defaults to `ansi()`. `new Renderer()` keeps its own `ansi()` hard default —
honouring the environment is exactly what this factory is for.
`examples/render.php` prints an extra section when either variable is
set:

```sh
GLAMOUR_STYLE=tokyo-night php examples/render.php
NO_COLOR=1 php examples/render.php
```

User-facing strings route through the shipped i18n surface —
`Lang::t()` (`src/Lang.php`) across the 16 locales in `lang/`; candy-mdview
consumes localized messages such as `theme.json_invalid`, thrown by the
`Theme::fromJsonString()` door its theme-config loader rides.

## Frontmatter

`Frontmatter::split($document)` takes the `---` fenced metadata block off
the front of a document. It returns `null` when there is no complete block,
otherwise a `Frontmatter\Split` with the raw `meta` text (the lines between
the fences, for your own YAML or key/value reader), the `body` after the
closing fence, and `bodyOffset`, the byte where the body starts. The fence
is a line of `---` (spaces and tabs allowed after it); `----` is not one.
An empty block (`---` then `---`) is a valid block with empty `meta`.
Whitespace-only lines are dropped from the start of `meta` and from the start
of the body; trailing blank lines in `meta` are kept as written, so trim it
yourself if you need it exact. CRLF documents work. A byte-order mark is not stripped; strip it first if
your input may carry one.

This strict grammar is deliberately not the fleet's only one (dated 2026-12, sugar-markdown-062): it is the correct rule for callers of
`Frontmatter::split`, while candy-mdview's glow-parity reader (`candy-mdview/src/FrontMatter.php`) is correct inside that pager — it also
accepts a `...` closing fence and refuses a block with no body after its closer, so the same file can strip differently across the two doors.

```php
use SugarCraft\Markdown\Frontmatter;

$split = Frontmatter::split("---\nname: demo\n---\n# Body\n");
$split?->meta;   // "name: demo"
$split?->body;   // "# Body\n"
```

## Folds

`withFolds(list<string> $headingIds)` folds the sections under the named
top-level headings. A folded heading keeps its own line, then a fold marker
line, and the blocks after it are hidden up to the next heading of any level.
A heading nested under a folded one is its own section and still shows.

IDs come from `Renderer::headingId($text)` applied to the heading's rendered
text, not its source: lowercase, each run of characters that are neither letters
nor digits becomes one hyphen, and the ends are trimmed. With `withEmoji(true)`,
`# :rocket: Launch` is the text "🚀 Launch", so its ID is `launch`, not
`rocket-launch`. A TOC built from source text must expand shortcodes first, or
it will fold nothing. Two headings with the same text share an ID. Folding an ID that
matches no heading changes nothing, and `withFolds([])` unfolds everything.
Folds work on the streaming path too, since each section starts at a heading.

```php
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;

$renderer = (new Renderer(Theme::dark()))->withFolds([Renderer::headingId('Usage')]);
```

## Cached renderers

`Renderer::cached(?Theme $theme = null, ?int $width = null)` returns the same
renderer instance for the same theme object and width on every call. A render
loop that asks for it each frame reuses one parser, one Environment and one
stylesheet, instead of building them per frame. The cache is keyed by theme
identity, so two equal but distinct theme objects get two renderers, and it
holds at most 32 pairs, evicting the least recently used. A renderer already
handed out stays valid after its entry is evicted.

## Theme catalog

`Theme::catalog()` returns every named theme the package ships, keyed by slug:
the stock roster (`Theme::names()`) and the bundled `solarized`, `monokai`
and `github` themes — glamour-derived, authored in this library's flat
schema (see **Two schemas** above), not glamour `styles.json` payloads.
Each entry is loaded once, through
the guarded door: `Theme::fromFile($path)` enforces the
`StyleGuide::MAX_CONFIG_BYTES` ceiling by default (an explicit `null`
lifts it), so a consumer loading its own theme file should call it —
the deprecated `Theme::fromJson($path, $maxBytes)` alias forwards the
same ceiling — instead of re-implementing a size-guarded read. Use
`Theme::catalogByName($name)` for a loose lookup: case, hyphens, underscores
and spaces are ignored, so `Tokyo-Night` and `tokyonight` name the same theme.
It returns `null` for anything else. CLI aliases are not part of the
catalog.

## HTML to Markdown

`Html\HtmlToMarkdown::convert($html, $baseUrl, $charset)` converts an HTML
document to Markdown: headings, paragraphs, emphasis, links, lists, code,
quotes and simple tables.

- **Drops.** `script`, `style`, `nav`, `svg`, `iframe`, `noscript`,
  `template`, `noembed` and `noframes` subtrees go whole, and so does
  any element the page hides itself: one with the `hidden` attribute or
  an inline `display:none` style.
- **Hiding gap.** Hiding by a stylesheet rule or a class is not
  evaluated, so text a page hides only through its CSS still reaches
  the output — and from there the downstream LLM model that consumes
  it (`candy-code`'s WebFetch feeds converted pages to its model);
  that is an accepted gap.
- **Link resolution.** Links resolve against `$baseUrl` through
  `Html\UrlReference::resolve($base, $reference)`, an RFC 3986 resolver.
- **Block breaks.** A non-block element that holds paragraphs
  (`details`, `center`, a `span` around blocks) keeps their breaks.
- **Null fallback.** The converter returns `null` when the caller
  should fall back to the raw body: for empty input, when `ext-dom` is
  absent, for a body over 512 KiB (refused before parsing), for a body
  the parser refuses, and for a body holding no renderable text (a lone
  `script`, say). The raw bytes that follow a `null` include the text
  the drop rule removed; that is the fallback contract `candy-code`'s
  WebFetch pins.

## Renderer options

```php
use SugarCraft\Markdown\{Renderer, Theme};
use SugarCraft\Markdown\Style\StyleSheet;

$renderer = (new Renderer(Theme::dark()))
    ->withWordWrap(80)               // wrap paragraphs / blockquotes / lists
                                     // (headings, code blocks, tables never)
    ->withHyperlinks(true)           // emit OSC 8 link envelopes
    ->withBaseURL('https://docs.example.com/')  // prefix relative links
    ->withTableWrap(true)            // wrap text inside table cells
    ->withInlineTableLinks(false)    // cells drop BOTH (url) + envelope
    ->withTableColumnBudget(true)    // scale table columns into the wrap, clip cells
    ->withTableColumnWrap(true)      // or: share out the wrap, fold text inside
                                     // each column (wins over the two above)
    ->withFenceColumnBudget(true)    // clip fenced lines to the wrap
    ->withLineNumbers(true)          // number highlighted fence lines
                                     // (gutter consumes the fence budget)
    ->withPreservedNewLines(true)    // keep source blank-line runs between blocks
    ->withStandardStyle('dracula')   // re-pick the stock theme
    ->withEmoji(true)                // expand `:smile:` shortcodes
    ->withStyleSheet(StyleSheet::base()); // cascade styles per block kind

echo $renderer->render("Hello :wave:\n");
```

`withBaseURL($url)` stores the base with exactly one trailing slash
(added when missing, collapsed when doubled); `withBaseURL(null)` —
or `withBaseURL('')` — disables resolution.

`withInlineTableLinks(false)` is a visual-only knob for OSC-8-capable
terminals: with it off a link inside a table cell loses **both** the
`(url)` suffix and the envelope — the destination disappears from the
rendered bytes entirely. Avoid it for accessible output and for
pipelines whose terminals do not render OSC-8.

With emoji on, expansion runs after parsing — code spans, fenced
blocks and link destinations keep the source bytes. 1,842 codes
resolve: the 1,837-entry GitHub cheat-sheet corpus (`GithubEmoji::MAP`)
merged with 39 curated house codes; the 34 names shared by both sets
resolve to the house glyphs. Unknown `:codes:` pass through verbatim.

`Renderer::renderMarkdown($md, ?Theme)` is a one-shot static
convenience for ad-hoc rendering. For repeated renders with the same
theme, build a Renderer and reuse it (the parser is cached per
instance). A Renderer is not reentrant: each render resets its block
stack, so reuse one instance for sequential renders — never two at
once.

### API at a glance

- Constructors / factories: the full 15-slot signature —
  `new Renderer(?Theme $theme = null, ?int $wrapWidth = null,
  bool $emitHyperlinks = true, ?string $baseUrl = null,
  bool $tableWrap = false, bool $inlineTableLinks = true,
  bool $tableColumnBudget = false, bool $preservedNewLines = false,
  bool $expandEmoji = false, bool $sanitize = true,
  bool $fenceColumnBudget = false, ?StyleSheet $styleSheetOverride = null,
  bool $lineNumbers = false, array $folds = [],
  bool $tableColumnWrap = false)`;
  plus `Renderer::ansi()`, `Renderer::plain()`, `Renderer::ascii()`,
  `Renderer::fromEnvironment()`, one-shot `Renderer::renderMarkdown($md, ?Theme)`,
  and the shared per-frame renderer `Renderer::cached($theme, $width, $tableColumnWrap)`.
- Channels: `render()` (whole string), `stream()` (chunk generator),
  `renderSection()` (per-section — the `parseSection()` /
  `renderParsedSection()` pair behind the streaming family is
  `@internal`), `write()` (render into a stream resource), `writer()`
  / `Writer::toPath()` / `Writer::toStream()` (push side), `StreamSink`
  (the sink both share), `Reflow::parse()` + `renderAt()` (wrap-width
  reflow of a held parse tree — the public door onto the same
  `@internal` pair).
- Readback: `defersStreaming()` tells buffered from streaming regime.
  `Theme::byName()` returns `?Theme` — null on an unknown name, which
  then lands silently on `ansi()` through `new Renderer($theme)`; for
  name-based construction prefer `withStandardStyle()` (throws on
  unknown, naming the `Theme::names()` roster; `Theme::requireName()`
  is the same refusal standalone) or `Theme::fromEnvironment($fallback)`.
  `auto` is not a `byName` slug — it is a `fromEnvironment()` channel,
  so a name lookup never probes the terminal. `Theme::fromFile()`
  and `Theme::fromJsonString()` complete the theme file/inline pair
  (`fromJson()` remains as a deprecated alias for `fromFile()`; its
  argument is still a path),
  and `Theme::mapStyles(callable)` rewrites every `Style` slot through
  one callback — the projection candy-code feeds through its
  `Theme::pair` colour bridge.

## Who uses this (and when not to)

- **In-repo dependents.** candy-mdview renders documents through this
  library's theme files and localized messages (`Lang::t()` keys such
  as `theme.json_invalid`, thrown by the `Theme::fromJsonString()` door
  its theme-config loader rides); candy-code consumes the `Theme` slots via
  the `mapStyles()` projection above and ships a markdown chat bridge.
- **When not to.** This library renders ANSI for terminals. If you
  want HTML output, use plain `league/commonmark` — the parser this
  library delegates to — directly, and skip the terminal layer.
- **One-stop vs pieces.** `Renderer` is the whole door: parse, style,
  wrap, hyperlink, write. The parts it composes are public if you need
  one alone: `StyleGuide` (glamour schema decoding), `SyntaxHighlighter`
  (tokenising with the plain-style degrade), `StreamSink` / `Writer`
  (the sink and push side of the streaming channels).

## Test

```sh
cd sugar-markdown && vendor/bin/phpunit
```

Inside the monorepo, refresh sibling vendors first (path-linked):
`php scripts/refresh-deps.php --mode=linked` from the repo root. A bare
`composer install` in the standalone split repo resolves siblings from
Packagist instead.

## Demos

### Render

![render](.vhs/render.gif)

### Themes

![themes](.vhs/themes.gif)

## Snapshot tests

Render output is covered by golden-file snapshot tests. Fixture files live
in `tests/fixtures/` with a `.golden` extension and are compared against
actual ANSI byte output via `SugarCraft\Testing\Snapshot\Assertions::assertGoldenAnsi()`.
`UPDATE_GOLDENS=1` is create-only: an existing fixture that differs
still fails and is never rewritten. To re-baseline after intentional
output changes, delete the fixture and re-record it:

```sh
rm tests/fixtures/<name>.golden
UPDATE_GOLDENS=1 vendor/bin/phpunit   # recreates the missing file
```

## Related

- [SugarCraft monorepo](https://github.com/detain/sugarcraft)

## Credits & inspiration

Markdown parsing is delegated to [league/commonmark](https://commonmark.thephpleague.com/);
the rendering layer, themes and ANSI pipeline were originally inspired by
[charmbracelet/glamour](https://github.com/charmbracelet/glamour) and the Go
[Charm](https://github.com/charmbracelet) ecosystem, of which SugarCraft is a
native PHP port.
