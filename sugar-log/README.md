<img src=".assets/icon.png" alt="sugar-log" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-log)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-log)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-log?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-log)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarLog

> Formerly published as `sugarcraft/candy-log` (renamed 2026-10). <!-- @rename-keep -->

sugar-log is a minimal, colorful leveled logging library for PHP 8.3+.

## Features

- **Leveled logging** — `Debug`, `Info`, `Warn`, `Error`, `Fatal` levels
- **Colorful output when the terminal supports it** — see [Styling](#styling) for the exact rules
- **Multiple formatters** — `TextFormatter` (default), `JsonFormatter`, `LogfmtFormatter`
- **Structured key/value pairs** — pass arbitrary context with every log call
- **Sub-loggers** — `with([...])` creates a child logger with persistent fields (a channel analogue: give each subsystem its own `withPrefix()`/`with()` child)
- **Per-field styling** — the `Styles` instance property `values` maps individual field names to their styles; `keys` styles the generic key and value roles
- **Threshold-friendly levels** — integer values (-4/0/4/8/12, charmbracelet/log-aligned deltas — not RFC 5424 severities) for easy threshold filtering
- **stdlog adapter** — `StandardLogAdapter` offers a Go-style call pattern (`print()`/`printLn()`/`fatal()`/`panic()`) over a sugar-log logger — a shape, not an interface: it implements no external contract (see [Stdlog adapter](#stdlog-adapter))
- **PSR-3 bridge** — `PsrBridge` implements `Psr\Log\LoggerInterface`; the eight severity methods never throw (a failed write lands as an internal notice, not an exception), while `log()` rejects unknown level strings by throwing an `InvalidArgumentException`, as PSR-3 itself prescribes
- **Record integrity** — colliding context keys are namespaced (`ctx_`), logfmt values escape `\` and `"`, control bytes are neutralized (see [Record integrity](#record-integrity))
- **Error-stream routing** — optional second stream for severe records (threshold defaults to `Error`) while keeping all other output on `STDOUT`
- **Hook system** — register callbacks per log level via `HookRegistry::onLevel()` — fired via `PsrBridge` (direct `Logger` calls never dispatch hooks)
- **Configurable log parts ordering** — `PartsOrder` DTO controls which parts appear and in what sequence
- **Read side** — `LogReader` tails a JSON, logfmt or text log from its end without loading the file, and `LogFilter` keeps records by level and field (see [Reading logs](#reading-logs)); `LogViewer` is a TEA model that shows them and follows the file through Cmd ticks (see [Viewing logs](#viewing-logs))

## Install

```bash
composer require sugarcraft/sugar-log
```

> **Stability:** this package requires its `sugarcraft/` siblings at
> `dev-master`. A Composer project left on the default `stable` minimum-stability
> cannot resolve them — add `"minimum-stability": "dev", "prefer-stable": true`
> to the consuming root (or pin the released `sugarcraft/*` tags once cut). The
> monorepo publishes all libs together, so sibling versions always line up.

## Quick start

```php
use SugarCraft\Log\Logger;
use SugarCraft\Log\Level;

$log = Logger::new(level: Level::Debug); // default threshold is Info; Debug must be opted into with level: Level::Debug
$log->debug('preheat cycle', ['stage' => 1]);
$log->info('Starting oven', ['degree' => 375]);
$log->warn('Almost ready', ['batch' => 2]);
$log->error('Temperature too low', ['err' => 'underheated']);
```

Every `Logger` constructor call also takes `formatter:`/`stream:`/`prefix:` — see [Output and streams](#output-and-streams). `err` has a dedicated helper: `withError()` writes the same shape from a string (as-is) or a `Throwable` (rendered `Class: message`). Stored as a persistent field, it can still be overridden by the per-record context.

## Levels

Levels carry charmbracelet/log-aligned integer deltas, from Debug at -4
through Fatal at 12. They are deliberately *not* RFC 5424 severities, so use
`->value` for threshold comparisons. A record is emitted when its level value is at or
above the logger's `minLevel` (default `Info`, hence the `Debug` opt-in
above). The two methods that bypass the filter are `print()` and its
formatted sibling `printf()`. A PSR-3 severity string (from env, config, or
the wire) maps onto this ladder via `Level::fromPsrString()`, which returns
`null` for unknown strings:

```php
use SugarCraft\Log\Level;
use SugarCraft\Log\Logger;

Level::Debug->value; // -4
Level::Info->value;  //  0
Level::Warn->value;  //  4
Level::Error->value; //  8
Level::Fatal->value; // 12

$log = Logger::new(); // threshold: Info
$log->info('info message');
$log->warn('warn message');
$log->error('error message');

try {
    $log->fatal('fatal message'); // writes the line, then throws RuntimeException
} catch (RuntimeException) {
    // the port's stop-signal: Go's log.Fatal would exit(1) right here
}

$log->print('always prints'); // bypasses the level filter — the label still renders
```

## Formatted helpers

Every level method has a `sprintf`-style sibling — `debugf()`, `infof()`,
`warnf()`, `errorf()`, `fatalf()`, plus `printf()` for the always-print
method — all sharing the shape `(string $format, mixed $context = [], mixed ...$args)`:

```php
use SugarCraft\Log\Logger;

$log = Logger::new();
$log->infof('batch %d done', 4);                      // scalar second arg = first sprintf arg
$log->infof('%d of %d loaves', ['oven' => 1], 7, 8);  // array second arg = context fields
```

The second parameter is `mixed` on purpose: an array there is the record's
context fields (the shape every unformatted method takes); anything else is
the first `sprintf` argument — so `infof('count %d', 7)` formats the way the
name promises instead of throwing `TypeError`. For context alongside real
arguments, pass the array second and the arguments after it (second line
above).

The five level-bound helpers consult `enabled($level)` *before* running
`sprintf`, so a call the level filter would drop pays neither the formatting
cost nor the side effects of building its arguments (a `__toString()` never
gets invoked). `enabled(Level $level)` returns whether a level passes the
current `minLevel`. `printf()` skips the guard exactly like
`print()` — it always renders — but still accepts the same `mixed` second
parameter.

## Static facade

`Log` is a process-shared facade over one lazily-created default `Logger` — the
package-level function style of charmbracelet/log:

```php
use SugarCraft\Log\Log;

Log::info('baking started', ['temp' => 375]);
Log::warn('timer almost up');
Log::error('power cut');
// The shared logger's threshold is Info, so Log::debug('...') is dropped
// until you lower it — install a child logger with the new threshold:
// Log::withMinLevel(Level::Debug);

try {
    Log::fatal('out of flour'); // writes, then throws RuntimeException
} catch (RuntimeException) {
    // handle, or exit deliberately — this is where Go's Fatal would stop
}

$fh = fopen('php://stderr', 'w');
Log::withOutput($fh); // install a child on the facade
// The swapped-in destination is process-lifetime state — the shared logger
// keeps $fh until it is re-pointed, so closing the handle here would leave
// every later Log:: call writing to a dead resource. Tear down by re-pointing
// first, then close:
// Log::withOutput(STDERR);
// fclose($fh);
```

Replace the shared logger wholesale with `Log::setLogger(Logger::new(...))`, and
`Log::reset()` returns to the lazily-created default.

The five severity helpers have formatted twins — `Log::debugf()`,
`Log::infof()`, `Log::warnf()`, `Log::errorf()`, `Log::fatalf()` — with the
same sprintf semantics as the `Logger` `*f()` helpers (`fatalf` writes the
line, then throws). `Log::print()` is the always-emitting helper the threshold
never drops: it writes an `Info` record bypassing the min-level filter,
mirroring `Logger::print()` — and there is deliberately no `Log::printf()`
twin. `Log::withMinLevel()` and `Log::withOutput()` are the one-call facade
forms of `Log::setLogger(Log::logger()->with…())`: each installs the
derived child on the facade and returns it. `Log::installPanicHandler()` is undone by
`Log::removePanicHandler()`, which restores whatever exception handling
existed before the first install.

## Structured fields

```php
use SugarCraft\Log\Logger;

$log = Logger::new();
$log->info('Baking cookies', [
    'flour' => '2 cups',
    'butter' => true,
    'temp' => 375,
]);

// Child logger with persistent fields
$baker = $log->with(['user' => 'chef', 'session' => 'am']);
$baker->info('Batch started'); // also has user + session
```

## Configuration mutators

Knobs come in up to two forms: `with*()` returns a modified **clone**
(the original is untouched — safe to derive shared loggers from it), while
`set*()` mutates the instance in place. Where both exist, they apply identical
validation.

| Knob | Clone | In place |
|---|---|---|
| Persistent fields | `with(array $fields)` | — |
| Prefix | `withPrefix(string)` | — |
| Formatter | `withFormatter(Formatter)` | — |
| Minimum level | `withMinLevel(Level)` | — |
| Parts order | `withPartsOrder(PartsOrder)` | — |
| Output stream | `withOutput(mixed)` | — |
| Time format | `withTimeFormat(?string)` | — |
| Error stream | `withErrorStream(mixed, ?Level)` | — |
| Timestamps | — | `setReportTimestamp(bool)` |
| Caller info | — | `setReportCaller(bool)` |
| Styles | `withStyles(Styles)` | `setStyles(Styles)` |
| Rotation | `withRotation(Rotator)` | `setRotation(Rotator)` |

Most knobs have one form each, the clone form: there is no
`setFormatter()` or `setMinLevel()`, and since 2026-12-10 the
in-place `setPrefix()`, `setPartsOrder()`, `setOutput()`, `setErrorStream()`
and `setTimeFormat()` twins are removed too. The remaining in-place setters —
`setReportTimestamp()`, `setReportCaller()`, `setStyles()` and `setRotation()`
— cover process-level reporting knobs. Rotation and Styles are the two knobs
that keep both forms: `withRotation()` and `withStyles()` are their clone
forms, and `setRotation()` installs a policy on a logger already shared by
reference. To change a
clone-only option on a logger that is already shared, install the child — on
the facade the one-call `Log::withMinLevel(Level::Debug)` does exactly that.

When `withFormatter()` receives a plain `TextFormatter`, the
logger's timestamp/caller settings are carried over to the adopted formatter
(other formatter types are taken as-is).

## Formatters

```php
use SugarCraft\Log\Formatter\TextFormatter;
use SugarCraft\Log\Formatter\JsonFormatter;
use SugarCraft\Log\Formatter\LogfmtFormatter;
use SugarCraft\Log\Logger;

$log = Logger::new(formatter: new JsonFormatter());   // structured output
$log = Logger::new(formatter: new LogfmtFormatter()); // logfmt key=value
$log = Logger::new(formatter: new TextFormatter());   // human line (the default)
```

`JsonFormatter` and `LogfmtFormatter` take an optional second constructor
argument, `$timeFormat` — a `DateTime` format string; it defaults to
`DateTimeInterface::ATOM` because machine parsers pin timestamps to that
shape, so change it deliberately, not casually. A `TextFormatter` line's
timestamp defaults to `Y/m/d H:i:s` — full date, then time, where upstream's
default is `time.Kitchen` (the sample output below shows that default).
Changes that apply mid-process exist too: `withTimeFormat()` (the only form
since 2026-12-10) re-seeds a live `TextFormatter` through its non-mutating
setter (class and every other option preserved); `Json`/`Logfmt` keep the format they resolved at
construction. Inside a **text** line,
array context values render as `[a b c]`: elements joined positionally,
associative keys not shown — use JSON or logfmt when key names matter.

### Writing a formatter

`Formatter` is a single method — `format(Level, string, array, DateTimeImmutable, ?string $caller, ?string $prefix): string` — and you own the entire rendered line: label, layout, escaping and terminator. Three rules are safety-critical:

- The terminator must be a **bare `\n`** — `Logger::emit()` writes your bytes untouched, so `PHP_EOL` would bake CRLF into shared logs (the interface docblock carries the same contract).
- Fold context keys through `RecordKeys::claim()`, which namespaces reserved names, empty keys and repeats to a `ctx_…` name.
- The `PartsOrder` honor contract applies to `TextFormatter` only — a custom formatter's part order is whatever `format()` emits.

```php
use SugarCraft\Log\Formatter;
use SugarCraft\Log\Formatter\RecordKeys;
use SugarCraft\Log\Level;
use SugarCraft\Log\Logger;

final class ClockFormatter implements Formatter
{
    public function format(Level $level, string $message, array $context, \DateTimeImmutable $time, ?string $caller, ?string $prefix): string
    {
        $used = [];
        $pairs = [];
        foreach ($context as $key => $value) {
            $pairs[] = RecordKeys::claim((string) $key, $used) . '=' . $value;
        }

        return $time->format('H:i:s') . ' ' . $level->name . ' ' . $message
            . ($pairs === [] ? '' : ' ' . implode(' ', $pairs)) . "\n";
    }
}

$log = Logger::new(formatter: new ClockFormatter());
$log->info('oven ready', ['temperature' => 180]);
```

## Styling

Styles are applied only when the destination can render them, and two
different layers decide that — they read different variables:

- **Construction (once, per logger/formatter):** `Probe::colorProfile()` from
  `sugar-colorprofile` evaluates the detection chain — `CLICOLOR_FORCE` and
  `FORCE_COLOR` each outrank `NO_COLOR` there — to pick the styled or plain
  default. Changing the environment afterwards does not re-probe an existing
  logger.
- **Per write (the destination gate):** `ColorGate` looks at exactly two
  things: `CLICOLOR_FORCE` (any non-empty value other than `0`, such as `1` or `true`; unset, empty or `0` is ignored)
  and whether the stream is a TTY. It never reads `NO_COLOR` or
  `FORCE_COLOR` — plain bytes reach files and pipes by design, and a TTY user
  who exports `NO_COLOR` after construction does not get plain output per write.

In short: `NO_COLOR` is honored at construction (and at panic-handler
install, which re-probes), never inside the per-write gate. A standalone
`new TextFormatter(useColors: true)` still emits SGR (ANSI color escape) by
contract — the gate lives in the `Logger`, not in the formatter.

Override level styles via `Logger::setStyles()` (read the current set with
`Logger::styles()`):

> **Style ownership:** a logger built without styles owns an independent
> snapshot, so mutating `Logger::styles()` changes that logger only. The
> process-wide `Styles::shared()` singleton is opt-in: explicitly installed
> via `setStyles(Styles::shared())`, it couples every logger sharing it. To
> stay private anyway, pick one of three sources and install it with
> `setStyles()`:
>
> 1. Build a fresh `Styles`.
> 2. Start from `Styles::snapshot()` — a private copy (mutable arrays fresh,
>    `Style` value-objects shared) safe to edit without touching the process
>    default.
> 3. Hand a `Styles` to the formatter instead of the logger.

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Log\Level;
use SugarCraft\Log\Logger;
use SugarCraft\Log\Styles;
use SugarCraft\Style\Style;

$log = Logger::new();
$styles = new Styles();
$styles->levels[Level::Error->value] = Style::new()->foreground(Color::parse('red'))->bold();
$log->setStyles($styles);
```

### Per-field styles

`Styles::keys` maps the log parts (`time`, `level`, `prefix`, `caller`,
`message`) and the field-pair roles (`key`, `value`) to individual `Style`
objects. Part roles ship as do-nothing styles (raw bytes, no SGR); the
formatter falls back to the matching property (`$timestamp`, `$prefix`,
`$caller`, `$message`) or the level color map when a part style is unset:

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Log\Logger;
use SugarCraft\Log\Styles;
use SugarCraft\Style\Style;

$log = Logger::new();
$styles = new Styles();
$styles->keys['time']    = Style::new()->foreground(Color::parse('cyan'));
$styles->keys['level']   = Style::new()->foreground(Color::parse('magenta')); // wins over the level map
$styles->keys['message'] = Style::new()->italic();
$styles->keys['value']   = Style::new()->foreground(Color::parse('green'));   // splits k=v into segments
$styles->values['batch'] = Style::new()->foreground(Color::parse('magenta')); // per-field override
$log->setStyles($styles);
```

### High-contrast environments

This port's level palette deliberately diverges from charmbracelet/log —
expect a silent visual break when migrating charm setups. The shipped
defaults retune the five levels for terminal legibility:

| Level | Upstream | Here |
|---|---|---|
| Debug | purple-63 | bright-black-8 |
| Info | green-86 | blue-4 |
| Warn | yellow-192 | yellow-3 |
| Error | red-204 | bold-red-1 |
| Fatal | magenta-134 | white-on-bold-red-7 |

The same defaults put `Debug`, the caller tag and generic keys on bright-black
— roughly 2.5–3:1 against the default background, marginal for long reading
sessions. Labels always carry text (color is never the only
channel), but where contrast matters, override the roles explicitly:

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Log\Level;
use SugarCraft\Log\Logger;
use SugarCraft\Log\Styles;
use SugarCraft\Style\Style;

$log = Logger::new();
$styles = Styles::snapshot();
$styles->levels[Level::Debug->value] = Style::new()->foreground(Color::parse('white'));
$styles->levels[Level::Info->value]  = Style::new()->foreground(Color::parse('cyan'))->bold(); // pure blue is the other marginal one
$styles->keys['key']                 = Style::new()->foreground(Color::parse('white'));
$styles->caller                      = Style::new()->foreground(Color::parse('white'))->bold();
$log->setStyles($styles);
```

Panic reports are not covered by these styles: the default `PanicFormatter::pretty()`
also paints the backtrace and footer in bright-black (ANSI 8), and no `Styles`
override reaches it. To keep a panic report high-contrast — in practice, ANSI-free —
pass an explicit formatter: `Log::installPanicHandler(PanicFormatter::plain())`. The
`pretty()`/`plain()` factories are the public surface; there is no per-role style knob.

Without a `value` style, each context pair is rendered as one `key=value` run
using `keys['key']`; setting `keys['value']` (or a per-field `values[$key]`)
renders key and value as separate styled segments around a bare `=`.

### Level text alignment

Text lines carry `Level::shortLabel()`'s three-character tokens
(`DBG`/`INF`/`WRN`/`ERR`/`FTL`), which replace upstream's `ToUpper` +
`MaxWidth(4)` clipping of the full level name (2026-12-21).

`Styles::padLevelText($label)` right-pads a level label to 5 characters for
column-aligned log output (the formatter pads the short labels it renders):

```php
use SugarCraft\Log\Styles;

Styles::padLevelText('INF');   // "INF  " — 'INF' plus two pad spaces to width 5
Styles::padLevelText('DEBUG'); // "DEBUG" (already 5 wide, returned unchanged)
```

Set the `padLevelText` property on a `Styles` instance to make
`TextFormatter` apply the padding to every rendered level label:

```php
use SugarCraft\Log\Logger;
use SugarCraft\Log\Styles;

$log = Logger::new();
$styles = new Styles();
$styles->padLevelText = true; // renders "INF  " / "DBG  " instead of "INF" / "DBG"
$log->setStyles($styles);
```

## Output and streams

By default **every level is written to `STDOUT`**. This deliberately deviates
from charmbracelet/log, which writes to `os.Stderr`; the single-stream default
is chosen for pipe-and-file ergonomics (all levels on one stream, severe
records optionally split). Under a web SAPI (php-fpm)
those constants are not defined at all: every STDIO touch resolves lazily to
`php://stdout` / `php://stderr` (never `php://output` — output buffering would
capture the notice channel) and degrades to silence when the stream cannot be
opened, rather than crashing on an undefined constant. Two knobs change where
records go: the destination (`stream:` at construction, `withOutput()` on a
live logger) and the severe-record split (`errorStream:`/`withErrorStream()`):

```php
use SugarCraft\Log\Formatter\TextFormatter;
use SugarCraft\Log\Logger;
use SugarCraft\Log\Level;

// 1. Custom stream — send a logger anywhere (immutable: returns a new Logger)
$log = Logger::new();
// fopen('a') creates the file as 0666 & ~umask — a typical umask of 0022
// leaves world-readable 0644; set umask 0077 (or chmod after) for a 0600 log.
// The mode arithmetic is POSIX: on Windows, log ACLs come from the parent
// directory instead.
$fh  = fopen(sys_get_temp_dir() . '/sugar-log-app.log', 'a');   // or pass the path string directly, below
$log = Logger::new(stream: sys_get_temp_dir() . '/sugar-log-app.log');  // append-mode, self-opened
$out = $log->withOutput($fh);

// 2. Error-stream routing — severe records go to a second stream
$err = fopen('php://stderr', 'w');
$log = Logger::new(errorStream: $err);                              // Error+Fatal → STDERR
$log = Logger::new(errorStream: $err, errorStreamAt: Level::Warn); // Warn and above → STDERR
$one = $log->withErrorStream(null);                                // back to a single stream
```

Either knob also accepts a file path string, which is opened append-mode on
assignment (each assignment opens its own handle); an unopenable path throws
with the path named, and a path that already exists but is not a regular file
(a symlink, FIFO or device) is refused rather than written through.

A path-opened handle is owned by the logger for its lifetime: rotation
reopens it, and nothing else closes it. A rotation attempt that fails
announces itself on STDERR per attempt and never throws.

Routing is decided per record when it is emitted; `Fatal` still throws
`RuntimeException` after writing. Constructor and `withOutput()`/
`withErrorStream()` reject streams that are
neither writable resources nor openable paths with an `InvalidArgumentException`. A record that cannot be written
(closed or unwritable handle) never throws: it is retried once after a flush
and the loss is announced as a sanitized `[sugar-log] log write failed:`
notice on STDERR — including a sanitized single-line copy of the dropped
record itself (control bytes swept, line breaks flattened, but payload text
readable, so a secret carried in a record's message surfaces on STDERR when
its intended destination fails). File streams are buffered by PHP — call
`$log->flush()` before hard-exit paths (SIGKILL, `posix_kill`, `exit()` paths
inside frameworks that intercept fatals) so nothing still in the buffer is
lost.

Write-side contract (2026-12-15, sugar-log-STEP-05): a resource must be opened
writable at assignment (read-mode handles are refused with an
`InvalidArgumentException`), a path string must be absent or a regular file —
symlinks and other non-regular objects are refused rather than written
through, with the same disclosed residual TOCTOU as the read side
(`LogReader::openNoFollow`); a `Rotator` with `keep=0` refuses non-regular
paths instead of truncating through a planted symlink.

## Rotation

A logger that opened its own stream can rotate it by size: rotation triggers
on write size and keeps N generations. The policy is a `Rotator`: a byte
bound plus the number of generations to keep.

```php
use SugarCraft\Log\Logger;
use SugarCraft\Log\Rotator;

// Rotate app.log once it has reached 1 MiB, keeping app.log.1 .. app.log.3.
$log = Logger::new(
    stream: sys_get_temp_dir() . '/app.log',
    rotation: Rotator::new(1024 * 1024, keep: 3),
);
```

The policy can also be installed after construction: `withRotation($rotator)`
returns a child carrying it, and `setRotation($rotator)` installs it in place —
the form to use on a logger already shared by reference.

The bound is checked before each record is written: a file at or past
`maxBytes` is rotated first, so the finished generation may overshoot the
bound by one record and the tripping record lands in the fresh file. The
newest rotated copy is always `path.1`, older ones shift down (`.1` becomes
`.2`, …), and everything past `keep` is dropped. `keep: 0` truncates the file
in place instead of renaming, so no generation is ever kept. Rotation applies
only to streams the Logger opened from a path string — a caller-managed
resource is written untouched, because closing and reopening it would violate
the caller's ownership of the handle. A rotation that fails (unreadable directory, refused
rename) is announced as a `[sugar-log] log rotation failed:` notice on STDERR
and never throws; the file simply keeps growing until it can be rotated.

The readers understand the naming: `LogReader::tail()` reads back through
`.1`, `.2`, … when the current file holds fewer lines than asked, and
`follow()` notices a rename — a cursor whose file is now a generation is
served the rest of that generation plus the current file in one continuous,
non-fresh chunk. `LogTailWindow` and `LogViewer` follow the same rule.

## Record integrity

Untrusted data can never forge or reshape a record:

- **Sanitization** — text reaching `TextFormatter` and `LogfmtFormatter` passes
  through `Sanitize::untrusted()`, stripping ESC-based injection (terminal
  repositioning, hyperlinks, image markers) before anything is written;
  `JsonFormatter` sweeps the same control bytes from message, prefix, caller
  and every context key and value before encoding (json_encode escapes C0
  bytes but passes C1 bytes through verbatim), and substitutes invalid UTF-8
  instead of letting it fail the encode.
- **logfmt escaping** — backslash and double-quote inside values are escaped
  (`\\`, `\"`), newline/CR/tab become `\n`/`\r`/`\t`, and a value is quoted
  whenever it contains whitespace, `=`, `"`, `\`, U+2028, or U+2029.
- **JSON escaping** — `json_encode` escapes U+2028 and U+2029 to `\u2028` and
  `\u2029` even under `JSON_UNESCAPED_UNICODE`, and `JsonFormatter` re-pins
  both byte-wise after a successful encode, so a record carrying a Unicode line
  separator stays one physical line for a `splitlines()`/JS reader. The
  `LogViewer` follows the same rule in its rows: a field value holding a lone
  U+2028 or U+2029 is emitted in quoted form rather than raw.
- **Reserved keys** — context keys colliding with the record envelope
  (`level`, `msg`, `time`, `caller`, `prefix`, `_encode_error`) are renamed
  with a repeated
  `ctx_` prefix in both JSON and logfmt output (`level` → `ctx_level`,
  `ctx_level` → `ctx_ctx_level`). An empty context key namespaces the same way
  (`''` → `ctx_`): decoders never see a bare `=` token or a `""` member.
  Decoded records therefore always carry the
  *real* level, time and message no matter what a context array contains.
- **Hostile shapes** — reference cycles in context terminate at a depth cap
  (`[...]`), non-finite floats become `'INF'`/`'-INF'`/`'NAN'`, a throwing
  `__toString()` is handled (the object reports its class name), and if an
  encode fails anyway the JSON fallback drops only the offending field — the
  envelope and every other entry survive, flagged by `_encode_error`.

## Reading logs

`LogReader::new($path, $format)->tail($n)` returns the last `$n` records as
`LogRecord` values, oldest first (`LogReader::json($path)` and
`LogReader::logfmt($path)` are its named presets; when the file's extension
should pick the format, `LogFormat::inferFromPath($path)` answers `Json` for
`.json`, `Logfmt` for `.logfmt`, and `null` for anything else — a `.log`
extension names no shape — so `LogFormat::inferFromPath($p) ?? LogFormat::Text`
coalesces a default). It reads backwards from the end of the file
in fixed chunks, so tailing a large log costs the lines asked for, not the
file size; `tail($n, $filter)` returns the last `$n` records a `LogFilter`
keeps, reading back as far as it takes to find them. `follow($cursor, $n,
$filter, $limit)` reads on from a `LogCursor`, and one of two arms runs:

- with a valid cursor: the matching records written since it, at most the
  newest `$limit`;
- with no cursor, or when the file was truncated or replaced: the last `$n`
  from the tail.

`$chunk->fresh` says which arm ran. A fresh read answers `tail()`'s records,
so a line still being written comes back torn, exactly as `tail()` returns
it; only a resumed read takes whole lines, and the `LogChunk` it returns
carries the next cursor. What a line becomes depends on the format:

- `LogFormat::Json` and `LogFormat::Logfmt` recover the level, message, time,
  prefix, caller and context fields;
- `LogFormat::Text` keeps the line as the message and lifts only the level.

For the text format, the level decision: what is parsed is the short label
the text formatter writes (`WRN`), with any color stripped first; it is
looked for wherever the writer's `PartsOrder` puts the level part; and when
the logger used a non-default order such as `PartsOrder::messageFirst()`,
pass that same order as the third parameter of `LogReader::new()`, or via
`withPartsOrder()`. Blank lines are not records; a file nobody has written
yet has none; a line the format cannot parse comes back with a null
level and the raw line as its message.

`LogFilter::new()->withMinLevel($level)->withField($key, $value)` keeps the
records meeting every condition. Field values compare by their written form,
so `withField('n', 42)` matches the JSON `42` and the logfmt `"42"` alike.
Reader and filter are immutable: every `with*()` returns a new instance.
`withMaxLineBytes($bytes)` bounds the read against a hostile file: no line is
read as longer than `$bytes` — a longer line comes back as its first bytes.
Unset (the default), one unfinished line costs its full length.

On a platform whose `stat` reports no inode (FAT-family volumes) or no mode
type bits (legacy Windows stat, some network filesystems), a zero reads as
*unknown*, never as *equal* (2026-12-20, sugar-log-STEP-10): `follow()` lets
the fingerprint and size continuity alone vouch for cursor validity, a
zero-inode cursor is never matched to a rotated generation, a zero-bits
`lstat` falls through to the post-open file check instead of refusing the
read, and a `LogTailWindow` whose path exists but cannot be opened announces
a `[sugar-log] log tail unreadable:` notice on STDERR before returning its
`[[], 0]`.

```php
use SugarCraft\Log\Formatter\JsonFormatter;
use SugarCraft\Log\Level;
use SugarCraft\Log\LogFilter;
use SugarCraft\Log\LogFormat;
use SugarCraft\Log\Logger;
use SugarCraft\Log\LogReader;

$path = tempnam(sys_get_temp_dir(), 'sugar-log-');
$log = Logger::new(formatter: new JsonFormatter(), stream: $path);
$log->info('oven on', ['svc' => 'oven']);
$log->warn('oven hot', ['svc' => 'oven', 'temp' => 260]);
$log->error('timer lost', ['svc' => 'timer']);

$records = LogReader::new($path, LogFormat::Json)->tail(50);
$hot = LogFilter::new()->withMinLevel(Level::Warn)->withField('svc', 'oven')->apply($records);

assert(count($hot) === 1 && $hot[0]->message === 'oven hot');
unlink($path);
```

Rotation is understood on the read side too — see [Rotation](#rotation):
`tail()` walks the kept generations (`path.1`, `path.2`, …) back from the
oldest line of the current file when it holds fewer lines than asked, and
`follow()` notices a file renamed to `.1` and serves the rest of that
generation together with the current file as one continuous chunk.
`tailWindow()` is single-file by default; `withGenerations($max)` lets a window
read that comes back short of its count fill the remainder from at most `$max`
rotated generations — the current file first, and `.1` never opened when that
tail already fills the count.

The reader strips a trailing CR before the LF and skips blank and
whitespace-only lines by default (`LineMode::Trimmed`). The raw-line mode,
`withLineMode(LineMode::Raw)`, is the opt-in for a reader that must return
the lines exactly as written: every line keeps its carriage return, and a
whitespace-only line is a record that counts toward `tail()`'s `$n` and
`follow()`'s `$n` and `$limit`, so a log ending in a blank line returns that
line. Only a line with no bytes at all is still skipped. The rest is the same
in both modes: `tail()` returns a final line still missing its newline, a
fresh `follow()` read does the same and only a resumed read leaves it for its
newline, and the read stays bounded by the lines asked for.

```php
use SugarCraft\Log\LineMode;
use SugarCraft\Log\LogReader;

$path = tempnam(sys_get_temp_dir(), 'sugar-log-');
file_put_contents($path, "boot\r\nready\r\n  \n");

$raw = LogReader::new($path)->withLineMode(LineMode::Raw)->tail(2);
$trimmed = LogReader::new($path)->tail(2);

assert($raw[0]->line === "ready\r" && $raw[1]->line === '  ');
assert($trimmed[0]->line === 'boot' && $trimmed[1]->line === 'ready');
unlink($path);
```

The byte-window mode, `tailWindow($n, ByteWindow::new())`, is the opt-in for
a reader that reads back by bytes rather than by lines asked for. Its
contract, per concern:

- **Window semantics.** The reader takes only a window at the end of the
  file: the last 64 KiB first (`ByteWindow::FIRST_BYTES`,
  `withFirstBytes()`), and, while the window does not start at offset 0 or
  just after a newline (`WindowBoundary::LineStart`, `withBoundary()`), a
  window 4 times as long (`ByteWindow::GROWTH`, `withGrowth()`), so the
  window's first line is always whole. With no `withMaxLineBytes()` cap the
  growth has none either: a file with no newline near its end (one very long
  last line) grows the window until it starts after a newline or at offset
  0, so that line, or the whole file, is read. A cap stops the growth one
  first window plus the cap from the end — the farthest back a line no
  longer than the cap can begin — and bytes older than that are not a whole
  line, so the window leaves them out.
- **Result.** `tailWindow()` returns a `WindowTail`: the last `$n` complete
  lines inside the window as records (`->records`), the offset the window
  began at (`->start`), and `->cut()`, which says whether the file holds
  older bytes the window left out. Fewer than `$n` lines may come back;
  when the window was not cut, the whole file was read, and older lines can
  only be in another file, such as a rotated generation.
- **Line mode.** A final line still missing its newline is dropped. The
  reader's `LineMode` applies to the window as it does in `tail()`.
  `tail()` and `follow()` never use the window.
- **Symlink and FIFO policy.** `tailWindow()` checks the path with `lstat`
  and refuses a symlink, even one to a regular file, although `tail()` and
  `follow()` follow it. Every refusal — a symlink, a FIFO, a directory, or
  a regular file that cannot be opened — throws a `RuntimeException` naming
  the path.
- **Missing file.** A path that does not exist is not a refusal: the window
  comes back with no records and start offset 0.

```php
use SugarCraft\Log\ByteWindow;
use SugarCraft\Log\LineMode;
use SugarCraft\Log\LogReader;

$path = tempnam(sys_get_temp_dir(), 'sugar-log-');
file_put_contents($path, "a long first line\nboot\nready\nwrite");

$window = ByteWindow::new()->withFirstBytes(8)->withGrowth(2);
$tail = LogReader::new($path)->withLineMode(LineMode::Raw)->tailWindow(5, $window);

assert(array_map(fn ($r) => $r->line, $tail->records) === ['boot', 'ready']);
assert($tail->start === 18 && $tail->cut());
unlink($path);
```

`LogTailWindow::new($path)->lines($n)` is the raw-line tail for a surface
that passes lines through unparsed: it returns `[$lines, $offset]`, the last `$n`
lines as written and the file's size, read through the same handle. It never
reads more than the last `LogTailWindow::WINDOW_BYTES` (256 KiB; change it
with `withWindowBytes()`), and when the file is longer than the window, the
window's first line is dropped, since it may start before the window. Blank
and whitespace-only lines are lines and count toward `$n` (only the newlines
at the very end of the file are trimmed), a carriage return before a newline
stays on its line, and a path that is missing, unreadable or not a regular
file returns `[[], 0]` rather than throwing. It is immutable like the reader.

```php
use SugarCraft\Log\LogTailWindow;

$path = tempnam(sys_get_temp_dir(), 'sugar-log-');
file_put_contents($path, "boot\n\nready\r\n");

[$lines, $offset] = LogTailWindow::new($path)->lines(2);

assert($lines === ['', "ready\r"] && $offset === filesize($path));
assert(LogTailWindow::new($path . '.absent')->lines(2) === [[], 0]);
unlink($path);
```

## Viewing logs

`LogViewer::new($reader, $filter)` is a sugar-core `Model` that shows the
newest records of a log through a `LogFilter` and follows the file as it
grows. The file is only read inside Cmds: `init()` reads at once and
starts the viewer's single follow chain, a `Cmd::tick` every `withInterval()`
seconds (`tick()`) that reads when the viewer follows and only waits
when it does not. `refresh()` is a one-off read beside the chain and never
starts a second one. Reads go through the filter: the first takes the last
`tailSize` records (set via `withTailSize()`) the filter keeps, scanning back
through the file as far as it takes, so a filter for rare errors finds them
far from the end.
Every later read resumes where the one before stopped and appends every
matching record written since, so a burst within one interval and the lines
written while the viewer was paused all show, repeated identical lines
included. The viewer holds at most `maxRecords` records (10,000 by
default), dropping the oldest. A line still missing its newline waits for it
on every resumed read, though the first read answers it torn as `tail()`
does; a truncated or replaced file, `withReader()`, `withFilter()` and a
failed read all start over from the tail. The filter also applies at render
time, so a stricter `withFilter()` narrows the records already held at once,
and the next read brings back what a looser one keeps.

`f` toggles follow; `withFollow()` does the same in code. Either one drops
the reads already in flight, so a paused viewer takes no late read. The chain
keeps running while paused, so after `withFollow(true)`, or `withReader()` on a
following viewer, it reads again at the next tick with no Cmd from you; issue
`refresh()` to read at once instead (the `f` key does this itself). A paused
viewer reads nothing on a tick, so after `withReader()` it keeps the old file's
records until it resumes or you issue `refresh()`. A failed read keeps the
records, sets `$viewer->error` and keeps following; until a read succeeds,
`view()` gives its bottom row to that error so the frozen records do not pass
for live ones. `view()` renders exactly
`withHeight()` rows: when the records overflow it, the newest
(`withScrollToBottom(false)`: the oldest held), and when they do not, all of
them from the top row with blank rows after. Rows are colored by level
(`withColor()`, `withStyles()`), padded and clipped to `withWidth()` when one
is set. JSON and logfmt records render as `[INF] message key=value`, with
`withShowTimestamps()` and `withShowLevel()` controlling the time and level;
text lines render as written, with escapes and control bytes removed.

```php
use SugarCraft\Log\Formatter\JsonFormatter;
use SugarCraft\Log\Level;
use SugarCraft\Log\LogFilter;
use SugarCraft\Log\LogFormat;
use SugarCraft\Log\Logger;
use SugarCraft\Log\LogReader;
use SugarCraft\Log\LogViewer;

$path = tempnam(sys_get_temp_dir(), 'sugar-log-');
$log = Logger::new(formatter: new JsonFormatter(), stream: $path);
$log->info('oven on');
$log->warn('oven hot', ['temp' => 260]);

$viewer = LogViewer::new(LogReader::new($path, LogFormat::Json))
    ->withFilter(LogFilter::new()->withMinLevel(Level::Warn))
    ->withHeight(1)
    ->withColor(false);

// What a Program does: run the init Cmd and feed its Msg to update().
[$viewer, $tick] = $viewer->update(($viewer->init())());

assert($viewer->view() === '[WRN] oven hot temp=260');
assert($tick !== null); // following: the next read is scheduled
unlink($path);
```

## Panic handlers

```php
use SugarCraft\Log\Log;
use SugarCraft\Log\PanicFormatter;

// Install a panic handler that catches uncaught exceptions and fatal errors,
// restores the terminal from altscreen mode, and prints a panic report —
// styled only when STDERR is a color-capable terminal at install time (or
// CLICOLOR_FORCE is set to any non-empty value other than 0), plain ANSI-free
// text otherwise.
Log::installPanicHandler();

// $showLocals/$redactPaths configure only the formatter chosen by default.
// To force them alongside your own formatter, build them into it — passing
// both throws instead of silently dropping the knobs.
Log::installPanicHandler(PanicFormatter::plain(true, ['/etc/secrets']));

// Restore terminal state manually (exit altscreen, show cursor).
// Called automatically by the panic handler, but safe to call directly.
Log::restoreTerminal();
```

The panic handler catches uncaught exceptions and fatal PHP errors (`E_ERROR`, `E_PARSE`, `E_CORE_ERROR`, `E_COMPILE_ERROR`, `E_USER_ERROR`), restores the terminal to a usable state, and prints a banner with the error class, message, and backtrace. The details:

- **Styling is decided once, at install time,** from whether STDERR is a
  color-capable terminal then (NO_COLOR suppresses it unless CLICOLOR_FORCE
  overrides); it is not re-evaluated per report, so a report captured to a
  file after a TTY install still carries ANSI unless you pass
  `PanicFormatter::plain()` explicitly.
- **All four banner roles** (`title`, `exception`, `backtrace`, `muted`) are
  replaceable per instance with `withTitleStyle()`, `withExceptionStyle()`,
  `withBacktraceStyle()` and `withMutedStyle()`, so the crash report's
  colors can be retuned without subclassing the formatter.
- **The two factory knobs:** both factories take `$showLocals` and
  `$redactPaths` — the latter a list of secret substrings (paths, tokens,
  any literal) replaced with `[redacted]` wherever it can surface — and
  they configure only the formatter chosen by default: combining an
  explicit formatter with non-default knobs throws `InvalidArgumentException`
  rather than silently ignoring the caller's privacy settings.
- **Untrusted messages:** the exception message has its terminal-control
  bytes swept and its newlines flattened, so a message that embeds user
  data can never forge extra report rows and no escape sequences are
  emitted into whatever displays the output.
- **`redactPaths` matching:** substrings are stripped from the message as
  they are from frames and locals under one policy — exact-substring
  matching on raw bytes (case-folded on Windows, where path case carries no
  meaning) before the control sweep, compared against both the configured
  form and its `realpath` when that path resolves, with empty entries
  ignored.
- **Install and report shape:** re-installing replaces the previous
  sugar-log handler instead of stacking; frames render as `?:?` when no
  file/line exists, and the report ends with a neutral footer identifying
  sugar-log for issue filing.
- **`showLocals` scope:** call arguments are dumped only for traces that
  carry them — PHP's engine omits `args` from exception traces, so for
  plain uncaught exceptions there are no locals to show; the knob is live
  for manually injected frame arrays.

## PSR-3 bridge

`PsrBridge` wraps a `Logger` instance and **implements** `Psr\Log\LoggerInterface`: all nine methods (`emergency`, `alert`, `critical`, `error`, `warning`, `notice`, `info`, `debug`, `log`) are real interface methods, so the bridge satisfies a `LoggerInterface` type-hint anywhere a PSR-3 logger is expected. The eight severity methods never throw — a hostile `__toString()` or a formatter that raises is handled and announced as a sanitized notice on STDERR, and the `RuntimeException` that backs `Fatal` is handled silently (its record already went out on the wire, so there is nothing to announce). Nothing propagates into the caller. Only `log()`, which takes the PSR-3 spec's `mixed $level`, may raise: an unrecognized or non-string level is an `InvalidArgumentException`, as PSR-3 itself prescribes for that method:

```php
use SugarCraft\Log\Logger;
use SugarCraft\Log\PsrBridge;
use Psr\Log\LogLevel;

$logger = Logger::new();
$psr = new PsrBridge($logger);

// All PSR-3 methods available
$psr->warning('Something is off', ['detail' => 'temperature rising']);
$psr->log(LogLevel::ERROR, 'Operation failed', ['code' => 500]);
```

Level mapping, in one place: `emergency`/`alert`/`critical` → `Fatal`
(the record carries the `FTL` label and routes to the error stream when one is
installed — the `errorStream` knob on the wrapped `Logger`; by default no error
stream exists and every level is written to STDOUT, see
[Output and streams](#output-and-streams)) — but the bridge swallows the
`RuntimeException` that backs `Fatal` (Go's exit is not portable here);
`error` → `Error`; `warning` → `Warn`; `notice` and `info` →
`Info`; `debug` → `Debug`.

The bridge also fires registered hooks after the write attempt (see
[Hook system](#hook-system)), enabling middleware-style interceptors. A failed
write that was announced as an internal notice still reaches the hooks — they
are part of the observability surface. Records the level filter drops never
fire hooks, and neither do messages whose `__toString()` throws before a
write is attempted. A hook
that throws is handled per-handler the same way — one hostile callback can
never cancel the walk or eat the log line.

## Hook system

The hook system lets you register callbacks that fire whenever a log entry is emitted at or above a given level. Hooks receive the `Level`, PSR-3 level string, message, and context — useful for reacting to a completed write: forwarding, counters, alerts. They run *after* the record is written and receive copies, so a hook can never modify or suppress the record it observes.

> **Note:** Hooks fire **only via `PsrBridge`**: calling `$logger->info()` or any other plain `Logger` method directly never dispatches them. To use hooks, wrap your `Logger` in a `PsrBridge` and call methods on the bridge. A record the bridge's level filter drops is neither written nor dispatched to hooks.

```php
use SugarCraft\Log\Logger;
use SugarCraft\Log\Level;
use SugarCraft\Log\Hook\HookRegistry;
use SugarCraft\Log\PsrBridge;

$logger = Logger::new();
$hooks = new HookRegistry();

// Register a callback for all Warn-and-above entries
$id = $hooks->onLevel(Level::Warn, function (Level $level, string $psrLevel, string $message, array $context) {
    // React to the completed write: dispatch, count, alert — never mutate.
    file_put_contents(sys_get_temp_dir() . '/sugar-log-warn.log', "[{$level->label()}] {$message}\n", FILE_APPEND);
});

// Wire the registry into the bridge — this is how hooks fire
$psr = new PsrBridge($logger, $hooks);
$psr->warning('Something is off'); // the hook above runs after the record lands

// Unregister when done ($id came from onLevel())
$hooks->remove($id);

// The registry can also be fired directly by an integration:
$hooks->fire(Level::Warn, 'warning', 'Something is off', []);
```

`HookRegistry::onLevel(Level, callable)` returns a registration ID. `HookRegistry::fire(Level, string, string, array)` dispatches to all handlers whose minimum level is met, and `remove(int)` unregisters a handler (unknown ids are ignored).

The `Hook` interface is also available for structured implementations:

```php
use SugarCraft\Log\Hook\Hook;
use SugarCraft\Log\Level;

final class MetricsHook implements Hook
{
    public function onLevel(Level $level, string $psrLevel, string $message, array $context): void
    {
        // Ship metrics to your observability platform
    }
}
```

Structured implementations register through `HookRegistry::addHook(Level, Hook): int` — the object-taking twin of `onLevel()`, whose second parameter is a bare `callable` (handing a `MetricsHook` to `onLevel()` is a `TypeError`). Both return a registration id that `remove()` accepts.

## Parts order

`PartsOrder` is a config DTO that controls which log parts appear and in what sequence when formatting. It ships with three named presets:

```php
use SugarCraft\Log\PartsOrder;

// Default: all six parts in canonical order
PartsOrder::new();       // [timestamp, level, prefix, caller, message, fields]

// Syslog-friendly: omits prefix and caller
PartsOrder::syslog();     // [timestamp, level, message, fields]

// Message-first: message comes before level and timestamp
PartsOrder::messageFirst(); // [message, level, timestamp, fields]

// Custom ordering
$order = new PartsOrder([PartsOrder::PART_MESSAGE, PartsOrder::PART_LEVEL, PartsOrder::PART_FIELDS]);

// Query whether a part is included
$order->has(PartsOrder::PART_CALLER); // false for syslog(), true for new()
```

Named part constants: `PART_TIMESTAMP`, `PART_LEVEL`, `PART_PREFIX`, `PART_CALLER`, `PART_MESSAGE`, `PART_FIELDS`.
The constructor rejects unknown or duplicated parts with an `InvalidArgumentException`
naming the offenders — a typoed `'msg'` would otherwise silently delete the
message from every rendered line. `PartsOrder` is honored only by
`TextFormatter`; JSON and logfmt ignore it (a JSON object has no member order,
a logfmt record is fixed-shape).

## Caller information

The normal way to enable caller reporting is `Logger::setReportCaller(true)`
(or the `reportCaller:` constructor argument); the logger then tags every
line it writes:

```php
use SugarCraft\Log\Logger;

$log = Logger::new(reportCaller: true);
$log->info('who called me'); // line carries a <file:line> tag
```

The column itself is computed by `CallerFormatter::find()`, which walks the
call stack (skipping at most 20 frames) and returns `"basename:line"` of the
first frame outside the log package, or `null` when the call site is not
found within that budget:

```php
use SugarCraft\Log\CallerFormatter;

$caller = CallerFormatter::find(); // e.g. "my-script.php:42"
```

## Stdlog adapter

`StandardLogAdapter` mirrors the *shape* of Go's `log.Logger` methods —
`print()`/`printf()`/`printLn()`/`fatal()`/`fatalf()`/`panic()`/`panicf()`,
plus `errorf()` as the twin of `Logger::errorf()` (Go stdlog never had an
Errorf) — over a sugar-log `Logger`. Be honest about the boundary: PHP has
no `*log.Logger` interface and no `net/http`, so the adapter implements **no
contract**; it is a call-pattern bridge (hand it to code written against
that method set):

```php
use SugarCraft\Log\Level;
use SugarCraft\Log\Logger;
use SugarCraft\Log\StandardLogAdapter;

$logger = Logger::new(level: Level::Debug);
$stdlog = new StandardLogAdapter($logger);               // un-forced
$warnlog = new StandardLogAdapter($logger, Level::Warn); // forced above Info
$stdlog->printLn('GET /health');  // lands like Logger::print(): INF label, bypasses the minLevel filter
$stdlog->printf('open %s in %dms', 'db', 12);            // vsprintf, then the print() path
$warnlog->printLn('disk 92% full'); // forced: rides the filter as WRN instead of bypassing
try {
    $stdlog->fatalf('listen %s failed', ':80'); // writes the record, then throws
} catch (RuntimeException) {
    // Go's Fatal would exit(1) here; the port's exit is a catchable throw
}
```

The constructor's second parameter, `$forceLevel`, decides what `print()`
(and `printf()`) does: with none forced — or with `Level::Info` — the write
bypasses the `minLevel` filter exactly like `Logger::print()`; with a level
above `Info` forced, `print()` goes through the filter like any ordinary
call at that level.

Go separates panic (recoverable unwind) from Fatal (`exit(1)`); in this port
the exit *is* a throw, so `fatal()` and `panic()` (and their `*f` twins)
write the same FTL record and throw the same `FatalLoggedException` — a
`RuntimeException` — which is precisely why catch-and-recover works here.

## Sample output

Three formatters, three records, no color (what a file sink or pipe receives):

```text
2026/11/03 07:15:04 WRN bakery <baker.php:88> Almost ready batch=2 oven=convection
{"level":"ERROR","msg":"Temperature too low","time":"2026-11-03T07:15:04+00:00","caller":"oven.php:31","prefix":"bakery","err":"underheated"}
time=2026-11-03T07:15:04+00:00 level=INFO msg="Starting oven" prefix=bakery degree=375
```

## Translations

Thrown messages are translated through `sugar-core`'s `Lang` lookup in `en`
plus 15 locales (exact → base → `en` → raw). The translated family is the
error messages: those thrown by `Logger`, `PsrBridge`, `PartsOrder`,
`LogReader`, `LogTailWindow`, `ByteWindow`, `LogViewer` and `Rotator`
(`logger.invalid_stream`, `logger.unopenable_stream`,
`logger.unwritable_stream`, `logger.unwritable_path`, `psrbridge.not_string`,
`psrbridge.unknown_level`, `parts.unknown`, `parts.duplicate`,
`reader.negative_count`, `reader.unreadable`, `rotator.negative_keep`,
`rotator.non_positive_bytes`, `rotator.rotate_failed`, `viewer.not_positive`,
`window.growth_too_small`), the
`logger.fatal` message, and the `log.fatal_*` fatal error-type names `Log`
renders. Log content — level labels, timestamps, field text — is never
translated. Selection is the **host
application's duty**: sugar-log never changes locale on its own — set it
through `sugar-core`'s i18n entry point at process start, and the routed
messages resolve accordingly.

## License

MIT

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
