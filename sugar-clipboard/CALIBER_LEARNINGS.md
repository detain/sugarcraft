# sugar-clipboard — Caliber Learnings

## Accumulated Learnings

- **The class-string 'casts' trap**: `(Closure)`/`(Terminator)` as value casts are illegal PHP; rely on typed constructor params for fail-fast and pass raw values through `copyWith`.
- **`\A...\z`, not `^...$`** for wire grammars: the `$` anchor admits a trailing newline, so a selection like `"c\n"` would smuggle a line break into an escape sequence (`Selection::GRAMMAR`).
- **base64 payload is structurally control-safe**: OSC 52 payloads never need `Ansi::stripOscControlBytes`-style sweeps — the alphabet excludes every control byte by construction. The thing to validate is the *selection* field (a `;?`/BEL forgery rides raw between delimiters; sugar-core-060).
- **Capability detection precedence**: explicit override → not-a-terminal (never paint escapes into a pipe) → hard refusals (`TERM=dumb`, `TERM_PROGRAM=Apple_Terminal`) → multiplexer conditional (tmux's default `set-clipboard=external` swallows app OSC 52; the `load-buffer` chain is the credible route) → allowlisted TERM_PROGRAM/TERM → xterm conditional (`allowWindowOps` default off). `TERM_PROGRAM` beats `TERM` everywhere on macOS.
- **Belt law for copy** (inherited from candy-code): a native-tool failure must not swallow the OSC 52 leg, and the OSC 52 leg's ceilings must not clip the tool leg. `Chain` receives the full original text; only the escape sequence carries the clipped copy.
- **xclip/wl-copy daemonize** — sending their stdout/stderr to pipes makes the bounded deadline wait on a daemon that never exits. Null device files at launch, one `proc_close` on every path, argv arrays (no shell), escalation driven by timeout only (a fast nonzero exit needs no kill).
- **`stream_select` says ready, `fwrite` says how much**: short writes are normal non-blocking behavior; judge progress on the byte count, never re-loop on select alone (busy-spin) or on select==0 (lost bytes).
- **Zero-dep posture is load-bearing**: sugar-core's clipboard util is planned to delegate *here*, so this lib must not depend on sugar-core (cycle). Locator/BoundedShutdown/Ansi shapes are re-implemented self-contained; the duplicated originals are the migration seams enumerated in README's seam census.
- **PHP 8 `proc_open` pipes are always blocking**: `stream_set_blocking(false)` is not redundant for long pastes or throttled readers — keep it.
- **Private constructor + static `new()` everywhere** (house factory rule): tests must call `Foo::new(...)`, never `new Foo(...)`; all five value/IO types here enforce it. (`Paste` is the one static-matrix exception — no instances by construction.)
- **Image-paste is a PLAN, not a spawn**: `pngpaste` names the destination as an argument while `wl-paste`/`xclip` write the image to stdout — two handoff shapes, so no uniform runner exists (unlike the copy chain's single stdin handoff); the caller keeps the spawn, the destination fd, and the scrubbed env (candy-code `Support/ClipboardImage`). The absences are pinned by the suite: no tmux arm (buffers carry text, never images) and no Windows arm (a PNG read needs inline C# — a shell, forbidden by the argv-only law). Arms stack rather than exclude, chain parity.

