# sugar-dashboard — Developer Guide

`sugar-dashboard` provides extension points for custom dashboard modules,
the plugin system with JSON protocol, and the module registry.

---

## Extension points

### Module interface (`Module`)

The `Module` interface extends `SugarCraft\Core\Model`, aligning with
the MVC-style Model–Update–View architecture used throughout SugarCraft:

```php
// The real SugarCraft\Dashboard\Module\Module interface adds only
// name() and minSize() on top of \SugarCraft\Core\Model (init/update/
// view/subscriptions); the signatures are spelled out here for reference:
interface Module extends \SugarCraft\Core\Model
{
    public function name(): string;

    /** @return array{0: int, 1: int} [width, height] */
    public function minSize(): array;
}

// Inherited from \SugarCraft\Core\Model:
//   public function init(): ?\Closure;
//   public function update(\SugarCraft\Core\Msg $msg): array;  // [nextModule, ?Cmd]
//   public function view(): string|\SugarCraft\Core\View;
//   public function subscriptions(): ?\SugarCraft\Core\Subscriptions;
```

**Update return type:** `update(Msg): array{0:Module,1:?Cmd}` — PHP lacks
tuple types, so destructure with `[$module, $cmd] = $module->update($msg)`.
When `$cmd` is not `null`, call it to produce the next `Msg` to process.

### BaseModule abstract class

`BaseModule` provides sensible defaults for all `Module` methods. Subclasses
only need to implement `name()`, `update()`, and `view()`.

```php
use SugarCraft\Dashboard\Module\BaseModule;
use SugarCraft\Core\Msg;

final class MyModule extends BaseModule
{
    public function name(): string
    {
        return 'my-module';
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function update(Msg $msg): array
    {
        // Return [nextModule, ?Cmd] — use withState() for immutable state updates
        return [$this->withState(['counter' => ($this->getState()['counter'] ?? 0) + 1]), null];
    }

    public function view(): string
    {
        return 'Counter: ' . ($this->getState()['counter'] ?? 0);
    }
}
```

#### `withState()` pattern

`BaseModule::withState(array $overrides): static` merges state overrides
into the current state and returns a new instance. It uses `clone` + direct
property mutation (avoids the `readonly`-property-wither trap):

```php
// Inside BaseModule subclass update():
return [$this->withState(['key' => 'new value']), null];

// Access current state:
$state = $this->getState(); // array<string, mixed>
```

### LegacyModule (deprecated)

`LegacyModule` is the old array-state interface kept for one release to
avoid breaking third-party modules. New code should implement `Module`.

```php
// The real SugarCraft\Dashboard\Module\LegacyModule interface:
interface LegacyModule
{
    public function name(): string;
    public function init(): array;              // @return array<string, mixed> metadata (name, minSize, interval)
    public function update(array $state): array;
    public function view(array $state, int $width, int $height): string;
    /** @return array{0: int, 1: int} [width, height] */
    public function minSize(): array;
}
```

**LegacyModuleAdapter** wraps a `LegacyModule` to satisfy the `Module`
contract, enabling the `Registry` to host both old and new modules:

```php
use SugarCraft\Dashboard\Module\LegacyModuleAdapter;

$adapted = LegacyModuleAdapter::from(fn(): LegacyModule => new MyLegacyModule());
// $adapted implements Module
```

### Module Registry

`Registry` provides dynamic module instantiation by name:

```php
use SugarCraft\Dashboard\Registry\Registry;

// Register a module (auto-detects legacy vs new-style)
Registry::register('my-module', fn(): Module => new MyModule());

// Get a module constructor by name
$ctor = Registry::get('my-module');
$module = $ctor();

// Check and list
Registry::has('my-module');        // bool
Registry::list();                   // list<string>

// Reset (useful for testing)
Registry::reset();
```

### Plugin system

The `Plugin` namespace provides a JSON-based plugin protocol:

```php
use SugarCraft\Dashboard\Plugin\Request;
use SugarCraft\Dashboard\Plugin\Response;
use SugarCraft\Dashboard\Plugin\PluginSdk;

$sdk = new PluginSdk();
$sdk->run();  // reads Request from stdin, writes Response to stdout
```

`ExternalModule` wraps a binary command as a `Module`:

```php
use SugarCraft\Dashboard\Plugin\ExternalModule;

$ext = ExternalModule::fromCommand('my-dashboard-module --width %d --height %d');
// $ext implements Module
```

### WeatherModule — built-in module example

`Modules\Weather\WeatherModule` demonstrates a production-ready `Module`
implementation with network fetch, caching, and graceful degradation.

#### Architecture

```
WeatherModule
├── HttpClient (interface — fetch(string $location): WeatherSnapshot)
│   └── WttrInClient (implements HttpClient; hits https://wttr.in/<loc>?format=j1)
├── WeatherSnapshot (readonly DTO: tempC, condition, location, fetchedAt)
└── TickMsg (internal Msg; 30-minute refresh interval)
```

The module ticks every 30 minutes (`Cmd::tick(1800.0, ...)`). On each
`TickMsg`, `fetchWeather()` is called:

1. **Cache check** — read `~/.cache/sugar-dashboard/weather.json`. If the cached
   snapshot is younger than 1800 s (TTL), return it immediately.
2. **Live fetch** — call `$httpClient->fetch($location)` (default `"auto"`,
   IP-based detection). On success, write the snapshot to the cache atomically
   (temp file + `rename`).
3. **Fallback** — if the live fetch throws a `RuntimeException` and a stale
   cache exists, return the stale cache (no upper age limit — network outages
   are served stale indefinitely). If no cache exists, re-throw.

The `view()` method renders `"{temp}°C {condition}\n{location}"` or
`"—°C unavailable"` when no data is available at all.

#### WEATHER_LOCATION environment variable

Set `WEATHER_LOCATION` in the environment to override the default IP-based
detection. Examples: `"Seattle"`, `"London"`, `"37.7749,-122.4194"`
(coordinates), `"~Tokyo"` (airport code):

```bash
WEATHER_LOCATION=Seattle php examples/dashboard-live.php
```

The value is passed directly to the `WeatherModule` constructor as the
`$location` argument. The `WttrInClient` URL-encodes it via
`rawurlencode()` before appending to `https://wttr.in/`.

#### Cache location

`WeatherModule::cachePath()` returns
`"~/.cache/sugar-dashboard/weather.json"`. The directory is created with
`mkdir(..., 0755, true)` on first write. Override in tests by subclassing
`WeatherModule` and overriding `cachePath()` to return a temporary path.

#### Extending or replacing the HTTP client

Swap the HTTP layer without touching `WeatherModule`:

```php
use SugarCraft\Dashboard\Modules\Weather\WeatherModule;
use SugarCraft\Dashboard\Modules\Weather\HttpClient;
use SugarCraft\Dashboard\Modules\Weather\WeatherSnapshot;

final class MockWeatherClient implements HttpClient
{
    public function fetch(string $location): WeatherSnapshot
    {
        return new WeatherSnapshot(
            tempC: 22.0,
            condition: 'Partly cloudy',
            location: $location,
            fetchedAt: new \DateTimeImmutable(),
        );
    }
}

// In your model:
$weather = new WeatherModule(new MockWeatherClient(), 'test-location');
```

`HttpClient::fetch()` throws `RuntimeException` on network failure; the module
catches it and falls back to cache.

### NotificationQueue — dual-ring pattern

`Components\Toast\NotificationQueue` implements a dual-ring queue per
the dashboard convention:

```
items[max 20]  ── active, dismissable ring
history[max 50] ── append-only ring
```

At small max sizes, two plain PHP arrays with `array_shift`/`[]=` achieve
O(1) amortized push and O(1) dismiss — no true ring buffer required.
Do NOT use `list` type hint (PHP 8.4 only — project is PHP 8.3); use `array`
with `@var list<T>` doc annotation.

#### Core operations

```php
use SugarCraft\Dashboard\Components\Toast\{NotificationQueue, Notification, Level};

// Push a notification onto the active ring
$queue = NotificationQueue::new()
    ->push(Notification::info('System online'))
    ->push(Notification::warning('CPU > 80%', title: 'High Load'))
    ->push(Notification::error('Disk full', title: 'Storage Alert'));

// Peek at the head (oldest active notification)
$current = $queue->current();  // Notification|null

// Dismiss the head — moves it to history
$queue = $queue->dismiss();    // always a fresh instance, even on an empty ring

// Fetch recent history (newest-first)
$recent = $queue->recent(5);   // list<Notification>

// All active items / all history
$all = $queue->all();          // list<Notification>
$hist = $queue->history();    // list<Notification>, oldest-first
```

#### Capacity eviction

When `items` is at capacity (20), pushing a new notification evicts the
oldest item into `history` before adding the new one. When `history` exceeds
50, its oldest entry is evicted. Both rings are bounded independently.

```php
// Adjust ring sizes
$queue = (new NotificationQueue(maxItems: 10, maxHistory: 25))
    ->push(Notification::info('msg'));

// Clone with different limits
$queue = $queue->withMaxItems(5)->withMaxHistory(100);
```

#### Level enum

`Level` is a native PHP enum with four cases:

```php
use SugarCraft\Dashboard\Components\Toast\Level;

Level::Info->icon();          // 'ℹ'
Level::Warning->icon();       // '⚠'
Level::Error->icon();        // '✖'
Level::Success->icon();      // '✓'

Level::Error->isError();    // true
Level::Warning->isHighlighted();  // true (Warning|Error)
Level::Info->isHighlighted();   // false
```

#### Toast adapters

`Toast` provides two factory adapters to bridge the Notification DTO into
styled toast output:

```php
use SugarCraft\Dashboard\Components\Toast\{Toast, NotificationQueue, Notification};

// From a single notification
$toast = Toast::fromNotification(Notification::warning('Check the logs'));

// From a queue — renders the current head, or null if queue is empty
$queue = NotificationQueue::new()->push(Notification::success('Done!'));
$toast = Toast::fromQueue($queue);  // Toast|null
```

Each `Level` maps to a distinct color scheme (Info → blue, Warning → amber,
Error → red, Success → green). The adapter preserves the `title` if set.

### Breakpoint — responsive layout helper

`Layout\Breakpoint` provides four static methods for responsive layout
decisions. Default thresholds (90 / 140) are the conventional dashboard values.

| Method | Behavior | Defaults |
|--------|-----------|----------|
| `narrow(int $width, int $threshold = 90): bool` | `true` when width is below threshold | threshold 90 |
| `medium(int $width, int $narrow = 90, int $wide = 140): bool` | `true` when narrow ≤ width < wide | narrow 90, wide 140 |
| `wide(int $width, int $threshold = 140): bool` | `true` when width ≥ threshold | threshold 140 |
| `pick(int $width, array $thresholds): string` | Returns first bucket whose bound exceeds `$width`; last `null`-valued entry is catch-all | — |

#### Basic usage

```php
use SugarCraft\Dashboard\Layout\Breakpoint;

if (Breakpoint::narrow($width)) {
    // Collapse multi-column to single-column
}

if (Breakpoint::medium($width)) {
    // Standard terminal size
}

if (Breakpoint::wide($width)) {
    // Multi-column side-by-side fits
}
```

#### Generic pick

```php
$bucket = Breakpoint::pick($width, [
    'narrow' => 90,
    'medium' => 140,
    'wide'   => null,  // catch-all
]);

// $bucket === 'narrow' at width < 90
// $bucket === 'medium' at 90 ≤ width < 140
// $bucket === 'wide'   at width ≥ 140
```

#### StackedGrid responsive collapse

`StackedGrid::render()` automatically collapses to a single column when
`Breakpoint::narrow($this->width)` is `true` — all items from all columns
are concatenated vertically. This keeps layouts readable on small terminals
without any additional wiring in the calling code.

```php
use SugarCraft\Dashboard\Layout\Grid\{StackedGrid, Options, ItemOptions};
use SugarCraft\Dashboard\Foundation\Item;

$grid = new StackedGrid(new Options(fitScreen: true));

// Add items to two columns
$grid->addItem($leftPanel,  new ItemOptions(column: 0));
$grid->addItem($rightPanel, new ItemOptions(column: 1));

$grid->setSize(80, 24);   // narrow → single column
$grid->setSize(140, 24);  // wide → two columns side-by-side
```

Override the collapse threshold by passing a second argument:

```php
use SugarCraft\Dashboard\Layout\Breakpoint;

if (Breakpoint::narrow($width, threshold: 100)) {
    // collapse to a single column
}
```

---

## State Persistence

`sugar-dashboard` provides atomic state persistence via the `State\Persistence`
class, which uses the tmp+rename pattern to ensure saved state is never in a
partially-written state even if a crash occurs mid-write.

### Persistence class

```php
use SugarCraft\Dashboard\State\Persistence;

$p = new Persistence();

// Save state atomically (tmp file + rename)
$p->save('/path/to/state.json', ['focus' => 'panel-1', 'expanded' => []]);

// Load state (returns null if file doesn't exist yet)
$state = $p->load('/path/to/state.json'); // array|null
```

The `save()` method:
1. Creates the parent directory with `mkdir(..., 0755, true)` if missing.
2. Writes to a temp file `/.tmp_<randomhex>.<basename>` with `LOCK_EX`.
3. Atomically renames the temp file to the target path.
4. Cleans up the temp file on any error.

The `load()` method:
- Returns `null` if the file does not exist.
- Throws `RuntimeException` if the file exists but is not valid JSON.
- Validates the `version` and `data` keys; throws on unknown version.

### Wired persistence — FocusManager, Boxer, StackedGrid

Three layout components expose `persistState()` and `restoreState()` methods
that delegate to `Persistence`:

| Component | Methods |
|-----------|---------|
| `FocusManager` | `persistState(Persistence, path)`, `restoreState(Persistence, path): self` |
| `Boxer` | `persistState(Persistence, path, collapsedAddresses)`, `restoreState(Persistence, path): array` |
| `StackedGrid` | `persistState(Persistence, path, collapsedAddresses)`, `restoreState(Persistence, path): array` |

The fixed `/tmp/dash-*.json` paths in the examples below are for
readability only. In real use write state under a directory your own
application owns — a fixed name in world-writable `/tmp` collides between
concurrent users and processes (mix in a per-session token such as
`uniqid()` if you must keep a temp path).

#### FocusManager example

```php
use SugarCraft\Dashboard\Layout\FocusManager;
use SugarCraft\Dashboard\State\Persistence;

$fm = new FocusManager();
$fm = $fm->register('panel-1')->register('panel-2');

// Persist current focus state
$persistence = new Persistence();
$fm->persistState($persistence, '/tmp/dash-focus.json');

// Restore on next launch
$fm = $fm->restoreState($persistence, '/tmp/dash-focus.json');
```

#### StackedGrid example

```php
use SugarCraft\Dashboard\Layout\Grid\{StackedGrid, Options};
use SugarCraft\Dashboard\State\Persistence;

$grid = new StackedGrid(new Options(fitScreen: true));

$persistence = new Persistence();

// Persist collapsed columns (which column indices are collapsed)
$grid->persistState($persistence, '/tmp/dash-layout.json', [
    '0.collapsed' => true,
    '1.collapsed' => false,
]);

// Restore collapsed state on next launch
$state = $grid->restoreState($persistence, '/tmp/dash-layout.json');
// $state === ['0.collapsed' => true, '1.collapsed' => false]
```

#### Boxer example

```php
use SugarCraft\Dashboard\Layout\Boxer\{Boxer, Node};
use SugarCraft\Dashboard\State\Persistence;

$rootNode = Node::horizontal(Node::leaf('/root/panel-1'), Node::leaf('/root/panel-2'));
$boxer = Boxer::tree($rootNode);

$persistence = new Persistence();

// Persist which nodes are collapsed in the tree
$boxer->persistState($persistence, '/tmp/dash-tree.json', [
    '/root/panel-1' => true,
    '/root/panel-2' => false,
]);

// Restore
$collapsed = $boxer->restoreState($persistence, '/tmp/dash-tree.json');
```

### Schema

Saved files use a versioned JSON envelope:

```json
{
  "version": 1,
  "data": { ... }
}
```

The `version` field allows future schema migrations without breaking existing
saved state files.

---

## Testing your extension

Use `BaseModule` subclasses directly in unit tests:

```php
use SugarCraft\Dashboard\Modules\Clock\ClockModule;
use SugarCraft\Dashboard\Modules\Clock\TickMsg;
use SugarCraft\Core\Msg;

$module = new ClockModule(showDate: true);
$this->assertSame('clock', $module->name());
$this->assertSame([20, 5], $module->minSize());

// Drive update cycle
[$next, $cmd] = $module->update(new TickMsg());
$this->assertInstanceOf(ClockModule::class, $next);

// Generic Msg also works (module checks instanceof TickMsg internally)
[$next, $cmd] = $module->update(new class implements Msg {});
$this->assertInstanceOf(ClockModule::class, $next);
```

For the `Registry`, call `Registry::reset()` in test teardown to avoid
cross-test pollution:

```php
use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Registry\Registry;

final class RegistryIsolationTest extends TestCase
{
    protected function tearDown(): void
    {
        Registry::reset();
        parent::tearDown();
    }
}
```

---

## Versioning policy

| Surface | Stability |
|---------|------------|
| `Module`, `BaseModule`, `LegacyModule`, `LegacyModuleAdapter` | Stable |
| `Registry` | Stable |
| `Plugin\*` | Stable |
| `Modules\*` (built-in modules) | Stable |
| `@internal` classes | Not covered by semver |

---

## Foundation namespace — dual-SSOT primitives

`SugarCraft\Dashboard\Foundation\*` carries the internal primitives
sugar-dashboard uses internally. Most of these are **intentionally distinct**
from same-named canonical types elsewhere in the monorepo — the two
families grew independently, so their API shapes differ.

| Dash Foundation | Canonical sibling | Status | Why distinct |
|-----------------|-------------------|--------|--------------|
| `Foundation\Color` | `\SugarCraft\Core\Util\Color` | **Alias** — same class via `class_alias` | True duplicate; sugar-dashboard now redirects via shim. Prefer the Core FQN in new code. |
| `Foundation\Style` | `\SugarCraft\Style\Style` | Both canonical | Dash carries `toAnsi(ColorProfile)` + public `?Color $foreground/$background`; Sprinkles carries padding/margin/borders + private `$fg/$bg`. Consumers access `$style->foreground->r` on the Dash shape. |
| `Foundation\Theme` | `\SugarCraft\Style\Theme` | Both canonical | Dash has 10 color slots + `bar()/text()/fg()/bg()/color()/highlight()` helpers; Sprinkles has 13 color slots (adds muted/info/border/separator/cursor) with readonly properties only. |
| `Foundation\Rect` | `\SugarCraft\Core\Rect` | Both canonical | Dash uses the rectmath bounds model (`minX, minY, maxX, maxY`); Core\Rect uses an offset+size model (`x, y, width, height`). Choose by the geometry model your code needs. |
| `Foundation\Buffer` | `\SugarCraft\Vt\Buffer\Buffer` | Both canonical | Dash Buffer is an immutable ANSI renderer (`Sizer`/`Drawable`); Vt Buffer is a mutable VT-output grid for terminal emulation. | <!-- @rename-keep -->
| `Foundation\Cell` | `\SugarCraft\Vt\Cell\Cell` | Both canonical | Dash Cell holds `(rune, Style)`; Vt Cell holds `(grapheme, Sgr, continuation, hyperlink)`. | <!-- @rename-keep -->
| `Foundation\StyleParser` | `\SugarCraft\Style\StyleParser` | Both canonical | Parses the same `[text](fg:red,bg:blue)` syntax, but produces Dash `Cell/Style` (which expose public `?Color $foreground`). NOT drop-in compatible with `Sprinkles\StyleParser`. |

**Implication for extension authors.** When implementing a custom `Module`
or wrapping a sugar-dashboard component, use the `SugarCraft\Dashboard\Foundation\*`
imports — not the Sprinkles/Core/Vt siblings. Type signatures across
sugar-dashboard assume the Dash shapes. The exception is `Color`, which is
the same class via alias and can be imported from either namespace.

Rationale notes live in `sugar-dashboard/CALIBER_LEARNINGS.md` entries
`[pattern:dual-foundation-ssot]`, `[pattern:dual-style-ssot]`,
`[pattern:dual-theme-ssot]`, `[pattern:dual-rect-models]`,
`[pattern:dual-buffer-roles]`, `[pattern:dual-cell-shapes]`.

---

## Interactive dashboard example (`examples/dashboard-live.php`)

`sugar-dashboard/examples/dashboard-live.php` is the canonical end-to-end example
of the `Module` + `Core\Model` + `Program` stack. It wires together:

| Component | Role |
|-----------|------|
| `DashboardModel` implements `Model` | Root model driven by `Program`; holds modules, `FocusManager`, `Boxer` |
| `Boxer` | Address-tree layout engine; `Node::horizontal()` assembles panels |
| `FocusManager` | Tracks which panel has keyboard focus; `focusNext()`/`focusPrevious()` for Tab/arrow rotation |
| `ClockModule` / `SystemModule` / `WeatherModule` | Three panels each implementing `Module` (init/update/view) |
| `ProgramOptions` | `useAltScreen`, `catchInterrupts`, `hideCursor`, `openTty` for TTY session |
| `Cmd::tick` | Per-panel periodic refresh: Clock at 1Hz, System at 2Hz, Weather at 30min |

### Message routing

`DashboardModel::update()` uses `msgToAddress()` to direct tick Msgs to the
correct module:

```php
use SugarCraft\Core\Msg;
use SugarCraft\Dashboard\Modules\Clock\TickMsg as ClockTickMsg;
use SugarCraft\Dashboard\Modules\System\RefreshMsg as SystemRefreshMsg;
use SugarCraft\Dashboard\Modules\Weather\TickMsg as WeatherTickMsg;

final class DashboardModel
{
    /**
     * Map a Msg type to the address of the module that handles it.
     * Returns null if the msg should be broadcast to all modules.
     */
    private function msgToAddress(Msg $msg): ?string
    {
        return match (true) {
            $msg instanceof ClockTickMsg => '0',
            $msg instanceof SystemRefreshMsg => '1',
            $msg instanceof WeatherTickMsg => '2',
            default => null,  // broadcast to all
        };
    }
}
```

Unknown Msgs (or `WindowSizeMsg`) are **broadcast** to all modules — they
each return `[self, null]` if they don't handle the msg.

### Keyboard handling

`handleKey()` intercepts `KeyMsg` before routing:

- `q` / `Ctrl-C` → return `false` so `update()` handles `QuitMsg`/`InterruptMsg`
- `Tab` / `Shift+Tab` → `FocusManager::focusNext()`/`focusPrevious()`
- `Up/Down/Left/Right` → `FocusManager::focusNext()` (all four cycle)

`DashboardModel` does **not** keep its own tick — it just routes tick Cmds
from the individual modules.

### Running the example

```bash
php examples/dashboard-live.php
```

The example checks `stream_isatty(STDOUT)` and exits cleanly in CI/pipe
environments rather than blocking on TTY input.
