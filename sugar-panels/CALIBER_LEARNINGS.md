# CALIBER_LEARNINGS — sugar-panels

### 2026-05-18 — style-composition
**Pattern:** sugar-panels composes sugar-style Border/Style as leaf-node state.

When adopting canonical styling primitives into a leaf-level library that
does not depend on the full TUI rendering stack, compose the foreign
objects as typed state on the Node rather than subclassing or re-implementing
the primitives.

```php
// Node carries optional sugar-style types as readonly state
public readonly ?Border $borderStyle;
public readonly ?Style   $style;
public readonly ?Align   $alignH;
public readonly ?VAlign  $alignV;
```

This keeps sugar-panels decoupled from the rendering internals of
sugar-style while still producing compatible border characters and
style attributes.
**Source:** leftover-rollout step 04.01 (6cd243acd2) — date from the git blame
of this file; the entry landed as `pattern:sprinkles-composition` and was
renamed `pattern:style-composition` at 05db598a05 (2026-10-23).

### 2026-10-01 — xset-sentinel
**Pattern:** Paired `bool $XSet` sentinel to distinguish "do not change" from explicit clear.

The house law is conditional — AGENTS.md's current wording, quoted verbatim:
"Nullable fields pair a `bool $XSet` sentinel only where null and unset are observably different to a caller; where null is itself the meaning (inherit / persistent / none) no sentinel is added and an explicit paired bool is fine — `sugar-toast`'s `Alert`/`Toast` (`expiresAt` null beside `bool $persistent`) is the cited exemplar, and there is deliberately no `$XSet` retrofit."
`Node::with()` is exactly the case that proviso covers — null and unset are
observably different for its clearable fields — so every clearable field of
`Node::with()` carries a companion flag (canonical sugar-style `Style`,
trait sugar-core `Concerns\Mutable`):

```php
private function with(
    ?Border $borderStyle = null,
    bool $borderStyleSet = false,
    ...
): self {
    ...
    $borderStyleSet ? $borderStyle : $this->borderStyle,  // set/clear vs keep
}
```

`withBorderStyle(?Border $b)` etc. forward `borderStyle: $b, borderStyleSet: true`,
so an explicit `null` (or `''` title, `[0,0,0,0]` margin) actually clears.

History (2026-06): this lib previously used a `Preserve` class-object sentinel
(before that a `nop(): \stdClass`), but only the public setters passed it —
inside `with()` the fallback `?? $this->x` / `!== ''` / `!== [0,0,0,0]` made an
explicit clear silently no-op while the docblocks and README promised clearing.
The flag-pair form removes that divergence between "argument omitted" and
"argument sent, value equals empty" by construction.
**Source:** audit #4 explicit-clear fix (c092441a28) — date from the git blame
of this file: that commit rewrote the 2026-05-18 `pattern:sentinel-nop` entry
into the flag-pair law; the `Preserve` era the History line recounts is dated
by the entry's own content (2026-06).

### 2026-05-18 — border-and-borderstyle
**Gotcha:** `withBorder(true)` auto-sets rounded border chars if no borderStyle is
set. `withBorder(false)` does NOT clear borderStyle.

The default border style is "rounded" for ergonomics. Callers who want
no border AND no implicit style must use `->withBorder(false)->withBorderStyle(null)`.
**Source:** 6cd243acd2 — date from the git blame of this file; header and
content unchanged since, and still true at the tip (`Node::withBorder()` seeds
`Border::rounded()` on enable and leaves `borderStyle` untouched on disable).

### 2026-05-18 — margin-sugar-panels-specific
**Gotcha:** `withMargin()` is sugar-panels-specific. sugar-style Style does not
carry margin as a first-class concept.

Margin is implemented directly on Node rather than delegated to Style,
preserving the boundary between the layout engine and the styling system.
**Source:** 6cd243acd2 — date from the git blame of this file; landed as
`gotcha:margin-sugar-boxer-specific`, renamed at ecaf1a6406 (2026-10-16).

### 2026-05-24 — lang-facade-base
**Pattern:** Lang class now extends `SugarCraft\Core\I18n\Lang` — `t()` method inherited from base; NAMESPACE and DIR are the only per-lib constants.
**Source:** core i18n refactor (lang-consolidation, f7e39f21e).
**Superseded 2026-11:** the dormant facade and its unread keys were dropped before any caller landed; see README *Internationalization*.

### 2026-05-31 — buffer-diff-boundaries
**Pattern:** The renderer invalidates the diff cache only at the two boundaries it can detect — first paint and viewport size change. Anything else that disturbs the terminal cursor between renders (an external cursor move, a host writing elsewhere) is invisible to the library: the consumer must call `resetPreviousFrame()` after it. Never try to diff across such a boundary.
**Anti-pattern:** Retaining a previousFrame across a window resize or an external cursor move produces a delta against a buffer that no longer maps to the physical terminal state — visual corruption.
**Source:** 2026-05 buffer-diff consumer work (the cursor-move half is consumer advice from a debugging integration, not a library-detected boundary — clarified 2026-11).

### 2026-06-23 — flex-grow-children
**Pattern:** `Node::withFlex(int)` / `withGrow()` add a `flex` weight. In `renderVertical`/`renderHorizontal`, if any child is flex, fixed children take their *natural* size (`totalHeight()`/`totalWidth()`, so borders/padding are reserved) and flex children share the leftover by weight (the last flex child absorbs the integer-rounding remainder so children sum to exactly the content span). With NO flex child, the historical weight-by-`min*` split is untouched (100% back-compat).
**Anti-pattern:** distributing the whole axis by `minHeight`-as-weight — a 3-leaf header/content/status splits ~1/3 each, clipping the content region to a third of the terminal on every screen.
**Footgun fixed alongside:** `Node::with()` defaulted `border` to `true` and passed it positionally, so ANY `with*()` call after `withBorder(false)` silently re-enabled the border. Changed to `?bool $border = null` → `$border ?? $this->border` (preserve unless a `with*` sets it). Required to express a borderless 1-line header/status next to a filling content panel.
**Caveat:** the inter-panel separator (drawn between children when `spacing === 0`) lands on the *last row* of the preceding child — fine for bordered panels (it merges with their border) but it overwrites a borderless 1-row leaf. Use `spacing >= 1`, or bordered panels, when composing tight flex layouts.
**Source:** 2026-06 flex/grow children work.

### 2026-06-23 — ansi-aware-content-placement
**Pattern:** Place leaf content one *visible cell* at a time, where a cell = its leading ANSI escape sequences + one grapheme. Group escapes with the grapheme they style (escapes are zero-width and must not consume a column), advance the cursor by the grapheme's visible width (sugar-core `Util\Width`), and blank the continuation cell of a wide grapheme. Apply the SAME visible-column measure to any truncation (`splitWord`) — never byte/codepoint offsets (`mb_substr`/`preg_split('//u')`).
**Anti-pattern:** Splitting a line per-codepoint and writing each byte into its own cell — every escape byte (`\e`, `[`, `7`, `m`) steals a column, so styled bodies mis-width and clip, and a clipped reverse-video span loses its reset and bleeds color into the border / next row.
**Reset safety:** track SGR open/closed across the placed escapes (skip the params of `38/48;5;n` and `38/48;2;r;g;b` color selectors so a color index of `0` isn't read as a reset) and emit a trailing reset on the last placed cell whenever a span is left open — by an unbalanced source or by width truncation. A redundant reset is harmless; a missing one bleeds.
**Source:** 2026-06 ANSI-aware content placement work.

### 2026-12-21 — container-border-default-flip
**Pattern:** `Node::horizontal()` / `Node::vertical()` construct with `border: false` (sp-S02, sugar-panels-007); the private ctor default stays `true` and `Node::leaf()` keeps it. Containers are scaffolding — a wrapper's own frame around already-bordered children drew a second box nobody asked for, and the measures charged two columns for it. A consumer that wants a wrapper frame calls `withBorder(true)` explicitly (examples/nested.php migrated in the same commit).
**Anti-pattern:** Treating the ctor's `true` as the shipped container polarity — post-flip `Node::vertical()->border` is false while the ctor default reads true; the factory value is the contract.
**Source:** sugar-panels review sp-S02, landed 2026-12-21.
