# SugarCraft Research Index

> Master index of all research findings across the SugarCraft monorepo.
> Each section links to detailed research documents with prioritized recommendations.

---

## Quick Start

To implement an item:

1. Find the feature you want in the index below
2. Click the link to read the full research document
3. Look for the **Priority** and **Effort** columns
4. Check the **Specific Code Patterns** section for implementation guidance

---

## Library Research Documents

### Core Libraries

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **sugar-core** | [research/libraries/sugar-core-research.md](libraries/sugar-core-research.md) | 1. Elm-Style Subscriptions, 2. Screen Stack, 3. Component Composition |
| **sugar-style** | [research/libraries/sugar-style-research.md](libraries/sugar-style-research.md) | 1. Theme class, 2. String color parsing, 3. Layout spacing |
| **sugar-pty** | [research/libraries/sugar-pty-research.md](libraries/sugar-pty-research.md) | 1. openpty() FFI, 2. waitpid() FFI, 3. Raw mode support |
| **sugar-vterm** | [research/libraries/sugar-vterm-research.md](libraries/sugar-vterm-research.md) | 1. DECSTBM margins ✅, 2. Auto-wrap ✅, 3. Subparam parsing ✅ (all landed; survey superseded 2026-11 — lib README is authority) |
| **candy-vcr** | [research/libraries/candy-vcr-research.md](libraries/candy-vcr-research.md) | 1. stats CLI, 2. RegexAssertion, 3. Gzip compression |

### Dashboard & Components

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **sugar-dashboard** | [research/libraries/sugar-dashboard-research.md](libraries/sugar-dashboard-research.md) | 1. Constraint layout, 2. StatefulWidget separation, 3. Reactive props |
| **sugar-widgets** | [research/libraries/sugar-widgets-research.md](libraries/sugar-widgets-research.md) | 1. validate_on timing, 2. restrict regex, 3. Table sorting/filtering |
| **sugar-forms** | [research/libraries/sugar-forms-huh-research.md](libraries/sugar-forms-huh-research.md) | 1. Vim keys, 2. Built-in validators, 3. Enhanced KeyMap |
| **sugar-table** | [research/libraries/sugar-table-research.md](libraries/sugar-table-research.md) | 1. StyleFunc, 2. Flex columns, 3. Viewport virtualization |
| **sugar-charts** | [research/libraries/sugar-charts-research.md](libraries/sugar-charts-research.md) | 1. Nice ticks, 2. Streaming, 3. Area fill |
| **sugar-overlay** | [research/libraries/sugar-overlay-research.md](libraries/sugar-overlay-research.md) | 1. Backdrop, 2. Animation, 3. Border chrome |
| **sugar-flexbox** | [research/libraries/sugar-flexbox-research.md](libraries/sugar-flexbox-research.md) | 1. Viewport, 2. Sticky via FlexBox, 3. Scrollbar |
| **sugar-panels** | [research/libraries/sugar-panels-research.md](libraries/sugar-panels-research.md) | 1. Box styles enum, 2. Text alignment, 3. Box titles |
| **sugar-navstack** | [research/libraries/sugar-navstack-research.md](libraries/sugar-navstack-research.md) | 1. Fix examples, 2. Closable interfaces, 3. Click regions |
| **sugar-cli** | [research/libraries/sugar-cli-research.md](libraries/sugar-cli-research.md) | 1. fang-surface parity inventory, 2. width-never-touches-a-device divergence, 3. two pending-ruling rows (theme capability detection; ASCII-chrome APIs) |
| **MySQL Workbench status & performance dashboard** (candy-sql parity study) | [mysql_workbench_dash.md](mysql_workbench_dash.md) | 1. Performance page metrics, 2. Two-connection cache model, 3. Page lifecycle / event-task model |

### Input & Readline

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **sugar-readline** | [research/libraries/sugar-readline-research.md](libraries/sugar-readline-research.md) | 1. History interface, 2. ↑/↓ navigation, 3. Vi/Emacs mode |
| **sugar-datepicker** | [research/libraries/sugar-datepicker-research.md](libraries/sugar-datepicker-research.md) | 1. Date range, 2. Focus nav, 3. Event store |
| **sugar-toast** | [research/libraries/sugar-toast-research.md](libraries/sugar-toast-research.md) | 1. ESC dismiss, 2. Stack fix, 3. Progress toasts |
| **candy-ansi-inspect** | [research/libraries/candy-ansi-inspect-research.md](libraries/candy-ansi-inspect-research.md) | 1. C0/C1 codes, 2. SGR styles, 3. JSON output |

### Shell & Apps

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **candy-scriptui** | [research/libraries/candy-scriptui-research.md](libraries/candy-scriptui-research.md) | 1. Auto-discovery, 2. ValueEnum options, 3. FlagSpec trait |
| **sugar-log** | [research/libraries/sugar-log-research.md](libraries/sugar-log-research.md) | 1. NO_COLOR env, 2. PadLevelText, 3. Level values |
| **sugar-ssh-server** | [research/libraries/sugar-ssh-server-research.md](libraries/sugar-ssh-server-research.md) | SHIPPED 2026-11: 1. Context propagation, 2. Channel events, 3. Session metadata (+ auth trio, subsystem, async) — see the doc's Status correction |
| **candy-ssh-launcher** | [research/libraries/candy-ssh-launcher-research.md](libraries/candy-ssh-launcher-research.md) | 1. proxy_jump, 2. SSH config import, 3. Identity files |
| **sugar-quickpick** | [research/libraries/sugar-quickpick-research.md](libraries/sugar-quickpick-research.md) | 1. Item interface, 2. Filter injection, 3. Persistent history |
| **candy-sql** | [research/apps/candy-sql-research.md](apps/candy-sql-research.md) | APP — moved out of libraries/ 2026-11; re-derived from code 2026-11-14; open gaps: DDL viewing, total row counts, external editor, undo/redo; star rows frozen at 2026-05 |

### Rendering & Media

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **candy-mdview** | [research/libraries/candy-mdview-research.md](libraries/candy-mdview-research.md) | 1. Pygments highlighting, 2. Enhanced themes, 3. File watching |
| **candy-codeshot** | [research/libraries/candy-codeshot-research.md](libraries/candy-codeshot-research.md) | 1. Bg colors, 2. Lang detection, 3. VS Code themes |
| **sugar-image** | [research/libraries/sugar-image-research.md](libraries/sugar-image-research.md) | 1. WezTerm fix, 2. Image deletion, 3. Quarter-block |
| **sugar-mouse** | [research/libraries/sugar-mouse-zones-research.md](libraries/sugar-mouse-zones-research.md) | 1. Hover tracking, 2. Drag detection, 3. Click count |
| **sugar-colorprofile** | [research/libraries/sugar-colorprofile-research.md](libraries/sugar-colorprofile-research.md) | 1. CLICOLOR, 2. Terminfo Tc, 3. tmux handling |
| **sugar-metrics** | [research/libraries/sugar-metrics-research.md](libraries/sugar-metrics-research.md) | 1. Histogram buckets, 2. Metric describe, 3. UpDownCounter |

### Games & Fun

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **candy-tetris** | [research/libraries/candy-tetris-research.md](libraries/candy-tetris-research.md) | 1. Full SRS, 2. T-Spin detection, 3. B2B bonus |
| **candy-minesweeper** | [research/libraries/candy-minesweeper-research.md](libraries/candy-minesweeper-research.md) | 1. Chord clicks, 2. Win detection, 3. Timer precision |
| **sugar-spring** | [research/libraries/sugar-spring-research.md](libraries/sugar-spring-research.md) | 1. SpringConfig presets, 2. CubicBezier, 3. SpringChain |
| **candy-flappy** | [research/libraries/candy-flappy-research.md](libraries/candy-flappy-research.md) | 1. Bird rotation, 2. Collision tests, 3. Variable gap |
| **sugar-animation** | [research/libraries/sugar-animation-research.md](libraries/sugar-animation-research.md) | 1. imagecreatefromstring, 2. Frame timing, 3. Floyd-Steinberg |

### Utilities

| Library | Research Doc | Top Priority Items |
|---------|--------------|-------------------|
| **candy-kv** | [research/libraries/candy-kv-research.md](libraries/candy-kv-research.md) | 1. JSON export, 2. Levenshtein, 3. TTL |
| **candy-git** | [research/libraries/candy-git-research.md](libraries/candy-git-research.md) | 1. Context help, 2. Branch ops, 3. Diff panel |
| **candy-code** | [research/libraries/candy-code-research.md](libraries/candy-code-research.md) | 1. Session persistence, 2. Streaming UI, 3. Context compaction |
| **candy-mail** | [research/libraries/candy-mail-research.md](libraries/candy-mail-research.md) | 1. TUI infra, 2. Vim keys, 3. Mastodon API |
| **sugar-treelist** | [research/libraries/sugar-treelist-research.md](libraries/sugar-treelist-research.md) | 1. FilterFunc interface, 2. FuzzyMatch, 3. Match indices |
| **super-candy** | [research/libraries/super-candy-research.md](libraries/super-candy-research.md) | 1. Copy/move, 2. Bookmarks, 3. Preview |
| **candy-git-server** | [research/libraries/candy-git-server-research.md](libraries/candy-git-server-research.md) | 1. Interactive TUI, 2. Repo browser, 3. git:// relay past the advertisement (HTTP shipped) |
| **candy-starter** | [research/libraries/candy-starter-research.md](libraries/candy-starter-research.md) | 1. editorconfig, 2. CI workflow, 3. configure.php |
| **candy-codetime** | [research/libraries/candy-codetime-research.md](libraries/candy-codetime-research.md) | 1. CSV export, 2. Tags, 3. Gaps detection |

---

## Top 20 Quick Wins (Low Effort, High Impact)

| # | Library | Feature | Effort | Research Link |
|---|---------|---------|--------|---------------|
| 1 | sugar-log | NO_COLOR env support | 1-2h | [link](libraries/sugar-log-research.md) |
| 2 | sugar-log | PadLevelText | 1h | [link](libraries/sugar-log-research.md) |
| 3 | sugar-colorprofile | CLICOLOR env support | 2-4h | [link](libraries/sugar-colorprofile-research.md) |
| 4 | sugar-toast | ESC dismiss | 1h | [link](libraries/sugar-toast-research.md) |
| 5 | sugar-toast | Stack offset fix | 1h | [link](libraries/sugar-toast-research.md) |
| 6 | candy-ansi-inspect | SGR underline styles | 1h | [link](libraries/candy-ansi-inspect-research.md) |
| 7 | candy-ansi-inspect | C0/C1 codes | 1-2h | [link](libraries/candy-ansi-inspect-research.md) |
| 8 | sugar-quickpick | Item interface | 2-3h | [link](libraries/sugar-quickpick-research.md) |
| 9 | sugar-navstack | Fix examples | 1h | [link](libraries/sugar-navstack-research.md) |
| 10 | sugar-navstack | Separator escaping | 1h | [link](libraries/sugar-navstack-research.md) |
| 11 | candy-codeshot | Background colors | 2h | [link](libraries/candy-codeshot-research.md) |
| 12 | candy-codeshot | Ligature flag | 1h | [link](libraries/candy-codeshot-research.md) |
| 13 | sugar-image | WezTerm detection fix | 0.5h | [link](libraries/sugar-image-research.md) |
| 14 | sugar-vterm | DECSTBM margins ✅ landed | 2-3h | [link](libraries/sugar-vterm-research.md) |
| 15 | sugar-vterm | Auto-wrap DECAWM ✅ landed | 2h | [link](libraries/sugar-vterm-research.md) |
| 16 | candy-kv | CSV/JSON export | 1-2h | [link](libraries/candy-kv-research.md) |
| 17 | candy-kv | Levenshtein suggestions | 1h | [link](libraries/candy-kv-research.md) |
| 18 | sugar-animation | imagecreatefromstring | 1-2h | [link](libraries/sugar-animation-research.md) |
| 19 | sugar-animation | Per-frame timing | 3-4h | [link](libraries/sugar-animation-research.md) |
| 20 | sugar-mines | Chord clicks | 2-3h | [link](libraries/candy-minesweeper-research.md) |

---

## Feature Categories

### Layout & Compositing

- **sugar-dashboard**: Constraint layout, StatefulWidget separation
- **sugar-overlay**: Backdrop, animation, overlay stacking
- **sugar-panels**: Multiple box styles, text alignment, titles
- **sugar-flexbox**: Viewport component, sticky positioning

### Data Visualization

- **sugar-charts**: Nice ticks, streaming, area fills
- **sugar-table**: StyleFunc, flex columns, virtualization
- **sugar-toast**: Progress toasts, max concurrent

### Input & Forms

- **sugar-forms**: Built-in validators, vim keys, fuzzy suggestions
- **sugar-readline**: History persistence, auto-suggest, vi mode
- **sugar-widgets**: validate_on timing, restrict regex, table sorting
- **sugar-datepicker**: Date range picker, event store, localization

### Terminal Capabilities

- **sugar-vterm**: Scrollback buffer, subparam parsing, cursor shapes
- **sugar-pty**: openpty FFI, waitpid FFI, raw mode
- **sugar-mouse**: Hover tracking, drag detection, click count
- **sugar-colorprofile**: CLICOLOR, terminfo Tc, color space handling

### App-Level

- **candy-scriptui**: Auto-discovery, ValueEnum, FlagSpec trait
- **candy-git**: Diff panel, branch ops, context help
- **candy-code**: Session persistence, streaming UI, context compaction
- **super-candy**: Copy/move, bookmarks, preview

### Games

- **candy-tetris**: Full SRS, T-Spin detection, B2B bonus
- **candy-minesweeper**: Chord clicks, improved win detection
- **sugar-spring**: SpringConfig presets, CubicBezier, SpringChain
- **candy-flappy**: Bird rotation, collision tests

---

## How to Use This Document

1. **Browse by Category**: Find the category that matches your interest
2. **Check Quick Wins**: Low effort items at the top of this doc
3. **Read Full Research**: Click any link to see detailed analysis
4. **Implement**: Each research doc has specific code patterns and effort estimates

---

*Last updated: 2026-05-13*
*Generated by: OpenCode researcher subagents*
