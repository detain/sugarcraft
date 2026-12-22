<img src=".assets/icon.png" alt="candy-starter" width="160" align="right">

# CandyStarter

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-starter)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-starter)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-starter?label=packagist)](https://packagist.org/packages/sugarcraft/candy-starter)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

![Terminal recording: the counter app — Up/Down change the count, q/Esc/Ctrl+C quits](.vhs/start.gif)

Template repo for bootstrapping a SugarCraft TUI app — part of the [SugarCraft](https://sugarcraft.github.io) family of terminal libraries and apps. What you fork is called the **template** throughout this README (the published package is `sugarcraft/candy-starter`); start from it and you have a working app.

```bash
composer create-project sugarcraft/candy-starter my-app --stability=dev
cd my-app
./bin/start
```

Run it and you'll see a working counter — quit with `q`, `Esc`, or Ctrl+C. Replace `src/Counter.php` with your own `Model` and keep editing.

## What you get

Every shipped file, and what it demonstrates:

```
my-app/
├── composer.json         # type: project — requires sugar-core + sugar-style
├── phpunit.xml           # failOnWarning gate; tests scan tests/, coverage spans src/
├── LICENSE               # MIT
├── README.md             # this walkthrough
├── CALIBER_LEARNINGS.md  # template gotchas for AI-agent config sync (fine to delete downstream)
├── .gitignore            # vendor/, composer.lock, phpunit caches, *.gif except !.vhs/start.gif
├── .assets/icon.png      # icon for the docs site
├── bin/start             # entry point — Program(new Counter()) + stopSignal() exit tail (128+N)
├── src/
│   ├── Counter.php       # demo Model: up/down/quit, styled border
│   └── Lang.php          # i18n loader — copy it when forking and change NAMESPACE
├── lang/                 # ar.php cs.php de.php en.php es.php fr.php it.php ja.php ko.php nl.php pl.php pt-br.php pt.php ru.php tr.php zh-cn.php — 16 locales mirroring the same two keys; en.php is the source
├── examples/             # async-and-subscriptions.php (tick subscriptions + both promise doors, CI-runnable) and headless.php (no-terminal scripted reference)
├── tests/
│   ├── AsyncSubscriptionExampleTest.php   # lints and runs each example, pins announce tokens and exit
│   ├── BinStartExecutionTest.php          # runs the real bin under script(1) — readiness, quit keys, external SIGINT
│   ├── BinStartExitTailTest.php           # pins the bin's stopSignal() exit tail (128+N)
│   ├── CounterTest.php                    # pinned behavior matrix — the test-shape reference
│   ├── LangTest.php                       # locale lookup, placeholder formatting, fallback to en
│   ├── LocaleParityTest.php               # every locale ships the same key set — bump the pinned count when locales change
│   ├── ModelContractDocumentationTest.php # README fence vs interface drift guard
│   ├── ReadmeSnippetsTest.php             # lint+execute every README php fence
│   └── SiteBodyTruthTest.php              # docs site body claims re-checked against the repo; README census vs tracked files
└── .vhs/
    ├── start.tape        # CI gif recording of the running app
    └── start.gif         # the rendered demo (kept tracked by .gitignore's !.vhs/start.gif; CI regenerates)
```

`bin/start` is a handful of meaningful lines: load the autoloader, build your `Model`, wrap it — `new Program(new Counter())` — and call `run()` on the instance. The Program harness owns the event loop, render tick, signal installation, raw-mode setup, and alt-screen lifecycle; you only write Models.

The exit tail then checks `stopSignal()`:

- **Signal-stopped run** — exits `128+N`: 130 after SIGINT, 143 after `kill`.
- **Cooperative quit** — exits `0`.
- **Ctrl+C is cooperative** — on a raw-mode tty the keypress reaches `update()` as a `KeyMsg` and the demo exits through `Cmd::quit()`, so 130 is the OS-delivered-signal path only (`kill -INT`, or a terminal whose raw-mode setup never landed).
- **The tail presumes `ext-pcntl`** — without it `sugar-core` installs no POSIX handlers, so a signal takes its default disposition and kills the process mid-run: the tail never executes and `stopSignal()` never answers, leaving only the cooperative `0` reachable. On Windows, where pcntl never exists, the console Ctrl handler stops the program through that same cooperative path.

Inside the monorepo the same script runs as `cd candy-starter && bin/start` once the package-local vendor exists (per-lib `composer install`, or `php ../scripts/refresh-deps.php --mode=linked` from inside the package — equivalently `php scripts/refresh-deps.php --mode=linked` from the repo root).

The autoloader resolves relative to the script's own file — the one `<package>/vendor/autoload.php` candidate — not the working directory, so `bin/start` runs from anywhere once the vendor is in place.

## Requirements

Two assumptions, nothing else:

- **Extensions.** PHP 8.3+ with `ext-intl` and `ext-mbstring` (both hard-required by `sugar-core`) and `ext-ffi` (required by `sugar-pty`, which arrives transitively via `sugar-core`). On Windows, `sugar-pty`'s FFI termios backend requires PHP 8.4+. The template declares no `ext-*` of its own; `composer` fails loudly with a platform error if one is missing — enable it with your distro's `php-intl` / `php-mbstring` / `php-ffi` packages (`pecl install ffi` where FFI isn't bundled).
- **Terminal.** A TTY-capable terminal is assumed for interactive use. Color is auto-detected and, since the demo emits no palette at all, it renders cleanly in monochrome — see the `openTty` note under "Running without a terminal" for piped-stream setups. That auto-detection is the limit of the terminal adaptation: the harness emits DEC private-mode escapes unconditionally, and box-drawing and cursor support are not probed, so under `TERM=dumb` expect raw control-sequence garbage rather than a graceful degrade — run the demo in a real terminal.

Packagist carries only `dev-master` today, so the quickstart passes `--stability=dev` — `create-project` refuses a dev-only package unless told to accept it. The equivalent command shape is `composer create-project sugarcraft/candy-starter:dev-master my-app`. Release tags (`candy-starter/v*`) do not exist yet, and the template itself ships no committed lock — the shipped `.gitignore` excludes it — so `dev-master` is the only channel and the flag stays required; once you have forked, reproducibility comes from the `composer.lock` you commit under Forking item 4.

## Anatomy of a SugarCraft Model

A `Model` class must **implement four** required methods — omit any one and PHP refuses to instantiate your class with a `contains 1 abstract method` fatal:

```php
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Subscriptions;

final class Greeter implements Model
{
    public function init(): ?\Closure { return null; }                     // optional startup Cmd (timers, fetch...)
    public function update(Msg $msg): array { return [$this, null]; }      // [next Model, optional Cmd]
    public function view(): string { return 'hello'; }                     // the current frame
    public function subscriptions(): ?Subscriptions { return null; }       // live Msg sources (ticks, streams...)
}
```

Only the *return* of `init()` is optional — the method itself is required, and returning `null` just means "no startup Cmd". `subscriptions()` is likewise required; return `null` when the model needs no subscriptions. And note the fence above narrows `view(): string` deliberately. The interface's contract is `string|View`, and the `View` value object carries extras a plain string frame cannot express:

- cursor placement and shape
- window title
- taskbar progress (OSC 9;4)
- terminal foreground/background colors (OSC 10/11)
- a per-frame mouse-tracking mode
- focus reporting
- bracketed paste
- a pixel-graphics image layer

A plain-string app may narrow — but if you ever want any of those extras, your return type must widen back to `string|View`.

This shape is the Elm-style Model–Update–View architecture — `src/Counter.php`'s class docblock carries its canonical definition, and the demo implements it. The demo schedules only `Cmd::quit()`; `sugar-core`'s `Cmd` also offers `every()`, `tick()`, `promise()` and friends — return one from `init()` or `update()` and the harness runs it, feeding whatever `Msg` it produces back through `update()`.

`update()` returns the next `Model` — a fresh instance whenever state changes, the current one whenever it doesn't. It never mutates `$this`: that's why the demo declares `public readonly int $n`, and why the "no change" arm can honestly return `$this`.

### Beyond keys

Keys are not the only traffic `update()` sees. The harness also dispatches `WindowSizeMsg` (once at startup, then on every resize) — the demo's one fixed box needs no layout recompute, so it drops them, but any width-aware app must capture that Msg **before** its key filter or resize handling is dead on arrival. Async work reports failure as an `ExceptionMsg` — whether you scheduled it with `Cmd::promise()` or it rides a `WorkerCmd`-backed promise — and through that single channel only: a Model that swallows it loses its errors in silence. `src/Counter.php` sketches both arms, commented, at the top of `update()`.

### Getting Msgs in

`update()` only ever sees what the harness dispatches, and there are exactly four doors in. The terminal is the first: keystrokes, mouse events, resizes and pastes arrive as `Msg` objects with no work from you. The other three are yours to wire — and the `bin/start` promise that "you just write the Model" holds only because they exist:

- **`subscriptions()` — the live-source seam.** The required interface method is not decoration. Return a `Subscriptions` collection — e.g. `(new Subscriptions())->withTick('clock', 1.0, $produce)` (also `withKey`, `withSignal`, `withCustom`; each `produce` is a `Closure(): Msg`) — and the harness starts every entry, re-diffs the set after each `update()` cycle (starting new ones, cancelling dropped ones), and dispatches whatever a subscription's `produce` returns, for as long as it stays in the set. The demo returns `null`: nothing live, nothing to reconcile.
- **A promise that resolves to a Msg.** `Cmd::promise($factory)` runs work off-loop; when its promise resolves **with a `Msg`**, the harness dispatches that Msg straight into your `update()` (resolving `null` dispatches nothing), and a rejection arrives as an `ExceptionMsg` — the failure channel named above.
- **`Program::send()`.** Public on the harness, and not a test-only back door — the harness itself uses it, e.g. its resize poll injects `WindowSizeMsg` through `send()`. Anything holding the program handle can push a Msg onto the running loop; a `send()` issued before `run()` is buffered and drained when the loop starts.

The demo opens none of these doors (no subscriptions, no promises, no external `send()` caller) — and before any door opens at all, the harness dispatches boot Msgs (`EnvMsg`, `ColorProfileMsg`, an initial `WindowSizeMsg`) that every `Model` must tolerate; "Beyond keys" shows the branching. Every real app wires at least one door, and they are how non-keyboard traffic reaches the Model. The first two together are what `examples/async-and-subscriptions.php` exists for: a tick subscription drives a scripted Model with no keystrokes, and both `Cmd::promise()` outcomes are painted — a resolve that lands as a dispatched Msg, a rejection that surfaces as `ExceptionMsg`. Run it like the app (`php examples/async-and-subscriptions.php`); it quits on `q`/`Esc`/`Ctrl+C` like the counter, and a piped run stops itself when its script finishes, so CI can execute it too.

### Trust boundary

`Program` writes whatever `view()` returns to the terminal **unmediated**. The styled frame is the one place your bytes become the user's screen. So render only text you control.

Text from outside — file contents, network responses, another user's input — goes through a sugar-core sanitizer first: `use SugarCraft\Core\Util\Sanitize;`, then whichever of its three policies the destination calls for. In short: `untrusted()` is the plain terminal-control sweep, `untrustedForDisplay()` layers on the CR and invisible-format handling multi-line panes need (see the log-tail note in "Common next steps"), and `untrustedForMarkedFrames()` additionally sweeps the zone sentinels a frame carrying image/mouse-marker machinery needs. `src/Counter.php`'s `view()` carries the per-policy detail — it is the code — and raw SGR and OSC-8 payload is an injection surface under all three, not a payload to pass through.

The demo renders an integer it owns, so it needs none — but the line where your app starts rendering the world is exactly the line this rule bites. The fleet-wide law is hubbed in [docs/TRUST-BOUNDARY.md](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md); the template keeps the short form.

## Common next steps

| Want to…                          | Reach for…                              |
|-----------------------------------|-----------------------------------------|
| Add a text input                  | `sugarcraft/sugar-forms` — `TextInput`   |
| Show a spinner while loading      | `sugarcraft/sugar-forms` — `Spinner`     |
| Render Markdown help text         | `sugarcraft/sugar-markdown` — `Renderer` |
| Tail a log into a scrollable pane | `sugarcraft/sugar-forms` — `Viewport`    |
| Build a multi-page wizard         | `sugarcraft/sugar-forms` — `Group`       |
| Plot a sparkline                  | `sugarcraft/sugar-charts` — `Sparkline`  |
| Style the frame (bold, faint, color) | `sugarcraft/sugar-style` — `Style`, `Theme` |
| Translate your UI strings         | Already wired: the demo frame reads `Lang::t('frame.count', ['n' => $n])` / `Lang::t('frame.hint')` from `lang/<code>.php` (16 locales, `bin/start` calls `T::setLocale(T::detect())`). Add keys to `lang/en.php` and mirror them in every locale file — `LocaleParityTest` fails on drift; codes in [LOCALES.md](https://github.com/detain/sugarcraft/blob/master/LOCALES.md). The set is regional-variant discretionary by choice (LOCALES.md law): `pt-br.php` ships as a genuinely divergent Brazilian revision, and `zh-tw.php` is deliberately absent — Traditional-Chinese readers fall back to `en` until a divergent translation lands (dated decision, 2026-12-16) |
| Make it `ssh`-accessible          | `sugarcraft/sugar-ssh-server`            |

One pattern the demo already models for you: its frame `Style` is built once into a static, and the memoize-at-the-boundary shape is what any constant decoration wants.

One trust note for the log-tail row: multi-line external text is exactly where CR-overwrite and bidi spoofing apply — pipe log contents (or any other foreign stream) through `Sanitize::untrustedForDisplay()` before it reaches a pane: the `untrusted()` sweep plus CR-to-LF conversion and invisible-format marking (sugar-core).

Add the dep, import its classes, return them from `view()`. Most are renderers on the shared `Style`-based vocabulary — but a few of them are not render-only: `sugar-ssh-server` runs an authenticated server around your Program, and `sugar-core`'s `Lang` registers its locale dir on first use and reads the locale files lazily per locale (memoized after the first lookup). Check each package's own README for setup and side effects instead of assuming the render-on-call shape. The demo itself covers the happy path only — one static frame, no color anywhere (the frame is rounded border glyphs, not a palette), and no loading or empty state — and the rows above are where you take it from there.

## Forking checklist

The seven things you actually have to change after `create-project`:

1. `composer.json` — rename `name` (and `description`) to your app.
2. `bin/start` — swap the `use App\Counter;` import and the `new Counter()` inside the `new Program(...)` call for your own Model.
3. `src/` and `tests/` — replace the demo Model and its matrix; keep the `App\` / `App\Tests\` namespaces or update the PSR-4 prefixes in `composer.json` to match. Also delete or adapt the three documentation guards that ship here (`ReadmeSnippetsTest`, `ModelContractDocumentationTest`, `SiteBodyTruthTest`): they pin *this* README and site page against the interface, and go red the moment your app stops being this tutorial.
4. `composer.lock` — the shipped `.gitignore` ignores it, which is right for this template repo but wrong for the app you fork it into: apps ship a lockfile for reproducible, auditable builds. Delete the ignore line and commit the lock.
5. Sibling deps (`sugarcraft/sugar-core`, `sugarcraft/sugar-style`) ride `dev-master` — deliberately bleeding-edge so the template never goes stale — and there is no released constraint to pin them to yet: every SugarCraft sibling is dev-only until its first `v*` tag is cut. Your reproducibility lever is the committed `composer.lock` from item 4; switch to released constraints only once tags exist.
6. Re-run `vendor/bin/phpunit` (or `composer test` — the template ships that script alias).
7. `src/Lang.php` and `lang/` — the i18n seam the code commands: rename `NAMESPACE` in `src/Lang.php` to your app's name, or consciously delete that class together with the `lang/` tree — and if you trim locales, bump the `16` in `LocaleParityTest::testSixteenLocalesShip()` in the same breath. The parity guard counts shipped locales and will not move on its own.

## Testing

Inside a `create-project` app the dependencies are already installed — just:

```bash
vendor/bin/phpunit
```

From a plain clone, install first (`composer install`), then the same command.

The included `tests/CounterTest.php` shows how to test `update()` deterministically by constructing `Msg` objects directly. No event loop, no terminal, no mocking — just call methods and assert the returned tuple.

### Running without a terminal

The template's own files read no environment variables — configuration is in code, via `ProgramOptions` (see `sugar-core`). The harness is a different story: `Program` hands `update()` a full `EnvMsg` snapshot at boot and probes color support via `ColorProfileMsg`. The shipped demo runs on plain defaults; the knobs, one per line:

- **`$environment`** — override the boot `EnvMsg` snapshot if it matters to you.
- **`useAltScreen`** — alt-screen takeover, off by default, so the demo renders on the main screen; the distinct `inlineMode` knob is also off.
- **framerate** — 60 fps.
- **`hideCursor`** — `true` is the default; pass `hideCursor: false` to leave the cursor visible.
- **mouse tracking / alt-screen** — reached only when you pass the options yourself.
- **`exitOnStdinEof`** — raw mode is enabled only when the input stream is a terminal: run with piped stdin (`php bin/start < /dev/null`, cron, CI) and the program won't get raw mode; it quits cleanly at EOF (exit 0). Pass `new ProgramOptions(exitOnStdinEof: false)` to keep running. Note that `cmd | cat` redirects only the output, so stdin stays the tty.
- **`openTty`** — pass `new ProgramOptions(openTty: true)` to grab the terminal itself (`/dev/tty`, on Windows the console) for input on piped streams; it swaps the output to the terminal as well, so frames stop reaching your pipe. On Windows this needs stdout or stderr on the console: with both redirected the program stays on the streams it was given, as it does on POSIX without a controlling terminal.

For a scripted or cron run with no terminal, the reference is `php examples/headless.php </dev/null>`: it drives `Counter::update()` from a fixed key list, prints one line per key and then the final frame, and exits 0 when the list is spent.

## Panic handler (optional)

SugarCraft supports an opt-in panic handler that catches uncaught exceptions and displays a styled backtrace when the app crashes. To enable it:

```bash
composer require sugarcraft/sugar-log
```

Then uncomment the panic handler block in `bin/start`:

```php
// use SugarCraft\Log\Log;
// Log::installPanicHandler();
```

> **Note:** In a monorepo development setup, add a path-repo to `composer.json` `repositories[]` first:
> ```json
> { "type": "path", "url": "../sugar-log", "options": { "symlink": true } }
> ```
> That block is development scaffolding only — **never ship it**. Remove it before publishing, or before any `composer create-project` of your app: a path repository in a published manifest is a hard fatal for every consumer, who has no `../sugar-log` next to their project.

One more production note about the handler itself: the styled backtrace prints absolute paths and the arguments of every frame — exactly what you want while debugging, and sensitive data if a crash ever renders on a shared or recorded terminal. For shipped apps, configure `sugar-log` to route uncaught errors to a log sink (file, syslog) and reserve on-screen backtraces for debug builds.

## License

MIT.

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
