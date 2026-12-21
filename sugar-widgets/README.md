<img src=".assets/icon.png" alt="sugar-widgets" width="160" align="right">

# SugarWidgets

> Formerly published as `sugarcraft/sugar-bits` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Bits\` → `SugarCraft\Widgets\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-widgets)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-widgets)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-widgets?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-widgets)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

sugar-widgets — TUI components for PHP 8.3+. It ships 14 first-party components
(Tabs, Tree (interactive), Progress, Paginator, Help, Key, Timer, Stopwatch,
Button, Rule, Disclosure, CollapsibleList, Confirm, Menu), two btop-derived
render helpers (`Input\TextEdit`, `Menu\OptionRow`), and the pure
`Window::around` scroll-window helper.

```sh
composer require sugarcraft/sugar-widgets
```

Requires PHP ≥ 8.3. Nothing beyond PHP itself is required (mbstring is
bundled with PHP). When you depend on this package standalone, its `sugarcraft/*`
siblings resolve from Packagist.

> The canonical setter vocabulary is `with*()` everywhere. The Bubbles short
> forms still forward one line each, and every one is dated for removal at
> **2.0**. In `Help`, each deprecated form and its replacement are: `styles()`
> → `withStyles()`, `separator()` → `withSeparator()`, `ellipsis()` →
> `withEllipsis()`, `fullSeparator()` → `withFullSeparator()`, `showAll()` →
> `withShowAll()`, `width()` → `withWidth()`. New code uses the `with*()` form.

> `Help::getStyles()` and `Help::getWidth()` are deprecated BC accessors. The
> house convention is bare accessors, so read the promoted readonly properties
> `styles` and `maxWidth` instead. Removal at 2.0.

> `Key\Help` is a deprecated alias of `Key\HelpRow` — the `{key, desc}` label
> pair shared its name with the `Help\Help` footer component, so every file
> that used both had to alias one at its `use` line. New code names
> `HelpRow`; the alias keeps old imports resolving. Removal at 2.0.

## Components

The table below lists the first-party components — Help, Key, Progress
(includes the AnimatedProgress spring-variant), Timer, Stopwatch,
Paginator, Tree, Tabs, Disclosure, CollapsibleList, Confirm, Menu — plus the two btop-derived render helpers,
`Input\TextEdit` and `Menu\OptionRow`, and the `Window\Window` helper.
The counted inventory lives once, in the intro at the top of this file.
Naming follows one rule per context: the Components table names each component
by its class path (`Help\Help`), while the keyboard table, headings and prose
use the bare class name (`Help`).

| Component | What it does | Notable messages |
|---|---|---|
| `Help\Help` | Render short or full key-help footers from a `Key\KeyMap` or a sugar-core `KeyBindings` registry. | — |
| `Help\HelpOverlay` | Scrollable full-help TEA model over a `Key\KeyMap` or `KeyBindings` registry; open with `withOpen()`, close on its own key; a bottom `… more …` marker row while rows remain below the window (`withScrollMarker()` opts out). | `HelpOverlayClosedMsg` (via Cmd on close) |
| `Key\KeyView` | Adapts a sugar-core `KeyBindings` registry into the `Key\KeyMap` that `Help\Help` renders, so help text is never hand-maintained. | — |
| `Key\Binding` | One key list plus a label and help row: `matches()` and static `any()` for dispatch, `disable()` and `unbind()` for state. | — |
| `Key\KeyMap` | The help-collection contract `Help\Help` renders; `Tabs\TabsKeyMap` is the shipped implementation. | — |
| `Progress\Progress` | Static progress bar with optional gradient fill, three render modes, and custom percent copy. | — |
| `Progress\AnimatedProgress` | Spring-physics animated progress bar (powered by `sugarcraft/sugar-spring`); reduced motion is honored by the engine. | `SpringTickMsg` |
| `Timer\Timer` | Countdown timer with a required duration; a dim state tag shows `not started`, `paused`, or `timeout` while it is not running. | `Timer\TimerTick` (alias `TickMsg`), `TimeoutMsg` |
| `Stopwatch\Stopwatch` | Count-up timer measuring wall-clock seconds; ticks are repaint drivers only, with the same idle state tag. | `Stopwatch\StopwatchTick` (alias `TickMsg`) |
| `Button\Button` | One-line push button — a SugarCraft original; Enter, Space, or a zone click presses it while focused. | `ButtonPressedMsg` |
| `Rule\Rule` | Horizontal or vertical divider — a SugarCraft original; auto length by default, an explicit `0` renders nothing. | — |
| `Disclosure\Disclosure` | Titled section that shows or hides its body — a SugarCraft original; starts closed and blurred. | `DisclosureToggledMsg` (via Cmd on a key toggle) |
| `Disclosure\CollapsibleList` | A vertical stack of `Disclosure` items under one cursor; each item opens and closes on its own. | `DisclosureToggledMsg` (carries the item index) |
| `Confirm\Confirm` | Yes/no prompt with an optional typed confirmation word — a SugarCraft original; four opt-in modes. | `ConfirmResolvedMsg` (via Cmd from the answering key) |
| `Menu\Menu` | Keyboard menu over a tree of `Menu\MenuItem`s with cascades — a SugarCraft original; opt-in modes below. | `MenuSelectedMsg` (via Cmd on `Enter` on a leaf) |
| `Paginator\Paginator` | Dot or arabic page indicator; navigation is gated on focus and blurred by default. | — |
| `Tree\Tree` | Interactive tree (cursor, expand/collapse, viewport scroll) over `Tree\Node` roots; prefer the `Node::branch`/`leaf` factories. | — |
| `Tabs\Tabs` | Tabbed panel with keyboard and mouse navigation, wrap/clamp modes, scrollable overflow, and an optional close affordance. | `TabClosedMsg` (via Cmd on close) |
| `Input\TextEdit` | Inline single-line editor value object with an underline caret, grapheme clusters, cell-budget windowing, and digits-only mode. | — |
| `Menu\OptionRow` | Static renderer for btop's options-menu row: a single-line form and a deprecated two-line form. | — |
| `Window\Window` | Pure scroll-window math for lists, menus and pickers — a SugarCraft original; every input is clamped, never rejected. | — |

### Detailed behavior

The table above is an index; the normative facts each component enforces —
required knobs, throw conditions, defaults, render modes — live in the
subsections below.

#### `Help\Help`

Render the short or full key-help footer from a `Key\KeyMap` or, generated row
for row, from a sugar-core `KeyBindings` registry.

- `Help::updateWithBinding($msg, $toggle)` flips show-all in response to a key.
- `Help::new(...)` is the house factory (all eight styling params optional; the
  constructor is private).
- Gap knobs: `withKeyDescGap()` / `withColumnGap()` / `withWidth()`.
- `withShowDisabled()` pins grayed-out bindings into the footer so a host can
  document commands that exist but are inactive (off by default; a disabled
  toggle never flips show-all).

#### `Help\HelpOverlay`

A scrollable full-help TEA model over a `Key\KeyMap` or a sugar-core
`KeyBindings` registry.

- `update(Msg): [HelpOverlay, ?Cmd]` scrolls on ↑/↓, `k`/`j`,
  PageUp/PageDown/space, Home/End and the mouse wheel; `view()` shows
  `withHeight()` rows from the offset.
- While `offset + height` falls short of `lineCount()`, `view()` appends a
  bottom marker row (`… more …`); the at-end frame carries no marker, and
  `withScrollMarker(false)` restores the plain window bytes. For a real bar,
  pair the CANONICAL `SugarCraft\Forms\Scrollbar\Scrollbar` the way
  `Tree\Tree` documents it — sugar-forms is not a dependency of this
  package, so a host that wants the bar requires `sugarcraft/sugar-forms`
  directly.
- Its own keys are a `KeyBindings` registry (`defaultKeys()`, remap with
  `withKeys()`).
- `withOpen()` opens it, and the close binding (Escape, `q`, `?`) closes it,
  emitting `HelpOverlayClosedMsg` via a Cmd on close.

#### `Key\KeyView`

The `Key\KeyMap` a sugar-core `Keys\KeyBindings` registry presents to
`Help\Help`.

- Every binding is generated from the registry (keys = its chords, help key =
  `label($id, '/')`, description = `help($id)` or the action id), so help text
  is never hand-maintained and a user override from `KeyBindings::fromFile()`
  shows up in the help as soon as it is loaded.
- `withShort(...$ids)`, `withColumns($cols)`, `withColumnSize($rows)`,
  `withKeySeparator()`, `withBindings()`.
- `Help::fullView($bindings)` wraps a bare registry in one for you.

#### `Key\Binding`

One key list plus a label and help row.

- Readonly `keys` / `help` (a `Key\HelpRow` `{key, desc}` pair) / `disabled`.
- `matches()` and static `any()` for dispatch; `withHelp()`, `disable()` /
  `withEnabled()`, `unbind()`. The `setKeys()` / `setHelp()` / `setEnabled()`
  spellings are dated BC aliases.
- Factories `Binding::new(...)` and `Binding::withDisabled(...)`.

#### `Key\KeyMap`

The interface `Help\Help` renders your bindings through.

- `shortHelp(): list<Binding>` for the inline row;
  `fullHelp(): list<list<Binding>>` for the expanded pane (one inner list per
  column). `Tabs\TabsKeyMap` is the shipped example.
- Naming, spelled out: inside this lib *KeyMap* answers to exactly one type —
  **this** help-collection contract (`SugarCraft\Widgets\Key\KeyMap`, mirroring
  bubbles `help.KeyMap`, and the name sugar-widgets keeps). What a reader meets
  elsewhere is not a rival contract: the sugar-forms submit/abort chords class
  is `SugarCraft\Forms\FormKeyMap` (renamed from `KeyMap` on 2026-12-12; a
  different shape that implements nothing here), `SugarCraft\TreeList\KeyMap`
  is sugar-treelist's cursor-key value object (it mirrors bubbles
  `list.NewKeyMap`), and `Tabs\TabsKeyMap` is an implementation *of* this
  interface.
- The two *Help* types no longer share a name either: the `{key, desc}` label
  bindings render through is `Key\HelpRow` (`Key\Help` is its deprecated alias
  until 2.0) and the footer component is `Help\Help` — a file that needs both
  imports both, with no alias.

#### `Progress\Progress`

A static progress bar.

- Gradient fill optional: `withColors(...)` / `withColorFunc(...)` /
  `withShowValue(...)`.
- Render modes via `withRenderMode(ProgressRenderMode)` — `Block` / `Line` /
  `Slim`, see *Render-mode feature matrix* below.
- Custom percent copy via `withPercentFormat(string)`.
- Upstream parity, era-rechecked 2026-12-21 (bubbles tip e209d47a): upstream
  has no bytes/title/height/unknown-state knobs (never had); `withGradient()`
  already renders the filled-portion blend upstream gates behind `WithScaled`,
  and the unscaled full-width variant is ruled not to port.

#### `Progress\AnimatedProgress`

A spring-physics animated progress bar (powered by `sugarcraft/sugar-spring`).

- Reduced motion is honored BY THE ENGINE, not by widget code: every `Spring`
  consults `Probe::reducedMotion()` (`sugar-colorprofile`; any value outside
  `''`/`0`/`false`/`no`/`off`) and snaps to target, a per-spring override always
  winning.
- Its tick is `SpringTickMsg`.

#### `Timer\Timer`

A countdown timer.

- `Timer::new($duration, $interval = 1.0)` — duration is required.
- `remaining` / `interval` are promoted readonly properties; the methods are
  `remaining(): float` and `withInterval(float)`. `timeout()` (the bubbles
  `Timeout` misnomer) and `interval()` are deprecated BC aliases reading the
  same fields, remove at 2.0.
- When not running, `view()` appends a dim state tag — `not started` before the
  first `start()`, `paused` after `stop()`, `timeout` once `TimeoutMsg` has
  fired — so the state is visible in the frame; running bytes are
  byte-identical; hosts style it themselves from the plain-text `stateLabel()`.
- In-flight ticks from stopped generations are refused via the tick `epoch`.

#### `Stopwatch\Stopwatch`

A count-up timer: `elapsed()`, `interval()`, `withInterval(float)`.

- `elapsed()` measures **wall-clock seconds** — a running stopwatch accrues real
  time (`microtime(true)`; tests script it via `Stopwatch::setClock()`), ticks
  are repaint drivers only, matching charmbracelet/bubbles stopwatch which adds
  message-time deltas; stop/reset freeze the reading.
- Same dim state tag as `Timer` while not running, with `not started` and
  `paused` distinct (`stateLabel()`).

#### `Button\Button`

A one-line `[ Label ]` push button — a SugarCraft original (at port time, and
still at the 2026-12-21 era recheck against bubbles tip e209d47a, upstream
bubbles has no Button — the lone upstream candidate is an unmerged 2020
prototype branch; antecedent: tview `AddButton`).

- `Button::new($label)`, `withFocused()` / `withDisabled()` / `withStyles()` /
  `withZoneManager()`.
- Enter or Space while focused, or a click on its sugar-mouse zone, makes
  `update()` return a Cmd yielding a `ButtonPressedMsg` (its `announcement()` is
  localized).
- A disabled button is inert and registers no zone.

#### `Rule\Rule`

A horizontal or vertical divider — a SugarCraft original (bubbles has never
shipped a Ruler — era rechecked 2026-12-21 against tip e209d47a; antecedent:
tview separators).

- `Rule::new($length)` / `Rule::vertical($length)`, `withTitle()` (horizontal
  only, clips to the budget), `withRune()` (exactly one cell), `withStyle()`.
- Omitted length = auto (`Rule::AUTO_LENGTH`, 40 cells); an explicit `0` renders
  nothing.
- Unstyled output carries no SGR, so it is `NO_COLOR`-safe.

#### `Disclosure\Disclosure`

A titled section that shows or hides its body — a SugarCraft original (bubbles
has no disclosure; antecedent: HTML `<details>`).

- `Disclosure::new($title, $body)`, `withOpen()` / `toggle()` / `withTitle()` /
  `withBody()` / `withIndicators($open, $closed)` (`▾`/`▸` by default) /
  `withIndent()` / `withWidth()` / `withTitleStyle()` / `withFocusedStyle()`;
  starts closed and blurred.
- The title is sanitized to one line; the body keeps its SGR, but every other
  escape, C0 control and C1 introducer is removed (as `Sanitize::untrusted()`
  does) and zone sentinels are stripped, so model or tool output is safe to pass
  as the body.
- `withWidth($cells)` budgets the open body: `0` (default) renders every line
  verbatim; a positive width leaves `cells - indent` cells per line and slices
  longer ones through `Width::truncateAnsi()` — SGR-aware, so a styled body
  keeps its colors — with a `…` tail where text was dropped. The header is
  never budgeted, and a negative width throws.
- `DisclosureToggledMsg` arrives via a Cmd when a key changes the state.

#### `Disclosure\CollapsibleList`

A vertical stack of `Disclosure` items under one cursor; each item opens and
closes on its own.

- `CollapsibleList::new($items)`, `focus()` / `blur()`; the list owns item focus
  and paints the item under the cursor focused only while the list is focused.
  Blurred, the cursor row's header is drawn muted (`withUnfocusedSelection()`,
  dim by default, `Style::new()` opts out) — blur must not erase WHERE the
  cursor is (W-15, the Tree law).
- Its `DisclosureToggledMsg` carries the item index.

#### `Confirm\Confirm`

A yes/no prompt with an optional typed confirmation word — a SugarCraft original
(bubbles has no confirm; huh's form toggle is sugar-forms `Field\Confirm`).

- `Confirm::new($prompt)`, `withTypedConfirm($word)` (throws on a word that is
  empty once sanitized) / `withoutTypedConfirm()` / `withPrompt()` / `reset()`;
  `isConfirmed()` / `isCancelled()` / `isPending()` / `isRejected()`.
- With a word set, only the exact word (case-sensitive, untrimmed) submitted
  with Enter confirms; a wrong word stays pending with the text kept, and
  view() adds a dim localized mismatch hint line (`confirm.rejected_hint`,
  the typed word against the required one) until the next edit clears the
  rejection — the error state is in the frame, not only in `isRejected()`
  (W-15).
- Four opt-in modes, all off by default: **affirmative set**
  `withAffirmatives(['y', 'j'])` (the keys that confirm, matched
  case-insensitively and multibyte-safe; default `['y']`, which covers `Y`;
  throws on an empty set, a non-string key, a key longer than one character, or
  a whitespace key, since Space, Enter and Tab never arrive as character keys),
  **cancel on other key** `withCancelOnOtherKey()` (any non-affirmative key
  press cancels instead of staying pending, Ctrl+Y and Enter included), **no
  hint** `withHint(false)` (view() drops the ` [y/n]` suffix), and **silent
  resolution** `withResolvedCmd(false)` (the resolving key returns a null Cmd;
  read `answer()`: true, false, or null while pending). The first two apply to
  single-key mode only.
- Accessors `affirmatives()` / `cancelsOnOtherKey()` / `showsHint()` /
  `sendsResolvedCmd()`.
- A `with*()` setter on an answered prompt makes it pending again with no typed
  text. The prompt, word and typed keys are sanitized to one line.
- `ConfirmResolvedMsg` arrives via a Cmd from the key that answers; none in
  silent-resolution mode.

#### `Menu\Menu`

A keyboard menu over a tree of `Menu\MenuItem`s with cascades — a SugarCraft
original (bubbles has no menu).

- `Menu::new($tree)` with `MenuItem::new($label, $id = null, $children = [])`
  entries (a non-`MenuItem` entry throws a `\TypeError`), `withItems()` (resets
  the cursor) / `withDropdown()`.
- `cursor()` (an immutable `Menu\MenuCursor` index path, no statics) / `depth()`
  / `isOpen()` / `level()` / `current()`.
- The default layout draws each open level as a column beside its parent row;
  `withDropdown()` draws the root as a one-line bar and the open cascade as a
  dropdown under its bar item. Labels are sanitized to one line.
- `withWidth($cells)` budgets the drawn columns: `0` (default) renders them
  unbounded; over the budget each open level's cells are truncated to that
  level's share of the columns, and a cell that loses text ends with `…`, so a
  narrow cascade signals its overflow instead of overrunning the host's frame.
  The dropdown bar line itself is not budgeted, and a negative width throws.
- Row kinds: `MenuItem::separator()` (drawn as a rule) and
  `MenuItem::toggle($label, $id, $checked)` (drawn with a check column), plus
  `withEnabled(false)`; a separator or disabled row is never opened or chosen.
  A disabled row is muted by default (dim, bar entry and cascade row alike);
  `withDisabledStyle()` restyles it and `Style::new()` opts out (W-15).
- Opt-in modes through `Menu::new($tree, $options)` / `withOptions()` with a
  `Menu\MenuOptions` (all off by default; see [Menu modes](#menu--opt-in-modes)).
- `MenuSelectedMsg` arrives via a Cmd from `Enter` on a leaf; it carries the
  leaf id, label and index path, plus the root title and the toggled flag when
  those modes are on.

#### `Paginator\Paginator`

A dot or arabic page indicator — the two upstream render types. A
2026-12-21 era recheck against bubbles tip e209d47a found upstream's family
is exactly those two; the `Type1024`/`TypeMixed` claim never existed on disk.

- Navigation is gated on focus — `focus()` / `blur()` like the family; BLURRED
  by default (call `focus()` for key routing, as with Tabs/Tree).
- Focus draws: while focused, the active dot (Dots) or the counter (Arabic)
  gains an underline — the Tabs underline-on-focus law (W-15), so focused and
  blurred frames are never byte-identical. `withFocusStyle()` restyles it and
  `Style::new()` opts out.

#### `Tree\Tree`

An interactive tree — cursor, expand/collapse, viewport scroll.

- Roots are `Tree\Node` values: `Node::branch($label, ...$children)` /
  `Node::leaf($label)`.
- Mind the raw constructor — its second parameter is `$value`, not children, so
  a 2-arg `new Node(...)` parks the child list in the value slot and renders
  flat; prefer the factories.
- Chrome glyphs and prefixes are immutable via `withStyle(...)`, checked at
  ingress; node labels are sanitized at RENDER (control characters stripped,
  `Sanitize::untrustedForMarkedFrames()` applied).

#### `Tabs\Tabs`

A tabbed panel — keyboard (`Tab`/`Shift+Tab`/`1-9`) + mouse navigation,
wrap/clamp modes, scrollable overflow.

- Setter enforcement matches the vocabulary: `withActive()` throws
  `tabs.bad_index` out of range (an empty bar is a no-op) and `withWidth()`
  rejects negatives with `tabs.neg_width`; render-time clamping stays as a
  defensive belt, not a silent rewriter.
- Mouse *zones* are opt-in: labels are only advertised to `sugar-mouse` when
  you attach a supplied manager with `withZoneManager()` or a `Mark` with
  `withMark()` (passing `null` detaches either); until then, clicks find
  nothing. Zone ids are scoped per bar by `zoneKey`, so bars built with `new()`
  on one manager never answer each other's clicks. Bars that share a template
  share a key, so give each bar its own `withZoneKey()` (non-empty, unique per
  manager; an empty key throws). `withZoneKey()` also pins ids across frame
  rebuilds.
- A click on a zone activates that tab whether or not the bar is focused, and
  does not grant focus (keyboard input stays focus-gated).
- While focused, the active tab renders underlined; blurred it renders plain —
  the focus state is visible in the frame bytes, and forward selection scrolls
  the window by the minimum that reveals the new tab (no paging).
- Interactive bars: `Tabs::interactive($labels, $zones)` attaches a `Manager` or
  a manager-free sugar-mouse `Mark` in one call.
- `withBadge($i, '3')` draws a badge after a label (null removes it,
  `withBadgeStyle()` styles it).
- `withClosable()` draws a close affordance (`×`, `withCloseGlyph()` replaces
  it) whose click, or `ctrl+w` while focused, closes the tab and returns a Cmd
  carrying `TabClosedMsg` (index and label as they were). `closeTab($i)` and
  `moveTab($from, $to)` are the value verbs, and badges and the active tab
  follow their tab.
- Clicks route three ways, none focus-gated: `MsgZoneInBounds` through
  `update()` (Manager), `clickZone($id)` with the id a `Scanner` hit returns
  (Mark, ids `<zoneKey>tab-N` / `<zoneKey>close-N`), or `clickAt($col)` against
  `spans()`, the `TabSpan` list of each visible tab's bar-relative cells
  (`tabAt($col)` resolves one column).
- `withLabelPadding($left, $right)` sets the blank cells around each label
  (default 1 and 1; `withLabelPadding(0, 0)` draws bare labels, a negative value
  throws `tabs.neg_padding`), and spans, hit-tests and the scroll window measure
  the padded text.
- Chrome options, each defaulting to the frame above:
  - `withDividerStyle($style)` draws the divider in its own style (null, the
    default, keeps the inactive style).
  - `withScrollMarks($left, $right, $markStyle = null, $separatorAfterLeft =
    true, $separatorBeforeRight = true)` replaces the `…` marks drawn when tabs
    are scrolled off each side (the right one also ends a clipped line), styles
    them, with `$separatorAfterLeft = false` joins the first visible tab to the
    left mark without a divider, and with `$separatorBeforeRight = false` draws
    the right mark straight after the last visible tab (a clipped line then
    keeps no empty SGR pairs before it); a mark with no width throws
    `tabs.scroll_mark_empty`.
  - `withScrollWindow(ScrollWindow::FirstKeepingActive)` scans from the first
    tab and shows the first run of tabs that keeps the active tab in view,
    instead of the default `ScrollWindow::Offset` sliding window.
  - `withWidthPolicy(TabWidthPolicy::ClipActive)` opts back into the historical
    narrow-width frame. By default (`TabWidthPolicy::MarksWhenClipped`) a bar too
    narrow to draw its first window tab whole draws the scroll marks alone — no
    clipped tab, and `spans()` reports none; `withClipActiveAtNarrowWidth()` is
    the one-bool spelling of the same door.
- `Tabs::strip($labels, $width, $active, $dividerStyle, $activeStyle,
  $inactiveStyle, $markStyle = null)` is the shell-strip preset: bare `│`
  divider, ` label ` cells, `‹`/`›` marks joined to the tabs, and
  `ScrollWindow::FirstKeepingActive` — the eight-setter chain candy-code's
  session, settings and media-form strips each copied. `TabSpan::hitSpans($spans)`
  returns the `[$start, $end, $index]` triples those hosts mapped by hand.

#### `Window\Window`

Pure scroll-window math for lists, menus and pickers — a SugarCraft original
(bubbles has no windowing helper).

- `Window::around($count, $selected, $size)` returns a readonly
  `Window\WindowSlice` with `start()`, `end()` (exclusive) and `length()`, so
  `array_slice($rows, $w->start(), $w->length())` is the visible rows.
- The window keeps the selection visible and centered as far as the bounds allow
  (btop's follow placement: an even size leaves one more row below).
- Every input is clamped, never rejected: a negative count or size is 0, a size
  past the count is the count, an out-of-range selection moves to the nearest
  end, and nothing to show is `[0, 0)`.

#### `Input\TextEdit` and `Menu\OptionRow`

The two btop-derived render helpers have their own sections under *btop helpers*
below: `Input\TextEdit` — underline-caret inline editor, and `Menu\OptionRow` —
btop options-menu geometry.

### Keyboard control

The first-party widgets below decode these keys inside their own
`update()` — the host forwards `KeyMsg` rows and the component moves:

| Component | Keys |
|---|---|
| `Tabs` | `Tab`/`Shift+Tab` next/prev (wraps by default; `wrap:` construction flag switches to clamp), `1`–`9` direct jump to tab N, `ctrl+w` closes the active tab on a closable bar; only decoded while focused — the bindings are `TabsKeyMap` defaults and the map is replaceable. On a closable bar, `TabsKeyMap::fullHelp()` omits the `ctrl+w` binding (the map cannot see whether its bar is closable), so a host that wants it in the in-app help appends `[$keyMap->closeTab]` itself |
| `Tree` | `↑`/`k`, `↓`/`j`, `Enter` toggles, `→`/`l` expands, `←`/`h` collapses, `g`/`G` jump, `Home`/`End` jump (same targets), `PageUp`/`PageDown` stride the visible height (whole list at height 0); only decoded while focused |
| `Disclosure` | `Enter`/`Space` toggles, `→`/`l` opens, `←`/`h` closes; only decoded while focused, key releases ignored |
| `CollapsibleList` | `↑`/`k`, `↓`/`j` move the cursor (clamped, no wrap), `Home`/`g`, `End`/`G` jump, and the `Disclosure` keys act on the item under the cursor; only decoded while focused |
| `Confirm` | `y`/`Y` (or the `withAffirmatives()` set) confirms, `n`/`N` or `Esc` cancels, other keys are ignored (Enter never confirms), or cancel under `withCancelOnOtherKey()`, Ctrl/Alt chords included; with `withTypedConfirm($word)`, printable keys and `Space` type, `Backspace` deletes, `Enter` submits, `Esc` cancels. Decoded while pending, with no focus gate (the host routes keys to it while shown); key releases ignored; Ctrl/Alt chords ignored by default, cancel under `withCancelOnOtherKey()` |
| `Menu` | `↑`/`↓` move within the active level (wraps at both ends), `→` or `Enter` opens a branch's cascade, `Enter` on a leaf selects it, `←` or `Esc` closes the active cascade back to its parent (a no-op with no Cmd at the root); the same keys in the dropdown layout. No focus gate (the host routes keys to it while shown); key releases and Ctrl/Alt chords ignored. The opt-in modes add `k`/`j`/`l`/`h`/`o`/`q` (vim keys), `→`/`←` along the bar (bar walk) and `Esc` to a closed state (closed state) |
| `Help` | no hardcoded key — `updateWithBinding($msg, $toggle)` flips the full view when `$msg` matches whatever `Binding` the host wires in (the bubbles convention is `?`); plain `update()` is a pass-through |
| `HelpOverlay` | scroll `↑`/`k`, `↓`/`j`, `PageUp`/`PageDown`/`space`, `Home`/`End`, and the mouse wheel; close with `Escape`, `q`, or `?` — its own keys are a `KeyBindings` registry, remappable via `withKeys()`; see *Detailed behavior → `Help\HelpOverlay`* |
| `Menu\OptionRow` | renders the `←`/`→`/`↵` control glyphs on the selected row but decodes nothing itself — the consumer's keymap drives the actions |

`Input\TextEdit` is likewise a value object with no key decoding: the
consumer feeds edits.

The form primitives (`TextInput`, `TextArea`, `ItemList`, `Viewport`,
`FilePicker`, `Scrollbar`, `Spinner`, `Cursor`) and their key decoding —
including vim mode via the shared `VimKeyHandler` — live in canonical
`sugarcraft/sugar-forms`; see its README for their bindings.

## Deleted aliases

The 22 `SugarCraft\Widgets\*` re-export shims (TextInput, TextArea, ItemList,
Viewport, FilePicker, Entry, SortMode, Scrollbar, Spinner, Cursor, BlinkMsg,
Mode, EchoMode, Styles, ValidateOn, TickMsg, Item, StringItem,
TextAreaEditedMsg, ViewportTickMsg, `Spinner\Style`, `Scrollbar\ScrollbarState`)
were removed on 2026-12-09. No backward compatibility: import the canonical
`SugarCraft\Forms\*` names.

### Msg routing cheat-sheet

bubbles ships one `Delegate` every component shares for key handling.
sugar-widgets deliberately diverges: routing is re-implemented per component
(this cheat-sheet + `Key\KeyMap`), so porters must NOT assume a drop-in
delegate. The adoption question is an open owner ruling recorded in
`docs/MATCHUPS.md` (SugarWidgets row), alongside the recorded dispositions of
the five unported bubbles components (Button / Ruler / Caret / Checkbox /
Group) and where to compose them instead.

Forward these into your model's `update()` so the embedded component can
react: `SugarCraft\Forms\Cursor\BlinkMsg` (the canonical home — Cursor is a
`sugar-forms` component now), `SugarCraft\Forms\Spinner\TickMsg` (likewise),
`SugarCraft\Widgets\Timer\TimerTick` + `SugarCraft\Widgets\Timer\TimeoutMsg`,
`SugarCraft\Widgets\Stopwatch\StopwatchTick`,
`SugarCraft\Widgets\Progress\SpringTickMsg` (AnimatedProgress),
`SugarCraft\Forms\TextArea\TextAreaEditedMsg` (TextArea's Ctrl+O round-trip),
`SugarCraft\Forms\Viewport\ViewportTickMsg` (Viewport's auto-scroll tick, armed
through `subscriptions()`), and `SugarCraft\Forms\ItemList\LoadMoreMsg` — the
text/list/viewport family is forwarded under its canonical
`SugarCraft\Forms\*` names.

The id-carrying components (`Timer`, `Stopwatch` here; `Cursor`, `Spinner` in
`sugar-forms`) filter in `update()` by their own `id()`, so multiple instances
of the same component coexist on one event loop. Every tick is id-routed:
`SpringTickMsg` carries the destination bar's `id` and generation `epoch`
exactly like the Timer/Stopwatch ticks, and `AnimatedProgress::update()`
refuses ticks addressed to another instance or armed before the current
transition, so N animated bars on one loop advance only their own chain. Timer
and Stopwatch ticks also carry an `epoch` (a generation counter bumped by
`start()`): a tick armed before a stop/start flip is refused rather than
double-counted.

Ticks are per-widget types: `TimerTick` and `StopwatchTick` each name their
owner (the old shared `TickMsg` spellings are deprecated aliases, removal at
2.0), and feeding one widget's tick into the other's `update()` raises a
`TypeError` — the tick type does not match that widget — instead of silently
no-oping.

Reduced motion in animated progress is an ENGINE guarantee, not a widget one:
`REDUCE_MOTION` / `PREFERS_REDUCED_MOTION` (any value outside
`''`/`0`/`false`/`no`/`off`) are read by `sugar-spring` — every `Spring`
consults `Probe::reducedMotion()` (`sugar-colorprofile`, probed once per
process — `Spring::resetReducedMotionProbe()` is the test seam) and snaps
straight to its target; a per-spring `$reducedMotionOverride` always wins over
the environment. The sugar-forms components are different: `Cursor\BlinkMsg`
and `Spinner\TickMsg` are not gated in the widget — hosts that follow WCAG
2.2.2 (Pause, Stop, Hide: moving content that starts automatically needs a
pause/stop/hide mechanism) must stop forwarding those ticks when the user asks
for reduced motion.

### Announcing state to assistive tech

Every state change in this library is observable twice over: in the frame
bytes and, where the transition is an event, in a message the host matches
in its `update()`. The frame half is the W-15 law — a state that gates input
or holds focus must be visible without a message consumer: Menu's dimmed
disabled rows, the muted Tree and CollapsibleList cursor row while blurred,
the Paginator's underline-on-focus, Confirm's rejection hint line, and the
`paused` / `timeout` tags Timer and Stopwatch append to their rendered
labels. The message half is what a screen-reader host announces:

| Component | Transition | Message |
|---|---|---|
| `Button\Button` | activation | `ButtonPressedMsg` — carries `announcement()` |
| `Confirm\Confirm` | resolution | `ConfirmResolvedMsg` — prompt + confirmed |
| `Menu\Menu` | leaf selection | `MenuSelectedMsg` — id, label, index path |
| `Disclosure\*` | open/close | `DisclosureToggledMsg` — title, open, index |
| `Tabs\Tabs` | tab close | `TabClosedMsg` |
| `Help\HelpOverlay` | close | `HelpOverlayClosedMsg` |
| `Timer\Timer` | timeout | `TimeoutMsg` |

`announcement()` stays Button-only by ruling, not by drift: a button
activation has one host-independent sentence ("{label} activated",
localized), while every other message above carries structured fields whose
sentence depends on host context (which row, which page, what the answer
gates) — and the state those messages report is already in the frame. A host
that speaks builds the sentence from the fields; a library-wide
`announcement()` would freeze copy the host localizes better. Timer and
Stopwatch start/stop/pause transitions and tab activation emit no message at
all — they are frame-visible by the same law.

### Color on constrained terminals (NO_COLOR / TERM=dumb)

Nothing in this lib self-detects. `Progress` takes `ColorProfile::TrueColor`
as its constructor default, and every component renders the colors it was
authored with. On a `TERM=dumb` or `NO_COLOR` host, suppressing color is the
host's job, not the widget's. The one-stop detector is `sugar-colorprofile`:
`Probe::colorProfile()` runs the full detection chain (CLICOLOR_FORCE,
FORCE_COLOR, **NO_COLOR**, TERM, COLORTERM — NO_COLOR counts only when set to
a NON-EMPTY value; an empty string means unset, per no-color.org), and
`Probe::isNoColor()` answers that preference directly.

Host pattern: detect once at startup, then pass the result down —
`withColorProfile()` on Progress, and palette-chosen shades in any `styleFunc`
/ `colorFunc` closure. Components deliberately do not read the environment
themselves, so a single detection point keeps every widget consistent.

### Empty collections render blank — per-surface truth

| Surface | Empty input renders |
| --- | --- |
| `Tree::view()` | no roots (or all collapsed out of the window) → the empty string |
| `Tabs::view()` | no labels → the empty string, or the `withPlaceholder($text)` text in the inactive style (clipped to the width) |
| `Paginator::view()` | no pages (`perPage <= 0` or `totalItems <= 0`) → the empty string — a lone dot claiming a page that does not exist was the old bug |

`Tabs` is the one surface with a placeholder hook: `withPlaceholder()`
labels an empty bar, and its default (the empty string) keeps the blank
frame. Tree and Paginator do not signal emptiness — an invisible
empty pane is the host's to detect and label (supply your own
placeholder row in the data, or branch before calling `view()`).

### The `0` dimension sentinel — one table, per-surface meanings

One law: `0` means auto / unbounded; a negative throws. Each
surface below applies it next to its setter and is pinned by
`tests/DimensionLawTest.php`:

| Surface | `0` means |
| --- | --- |
| `Tree::withSize()` either axis | unbounded — all rows, no truncation |
| `Tabs` `width:` / `withWidth()` | no clip — the full bar renders (`::new()` defaults to 0) |
| `Rule::withLength()` | invisible — renders nothing; auto is the omitted (`null`) length, `Rule::AUTO_LENGTH` (40) cells |
| `TextEdit::view(limit)` | `<= 0` = unlimited cells |
| `Progress::withWidth()` | bar collapses to its label text only |
| `Help::withWidth()` | no cap on either view (the width clamp is idle at `0`) |
| `Menu::withWidth()` | unbounded — every column renders full, no truncation or marker |
| `Disclosure::withWidth()` | unbounded — open body lines render verbatim |

### Verb return-shape parity

The house law: a value verb returns `self`; only `update()` — and
the explicitly command-carrying `*WithCmd` / state-machine verbs — return
the `[model, ?Cmd]` tuple that the Program dispatches. `subscriptions()`
already carries the tick-arming capability, so nothing else needs to.

| Component | Value verbs (`self`) | Command-carrying (`[model, ?Cmd]`) |
|---|---|---|
| `Progress` | `withPercent` / `incrPercent` / `decrPercent` / `with*` | `update()` (pass-through) |
| `AnimatedProgress` | `setPercent` / `incrPercent` / `decrPercent` / `jumpTo` / `with*` | `setPercentWithCmd` / `incrPercentWithCmd` / `decrPercentWithCmd`, `update()` |
| `Timer` | `stop` / `reset` / `withInterval` | `start()` / `toggle()`, `update()` |
| `Stopwatch` | `stop` / `reset` / `withInterval` | `start()` / `toggle()`, `update()` |
| `Tabs` / `Tree` | `focus` / `blur` / `with*` / cursor moves | `update()` |
| `Paginator` | `with*` / `focus` / `blur` | `update()` (nav keys inert while blurred) |
| `Help` | `with*` — not a `Model`; `update()`/`updateWithBinding()` are bespoke `self` verbs (rationale in its docblock) | — |
| `HelpOverlay` | `withOpen` / `withHeight` / `scrollBy` / `scrollTo` / `with*` | `update()` |

`AnimatedProgress` previously contradicted *itself* (`setPercent` array
vs `jumpTo` self), and `focus()` wrapped an always-`null` command on
Tabs/Tree while `blur()` returned `self` — both are now resolved;
dropping the empty tuple from `focus()` carries zero lost capability
(no in-repo consumer needed the null), and the old array flows migrate to
the `*WithCmd` spellings. A static→animated drop-in that calls
`withPercent`-style verbs compiles without a `TypeError` either way.

## Quickstart — TextInput with autocomplete

> `TextInput` and `Spinner` live in canonical `sugarcraft/sugar-forms`
> — `composer require sugarcraft/sugar-forms` to follow the example below.
```php
use SugarCraft\Forms\TextInput\TextInput;
use SugarCraft\Core\{Cmd, Model, Msg, Program};
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;

final class Search implements Model
{
    public function __construct(public readonly TextInput $ti) {}

    public function init(): ?\Closure { return null; }

    public function update(Msg $msg): array
    {
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Enter) {
            return [$this, Cmd::quit()];
        }
        if ($msg instanceof KeyMsg && $msg->type === KeyType::Tab) {
            return [new self($this->ti->acceptSuggestion()), null];
        }
        [$ti, $cmd] = $this->ti->update($msg);
        return [new self($ti), $cmd];
    }

    public function view(): string
    {
        $body = $this->ti->view();
        if (($s = $this->ti->currentSuggestion()) !== null) {
            $body .= "\n  → $s";
        }
        return $body;
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        return null;
    }
}

[$ti, $cmd] = TextInput::new()
    ->withSuggestions(['apple', 'apricot', 'banana', 'cherry'])
    ->showSuggestions()
    ->withValidator(fn(string $v) => strlen($v) >= 2 ? null : 'too short')
    ->focus();

(new Program(new Search($ti)))->run();
```

## Quickstart — animated progress bar

```php
use SugarCraft\Widgets\Progress\AnimatedProgress;

$bar = AnimatedProgress::new()
    ->withWidth(40)
    ->withDefaultGradient();

[$bar, $cmd] = $bar->setPercentWithCmd(0.75);
// dispatch $cmd via the Program — ticks re-fire from inside update()
// until the bar settles within 5e-4 of the target.
```

## Quickstart — TextInput with placeholder styling and prefix/suffix

```php
use SugarCraft\Forms\TextInput\TextInput;
use SugarCraft\Style\Style;
use SugarCraft\Core\Util\Color;

$ti = TextInput::new()
    ->withPlaceholder('Enter command…')
    ->withPlaceholderStyle(Style::new()->faint())           // the built-in default
    ->withPrefix('$ ')                                      // fixed prefix
    ->withSuffix(' <');                                     // fixed suffix

echo $ti->view();
// $ > Enter command… <   (the built-in '> ' prompt precedes the dim placeholder;
//   once focused the placeholder is replaced by the reverse-video block cursor)
```

## Menu — opt-in modes

`Menu` has one default mode (the key table above) and adds ten more for an
application menu bar. Nine are `MenuOptions` flags a host turns on one by one,
so the menu bar can run on `Menu` with no visible change; every flag is off
unless named, and `MenuOptions::menuBar()` turns all nine on. The tenth, the
consumed-key result, is not a flag: it is always available by calling
`step($msg)` instead of `update($msg)`. Modes switched on later through
`withOptions()` take effect at once: if the cursor rests on a row that the new
modes skip, it re-lands on the nearest kept row, as if that level had just
opened.

```php
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuItem;
use SugarCraft\Widgets\Menu\MenuOptions;

$menu = Menu::new([
    MenuItem::new('File', 'file', [
        MenuItem::separator(),
        MenuItem::new('Save', 'cmd:save')->withEnabled(false),
        MenuItem::new('Quit', 'cmd:quit'),
    ]),
    MenuItem::new('View', 'view', [MenuItem::toggle('Git', 'pane:git')]),
], MenuOptions::new()->withSkipSeparators()->withSkipDisabled()->withClosable())
    ->withDropdown()
    ->openAt(0);              // lands on Quit

$step = $menu->step($keyMsg); // MenuStep: menu(), cmd(), consumed(), changed()
```

| Mode | Turn on | What changes |
| ---- | ------- | ------------ |
| Separator skip | `withSkipSeparators()` | `↑`/`↓` never rest on a `MenuItem::separator()` row, and a level that opens lands on its first row that is not one |
| Disabled skip | `withSkipDisabled()` | `↑`/`↓` never rest on a `withEnabled(false)` row, and a level that opens lands on its first enabled row |
| Leading-separator skip | `withSkipLeadingSeparator()` | a level that opens (and a new menu's root) lands past its leading separators; moving still steps onto later ones |
| Bar walk | `withBarWalk()` | `→` on a row that opens nothing moves to the next root item, `←` on the first dropdown level (or the bar) to the previous one, both wrapping; from a dropdown the new root's cascade opens |
| Closed state | `withClosable()` | `Esc` on the first dropdown level or the bar closes the menu (`isClosed()`), choosing a leaf closes it, and an empty tree is closed; a closed menu answers no key until `openAt($index)` reopens it (an empty tree, until `withItems()` gives it rows); `closeAll()` closes it |
| Vim keys | `withVimKeys()` | the Char keys `k`, `j`, `l`, `h`, `o`, `q` (either case) act as `↑`, `↓`, `→`, `←`, `Enter`, `Esc` |
| Toggle rows | `withToggleRows()` | `Enter` on a `MenuItem::toggle()` row flips its checked flag in the tree, keeps the menu open (even under the closed state), and the `MenuSelectedMsg` carries the new flag in `checked` |
| Hover preview | `withHoverPreview()` | `hover($path)` moves the cursor to a full index path and, on a branch, previews its cascade without entering it; `preview()` reads the previewed path for a renderer and `view()` draws it unmarked; `→`/`Enter` enter it, `↑`/`↓` end it, and `←`/`Esc` end it before any level closes |
| Consumed-key result | call `step($msg)` | the same key map as `update()`, returning a `Menu\MenuStep` whose `consumed()` tells a key the menu answered without changing anything from a key it does not handle (unbound keys, releases, chords, and any key to a closed or empty menu) |
| Root title | `withRootTitle()` | every `MenuSelectedMsg` carries the root item's label in `rootTitle` beside the row `label` and the command or pane `id` |

`update()` keeps its `[Menu, ?Cmd]` shape in every mode. Without the modes,
`openAt($index)` opens a root item's cascade and `closeAll()` closes every
cascade back to its root item.

## btop helpers — TextEdit, OptionRow, position-colored Progress

These helpers came from [candy-top](https://github.com/detain/sugarcraft/tree/master/candy-top) (the btop-inspired system monitor) and are useful to any TUI that draws overlays, option screens, or gradient meters: two value-object renderers (`Input\TextEdit`, `Menu\OptionRow`) and one `Progress` color callback (`withColorFunc`).

### `Input\TextEdit` — underline-caret inline editor

A pure immutable value object (not a Model–Update–View component) mirroring btop
`Draw::TextEdit` — the proc filter bar and options-menu value editor. The
caret is drawn as an SGR underline (`TextEdit::UL` / `TextEdit::UUL`) on
the cluster under it, so several editors can be on screen while the
hardware cursor stays hidden. For a focusable, blinking, validated input
use `TextInput` instead.

```php
use SugarCraft\Widgets\Input\TextEdit;

$edit = TextEdit::new('firefox')   // caret defaults to the end
    ->home()->right()->right()     // caret on "r"
    ->insert('X')                  // "fiXrefox"
    ->backspace();                 // "firefox", caret 2
echo $edit->view();                // "fi\e[4mr\e[24mefox"
echo TextEdit::new('a-very-long-filter-string')->view(10); // "er-string\e[4m \e[24m"

$pid = TextEdit::new('', numeric: true)->insert('12')->insert('a')->insert('3');
echo $pid->text();                 // "123" — non-digit input is rejected whole
```

- `new(string $text = '', ?int $caret = null, bool $numeric = false)`;
  accessors `text()` / `caret()` / `numeric()` / `length()`.
- Editing: `left()` / `right()` / `home()` / `end()` / `withCaret(int)`
  (clamped) / `insert(string)` / `backspace()` / `delete()` / `clear()`.
- The caret counts **grapheme clusters** (a ZWJ emoji or combining
  sequence moves and deletes as one); `view(int $limit = 0)` budgets in
  **display cells**, windowing around the caret with btop's half-budget
  law. Unlike btop, the end-caret cell is charged to the budget, so
  output never exceeds `$limit` — with one carve-out: when `$limit < 2`
  a lone wide cluster sitting under the caret stays visible and the
  output may overrun the budget by one cell (clipping the caret away
  would hide the position). `$limit <= 0` is unlimited.
- `withNumeric(bool $on = true)` strips existing non-digits (keeping the
  caret on the same surviving digit) so `text()` is always parseable.

### `Menu\OptionRow` — btop options-menu geometry

`OptionRow::renderRow(...)` is the primary API: the single-line btop
option row `← label … value ↵ →` sized to the field width the caller
provides, floored at 16 cells (`max(16, $field)`) so a row always
renders into at least 16 columns even when the caller budgets less —
label and value share the budget. Caller-supplied label/value data is
run through the lib-wide marked-frames sanitizer (raw ESC and forged
zone sentinels are neutralized, and clipping preserves ANSI emitted
for the row), so styles belong in the `Style` slots, not in the data.

> `OptionRow::render(...)` is the older two-line form: it centers the bold
> name in `$nameCol` and the value line in `$valueCol`. It is **deprecated** —
> prefer `renderRow()`. Its second line was built `valueCol + 4` cells wide
> regardless of `$nameCol`, so it overran the next column whenever
> `nameCol < valueCol + 4` (with the default 29/25 pair, that is whenever
> `nameCol < 29`). It now clips to `$nameCol`, which is byte-identical at the
> default pair, and stays supported for candy-top.

The row draws `←` / `→` on the selected row while it is not editing and
`$hasArrows` is set; it draws `↵` (or `E` with `tty: true`) only when
the row is *both* selected and `$editable`. Passing a
`TextEdit` with `editing: true` renders its underline-caret view inline
in the value band (clipped to its slot; the arrows hide while editing).

```php
use SugarCraft\Widgets\Input\TextEdit;
use SugarCraft\Widgets\Menu\OptionRow;
use SugarCraft\Core\Util\Color;
use SugarCraft\Style\Style;

echo OptionRow::renderRow(
    'Update ms',
    TextEdit::new('2000', numeric: true),
    selected: true,
    editing: true,
    hasArrows: true,
    editable: true,
    selBg: Style::new()->background(Color::hex('#3d59a1')),
    selFg: Style::new()->foreground(Color::hex('#ffffff')),
);
```
`render()` remains supported as the legacy two-line shim above.

Centering follows btop `cjust` (the odd spare column goes on the left,
the opposite of `Width::padCenter()`); over-wide text truncates to the
column in display cells. The selected style deliberately bleeds into the
value line, so the selected option reads as one two-row block. Optional
`title:` / `main:` styles color the unselected name / value.

### `Progress::withColorFunc` — bar width as a 4th argument

The color closure is now called
`fn(int $i, int $filledCells, float $percent, int $barWidth): Color` —
`$barWidth` is the true cell width (filled + empty, after any percent
suffix). That lets each filled cell take its color from its *position*
on a 101-stop ramp, btop-style. Three-parameter closures keep working.

```php
use SugarCraft\Widgets\Progress\Progress;
use SugarCraft\Core\Util\Color;

$ramp = Color::hex('#50fa7b')->blend1d(Color::hex('#ff5555'), 101);
echo Progress::new()
    ->withWidth(20)
    ->withShowPercent(false)
    ->withPercent(0.6)
    ->withColorFunc(static fn (int $cell, int $filledCells, float $percent, int $barWidth): Color
        => $ramp[(int) round(($cell + 1) * 100 / $barWidth)])
    ->view();
```

This gives btop's *coloring*, not its fill count (Progress fills
`round(percent * barWidth)` cells, where `barWidth` is the total width minus the width
of the measured percent-suffix when the `%` label fits — see the `computeBarLayout()`
reserved-suffix math). For an exact btop meter use sugar-charts
`Meter::withGradient($stops, positionWise: true)`.

## Render-mode feature matrix (Line / Slim / Block)

`withRenderMode()` picks the glyph vocabulary; which color APIs are
honored **depends on the mode** (verified against the source branches,
pinned by `ProgressTest::testRenderModeFeatureMatrixMatchesCode`):

| API | `Block` (default) | `Line` | `Slim` |
|---|---|---|---|
| runes via `withRunes()` | ✓ | ✗ fixed `━`/`─` | ✗ fixed `▌`/`▒` |
| `withGradient()` / `withColorFunc()` | ✓ | ✗ | ✗ |
| solid `withColors()` | ✓ | ✓ | ✓ |
| percent suffix | ✓ (reserved inside width) | ✗ never printed | ✓ (yields: hidden if it cannot fit) |

The per-cell coloring Line and Slim drop is a deliberate announcement,
not a silent gap — upgrading those modes is an open design call. Also
keep `width >= label + 6` when the percent suffix is on: Block reserves
the suffix inside the configured width, Line mode lets the whole row
overflow, and `viewWidth()` reports the honest rendered width.

## Localization

Exception messages and label copy resolve through
`SugarCraft\Widgets\Lang` (the `sugar-core` i18n lookup: exact locale →
base language → `en` → raw key). `lang/en.php` is the source of truth,
mirrored into 16 further locales (ar, cs, de, es, fr, it, ja, ko, nl,
pl, pt, pt-br, ru, tr, zh-cn, zh-tw); placeholder tokens such as `{column}`
survive in every locale, and `tests/LangTest.php` fails closed when the
per-locale key sets diverge, when a locale drops a placeholder, or when
`src/` requests a key the catalogue does not ship.

## Snapshot tests

Render output is covered by golden-file snapshot tests. Fixture files live
in `tests/fixtures/` with a `.golden` extension and are compared against
actual ANSI byte output via `SugarCraft\Testing\Snapshot\Assertions::assertGoldenAnsi()`.
Re-recording is create-only — an existing fixture is never silently
overwritten — so after an intentional output change delete the affected
fixtures first:

```sh
rm tests/fixtures/<name>.golden
UPDATE_GOLDENS=1 vendor/bin/phpunit --filter <owningTest>
git diff tests/fixtures/   # the rewrite must be the disclosed delta
```

## Tests

```sh
cd sugar-widgets && composer install && vendor/bin/phpunit
```

## Demos

The three `Program`-driven demos (Tabs, Timer loop, Tree) refuse fast
with exit 1 when stdin is not a TTY (CI/cron/piped runs); the rest are
plain scripts that render and exit.

### Help

![help](.vhs/help.gif)

### Paginator

![paginator](.vhs/paginator.gif)

### Progress

![progress](.vhs/progress.gif)

### Stopwatch

![stopwatch](.vhs/stopwatch.gif)

### Tabs

![tabs](.vhs/tabs.gif)

### Timer

![timer](.vhs/timer.gif)

For a tick-driven countdown on a real event loop — the
`Subscriptions::withTick` → `TickMsg` → `update()` chain — see
[`examples/timer-loop.php`](examples/timer-loop.php).

### Tree

![tree](.vhs/tree.gif)

## Related

- [SugarCraft monorepo](https://github.com/detain/sugarcraft)

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
