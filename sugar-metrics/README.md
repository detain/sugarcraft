<img src=".assets/icon.png" alt="sugar-metrics" width="160" align="right">

# SugarMetrics

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-metrics)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-metrics)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-metrics?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-metrics)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

![showcase](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-metrics/.vhs/showcase.gif)

Lightweight telemetry primitives for SugarCraft / SugarSshServer servers. Seven instrument kinds — counters, gauges, histograms, summaries, up/down counters, async counters and async gauges — with pluggable backends and drop-in middleware for SSH session metrics.

> Formerly published as `sugarcraft/candy-metrics` (renamed 2026-10). <!-- @rename-keep -->

```sh
composer require sugarcraft/sugar-metrics
```

## Requirements

PHP >= 8.3. Three native extensions are enforced *transitively* — this manifest names none of them:
`ext-intl` and `ext-mbstring` arrive via `sugarcraft/sugar-core`, and `ext-ffi` arrives via
`sugarcraft/sugar-ssh-server` → `sugarcraft/sugar-pty` (whose own manifest hard-requires it). Check
them before wiring metrics into a minimal container.

The `sugarcraft/sugar-ssh-server` hard requirement is by design and serves only the optional drop-in `SessionMetrics` middleware — the `Registry`, the instruments and every backend never touch it, so a consumer that skips the middleware autoloads none of its code (nor its transitive crypto/pty stack). That promise is AUTOLOAD-only: Composer's platform checks still *install and enforce* the extensions above (and sugar-ssh-server's own deps) whether or not the middleware is ever used (sugar-metrics-059).

## Concepts

| Primitive        | Behaviour                                                                                                                               |
|------------------|----------------------------------------------------------------------------------------------------------------------------------------|
| Counter          | Monotonic value that accumulates (connect counts, errors). Negative samples are refused.                                               |
| Gauge            | Instantaneous value that replaces on set (queue depth, RSS).                                                                            |
| Histogram        | Distribution of samples (latency, payload size). Negative samples are refused; the Prometheus backend emits 14 cumulative `le` buckets — the 11 classic client_golang boundaries extended with 25/50/100 — plus `+Inf`. |
| Summary        | Quantile family (0.5/0.9/0.99) over a bounded reservoir; negative samples are legal. The Prometheus backend renders `quantile`/`_sum`/`_count` lines; StatsD observations ride the `\|h` token. |
| UpDownCounter    | Synchronous counter that supports positive *and* negative increments — used for values that go up and down (active connections).     |
| AsyncCounter     | Counter backed by a callback; call `sample()` (optionally with per-call tags) whenever you want the current external reading emitted.  |
| AsyncGauge       | Gauge backed by a callback; call `sample($tags)` to emit an instantaneous external reading (memory, queue depth, pool size).          |

A `Registry` is the application-facing facade; it forwards every emit to the configured `Backend`. Backends decide how to persist or forward. In this library a *tag* is a key/value pair attached to an emit; the Prometheus text format calls the same thing a *label* (`PrometheusFileBackend` translates).

## Instrument factory helpers

The registry exposes dedicated factory methods that return instrument objects — useful when an instrument is held for repeated `inc()` / `set()` / `add()` / `observe()` / `sample()` calls. All seven kinds are holdable (sugar-metrics-021; `newSummary` joined the set with BO #26): the sync trio `newCounter` / `newGauge` / `newHistogram` mirror the `newUpDownCounter` shape, and the async pair takes a callback:

```php
$reg = Registry::new($backend);
$hits = $reg->newCounter('http.requests', 'Requests served', ['route' => '/api']);
$hits->inc();          // default step 1.0, static route tag rides
// ... later, from anywhere holding $hits ...
$hits->inc(1, ['status' => '500']);   // per-call tags merge on top
$connCounter = $reg->newUpDownCounter('server.active_connections', 'Active server connections', ['host' => $host]);
$connCounter->add(1);    // connection opened
// ... later ...
$connCounter->add(-1);   // connection closed
```

Factory tags are *static instrument tags*: the `$tags` you pass to a factory ride on **every** `add()` / `observe()` / `sample()` from that instrument, and per-call tags merge on top (per-call wins on conflicts). `sample()` on the async instruments accepts an optional tag array for exactly that merge. The `$help` string is metadata carried by the instrument (`name()` / `help()`), and it auto-plumbs (sugar-metrics-006): the first `inc()` / `set()` / `add()` / `observe()` / `sample()` from an instrument with non-empty help registers a `Descriptor` for that name, so the `# HELP` lines in the Prometheus textfile arrive without a hand-written `register()` call. The skip arms: empty help, and names outside the exposition grammar (`Descriptor`'s constructor checks the RAW name and refuses dots — see *Names on the wire* below), keep help as pure metadata.

Async instruments accept a callback that reads the external value each time you sample it:

```php
$gcCount = $reg->newAsyncCounter('jvm.gc.count', 'JVM garbage collection count', fn() => $jvm->gcCount());
$gcCount->sample();    // invokes the callback and emits the reading now — nothing sweeps automatically
$pool = $reg->newAsyncGauge('db.pool.size', 'Open database connections', fn() => $pdo->poolSize());
$pool->sample(['shard' => 'eu']);    // static + per-call tags merge on this one sample
```

Direct emits for every kind exist too — `$reg->upDownCounter()`, `$reg->asyncCounter()`, `$reg->asyncGauge()` take the value (and tags) inline without an instrument object. All seven direct emits name their numeric parameter `$value` (sugar-metrics-017), so named-arg calls port identically across kinds; `counter()` is the one kind whose `$value` defaults to `1.0` — calling it bare is a +1, mirroring the instrument verb `Counter::inc($by = 1.0)` — while the other six require the number, since no honest default exists for them.

## Names on the wire

Metric names and tag keys are *not* free text on every wire, and the folds differ per backend. The folds run on the *emit path* only — a registered `Descriptor` name must already be in the exposition charset (its constructor refuses dots, see *Descriptor registration*):

- **StatsD** (`StatsdBackend`): the metric name may keep dots (`http.requests` is idiomatic) but colons are flattened to `_` because `:` separates value from type on the wire, and braces `{` `}` fold in names too so a DogStatsD line-prefix dispatch (`_sc{...}` service checks, `_e{...}` events) can never be forged by an attacker-influenced name. Tag keys keep letters/digits/dots/underscores *and all other punctuation the sweep below does not name* — the sweep is a denylist of exactly `:` `|` `,` space, control/DEL, the C1 range and the Unicode line/paragraph separators U+2028/U+2029 (plus `{` `}` at the metric-name position), so `-`, `/`, `@`, `=`, `#` survive raw.
- **Prometheus textfile** (`PrometheusFileBackend`): metric names keep `:` (a legal Prometheus name character) and fold every other illegal rune (including `.`) to `_`; label names never keep `:` — illegal runes become `_`.
- **JSON stream**: names are emitted verbatim inside a JSON string — the encoding itself is the framing.

Because the answer is per-backend, it is askable (sugar-metrics-016): `Registry::exposedName($name)` returns the spelling `$name` reaches *this registry's* backend under, without emitting a sample — `a:b` answers `a:b` over a textfile backend and `a_b` over StatsD, `http.requests` answers `http_requests` there and survives here. Each fold-carrying backend also exposes the fold directly as a public static `wireName()` (`PrometheusFileBackend::wireName()`, `StatsdBackend::wireName()`), and a backend that folds nothing (`InMemory`, `JSON stream`, `Multi`) answers with the name unchanged, because that is its truth. To register a descriptor from a name you emit rather than re-deriving its exposition spelling by hand, use `Descriptor::newFromEmitName()` (see *Descriptor registration*).

Because the name/label folds are many-to-one, `PrometheusFileBackend` refuses silent collisions: two *distinct* raw series that fold onto the same metric name or the same label key throw a `RuntimeException` — at the second write, and at a `remove()` whose own raw never owned that folded key (see Cardinality management) — instead of merging or silently wiping the innocent twin behind your back.

Kind mapping to wire tokens:

| Registry kind    | StatsD                        | Textfile `# TYPE` | JSON `kind`       |
|------------------|-------------------------------|-------------------|-------------------|
| counter          | `\|c`                         | `counter`         | `counter`         |
| gauge            | `\|g`                         | `gauge`           | `gauge`           |
| histogram        | `\|h` (DogStatsD histogram token; etsy-style timers use `\|ms`) | `histogram`       | `histogram`       |
| summary          | `\|h` (StatsD has no summary token; observations ride the histogram verb) | `summary`         | `summary`         |
| upDownCounter    | signed `\|g`                  | `gauge`           | `up_down_counter` |
| asyncCounter     | absolute `\|g`                | `counter`         | `async_counter`   |
| asyncGauge       | `\|g`                         | `gauge`           | `async_gauge`     |

## Cardinality management

Every unique label-value combination is a distinct time series. High-cardinality labels (e.g. `user_id`, `request_id`) can exhaust memory if left unchecked.

The registry tracks per-metric cardinality and, when the limit (default: 10 000, must be ≥ 1 — anything else throws at construction) is exceeded, evicts the **oldest** combination (FIFO) — dropping it from the tracker *and* reclaiming that series from the backend, so a tag flood cannot grow backend memory without bound. Precisely: eviction delegates to the backend's `remove()` — storing backends (`InMemoryBackend`, `PrometheusFileBackend`) genuinely release the series, while `StatsdBackend` and `JsonStreamBackend` have nothing to retract once emitted and their `remove()` is a deliberate no-op, so against a push-only arm eviction bounds only the tracker. `MultiBackend` fans the call out to each child. The cardinality key is built from sorted, backslash-escaped `k=v` pairs (see `Util::tagKey()`), so lookalike tag sets such as `['x' => 'a|y=b']` and `['x' => 'a', 'y' => 'b']` stay distinct series. The tracker bounds *series per metric name*; the set of metric names itself is unbounded — treat untrusted strings as label values, never as metric names. A registry cloned with `withTags()` tracks its own budget independently of its parent.

```php
// Default limit of 10 000 label combinations per metric
$reg = Registry::new($backend);

// Custom limit
$reg = Registry::new($backend, [], 500);

// Inspect current cardinality, and the configured ceiling
$reg->cardinality('http.requests');      // → int
$reg->cardinalityLimit();                // → int (500)

// Free one tracker slot (default tags are merged in first, so you pass
// just the per-emit tags) — the backend series stays on the wire:
$reg->releaseBudget('http.requests', ['route' => '/logout']);

// Erase the series — tracker entry AND (on storing backends) the backend
// value; remove() is the only verb that does this:
$reg->remove('http.requests', ['route' => '/logout']);

// Push the current state to the backend (textfile durability — see below)
$reg->flush();
```

Backends bound their own storage too. `InMemoryBackend` caps histogram samples per series (`maxSamplesPerKey`, default 4 096, reservoir-sampled) and — since this release — total series (`maxSeries`, default 0 = uncapped, oldest dropped FIFO when set). `PrometheusFileBackend` caps series per family (`maxSeriesPerFamily`, default 10 000, oldest dropped FIFO) and refuses a limit below 1. `Backend::clear()` resets a backend's accumulated state; the registry exposes it via `$reg->backend()->clear()`.

## Descriptor registration

The `Descriptor` DTO carries a metric's name, help text, type, and label keys. Register it with the registry so `PrometheusFileBackend` emits the family's `# TYPE` and `# HELP` lines even before the first sample arrives — informational metadata (the textfile format itself accepts sample-only families), handy for spotting declared-but-idle metrics:

```php
use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;

$reg = Registry::new(PrometheusFileBackend::new('/var/lib/app/metrics.prom'));

$reg->register(Descriptor::new(
    name: 'http_request_duration_seconds',
    help: 'HTTP request duration in seconds',
    type: 'histogram',
    labelKeys: ['route', 'status'],
));

$stop = $reg->time('http_request_duration_seconds', ['route' => '/api/foo']);
// … do the work …
$elapsed = $stop();   // emits the duration and returns it (float seconds)
```

The constructor validates its input: a non-empty name matching `[a-zA-Z_:][a-zA-Z0-9_:]*`, non-empty help free of C0 control bytes and DEL, a type in `counter|gauge|histogram|summary|upDownCounter|asyncCounter|asyncGauge`, and non-empty string label keys — violations throw. Because the name is checked RAW, dotted names like `http.request.duration` are refused here even though they are idiomatic on StatsD and legal to *emit* (the backend folds them at write time): register the descriptor from the name you emit with `Descriptor::newFromEmitName('http.request.duration', …)` (sugar-metrics-016), which folds to the exposition spelling `http_request_duration` through the same single implementation `Registry::exposedName()` answers with, then validates the folded bytes through these same doors. Hand-folding is what let a registration and its emissions name different families in silence; note the one case the backend still refuses loudly — an *untagged* `http.request.duration` emit followed by the folded registration (the collision guard keys raw identities per family), so register before the first sample or emit the folded spelling. `register()` is idempotent *only for identical re-registration*: same type **and** same help is a no-op; anything else throws rather than silently picking a winner (per `withTags()` child registries: see the `withTags()` section — children inherit the ledger, so this door guards the whole family). A `summary` descriptor declares the family; when samples exist, the Prometheus textfile backend renders the `quantile`/`_sum`/`_count` lines itself (see `PrometheusFileBackend::summary()`), and a descriptor without samples still emits only the family's `TYPE`/`HELP` lines. The descriptor universe is the seven instrument kinds (sugar-metrics-018), and the exposition maps them onto the four Prometheus wire types: `counter` and `asyncCounter` → TYPE `counter`, `gauge`, `upDownCounter` and `asyncGauge` → TYPE `gauge`, `histogram` → TYPE `histogram`, and `summary` → TYPE `summary` backed by `Registry::summary()`/`newSummary()`.

`time()` records the sample exactly once — a second call to the stop-fn re-reads the clock and returns the then-current elapsed seconds, but records nothing further. Elapsed is measured on the monotonic clock (`hrtime()`), so a system-clock step (NTP correction, manual set) can never drive a negative duration into the histogram — and out of your `finally` arm; the reading is a duration, never a wall-clock timestamp.

## Usage

The two happy paths are one-liners (sugar-metrics-045): `Registry::inMemory()`
for a registry that just accumulates (tests, boot probes), and `Registry::to($target)`
for one that streams newline JSON to a path, a resource, or `php://stderr`
when `$target` is null. Both forward every argument to the explicit
`Registry::new(new InMemoryBackend())` / `Registry::new(new JsonStreamBackend($target))`
shape — use that whenever a non-default backend belongs in the picture:

```php
use SugarCraft\Metrics\Registry;

$reg   = Registry::inMemory();
$audit = Registry::to('/var/log/metrics.json');
```

Full wiring:

```php
use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Backend\StatsdBackend;

$reg = Registry::new(StatsdBackend::new('127.0.0.1', 8125));

$reg->counter('http.requests', 1, ['route' => '/api/foo', 'status' => '200']);
$reg->gauge  ('queue.depth',   42);

$stop = $reg->time('http.duration', ['route' => '/api/foo']);
// … do the work …
$stop();
```

`withTags()` returns a registry that pre-tags every emit:

```php
$req = $reg->withTags(['request_id' => $rid, 'user' => $userId]);
$req->counter('events');   // tagged with request_id + user automatically
```

A child cloned by `withTags()` inherits a *snapshot* of the parent's descriptor ledger, so a clashing re-registration on the child throws like one on the parent would (it no longer silently overwrites the shared family metadata). TYPE/HELP is backend-global regardless: a descriptor registered on any instance takes effect for every instance sharing the backend, so re-registering through a child to make emissions 'see' the metadata is unnecessary — and cross-registry conflicts (two registries over one backend, neither descended from the other) are caught only by the backend fold map, never by the per-instance ledgers.

If `$rid` / `$userId` come from untrusted callers, treat them like any other tag value: the backends sweep them for wire framing, but cardinality-wise every distinct value is a new series — hash or bucket before tagging.

## Backends

### `InMemoryBackend`

Useful for tests and as one arm of a fan-out. Counters add up, gauges hold the last value, histograms keep a bounded reservoir of samples per series (default 4 096). Until the reservoir fills it keeps every sample in arrival order; after that a new sample is accepted with probability cap/n — it replaces slot `j = mt_rand(0, n-1)` only when `j` falls inside the reservoir, so most later samples are discarded outright and the retained set stays a uniform random sample of the whole stream (Algorithm R). Set `maxSeries` to bound the total number of series (FIFO eviction; 0 leaves it uncapped).

**Reading it in tests.** The structured read surface is `snapshot()`: every accumulated series as its own row — `{name, kind, tags, value}` — with the internal storage key decoded back to the faithful name and tags you emitted (byte-exact, even for names carrying `|` or `=`; a histogram row's `value` is the reservoir sum). `histogramSummary(name, tags)` aggregates one series into `{name, tags, count, observed, sum, mean}` or returns `null` when absent. Both examples print through this surface. The raw maps are still exposed for zero-copy access: `counters()`, `gauges()`, `histograms()`, `summaries()`, `upDownCounters()`, `asyncCounters()`, and `asyncGauges()` return the tracked maps keyed by the internal series key — the bare escaped `name` for untagged series, `name|` plus the canonicalized tag key otherwise; splitting those keys by hand re-implements the escaper, which is exactly what `snapshot()` exists to avoid. The per-series accessors take the parts instead: `counterValue(name, tags)`, `upDownCounterValue(name, tags)`, and `asyncCounterValue(name, tags)` report `0.0` for a series that was never recorded, while `gaugeValue(name, tags)` and `asyncGaugeValue(name, tags)` return `null` — a gauge has no meaningful zero, so absent and zero are distinguishable. `histogramValues(name, tags)` returns the retained samples (`[]` for an unseen series), and `seriesCount()` / `clear()` do what they say. Two traps (unchanged on the raw route, honestly split by `histogramSummary`): the histogram store is the **reservoir**, not the stream — once a series has seen more than `maxSamplesPerKey` samples, `array_sum(histogramValues(...))` sums the retained subset, not the true total (`count` is the reservoir size, `observed` the full stream; assert on sample count and shape, or raise the cap); summaries() mirrors the histogram shape (the same reservoir machinery backs both kinds, folded in `reservoirObserve()` to keep the two storage paths a single implementation), and the counter-zero vs gauge-`null` asymmetry means an unset gauge reads `null`, never `0.0`. `hasSeries(name, tags)` is the blessed disambiguation for that asymmetry (sugar-metrics-019): it answers existence directly for every kind — false for a tuple never emitted (and again after `remove()`/`clear()`), true for a series recorded at `0.0` — keyed through the same `Util::tagKey` fold as the writers, so no reader has to guess presence from a value polarity.

### `JsonStreamBackend`

Newline-delimited JSON, one event per line. The simplest, most diagnostic-friendly target. Default writes to `stderr`. Non-finite values render as the strings `"NaN"`, `"+Inf"`, `"-Inf"` (JSON has no number literal for them).

```jsonl
{"ts":"2026-05-02T16:30:00+00:00","kind":"counter","name":"hits","value":1,"tags":{"route":"/x"}}
```

A string file target's parent directory must exist and be writable — construction throws a `RuntimeException` naming the path otherwise. When `throwOnError` is set (the default), an unencodable emit or a failed flush throws instead of vanishing; with `throwOnError: false` the same conditions drop the event silently. A newly created string file's mode follows the process umask — `PrometheusFileBackend` no longer shares that consequence (its publish mode is `chmod`'d, 0600 by default), so for the ndjson stream choose a umask your reader can open. And the stream records tag values as captured: values that pass through `SessionMetrics` can carry personal data (usernames, term strings), so choose the sink path accordingly.

### `StatsdBackend`

UDP datagrams in the etsy / DogStatsD wire format. The constructor takes seven knobs: `host` (`127.0.0.1`) and `port` (`8125`) for the sink, `dogstatsd` (`true`) for the tag segment, `failSilently` (`true`), `timeout` (`1.0` seconds bounding the socket CONNECT only — PHP applies it to connect(), not to the blocking `gethostbyname()` beneath a named host, so a blackholed resolver can stall construction past the bound; pass an IP literal or a pre-resolved socket when you need a hard wall), `existingSocket` (bring your own connected stream resource when you manage the socket yourself), and `maxPacketBytes` (`1420`) — the pack ceiling described below. Opening the UDP socket happens at construction and throws a `RuntimeException` naming the endpoint if it fails; from then on `failSilently: true` means telemetry never breaks the program it instruments — failed or short writes are dropped. UDP is fire-and-forget, so even a write the socket accepts is no proof the stats agent received the datagram: packets can still vanish silently on the way. With `failSilently: false` write-side failures raise instead (that cannot resurrect a packet the network already dropped). For first runs, point the registry at `JsonStreamBackend` on stderr or at `InMemoryBackend` — you see exactly what would be emitted before wiring a collector.

Tags emit as `|#k:v,...`; with `dogstatsd: false` tags are dropped entirely (legacy StatsD has no tag channel). Every wire token is flattened at the send chokepoint so untrusted label values can never forge a second field, pair or line — the sweep is argued complete against all four grammars a Datadog-tagged agent dispatches on the port: metric lines, `#k:v` tag segments, `_e{...}` events and `_sc{...}` service checks. In metric names, control bytes, DEL, the C1 range, the Unicode LINE/PARAGRAPH SEPARATORS U+2028/U+2029 (a UTF-8-decoding line splitter sees them as newlines — they now fold like the byte-level ones), `|`, `,`, space, `:` — and the prefix-dispatch enablers `{` `}` — become `_`; in tag keys the identical sweep applies (the same set, `:` included — measured: `a=b` rides raw, `a:b` folds to `a_b`; braces stay raw inside the tag grammar); in tag values `|`, `,`, space and control/C1 bytes become `_` while `:` is kept (safe, since a pair token can no longer contain a separator). Colons inside a tag *value* therefore survive; colons in the *name* or in a *key* do not. The sweep is a denylist: other punctuation (`-`, `/`, `@`, `=`, `#`) survives everywhere except braces at the name position.

```
hits:1|c|#route:/x,env:prod
```

**Packed wire (P3-6).** Emit lines ride a pack: consecutive metrics coalesce into ONE write joined by `\n` (DogStatsD multiplexing — agents dispatch each line separately) until the next join would cross `maxPacketBytes`; a line that alone exceeds the ceiling rides by itself, never truncated, and `maxPacketBytes: 0` restores the legacy one-line-per-write shape. Because emission is now deferred, `flush()` became a real drain point: it sends the pending tail and raises in loud mode (write refusals stay quiet in `failSilently: true`). The destructor drains best-effort and silently — a throwing destructor is itself a fatal, so only explicit `flush()` surfaces delivery problems — and `clear()` discards built-but-unwritten lines along with the wire memos.


Type tokens follow the table in *Names on the wire*; notably async counters emit an absolute `|g` (StatsD `\|c` is itself a monotonic counter, so re-publishing a cumulative external reading as `|c` would double-count it). Histograms ride `\|h` in both tag modes; with `dogstatsd: false` the lib still ships `\|h` — the current Prometheus statsd mapping drops `\|h` series entirely, so collector-side tolerance for the legacy shape is a deployment decision, not something the wire grammar here can fix (sugar-metrics-060). And the integrity note: UDP carries no authentication and no integrity protection — anything that can reach the sink port can emit *as* your service, untraceably (sugar-metrics-050). Keep `host` at `127.0.0.1` or inside a trusted network boundary; no fold or clamp in `StatsdBackend` defends against a forged datagram, only against smuggled wire bytes.

### `PrometheusFileBackend`

HELP text and label values ride a byte-oriented control sweep (C0/DEL and the canonical UTF-8 spellings of C1 fold to `_`), and the result is then REPAIRED to valid UTF-8 rather than rejected: malformed bytes (a latin-1 username, a truncated sequence) become U+FFFD, because the exposition format mandates UTF-8 and one invalid byte is enough for a strict collector to reject the whole file. Well-formed UTF-8 passes byte-identical.

Atomically rewrites a `.prom` textfile-collector file with the current state of every metric. Pairs with `node_exporter --collector.textfile.directory=…`. Each `flush()` stages a fresh body into a uniquely named per-writer file (`<path>.<pid>-<entropy>.tmp`) created with `x+` — a taken name fails closed and the writer retries with a fresh entropy draw, so planted or crash-residual bytes can never be published — fsyncs it, and publishes with an atomic `rename()`; rename(2) alone carries the atomicity (a reader sees the old file or the new one, never a half-written body), and a best-effort directory fsync after it makes the published link survive power loss. Simultaneous flushes resolve last-writer-wins; a crashed flush leaves at most one stale staging file behind. That win is scoped to one file, so each process MUST publish to its own path (dated 2026-12-20) — two backends sharing one path erase each other's series between flushes, because every `flush()` rewrites the whole body from that process's own accumulators and a scraper sees only whichever process flushed last; one textfile per writer is the contract, and `examples/ssh-server-with-metrics.php` shows the shape (a uniqid-suffixed path per process). The `.tmp` suffix is node_exporter's version-independent ignore rule for textfile directories (this repo ships no live-collector CI; the rule predates the 1.6 filter flag and is what node_exporter's own atomic-write recipe prescribes), and a cadence-gated sweep reclaims residue of its own staging pattern older than one hour (sugar-metrics-044, dated 2026-12-21): the first successful publish of a backend sweeps — the shape that reclaims after a crash-killed writer — and later publishes re-scan at most once every five minutes, since nothing can age past the hour-long grace window between two flushes. A stale file can therefore sit in the directory until the next sweep tick; names are per-writer-unique and this class is the only writer, so a swept stale cannot be a flush in flight. The published file is mode 0600 by default (`chmod` on the exclusive staging path before the rename — umask-independent); pass `fileMode: 0644` when the exporter reads as a different user. The parent directory of the target must exist and be writable; `flush()` throws a `RuntimeException` naming the staging path if it is not.

Counter values accumulate across `flush()`s; histograms emit the 14 cumulative bucket boundaries (`le="0.005"` … `le="100"` — the classic client_golang set extended with 25/50/100) plus `le="+Inf"`, alongside `_count` and `_sum`. Bucket boundaries passed to the constructor must be finite, strictly increasing **and pairwise distinct under the `(string)` fold that renders `le="…"`** (PHP `precision=14`): bounds that differ only below that cast band — `1e16` beside `1e16+2` — are float-distinct and ascending, yet would render two identical `le` series, the exact duplicate-series shape the flush-time guard below refuses. So the constructor asserts the render fold too, and throws an `InvalidArgumentException` naming the offending index (dated 2026-12-18, sugar-metrics-023). A caller-supplied `le` tag is refused on histograms — it would forge a second bucket label. Series per family are capped (`maxSeriesPerFamily`, default 10 000, oldest dropped FIFO), and `remove()` / `clear()` reclaim accumulated series from memory so a tag flood cannot grow the backend without bound. Exposition integrity is guarded at flush time: a histogram sharing its base name with any other kind of metric throws a loud `RuntimeException` even under different label sets (a histogram emits only derived `_bucket`/`_count`/`_sum` lines, so such a pair would otherwise publish them under the other kind's `# TYPE`), and two series with identical emitted name+labels (possible only through a sanitizing fold the registry could not see, or a counter colliding with a histogram's derived `_count`/`_sum`) likewise throw, naming the offender instead of publishing a file Prometheus will reject wholesale. Summaries (BO #26) render `name{quantile="…"} v` lines for 0.5/0.9/0.99 plus `_count`/`_sum`, estimated from a per-series bounded reservoir (`PrometheusFileBackend::SUMMARY_MAX_SAMPLES`, default 1 024, Algorithm R) — quantiles are approximations, and exact tails are what histograms are for; past-cap draws use the global `mt_rand` engine, so pin flood behavior with `mt_srand()`. A caller-supplied `quantile` tag is refused on summaries just as `le` is on histograms, and a summary family sharing its base name with any other kind trips the same two-kinds guard (the derived `quantile`/`_sum`/`_count` identities ride the duplicate-series guard too).

**Scrape surface and incremental render (P3-6).** `exposition()` returns exactly the bytes a successful `flush()` would publish — file path and scrape path share one builder, so they cannot drift — without writing the file or consuming dirty state. Rendering is incremental: every series' bytes are cached and only dirty-or-never-rendered series re-encode, so idle scrapes pay concatenation; reclaim, `remove()` and `clear()` drop cached bytes, and the dirty flags clear only after the rename succeeds, so a failed publish is retried by the next `flush()` instead of gating on a stale file.

**Always call `flush()` explicitly** — e.g. on every scrape-adjacent tick or session close — to guarantee delivery and surface errors; the library arms no timers of its own. The destructor invokes `flush()` automatically, but everything it throws is silently swallowed in `__destruct` — a failed open, a short write, a failed fflush or fsync, a failed rename, or even an exposition-integrity refusal all vanish at shutdown (destructors must not throw, so nothing surfaces there). Explicit calls throw a `RuntimeException` on failure — a failed open of the staging path, a short write, a failed fflush or fsync, or a failed rename. `clear()` resets accumulated state but does not delete the already-written `.prom` file — the next `flush()` rewrites whatever remains.

### `MultiBackend`

Fan out to multiple backends — e.g. live StatsD plus a JSON audit trail. Constructing it with zero children throws.

```php
$reg = Registry::new(MultiBackend::new(
    StatsdBackend::new(),
    JsonStreamBackend::new('./metrics.jsonl'),
));
```

Error isolation: with the plain constructor the fan-out stops at the first failing child and that failure propagates unchanged. Build with `MultiBackend::withContinueOnError(...)` instead and every child gets a turn: all failures are collected and rethrown as one `MultiBackendException`, whose `errors()` method returns the collected `Throwable`s. The rule holds for *every* operation — emits, `remove()` and `clear()` alike: `remove()` / `clear()` propagate the first child failure by default and aggregate under `withContinueOnError`.

### `HttpExposition`

`HttpExposition` wraps a `PrometheusFileBackend` and owns only the response wire shape (P3-6): `HttpExposition::new($backend)->response('GET')` returns the complete HTTP/1.1 bytes — `200 OK`, the `Content-Type: text/plain; version=0.0.4; charset=utf-8` the text exposition format mandates, an honest `Content-Length`, `Connection: close` — over exactly the body `flush()` publishes. `HEAD` carries the same framing without a body (RFC 9110); any other method is refused `405 Method Not Allowed` with an `Allow: GET, HEAD` before the backend is touched. `serve($client)` writes one full response to a caller-owned connected stream and returns the byte count, total-or-refused: a half-published exposition poisons the whole scrape for a strict parser. The stream is written as handed in: a `stream_socket_accept()` client is **blocking** by default, and a reader that stops draining parks `fwrite` in the kernel past the two-strike guard (dated 2026-12-21, sugar-metrics-012) — hand `serve()` a non-blocking or externally-deadlined stream, or pass its optional third argument `serve($client, $method, $timeoutSeconds)` for a `stream_select`-bounded write loop: a wall-time overrun refuses the same way the guard does, naming the partial bytes already on the wire, and `0.0` (the default) keeps today's unbounded shape. Exposure posture: the scrape answers with every metric name, label value and sample the process holds, unauthenticated — front it on loopback or a trusted interface, or behind an authenticating proxy. The library opens no listener and arms no timer — the app owns the socket and calls `serve()` per request; `content()` / `headers()` expose the pieces when your own HTTP layer assembles responses. Hand `headers()` the already-rendered body — `headers($body)` — and the `Content-Length` is derived from those exact bytes, so the scrape renders once and the framing can never describe fresher bytes than the body it ships (dated 2026-12-21, sugar-metrics-033); the no-arg shape renders again, which is right standalone and a misframe paired with a held body.

### Writing a backend

`SugarCraft\Metrics\Backend` is eleven `void` methods and nothing else (sugar-metrics-011):

| Method | Contract |
|--------|----------|
| `counter($name, $value, $tags)` | monotonic add (`$value >= 0`; the registry refuses negatives at the verb) |
| `gauge($name, $value, $tags)` | set the current level — last write wins, negatives allowed |
| `histogram($name, $value, $tags)` | observe one sample into the named family's distribution |
| `summary($name, $value, $tags)` | observe one sample into the named family's summary — the backend keeps the raw observations, no caller-supplied buckets |
| `upDownCounter($name, $amount, $tags)` | apply a *signed* delta |
| `asyncCounter($name, $value, $tags)` / `asyncGauge($name, $value, $tags)` | publish an ABSOLUTE reading of externally-owned state |
| `describe(Descriptor $descriptor)` | record a family's TYPE/HELP metadata; called once per new registration, so a backend with no metadata channel may no-op |
| `flush()` | make buffered state observable (rewrite the file, drain the buffer); the shipping sinks throw a `RuntimeException` here on write failure |
| `remove($name, $tags)` | reclaim one series — the eviction hook the cardinality caps call during churn, so it must tolerate being called at any time |
| `clear()` | reclaim everything |

Conventions the shipped backends keep to: emit verbs may throw on structurally invalid input (a name or label key that folds to empty refuses at the exposition chokepoint; a cross-kind name collision refuses loudly) — never accept-and-corrupt; the tag array merges with registry default tags already applied by the caller, raw, before dispatch; nothing arms timers — `flush()` happens only when the application calls it (or a destructor attempts its one swallowed pass); and the whole surface is value-typed (`string`/`float`/`array`) so a backend can be exercised without touching a wire.

## Deployment

Two exposition paths ship, and neither is self-configuring: the `.prom` textfile, which a machine-local collector reads out of a directory, and `HttpExposition`, which answers a scraper over a socket your application owns. They share a failure mode — the bytes can be exactly right and still never reach a Prometheus, with nothing on this side throwing. Four boundaries decide whether they do. (dated 2026-12-21, sugar-metrics-011)

### The textfile has to cross the container boundary

`PrometheusFileBackend` writes one file; [node_exporter's textfile collector](https://github.com/prometheus/node_exporter#textfile-collector) publishes the files in whatever directory it was handed by `--collector.textfile.directory=…`. Those are two processes, and in a containerised deployment they are usually two filesystems — the directory is a channel only if the *same* directory is mounted into both, as a bind mount or named volume under [Docker](https://docs.docker.com/engine/storage/bind-mounts/) or an `emptyDir` shared between the app and exporter containers under [Kubernetes](https://kubernetes.io/docs/concepts/storage/volumes/#emptydir).

Mount it on the writer only and every `flush()` still succeeds exactly as written — staging file created, fsynced, renamed, returned — because the writer is happy in a directory nobody else can see, while the collector reads its own empty one. Nothing throws, no series ever appears, and the gap is indistinguishable from a service that received no traffic. The mirror-image mistake is the loud one: the parent directory must exist and be writable, and `flush()` throws a `RuntimeException` naming the staging path when it is not. So the half that can bite invisibly is the reader's mount, which means the check that matters is on the collector side — scrape node_exporter and grep for your metric name, because a green `flush()` proves only that a file was written *somewhere*. Two more conditions on the same boundary, both stated above under *Backends*: the published file is mode 0600, so a collector running as a different user needs `fileMode: 0644` or it cannot open what it found; and one path belongs to one writer, because last-writer-wins is scoped to a single file.

### Flush cadence, `maxSeriesPerFamily` and the scrape interval

Nothing here arms a timer, so on the textfile path the body a scrape reads changes only when you call `flush()` — and the scraper is reading a file, not a process. The age of the newest sample Prometheus can see is `now − last flush()`, not `now − last emit()`: flush every 60 s against a 15 s [scrape interval](https://prometheus.io/docs/prometheus/latest/configuration/configuration/#scrape_config) and four scrapes in five re-sample identical bytes, every one of them looking current. The `.prom` carries no timestamp of its own and nothing distinguishes staleness from a quiet service, so cadence is a contract you keep rather than one anything enforces: flush at or below the scrape interval, never slower than your staleness tolerance, and accept that flushing faster than the scrape is cost with no reader.

The cost and the ceiling are the same number. Every publish rewrites the whole body (fsync, rename, best-effort directory fsync), so bytes per flush grow with total series × lines per series — a histogram family alone pays 15 bucket lines for each of its series. `maxSeriesPerFamily` (default 10 000) caps exactly that: the body a scrape must carry and the CPU a publish pays. Size the three knobs together, because they trade against each other — a larger ceiling means a fatter file and a slower flush, a slower flush forces a longer cadence, and a longer cadence forces a longer scrape interval before staleness shows. When the ceiling is what gives, eviction is FIFO on the family's oldest series: the exposition stays internally valid and the dropped series simply stop appearing, which reads as a service that stopped doing things. The upstream advice is not to invent that cardinality in the first place — [Do not abuse labels](https://prometheus.io/docs/practices/instrumentation/#do-not-abuse-labels); the registry's own tracker (*Cardinality management*) is a backstop, not a design.

### Front the HTTP endpoint — the library authenticates nothing and terminates no TLS

`HttpExposition` owns the response wire shape and nothing above it: no auth challenge, no credential accepted, plaintext HTTP/1.1. The exposure posture stated under *Backends* is the whole of it — the scrape answers with every metric name, label value and sample the process holds, unauthenticated, to anyone who completes a connection. That is a confidentiality surface and not only an availability one, and on a `SessionMetrics`-instrumented process it is concrete: the `user` label carries the SSH username of every session since the process started. Bind the listener to loopback or to an interface that is already a trust boundary; where the network is not the boundary, put an authenticating proxy in front of it and have Prometheus present credentials to that proxy (`basic_auth` / `authorization` in the scrape config).

TLS is the same decision one layer up, and it is not this library's to make: there is no listener here to attach a certificate to, so termination belongs to the fronting proxy, sidecar or mesh, and the other half is Prometheus's own [HTTPS and authentication setup](https://prometheus.io/docs/prometheus/latest/configuration/https/) plus its client-side `tls_config`. Keep the two purchases separate — TLS buys confidentiality and proves nothing about *who* is reading; an unauthenticated endpoint wrapped in TLS still hands the entire label space to anyone who can connect. The write-side bound the same posture depends on is `serve($client, $method, $timeoutSeconds)`, stated under *Backends* (dated 2026-12-21, sugar-metrics-012): a `stream_socket_accept()` client is blocking by default and a scraper that stops draining parks `fwrite` in the kernel, so hand `serve()` a non-blocking or externally-deadlined stream or pass a positive `$timeoutSeconds` — the default `0.0` is unbounded on purpose, and a fronted endpoint is precisely where an unbounded write stops being theoretical.

### Short-lived jobs: there is no push path in this library

Said plainly, because the two paths above can be read as if one of them pushed: this library has no push path. It ships no Pushgateway client, no HTTP client of any kind and no push-protocol codec — the only outbound socket under `src/` is `StatsdBackend`'s UDP write to a StatsD agent, a different sink speaking a different protocol. Nothing here will POST metrics to a gateway for you, and [When to use the Pushgateway](https://prometheus.io/docs/practices/pushing/) is the upstream answer to the job-that-exits-before-the-scrape problem; read it before deciding you need one.

A short-lived job has two workable shapes, and the first ships here. Point it at `PrometheusFileBackend` and let the file outlive the process: the textfile collector serves what is on disk, so a `.prom` published at job exit keeps reporting after the job is gone — with the honest caveat that it keeps reporting it *unchanged*, since nothing can rewrite a file whose writer has exited. A counter in that file freezes at its last value and looks like a job that stopped doing work; a gauge frozen the same way looks like a value that held. Delete or rewrite the file when the job's own lifetime ends, and give each job its own path for the one-file-one-writer reason above. The second shape is a real [Pushgateway](https://github.com/prometheus/pushgateway), which owns the lifetime question a textfile cannot: group keys carried in the URL path (`/metrics/job/<job>/<label>/<value>`), an explicit `DELETE` per group, and `push_time_seconds` / `push_failure_time_seconds` stamped onto every group so a pusher that stopped running is alertable *as stopped* rather than as frozen. Speaking to it from PHP is an ordinary `POST` carrying exposition text, and none of that is implemented here.

## SugarSshServer session middleware

Wires session telemetry into a SugarSshServer stack:

```php
use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Server;
use SugarCraft\SshServer\Session;
use SugarCraft\Metrics\Registry;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\Middleware\SessionMetrics;

// The library arms no timers and the textfile is written only on flush() or at
// exit, so a long-lived server must flush after each session itself.
final class FlushMetrics implements Middleware
{
    public function __construct(private readonly Registry $registry)
    {
    }

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        // finally: a session that throws is the one whose error sample must reach the textfile.
        $completed = false;
        try {
            $next($ctx, $session);
            $completed = true;
        } finally {
            try {
                $this->registry->flush();
            } catch (\Throwable $flushError) {
                // A flush failure must not replace the session's own exception;
                // on a clean session there is none to protect, so it surfaces.
                if ($completed) {
                    throw $flushError;
                }
            }
        }
    }
}

$reg = Registry::new(PrometheusFileBackend::new('/var/lib/ssh/metrics.prom'));

// FlushMetrics is registered first so it wraps SessionMetrics and flushes after
// SessionMetrics has recorded the session's duration and error samples.
Server::new()
    ->use(new FlushMetrics($reg))
    ->use(SessionMetrics::new($reg))
    ->use(/* ... your stack ... */)
    ->serve();
```

Long-lived servers must call `flush()` themselves, as `FlushMetrics` does. Without a flush per session the textfile shows no `ssh_session_*` series until the process exits. The bundled `examples/ssh-server-with-metrics.php` follows the same pattern.

Per session this emits:

| Metric                    | Type      | Tags                              |
|---------------------------|-----------|-----------------------------------|
| `ssh_session_connect`     | counter   | `user`, `term`                    |
| `ssh_session_duration`    | histogram | `user`, `term`                    |
| `ssh_session_error`       | counter   | `user`, `term`, `exception`       |

`user` and `term` are attacker-controllable, so they are normalised to `[A-Za-z0-9._:@/-]` (everything else collapses to `_`) and clamped to 64 bytes. The same clamp is applied to every value your `extraTags` closure returns — the closure contributes tag *keys* freely, but its values cannot smuggle unbounded or control bytes into the scraped label space. Base `user`/`term` stay authoritative: an `extraTags` entry returning a `user` key can never rewrite the normalised session identity. The `exception` tag carries the throwable class **basename** normalised the same way — a public scrape should not fingerprint your dependency layout through full FQCNs — and it is assigned *after* the merge, so a closure can never shadow it either; operators on a private sink can restore full names with `new($registry, extraTags: …, fullExceptionClass: true)` (backslashes fold to `_`).

Pass `extraTags` (a callable receiving the `Session`) to add things like client subnet, geo, build version.

The middleware only *emits* — it registers no `Descriptor`s, so a textfile sink shows nothing for a family until its first session (sugar-metrics-010). To publish `# TYPE`/`# HELP` up front, pre-register the names it emits; each is spelled with underscores because that is the name both shipped folds answer with (`Registry::exposedName()` asks that question without emitting, and `Descriptor::newFromEmitName()` folds-and-validates the emit name into the descriptor, so there is no manual fold left to get wrong — see *Names on the wire* and *Descriptor registration*):

```php
$reg->register(Descriptor::newFromEmitName('ssh_session_connect',  'SSH connect attempts',             'counter',   ['user', 'term']));
$reg->register(Descriptor::newFromEmitName('ssh_session_duration', 'Seconds each session stayed open', 'histogram', ['user', 'term']));
$reg->register(Descriptor::newFromEmitName('ssh_session_error',    'Sessions ended by an exception',   'counter',   ['user', 'term', 'exception']));
```

The bundled `examples/ssh-server-with-metrics.php` honours `SSH_METRICS_TEXTFILE=<path>` and publishes textfile exposition there alongside its StatsD packets; the library itself never reads the environment (sugar-metrics-061).

## Localization

Every exception message in this library is looked up through `SugarCraft\Core\I18n\Lang` (the metrics namespace facade), so failures render in the operator's locale. The *lookup* flows through `Lang`; the *selection* lives on `T`, and the library never sets the locale itself — out of the box every message renders from `lang/en.php`. Select one at startup:

```php
\SugarCraft\Core\I18n\T::setLocale('de');   // messages arrive in German
```

`T::detect()` (reads `LC_ALL`, `LC_MESSAGES`, `LANG`) is the opt-in alternative; prefer pinning the locale per service over detecting it.

Seventeen locales ship: `ar`, `cs`, `de`, `en`, `es`, `fr`, `it`, `ja`, `ko`, `nl`, `pl`, `pt`, `pt-br`, `ru`, `tr`, `zh-cn`, `zh-tw`. Locale parity is pinned by the test suite.

## Status

Feature-complete and in production use: all seven instrument kinds holdable (`newCounter`/`newGauge`/`newHistogram`/`newSummary` join the async trio), Registry cardinality tracking with FIFO eviction and backend reclaim, exposition-integrity guards, incremental exposition render with a pure scrape surface (`PrometheusFileBackend::exposition()`) and an HTTP response wrapper (`HttpExposition`), packed StatsD datagram writes, Prometheus summary quantile rendering from a bounded reservoir, fsync-before-rename durability, a structured read surface (`snapshot()`/`histogramSummary()`), and five backends — `InMemory`, `JsonStream`, `Statsd`, `PrometheusFile` and `Multi`. 485 tests (5,357 assertions; ≈25 s full run measured on the P3-6 lane host — the two-process staging and append pins cost real wall time; pure unit legs stay a few seconds): Registry, each backend, the incremental-render and HTTP-framing pins, SessionMetrics middleware, wire-format and tag-key collision pins, hex-level forgery pins, i18n locale parity across all 17 shipped locales, and example smoke checks.

## Breaking changes

**`Registry::deleteLabelValues()` → `Registry::releaseBudget()` (2026-12-21).**
The old name spent the fleet's reclaim verb ("delete", cf. `Backend::remove`)
on a strictly smaller job: it drops one label-combination entry from the
cardinality tracker and leaves the backend series on the wire.
`releaseBudget()` names what it frees, and `remove()` is the single "erase the
series" verb. `deleteLabelValues()` stays as a deprecated alias forwarding to
`releaseBudget()` — stale call sites keep working unchanged, pinned by
`RegistryTest::testDeleteLabelValuesAliasStillResolvesAndForwardsUnchanged`.
A repo-wide grep found no call sites outside sugar-metrics itself, so no
in-tree consumer needed restatement.

**SessionMetrics wire names: `ssh.session.*` → `ssh_session_*` (2026-12-21).**
The middleware now emits the underscore spelling it has always *reached* the
Prometheus textfile under, so one session publishes one family name on every
wire instead of one name per dialect. **Prometheus output is byte-identical**
— the textfile backend folded the dots at the exposition, and the folded
spelling is what it still shows. **StatsD is the breaking leg**: this backend
keeps dots, so `ssh.session.connect:1|c` on the wire is now
`ssh_session_connect:1|c`, and any dashboard, alert rule or capture filter that
matched the dotted name must be re-pointed (the change is a rename, not a
re-typed or re-tagged series — the value, kind and tags ride unchanged). The
old manual-fold dance is gone with it: pre-register with
`Descriptor::newFromEmitName()` on the name you emit, and ask
`Registry::exposedName()` for the spelling a backend will answer with
(sugar-metrics-016).

**Value vocabulary: `$value` on all seven direct emits, async `observe()` →
`sample()` (2026-12).** The seven Registry emit doors now all name their
numeric parameter `$value` — a named-arg call
`upDownCounter(name: 'x', amount: 3)` must become `value: 3` (positional
calls are unaffected). `counter()` keeps its `1.0` default as the single
sanctioned default on this surface (a bare `counter('hits')` is a +1,
mirroring `Counter::inc($by = 1.0)`); the other six kinds still require the
number. The async collect verb `AsyncCounter::observe()` /
`AsyncGauge::observe()` is renamed to `sample()` with no alias, so one verb
no longer means "run the collector callback" on async objects while meaning
"record a value" on the sync `Histogram`/`Summary` — the sync pair keeps
`observe()`, honest for a value-taking call. A repo-wide grep found no
consumer of the renamed surface outside sugar-metrics (candy-git-server uses
only positional `inc()`), so the rename landed complete in one pass.

**`MultiBackendException::getErrors()` → `errors()`.**
 The accessor now follows
the library's bare-accessor convention (no `get` prefix). A repo-wide grep
found no call sites outside sugar-metrics itself, so the rename landed complete
in one pass; external code still calling `getErrors()` must switch to
`errors()`.

**Wire-integrity hardening (2026-11).** These were silent-corruption or
silent-loss behaviours; they are now loud:

- StatsD lines: colons in metric *names* are flattened to `_` (they forged the
  value/type separator), and `,`, space, pipe, control bytes and the C1 range
  are swept out of every wire token — attacker-influenced tag values can no
  longer forge pairs, fields or datagram lines.
- `PrometheusFileBackend` refuses, at write time, two distinct raw names/tag
  keys whose sanitising fold would collide (previously one silently overwrote
  the other, or the fold produced a duplicate label that made the *entire*
  exposition scrapable-nothing); one metric name used as two kinds — a
  histogram and any other kind sharing the base name, even under different
  label sets — and duplicate emitted series (a metric name clashing with a
  histogram's derived `_count`/`_sum`, or the old silent `newUpDownCounter`
  tag-drop replaying as a re-type) now throw at flush instead of poisoning the
  file.
- Histograms reject a caller-supplied `le` tag; bucket-boundary lists must be
  finite, strictly increasing **and pairwise distinct under the `(string)` fold
  that renders `le`** — all three validated in the constructor, because a pair
  that folds to one `le` label is refused at the only door that can admit it.
- `Registry` cardinality limits below 1 throw at construction; negative values
  on monotonic counters and histograms throw (gauges, up/down counters and
  async instruments still accept negatives); re-`register()` with a different
  type or help throws instead of first-write-wins.
- `Descriptor` constructor validates name charset, help text, type and label
  keys (previously six literal `throw`s with unvalidated input landing in the
  exposition).
- `MultiBackend` with zero children throws; `remove()` / `clear()` now honour
  the error mode (they previously swallowed child failures even in default
  mode).
- `JsonStreamBackend`: the `updowncounter` kind string is now
  `up_down_counter`, and an unencodable payload throws in loud mode instead of
  dropping the record.
- `Registry::flush()` is public — long-lived textfile deployments should drive
  it (the library still never arms timers of its own).
- `observe()` on `AsyncCounter`/`AsyncGauge` takes optional per-call tags
  merged over the instrument's static tags (the verb is `sample()` since the
  2026-12 rename above).
- SessionMetrics metrics renamed `wish.session.*` → `ssh.session.*` (the wish
  lineage name predated the 2026-10 rename); `InMemoryBackend` gained a
  `maxSeries` cap knob; `StatsdBackend` async counters emit absolute `|g`
  instead of signed `|c` deltas (StatsD counters are monotonic — publishing a
  cumulative external reading as `|c` double-counted it).
