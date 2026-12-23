<img src=".assets/icon.png" alt="candy-sql" width="160" align="right">

# CandySql

> Formerly published as `sugarcraft/candy-query` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Query\` → `SugarCraft\Sql\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=candy-sql)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=candy-sql)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/candy-sql?label=packagist)](https://packagist.org/packages/sugarcraft/candy-sql)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->


![demo](.vhs/play.gif)

Terminal SQL client on the SugarCraft stack for PHP 8.3+ — MySQL, MariaDB, PostgreSQL and SQLite, with Workbench-style admin dashboards.

```bash
composer require sugarcraft/candy-sql
```

## Contents

- [CLI usage](#cli-usage)
- [Saved connections](#saved-connections)
- [Terminals and non-tty use](#terminals-and-non-tty-use)
- [Keys](#keys)
- [Editing table data](#editing-table-data)
- [Architecture](#architecture)
- [Connection factory](#connection-factory)
- [Schema introspection](#schema-introspection)
- [Query plan viewer](#query-plan-viewer)
- [Admin providers](#admin-providers)
- [Result table](#result-table)
- [Server Status page](#server-status-page)
- [Performance Reports](#performance-reports)
- [Performance Schema Setup](#performance-schema-setup)
- [Alerting](#alerting)
- [Resilience](#resilience)
- [Status-Snapshot History (default-on in the launcher)](#status-snapshot-history-default-on-in-the-launcher)
- [Accessor deprecation (2026-10-24)](#accessor-deprecation-2026-10-24)
- [Deprecations and 2.0.0 removals](#deprecations-and-200-removals)
- [Internationalization](#internationalization)
- [Accessibility](#accessibility)
- [Known limitations](#known-limitations)
- [Demos](#demos)
- [DatabaseInterface](#databaseinterface)
- [Test](#test)
- [Credits & inspiration](#credits--inspiration)

## CLI usage

First run, no database at hand: `php examples/play.php` seeds an in-memory
SQLite instance (`users`/`posts`) and opens the Tables browser over it — the
Admin dashboard belongs to MySQL/PostgreSQL servers (on SQLite the pane answers
through the empty-context fallback documented under *Key routing*). Invoked with
no arguments, the launcher presents a picker of your saved connections when the
stdout is a terminal and at least one entry exists (see
[Saved connections](#saved-connections) below); in every other case it prints
a one-line `USAGE:` reminder and exits 2;
`bin/candy-sql --help` prints the full flag table (exit 0) and `--version`
prints the build stamp (exit 0).

```bash
# (the `bin/candy-sql` form below assumes a monorepo checkout — installed as a
#  composer dependency the launcher is at `vendor/bin/candy-sql`, same flags)
# SQLite via bare path (inferred as Flavor::Sqlite)
bin/candy-sql app.sqlite

# Password via environment instead of argv — the preferred shape whenever a
# password is needed (keeps the secret out of /proc/<pid>/cmdline)
CANDY_SQL_PASS=secret bin/candy-sql --driver=mysql --user=root --db=mydb

# Any DSN — MySQL, PostgreSQL, SQLite (flags use --key=value form)
bin/candy-sql --dsn=mysql://user:pass@localhost:3306/dbname
bin/candy-sql --dsn=pgsql://user:pass@localhost:5432/dbname
bin/candy-sql --dsn=sqlite:///absolute/path/to/db.sqlite

# The same DSN strings also ride as the positional argument (no --dsn= prefix
# needed), and :memory: dials a throwaway database that is never a file:
bin/candy-sql mysql://user:pass@localhost:3306/dbname
bin/candy-sql sqlite://:memory:

# Individual flags (no DSN)
bin/candy-sql --driver=mysql --host=localhost --port=3306 --user=root --db=mydb

# Status-snapshot history: on by default at $HOME/.candy-sql/history.db
bin/candy-sql app.sqlite --no-history
bin/candy-sql app.sqlite --history=/var/tmp/my-history.db

# Saved connection by name (interactive no-arg launch opens the picker)
bin/candy-sql --connect=prod
```

Supported drivers are `sqlite`, `mysql` and `pgsql` (`ConnectionFactory::SUPPORTED_DRIVERS`); anything else — including
`sqlsrv://` DSNs — throws at parse time. A SQLite path must name an **existing** file: `SqliteDatabase::open()`
hard-refuses nonexistent paths rather than silently creating an empty database that loses every write at exit.
The same no-create law now guards **every** SQLite file the launcher dials, not just the bare-path form —
positional DSN, `--dsn=sqlite:///path`, and `--driver=sqlite --db=path` all route through
`ConnectionFactory::createSqlite()`, which answers the identical `no such SQLite file` refusal before PDO's
create-on-open default can mint an empty database (`:memory:` stays exempt) — point at a real file or
import first (e.g. `sqlite3 fresh.sqlite < dump.sql`).

**Extensions.** The composer manifest hard-requires `ext-pdo_sqlite` and `ext-sqlite3`, while `ext-pdo_mysql` and
`ext-pdo_pgsql` are only *suggested* — they are optional per-server features a plain install may not need. In practice:
every SQLite shape above works out of the box, but a MySQL or PostgreSQL target requires the matching PDO driver
installed in the runtime first (`pdo_mysql` for `--driver=mysql` / `mysql://` DSNs, `pdo_pgsql` for
`--driver=pgsql` / `pgsql://` DSNs); when it is missing, the connect fails with PDO's `could not find driver` before
any of the app's own gates run.

**Timeouts.** `ext-pcntl` arms the SIGALRM-based query timeout (`StatementTimeout`); without it the timeout degrades
to the driver's network timeout instead of the configured deadline (Windows and slim Docker php-cli images are the
usual pcntl-less hosts). **Async transport.** `react/mysql` is pinned to an untagged `0.7.x-dev` by documented
law (see `ReactMysqlConnection`; revisit rule there) — the launcher boots with a `class_exists` guard so a
branch-HEAD break answers as one named refusal at launch instead of failing mid-pane.

`App::start($db, Flavor $flavor = Flavor::Sqlite, ?HistoryRecorder $historyRecorder = null, ?string $sslMode = null)` accepts an
optional `$flavor` override, an optional history recorder (the launcher builds one itself — see Status-Snapshot History), and an optional
`$sslMode` override: unset, the MySQL ssl-mode is derived from a real `MysqlDatabase` handle to feed the TLS gate (see the
*MySQL SSL* note under [DSN format](#dsn-format) below); the explicit string exists as a test seam because `MysqlDatabase` is final with a private constructor.

## Saved connections

Named servers live in `$XDG_CONFIG_HOME/candy-sql/connections.json`
(falling back to `$HOME/.config/candy-sql/connections.json`), written once
and dialed forever with `--connect=<name>` — or chosen interactively by a
no-arg launch. The directory is created 0700 and the file 0600; a
pre-existing readable file is tightened on load, never loosened.

```json
{
  "connections": {
    "prod":  {"driver": "mysql", "host": "db.example.com", "port": "3306",
              "user": "app", "db": "shop", "ssl-mode": "verify_identity",
              "pass-env": "PROD_DB_PASS"},
    "local": {"driver": "pgsql", "host": "127.0.0.1", "port": "5432",
              "user": "pg", "db": "dev"},
    "scratch": {"driver": "sqlite", "db": "/tmp/scratch.sqlite"}
  }
}
```

Allowed fields are `driver`, `host`, `port`, `user`, `db`, `ssl-mode` and
`pass-env`; unknown fields, unsupported drivers, non-numeric ports and
malformed names are refused by name (one line, exit 2 — never a stack
trace). **Passwords are never stored on disk:** an entry points at an
environment variable via `pass-env`, read at dial time; a `pass` field in
the file is a hard refusal that says so. Without `pass-env`, the global
`CANDY_SQL_PASS` fallback behaves exactly as with individual flags.
`--connect` cannot be combined with explicit connection arguments.

## Terminals and non-tty use

The launcher is an interactive terminal program. With stdout not a
terminal — a pipe, a redirect, CI capture — it dials the connection, then
refuses with exit 2 and one honest line instead of streaming alt-screen
and color bytes forever. `--help`, `--version` and the input-refusal
messages are plain text and unaffected. To drive candy-sql from a script,
run it under a pty (`script -qec 'candy-sql app.sqlite' /dev/null`), or
render headless from library code — `ResultTable::renderPlain()` and the
embeddable renderer exist for exactly that. Colour inside a real terminal
follows sugar-core's detection authority (`NO_COLOR`, `TERM=dumb`,
`COLORTERM`), so styling collapses gracefully on limited terminals rather
than spraying unreadable bytes.

## Keys

| Key                | Action                                          |
|--------------------|-------------------------------------------------|
| `Tab`              | Cycle pane (Tables → Rows → Query → Admin)      |
| `↑/↓` or `j/k`     | Move cursor in active list pane                 |
| `↑/↓` (query pane) | Move the editor cursor between lines (chars reach the buffer, so this never scrolls a list here) |
| `←/→` or `h/l`     | Move the Rows pane's cell cursor between columns, scrolling the grid to keep it in view (`App::handleRowsKey`) |
| `PgDn` (Tables or Rows pane) | Page the table preview forward one 100-row server-side window (SQL-O11; inert for a query-pane result and while the `/` filter line is open) |
| `PgUp` (Tables or Rows pane) | Page the table preview back one 100-row server-side window (SQL-O11; the status line counts `page X (rows a–b)`) |
| `e` (Rows pane)    | Edit the cell under the cursor — table preview only; shows the `UPDATE`, writes on `Enter` (see *Editing table data*) |
| `o` (Rows pane)    | Insert a row: `Enter` steps through the columns (empty = `DEFAULT`), then confirm |
| `D` (Rows pane)    | Delete the row under the cursor — shows the `DELETE`, writes on `Enter` |
| `y` (Rows pane)    | Yank the cell under the cursor (not the row) to the terminal clipboard via OSC 52; a TERM that cannot carry the sequence (dumb / Linux console / unset) never sees the bytes and the status line prints the cell's plain text instead (SQL-O20) |
| `Enter` / `Space` (Tables pane) | Load the highlighted table into the rows pane; the Rows pane arms no Enter/Space at all (SQL-O16 — the legends list only keys an arm consumes) |
| `Enter` (query pane) | Insert a newline in the editor — run with `Ctrl+R`/`Ctrl+E`/`Ctrl+Enter` (`App::beginRunQuery`) |
| `Ctrl+R`           | Run the SQL in the query pane                   |
| `Ctrl+E`           | Run the SQL in the query pane                   |
| `Ctrl+Enter`       | Run the SQL in the query pane (alias of `Ctrl+R`/`Ctrl+E`) |
| `Ctrl+F`           | Save the query pane's text to the favorites list (session state — see disclosure below) |
| `Ctrl+Shift+F` | Remove the current query from favorites |
| `Backspace`        | Delete last character (query pane)              |
| `x` / `i` (Tables or Rows pane) | Open the export / import file line — `x` needs rows on screen, `Ctrl+S` aliases its export half; while open, `Enter` submits and `Esc` closes (SQL-O07) |
| `H` (Tables, Rows or Admin pane) | Read the recorded status history — last-window counter trend folded into the Rows pane (SQL-O13) |
| `:tx …` (query pane, run with the run keys) | Transaction control on either transport: `:tx` or `:tx begin` opens, `:tx commit` closes, `:tx rollback` closes discarding the work (two-press, like the destructive-statement gate); the status bar carries a `[TX]` badge while open (SQL-O12; D26 option A, 2026-12-10: on the async transport `:tx` pins one dedicated connection for the transaction's lifetime — query-pane statements ride it, the shared pool never does, and placeholder-bound statements are refused while the pin is live) |
| run with `?` / `:name` placeholders in the statement (query pane) | Opens a per-parameter prompt line instead of running: `Enter` binds the typed value (an empty submit binds NULL), `Esc` or `Ctrl+C` cancels the whole prepared run without quitting, the last answer re-enters the run path — the destructive gate still arms on the placeholder text first. The statement reaches the server through `prepare`/`execute` bound, never concatenated; `?` and `:name` may not be mixed; bound runs execute synchronously (SQL-O23) |
| `?` (Tables, Rows or Admin pane) | Toggle the key-help overlay — the per-pane binding roster generated from the same routing table the legends and this page describe; ANY key closes it (`Ctrl+C` included, so help cannot quit the app). In the Query pane `?` stays a typeable rune (and the SQL-O23 placeholder mark) (SQL-O21) |
| `q` / `Esc`        | `Esc` cancels a running query first whenever one is in flight (any pane, SQL-O08, unless an open parameter prompt, `/` filter, file or edit line, an open admin page on the Admin pane or the `?` overlay holds the keyboard); otherwise `q`/`Esc` quit from the Tables and Rows panes only — inside Admin, `q` returns to Tables and `Esc` cancels an open modal dialog; inside the query pane `q` types |
| `Ctrl+C`           | Cancel the running query when one is in flight; quit when the app is idle (SQL-O08 superseded the old unconditional quit). Not while the `?` overlay is open (its next key, `Ctrl+C` included, only closes it), and an open parameter prompt takes it first (it answers `Ctrl+C` by cancelling the prepared run, SQL-O23) |

### Admin Dashboard Keys

| Key                | Action                                          |
|--------------------|-------------------------------------------------|
| `[p]`              | Pause/resume auto-refresh (global)              |
| `[r]`              | Every admin page: drops the shared query cache so the next tick re-reads live data, and forwards the key — Dashboard resets its counters, Connections refreshes the processlist, the remaining pages just take the cache drop (SQL-O16 truth pass) |
| `[j/k]` `[↑/↓]`    | Navigate rows down/up on the row-navigable pages (Variables, Connections, Reports, PerfSchema, Debug) |
| `[e]`              | Edit selected variable — dynamic vars only (Variables page): type new value, [Enter] confirm → [Enter] execute or [Esc] cancel. The dialog spells out the three scopes that `[p]` cycles: GLOBAL = runtime only (lost on restart), PERSIST = runtime + config file, PERSIST_ONLY = config file only (applies at next restart) |
| `[w]`              | Toggle read/write filter (Variables page)       |
| `[s]`              | Focus search input (Variables page)              |
| `[f]`              | Toggle hide-sleeping filter (Connections page)  |
| `[b]`              | Toggle hide-background filter (Connections page)  |
| `[i]`              | Toggle skip-full-info footer (Connections page)   |
| `K` / `X`          | Connections page: arm `KILL CONNECTION` / `KILL QUERY` for the selected thread (background/system threads are refused outright) |
| `[Enter]` / `[Esc]` | Connections page: `[Enter]` focuses the Details / Attributes / MDL detail-tab bar and opens a panel under it with the active tab's data for the selected thread; while it is focused `Tab` / `Shift+Tab` cycle the detail tabs and `1` – `3` jump to one (instead of cycling panes or picking an admin page), and `[Esc]` (or leaving the Admin pane) hands the keyboard back and closes the panel. A left click on a tab label activates that tab and opens its panel (candy-sql reports the mouse only while the Connections page is on screen, so every other pane keeps plain-drag text selection; on the Connections page most terminals still select text on Shift+drag). With the panel open the page stays inside the terminal height: the panel takes the rows the processlist leaves free, and when fewer than four are free the table shows fewer rows instead, so the key-hint line is never pushed off |
| `y`                | Fire the armed kill / staged PerfSchema commit — any other key cancels (fail-safe: a stray keystroke never kills a session) |
| `[c]`              | Stage commit of pending changes (PerfSchema page); `[y]` fires, any other key cancels |
| `[c]`              | Toggle column unit formatting (Reports page)    |
| `[x]`              | Build CSV of the current report into page state — not written to disk (Reports page; see disclosure below) |
| `[a]`              | Dismiss all pending alerts (Dashboard)          |
| `[c]` / `[f]`      | Debug page: clear the query log / toggle the error-pinned lane (SQL-O16 — both were undocumented) |
| `1` – `8`          | Switch admin page (see digit map below)         |

**Session-state-only surfaces (disclosed):** `Ctrl+F`/`Ctrl+Shift+F` add and remove
the current editor text in a session-scoped favorites list inside `QueryState`; each
chord reports its outcome on the status line (`saved (N)`, `already saved (N)`,
`removed (N)`, `not in favorites (N)`, `nothing to save`), but no pane renders the
list yet — closing the app drops them. `↑`/`↓` in the Query pane
recall executed statements from the capped history into an empty editor with a
`history N/M` status readout; a drafted query is never overwritten, and a recall
walk ends as soon as you edit. Likewise `[x]` on the Reports page regenerates
`ReportsPage::exportToCsv()` into the page object (readable via `lastExportCsv()`);
it still never touches the filesystem by itself — but since SQL-O07 the TUI does:
`Ctrl+S`/`x` (export) and `i` (import) open a file line that reads and writes
disk through the same `Db\Export\CsvExporter` API described under Exporters.

**Keys that do NOT work as labeled** — they exist in the page code, but the app never reaches them (the one exception: while a modal dialog is open, App hands every key to the page instead, and the dialog consumes or cancels it):

- The Variables and PerfSchema pages' own `Tab`/`Shift+Tab` tab-cycling handlers: `Tab` cycles the focus pane at the app level. Kept for standalone (non-app) use only.
- The Connections detail tabs are no longer on this list (AUD §2 #19): `[Enter]` focuses their bar, and while it is focused the page claims `Tab`, `Shift+Tab` and `1`–`3` ahead of the pane cycle and the page picker (`PageBase::claimsKey()`); `[Esc]` releases them. With the bar blurred, `Tab` and the digits keep their app-level meaning.
- The live in-app substitutes are the page-local keys App does delegate: `h`/`l` (or the arrows) cycle PerfSchema tabs, and the PerfSchema Easy Setup actions run on the `[` / `]` / `.` bracket trio (once-038: three keys — not a "pair", a misnomer its code comment echoed) — the same convention the Reports page uses for its own navigation.

> **Key routing** — the full `App::update()` dispatch order, arm semantics included, lives in [Architecture → Key routing](#key-routing).

> **MySQL / PostgreSQL only** — the Admin pane needs server introspection data. On SQLite, `App::adminPage()` finds no context to serve and falls back to `EmptyServerContext`: the variable, status and plugins accessors return empty sets, `statusVariablesTs()` reports `0.0`, `wasReset()` reports `false`, `refresh()` is a no-op, and `connection()` answers a `NullDatabase` handle that returns empty data and never throws (each leg pinned by `EmptyServerContextTest`). No context exposes a processlist accessor — those grids go through `Admin\Connections\ProcesslistProvider` — so run the admin panes against MySQL or PostgreSQL to see live content.

### Admin Page Digit Map

The admin sidebar is split into two sections (Management, then Performance). The admin digit handler accepts `1`–`9`; digits `1`–`8` select pages in display order, and any accepted digit with no page at that position (`9`) is ignored:

| Digit | Management Section | Digit | Performance Section |
|-------|--------------------|-------|----------------------|
| `1`   | Process List       | `5`   | Query Stats          |
| `2`   | Variables          | `6`   | Dashboard            |
| `3`   | Status             | `7`   | Table Stats          |
| `4`   | Debug              | `8`   | Performance Schema   |

Digit `4` selects **Debug** (a Management-section page); digit `8` selects **Performance Schema**. Display order and digit selection are both derived from `AdminPane::orderedCases()` — any code needing the mapping should call that method rather than hard-coding indices.

> **Page state survival** — Admin pages (Variables, Dashboard, Connections, etc.) preserve their in-memory state (active tab, cursor position, pending edits) across the admin poll cycle (1.0s tick, 1.0s fetch window — `CacheTtl::DASHBOARD`). Fresh server data is read from the shared `AdminQueryCache` on each render; only switching panes (digits `1`–`8`) rebuilds the page from scratch.

## Editing table data

The Rows pane of a **table preview** is an editable grid (SQL-O03; the model of
jorgerojas26/lazysql's change-cell / new-row / delete-row flow). `h`/`l` move a
reverse-video cell cursor; three chords act on it, each staging the exact
statement on the status line and writing nothing until `Enter` confirms (`Esc`
cancels at any stage, and while the line is open it owns the keyboard — `q`,
`Tab` and `x` are value letters there):

| Chord | Flow |
|-------|------|
| `e`   | The cell's current value is the starting buffer; type, `Ctrl+N` toggles NULL, `Enter` shows `UPDATE "t" SET "c" = 'v' WHERE "id" = 5`, `Enter` again commits. An unchanged value writes nothing. |
| `o`   | One prompt per column (name, declared type, `n/total`); `Enter` accepts, an empty entry leaves the column to its `DEFAULT`, `Ctrl+N` stores NULL; the full `INSERT` is shown before it commits. |
| `D`   | Shows `DELETE FROM "t" WHERE "id" = 5`; `Enter` deletes. |

Safety laws: rows are addressed by their **full primary key** (`DmlBuilder` cannot
build a statement without one), every identifier goes through `Identifier::quote`
and every value is a bound parameter, and `DmlRunner` wraps each write in
`BEGIN` … `COMMIT` that **rolls back unless exactly the promised row count was
touched** (an `UPDATE` that writes the value already there is reported as "no
row changed"; a row deleted by another client in the meantime refreshes the
preview instead of erroring). A read-only database or user fails the same
way — rolled back, named, data untouched. Refusals (all named, locale-aware):
read-only session (`--read-only`), query results and plan views, no row under
the cursor, no primary key, NULL/binary key value, binary or large cell,
unreadable schema. Postgres primary keys are read from the `PRIMARY KEY`
constraint (the provider used to report none).

## Architecture

Names in the `File` column below are resolved against the `SugarCraft\Sql\` root namespace:
prepend `SugarCraft\Sql\` to any entry for its exact import (e.g. `Db\ServerVersion` is
`SugarCraft\Sql\Db\ServerVersion`). The DB server-version parser is `Db\ServerVersion`; the app's
`--version` resolver lives in `src/Version.php` (`SugarCraft\Sql\Version`) and is not in
these tables.

| File              | Role                                                                                          |
|-------------------|----------------------------------------------------------------------------------------------|
| `Db\ConnectionConfig`| Readonly value object: driver, host, port, user, pass, dbname, sslMode, dsn. Pass never echoed. |
| `Db\ConnectionFactory`| Static factory — four entries: `fromDsn()` parses a DSN into a `ConnectionConfig` without connecting; `fromConfig()` and `fromArgv()` connect and return a `DatabaseInterface`; `fromPath()` opens a bare SQLite file path.    |
| `Db\Flavor`          | Enum: `MySQL`, `MariaDB`, `Percona`, `Postgres`, `Sqlite`. Used to identify database flavor. `Flavor::detectFromDriver(string $driverName, string $version = '', string $versionComment = '')` detects flavor from a PDO driver name plus an optional version string and version comment — the comment carries the MariaDB/Percona discriminator that a bare `5.5.5-`-prefixed version string hides. |
| `Db\DmlBuilder` / `Db\DmlStatement` / `Db\DmlRunner` | The cell editor's write path (SQL-O03): `DmlBuilder::new($flavor)->update()/insert()/delete()` yields a `DmlStatement` (`?`-placeholder SQL + bound `params` + a literal `display` for the confirm line); `DmlRunner::run()` executes it in a transaction and rolls back unless the touched-row count matches. |
| `App\EditState` / `App\EditPlanner` | The seventh `App` state group (`edit`: stage, key, buffer, staged statement) and the pure refusal ladder (primary key present, key not NULL/binary, cell not binary) in front of every write. |
| `Db\ServerVersion`  | Parser for server version strings. Handles MariaDB `5.5.5-` prefix. `isAtLeast(int $major, int $minor = 0, int $release = 0): bool` compares versions. |
| `Database`        | ⚠️ Deprecated thin alias to `SqliteDatabase`. Use `DatabaseInterface` for driver-agnostic code.   |
| `Db\MysqlDatabase`   | `DatabaseInterface` implementation via PDO `mysql`. Implements `serverVersion()`, `driverName()`, `ping()`, `databases()`. |
| `Db\PostgresDatabase`| `DatabaseInterface` implementation via PDO `pgsql`. Implements `serverVersion()`, `driverName()`, `ping()`, `databases()`. |
| `Db\PreparedStatementInterface` | Driver-neutral prepared statement interface: `execute()`, `fetch()`, `fetchAll()`, `rowCount()`, `closeCursor()`. Abstracts PDOStatement so callers work with a uniform type across drivers. |
| `Db\PdoPreparedStatement` | `PreparedStatementInterface` via PDOStatement. Wraps any PDO driver statement in the neutral interface. All implementations (`MysqlDatabase`, `PostgresDatabase`, `SqliteDatabase`) return this wrapper from `prepare()`. |
| `Pane`            | Enum for pane focus + `next()`.                                                              |
| `App` (Model)      | Tables list, rows pane, in-progress SQL editor buffer, error string, status string.         |
| `App\MouseScopedApp` (Model) | The model `bin/candy-sql` runs: delegates to `App` and paints each frame as a `View` carrying `App::frameMouseMode()`, so mouse reporting is on only while the Connections page is on screen. |
| `Renderer`        | Three rounded-border panes — tables, rows, query — with the focused pane's border hue swapped (#ff66aa → #00ffaa) and a bold ▶ marker on its frame title; the glyph is the color-independent focus leg, surviving the NO_COLOR reduced profile where the hue swap collapses. |
| `SchemaBrowser`   | Schema introspection via strategy pattern — delegates to driver-specific `SchemaProviderInterface` implementation based on `Flavor`. |
| `Schema\SchemaProviderInterface` | Interface for driver-specific schema introspection. Implement `tables()`, `columns()`, `indexes()`, `foreignKeys()`. |
| `Schema\SqliteSchemaProvider` | `SchemaProviderInterface` via PRAGMA queries (tables, columns, indexes, foreign keys). |
| `Schema\MysqlSchemaProvider` | `SchemaProviderInterface` via `INFORMATION_SCHEMA` queries. |
| `Schema\PostgresSchemaProvider` | `SchemaProviderInterface` via `pg_catalog` + `information_schema` queries. |

| File              | Role                                                                                          |
|-------------------|----------------------------------------------------------------------------------------------|
| `ExplainView`     | Renders `EXPLAIN` output as a color-coded ANSI tree. Uses strategy pattern — delegates to driver-specific `ExplainProviderInterface` based on `Flavor`. |
| `Explain\ExplainProviderInterface` | Interface for driver-specific EXPLAIN parsing. Implement `explain(string $sql): array` returning a list of explain rows; the connection handle is constructor-injected on the provider, never a parameter. |
| `Explain\SqliteExplainProvider` | `ExplainProviderInterface` via `EXPLAIN QUERY PLAN`. Returns raw rows; tree-prefix (`|--`, `` `-- ``) depth parsing lives in `ExplainView::depthFromDetail()`. |
| `Explain\MysqlExplainProvider` | `ExplainProviderInterface` via `EXPLAIN`. Returns `EXPLAIN` formatted rows with tag/parent/detail/indent. |
| `Explain\PostgresExplainProvider` | `ExplainProviderInterface` via `EXPLAIN (FORMAT JSON)`. Parses JSON structure for tree hierarchy. `(ANALYZE)` is deliberately NOT added: on PostgreSQL `EXPLAIN ANALYZE` EXECUTES the statement, and a plan inspector must never run what it inspects. |
| `Admin\AdminProviderInterface` | Flavor-agnostic admin-data port: `flavor()`, `fetchStatusVariables()`, `fetchServerVariables()`, `fetchProcesslist()`, `maxConnections()`, `statusVariablesTs()`, `wasReset()`, `refresh()`. Bridges to `ServerContextInterface` and `ServerContext`. |
| `Admin\Providers\MysqlAdminProvider` | `AdminProviderInterface` adapter over `ServerContext` — the context issues `SHOW GLOBAL STATUS`, `SHOW GLOBAL VARIABLES`, and `SHOW PLUGINS`; the provider itself issues `fetchProcesslist()` (prefers Performance Schema `performance_schema.threads` with graceful fallback to `SHOW FULL PROCESSLIST` on permission errors). |
| `Admin\Providers\PostgresAdminProvider` | `AdminProviderInterface` via `pg_stat_database`, `pg_settings`, `pg_stat_activity`. Dashboard/connections implemented via `PostgresWidgetCatalog`. |
| `Admin\Dashboard\PostgresWidgetCatalog` | Provides `io()` (10 widgets: tuple metrics) and `cache()` (4 widgets: Shared Buffers) panels. The Shared Buffers byte conversion `parseSharedBuffers()` is a private method of `Admin\Providers\PostgresAdminProvider`, not of this catalog. |
| `ResultTable`    | Renders SQL result sets with horizontal scrolling, JSON pretty-print (2-space indent), styled NULL token, and column auto-sizing. `scrollLeft()`/`scrollRight()` builders. |
| `Admin\ServerStatus\ServerStatusPage` | 2-column admin page: info/features/directories/SSL/replication/firewall panels on left, `SidebarGaugeSet` on right. Gauges poll ServerContext and optional Sampler for per-second rate calculations. `r` refresh; `q` returns to the Tables browser (as on every admin page). |
| `Admin\ServerStatus\ServerInfoCard`    | Info card with host, socket, port, version, uptime (computed to running-since). |
| `Admin\ServerStatusSnapshotAdapter` | Adapter wrapping `ServerContextInterface` to satisfy `StatusSnapshotProviderInterface`, enabling `Sampler` to compute per-second rate deltas across poll cycles. Stores snapshots internally so two-sample rate logic can operate on the same context without the context needing to implement the interface directly. |
| `Admin\Sampler` | Rate computer service: takes two status snapshots and elapsed time, computes per-second deltas (Bytes_received, Bytes_sent, etc.) with negative-delta clamping. Restart detection is consumed from `provider->wasReset()` via `StatusSnapshotProviderInterface` — delegating to `ServerContext::detectReset()` as the single owner. Advance via `sample()` on each gauge refresh cycle. |
| `Admin\Variables\VariablesPage`     | Dual-tab (Status/System) variable browser with category tree, search filtering, keyboard nav (j/k/w/s/e/q), and inline edit via VariableEditor. The `[e]` key opens a two-phase dialog: type the new value (DLG_INPUT), press [Enter] to review the SET statement (DLG_CONFIRM), then [Enter] again to execute or [Esc] to cancel. Self-write is guarded: setting a variable to its current value is a no-op. Static (non-dynamic) variables show error 1238 with a clear message rather than silently refusing. The `[tab]` Status/System toggle is unreachable while the app runs: `App::update()` consumes `Tab` for global pane cycling before admin delegation, so the page's handler (`VariablesPage::update()` Tab arm) is kept only for standalone use (the ConnectionsPage detail tabs below escape this by claiming the key while their bar is focused). Mirrors jorgerojas26/lazysql VariablesPage. |
| `Admin\Variables\VariableEditor`    | Inline editor for MySQL variables via `SET GLOBAL` / `SET PERSIST` / `SET PERSIST_ONLY` / `RESET PERSIST` (8.0+). Value binding rides PDO_MYSQL's emulated prepares (the default): MySQL has no native placeholder in a SET-value position, so PDO quotes the value client-side into the statement text before the server sees it — the `?` is real quoting by PDO, not a server-side prepared statement. Backtick-escapes variable names (from catalog, not user input). Error handling: 1142 (no privilege), 1227 (access denied), 1238 (variable is not dynamic — requires restart or use PERSIST_ONLY), 3680 (persisted_variables restriction). Press [p] in the edit dialog to cycle through GLOBAL → PERSIST → PERSIST_ONLY modes. Mirrors `mysql-workbench wb_admin_variable_editor`. |
| `Admin\Variables\VariableMetadata` | Immutable descriptor: name, description, editable flag, **dynamic flag**, group memberships. Single MySQL system variable. `editable` = can be set at all (SET GLOBAL / SET PERSIST); `dynamic` = can be changed at runtime without restart (static vars like `innodb_log_file_size` accept SET GLOBAL but error 1238). Constructed from `data/variable_metadata.json` (1563 entries). |
| `Admin\Variables\Catalog` | Loads `data/variable_metadata.json` (1563 variables, 67 groups). Provides `get()`, `all()`, `byGroup()`, `groups()`, `isEditable()`, `isDynamic()`. `isDynamic()` returns false for static variables (e.g. `innodb_log_file_size`) — used by VariablesPage to gate inline editing. Missing metadata is non-fatal — the page renders without categories or `[rw]` indicators. |
| `Admin\Connections\ConnectionsPage`  | Processlist browser with selection navigation (j/k/↑/↓), hide-sleeping filter (f), and async refresh (r) via `Cmd::send`. The Details / Attributes / MDL detail tabs are a sugar-widgets `Tabs` bar built with `Tabs::interactive()` and a sugar-mouse `Mark`, so it publishes Mark zones: `update()` takes a left-button press in page-relative 1-based coordinates (App subtracts `Renderer::adminPageOrigin()` from the screen position before forwarding), scans the zone-marked frame and activates the tab hit (the painted frame carries no markers). `Enter` focuses the bar; while focused `claimsKey()` takes Tab / Shift+Tab / 1–3 ahead of the app's pane cycle and page picker, and `Esc` releases them (AUD §2 #19); App also calls `releaseKeys()` when the user leaves the Admin pane. Under the bar, `detailLines()` holds the active tab's `ConnectionDetailTabs` data for the selected thread: read only on a one-shot action — Enter (again on a focused bar to re-read), a tab switch by key or click, or `withDetailTab()` — as a bounded synchronous read under the `StatementTimeout` guard; never from `view()`, the repeatable keys (j/k/↑/↓, f, r) or a poll-tick reload, which instead show a no-read "press Enter to load" line (`conn.detail_pending`) when a different thread lands under the selection, so a stalled server cannot freeze a held key or the poll; closed by `Esc`. **Layout change (new UI, not a migration):** earlier releases rendered no detail-tab strip at all, so there were no earlier labels to keep. The bar is a new row above the processlist table on every render, the panel under it is new, and every string they use is new in all 16 catalogs: the tab names `conn.tab_details` / `conn.tab_attributes` / `conn.tab_mdl`, the panel's `conn.detail_none` and `conn.detail_pending`, the focused-bar hint `conn.help_tabs`, and the help-overlay row `help.ad_detail_tabs`. `ConnectionDetailTabs` (the data API) is unchanged. Mirrors jorgerojas26/lazysql ConnectionsPage. |
| `Admin\Connections\ConnectionFilters` | Immutable filter config: hide-sleeping, hide-background, skip-full-info, refresh-rate. All fields are readonly with paired `$Set` sentinels. |
| `Admin\Connections\ConnectionCounters` | Connection metrics from `SHOW GLOBAL STATUS`: threads-connected/running/cached, connections, aborted-connects, connection-errors. Computes `connectionUsageRatio()` lazily (0.0–1.0). |
| `Admin\Connections\ConnectionDetailTabs` | Three detail tabs (Details/Attributes/MDL) per processlist thread. Details from `performance_schema.threads`; Attributes from `session_connect_attrs`; MDL from `performance_schema.metadata_locks` with graceful fallback to `information_schema.metadata_lock_info`. Gracefully returns `null` on permission errors (1142/1146/1227/42000). |
| `Admin\Connections\ProcesslistProvider` | Fetches processlist via PS (`performance_schema.threads` + `session_connect_attrs`) with fallback to `SHOW FULL PROCESSLIST` on permission errors. Memoized via `cachedFilteredProcesslist` in `ConnectionsPage` to avoid 2–3× fetch per render. |
| `Admin\ServerStatus\ReplicaStatusProvider` | Fetches replica status via `SHOW REPLICA STATUS` (MySQL 8+) or `SHOW SLAVE STATUS` (MySQL 5.x/MariaDB), graceful 1227 handling. |
| `Admin\ServerStatus\SidebarGauge` | Single metric gauge with threshold coloring (green/yellow/red). Uses horizontal Gauge for all metric types. |
| `Admin\ServerStatus\SidebarGaugeSet` | Collection of 5 gauges: Connections, Traffic, Key Efficiency, QPS, InnoDB. Polls ServerContext and optional `Sampler` for per-second rate calculations. Traffic gauge uses Sampler delta (Bytes_received/Bytes_sent) for baseline-corrected per-second ratio; key-efficiency uses `Key_reads / (Key_reads + Key_read_requests)`. Sampler advances on each `withRefresh()` call via `ServerStatusSnapshotAdapter` bridging `ServerContextInterface` to `StatusSnapshotProviderInterface`. |
| `Admin\Reports\Catalog` | Loads `data/sys_reports.json` (report widget definitions). Provides `get()`, `all()`, `byCategory()`, `categories()`. Categories are sorted by a curated `CATEGORY_ORDER` constant (problems first, matching MySQL Workbench Appendix B) rather than alphabetically. Unknown categories fall through to alphabetical ordering after the curated set. Uses `ColumnType::tryFrom()` to gracefully handle unknown column type strings rather than throwing a fatal. |
| `Admin\Reports\ReportsPage` | Performance Reports admin page: left category/report tree + right sortable/exportable grid. `validate()` acquires the `$this->context->connection()` handle and loads `Catalog` (file I/O) — no DB queries on the render path (`ReportsPage::validate()`). Navigation methods `withSelectPrevCategory()` / `withSelectNextCategory()` / `withSelectPrevReport()` / `withSelectNextReport()` cycle through the catalog with wrap-around. `selectedColumnIndex` tracks the focused column for unit display targeting (future work). Footer shows keybindings `[j/k] nav rows  [h/l] category  [[]/[]] report  [,/.] column  [c] unit  [r] refresh  [x] export  [q] back`. |
| `Admin\Reports\ReportRunner` | Executes `SELECT * FROM sys.<view>` for report views. MySQL cannot parameterise table names, so the view name rides literal SQL escaped through `Identifier::quote()`'s MySQL arm (backticks and backslashes doubled) with the limit cast to `int` — the safety mechanism is escaping, not preparation. `run()` applies time/byte unit formatting; `runRaw()` returns unformatted values. |
| `Admin\Reports\AvailabilityChecker` | Checks which sys schema views are available via `SHOW FULL TABLES FROM sys WHERE Table_type='VIEW'`. Caches results in-memory. `discoverViews()` catches `\Throwable` (not just `\PDOException`) because React/cached connections can surface non-PDO errors. |
| `Core\Msg\ReloadReportMsg` | Message dispatched by `App` after `AdminDataLoadedMsg` to trigger async report loading. `ReportsPage::update()` handles this by calling `loadCurrentReport()` which queues the query via `AsyncCachedConnection` for the next admin tick. |
| `Admin\Calc\InnoDBBufferPoolUsageBytes` | Computes buffer pool usage percentage using bytes-based formula: `(Innodb_buffer_pool_bytes_data / Innodb_page_size) / Innodb_buffer_pool_pages_total * 100` (the MySQL Workbench dashboard appendix formula). This replaces the older `(total - free) / total` page-count approximation and correctly handles partially-filled pages. |
| `Admin\Dashboard\TimeSeriesCell` | Renders a timeline sparkline using Streamline. For tuple-valued widgets (e.g. `MakeTuple` with SELECT/INSERT/UPDATE/DELETE rates), uses `max()` to show the dominant series rather than summing unrelated counters. Sliding window of `$windowSize` (default 160) data points with auto-scale "nice ceiling". |
| `Admin\Dashboard\CounterCell` | Renders a K/M/G-scaled counter widget. Used for timeline companion counters and standalone rate widgets (SELECT/s, INSERT/s, etc.). Uses `array_sum()` for tuple-valued widgets since counters are additive by design. |
| `Admin\Dashboard\MeterCell` | Renders round (GaugeCircle) and level (Gauge) meters. Tracks `$value` and `$max` separately for level-meter readout display. `viewLevel()` appends `sprintf($format, (int)$value, (int)$max)` when the widget's format string is non-trivial (e.g. `'%d / %d'` for Connections). |
| `Admin\Dashboard\WidgetCatalog` | Declarative widget tables mirroring MySQL Workbench Appendix A dashboard definition. `network()`, `mysqlPre80()`, `mysqlPost80()`, `innodb()` return widget entry arrays. `innodb()` registers 19 widget entries under 17 distinct names: Workbench's Disk Writes and Disk Reads frames each pair a byte-rate timeline with a counter row, so those two names appear twice. |
| `Admin\Dashboard\WidgetRegistry` | Widget kind constants (`KIND_TIMELINE`, `KIND_COUNTER`, `KIND_ROUND`, `KIND_LEVEL`) and version-gated factory (`build()`) assembling Network + MySQL + InnoDB panels. `network()`/`mysql()`/`innodb()` provide per-panel access for `buildSectionWidgetCache()` in `DashboardPage`. |
| `Admin\Calc\TableOpenCacheHitRate` | Computes Table Open Cache hit ratio: `hits / (hits + misses) * 100` from `Table_open_cache_hits/misses`. Mirrors MySQL Workbench dashboard expression. |
| `Admin\Resilience\ReconnectManager` | Detects MySQL errors 2002/2003/2013 (connection lost), stores `ConnectionConfig`, and retries via `attemptReconnect()`. Throws `ReconnectException` on failure. |
| `Db\ReconnectException` | Exception thrown when reconnection fails after a MySQL connection error. |
| `Admin\Resilience\StatementTimeout` | Wall-clock cap for synchronous DB work. `run(callable)` bounds any blocking leg; `execute(PDOStatement)` is the statement-shaped shim over it. Production consumers: `App`'s sync run/browse/boot legs, `AsyncCachedConnection`'s write-through delegation. Uses `pcntl_alarm()`; without pcntl the alarm is transparent — the driver network timeouts (`Db\MysqlDatabase::NETWORK_TIMEOUT_SECONDS`, `Db\PostgresDatabase::CONNECT_TIMEOUT_SECONDS`) remain as the transport-level bound. Throws `StatementTimeoutException` naming the budget. |
| `Admin\Resilience\StatementTimeoutException` | Thrown when a capped synchronous leg exceeds its wall-clock budget. The message names the budget; the statement itself is abandoned with the connection (the async transport's cancel path is the `ReactMysqlConnection` `KILL QUERY` leg, not this class). |
| `Admin\Alerts\Severity` | Enum: `Info`, `Warning`, `Critical`. Maps to `ToastType` via `toToastType()` — `Info→Info`, `Warning→Warning`, `Critical→Error`. |
| `Admin\Alerts\Alert` | Immutable alert value object: severity, metric, message, value, threshold, firedAt, metricKind. Factory helpers: `::warning()`, `::critical()`, `::info()`. `toToastMessage()` formats based on `MetricKind` — `Ratio` multiplies by 100 (percentage), `Seconds` appends "s", `Count` renders as integer. |
| `Admin\Alerts\AlertThresholds` | Immutable threshold configuration with fluent `with*()` builders. Presets: `::new()` (bare), `::standard()` (60%/80%), `::strict()` (50%/70%). Watches connection usage, aborted rate, slow query time, thread running, connection errors. |
| `Admin\Alerts\AlertNotifier` | Toast notification dispatcher. Mute-safe by default (no factory = all calls no-op). `::withDefaults()` bootstraps a standard factory. `notify(Alert)`, `notifyWarning()`, `notifyCritical()`, `notifyError()`, `notifyInfo()`, `view()` composites toast over a background viewport. |
| `Admin\Alerts\AlertManager` | Stateless alert checker. `checkAllMetrics(statusVariables, serverVariables)` returns `array<string, Alert>` and is the app's only wired alert seam (dashboard tick; MySQL watches, plus the pg arm via `withFlavor(Flavor::Postgres)`). Each alert carries a `MetricKind` (`Ratio`, `Seconds`, `Count`) that controls how its value is formatted in toast messages. The counters pair `checkConnectionUsage(ConnectionCounters)`/`checkAndDispatch()` is public but unwired — deprecated toward 2.0.0 (see Alerting → Watched metrics). No state held between calls. |
| `Admin\PerfSchema\PerfSchemaPage` | Performance Schema configuration page with 7 tabs (Easy Setup, Instruments, Consumers, Actors, Objects, Threads, Options). Version-gated loading: `setup_actors` table skipped on <5.6; `setup_objects.ENABLED` column omitted on <5.6.3; `setup_timers` (mutable) used on <8.0 vs `performance_timers` (read-only) on >=8.0. Threads tab shows `INSTRUMENTED` column from `performance_schema.threads`. `[c]` stages a commit — the page lists the prepared statements and waits for `[y]`; any other key cancels (destructive-confirmation parity with the kill and SET GLOBAL prompts). `[r]` reverts. |
| `Admin\PerfSchema\SetupTimers` | Mutable model for a PS timer entry. On MySQL <8.0, loaded from `performance_schema.setup_timers` and can be modified via `withTimerName()`. `isDirty()` tracks unsaved changes; `commitStatements()` returns a fully-literal statement — e.g. `UPDATE performance_schema.setup_timers SET TIMER_NAME = 'MICROSECOND' WHERE NAME = 'wait/cpu'` — with identifiers backtick-quoted and values interpolated as escaped quoted literals (no `?` placeholders: MySQL has no native placeholder in the SET-value position, and PDO_MYSQL's emulation does the client-side quoting). On MySQL >=8.0, loaded from `performance_schema.performance_timers` as clean (read-only) instances. |
| `Admin\PerfSchema\SetupThreads` | Mutable model for a PS thread entry carrying `INSTRUMENTED` flag. `withInstrumented(bool)` toggles; `isDirty()` tracks changes; `instrumentedFragment()` generates a `THREAD_ID=N AND INSTRUMENTED='YES'/'NO'` SQL fragment for CommitPlanner's batch UPDATE (wiring deferred to a planned follow-up). |
| `Admin\PerfSchema\CommitPlanner` | Generates SQL statements to commit PS configuration changes. All statements are fully parameterized — returns `list<array{sql:string, params:list<mixed>}>` tuples with all values bound as `?` placeholders, not interpolated. Produces anchored `UPDATE ... RLIKE '^name$'` for instruments (regex-escaped via `preg_quote()`), `UPDATE ... IN(?)` for consumers, and `INSERT/UPDATE/DELETE` for actors and objects. SetupTimers/SetupThreads wiring deferred to a planned follow-up. |
| `Admin\History\HistoryStoreInterface` | Persistence interface for admin status history: `save(StatusSnapshot)`, `query(DateTimeImmutable $since, DateTimeImmutable $until): list<StatusSnapshot>`, `queryBoundaries(since, until): list<StatusSnapshot>` (oldest/newest two, no full-window read), `count()`, `prune(DateTimeImmutable $before): int`, `close()`. |
| `Admin\History\SqliteHistoryStore` | `HistoryStoreInterface` via SQLite with WAL mode. Schema: `history(id INTEGER PRIMARY KEY, ts REAL, recorded_at TEXT, variables TEXT)` — `variables` is the JSON-encoded status-variable map. A freshly created store is owner-only (dir 0700 / file 0600). Bounded by `RETENTION_MAX_ROWS` (newest 10 000 rows) and `RETENTION_HOURS` (72 h) — enforced at open and after every insert; both caps are constructor-overridable for tests. |
| `Admin\History\HistoryRecorder` | Passive recorder implementing `StatusSnapshotProviderInterface`. `record(StatusSnapshot)` persists one snapshot; `recordFromProvider()` pulls from an attached provider; `pruneOlderThan($cutoff)` delegates to the store. It writes only when told — no active recording, no coupling to the UI. Records server metrics (`StatusSnapshot`), not SQL query text. |
| `Admin\History\HistoryQuery` | Read-side helpers over a store: `query(float $sinceTs, float $untilTs): list<StatusSnapshot>`, `querySince(float $sinceTs)`, `rate(string $variable, float $sinceTs, float $untilTs): ?float` (per-second delta computed from the TWO window boundaries via `queryBoundaries` — the full window is never materialized; `null` when fewer than two rows are available). |

The PDO connection is the only stateful dependency; tests use a `:memory:` SQLite to exercise the full transition surface (load tables, switch panes, run query, error handling) without fixture files.

Multi-driver support is now available via `DatabaseInterface`. `CsvExporter` and `SqlExporter` provide driver-agnostic export.

### Key routing

`App::update()` consumes the keyboard in this order — each step sees only what the steps above it released (once-037: this contract used to be one 1,100-character semicolon wall):

1. **Ctrl+C** — cancels a running query when one is in flight (not while the `?` overlay is open, whose next key only closes it). An open parameter prompt takes the key first and answers `Ctrl+C` by cancelling the prepared run (SQL-O23). Quits when idle (SQL-O08 superseded the old unconditional quit).
2. **Admin modals and claimed keys** — on the Admin pane, every key goes to the page while it is modal (`PageBase::isModal()`: the variable-editor dialog, the GTID dialog, a pending kill confirmation, or a staged PerfSchema commit); `Esc` goes to the page whenever it is present; and a key the page claims (`PageBase::claimsKey()`) goes to it ahead of steps 4 and 9 — today only the focused Connections detail-tab bar, which claims `Tab`, `Shift+Tab` and `1`–`3`.
3. **q/Esc** — quit **only from the Tables and Rows browser panes**. The in-flight `Esc` cancel (SQL-O08, its own `Esc` arm in `App::update()`, not step 1's `Ctrl+C` arm) answers `Esc` before the pane chords do, unless an open `/` filter, file or edit line holds the keyboard; in the Query pane `Esc` no longer discards a drafted query.
4. **Tab** — cycles the focus pane.
5. **Tables pane** — `/` opens a live filter line over the table names; while it is open the line owns the keyboard (`Esc` abandons it and clears the filter instead of quitting, `q` is just a filter letter, arrows move the filtered cursor, Enter commits and loads). Cursor movement never fetches: only Enter/Space loads the highlighted table's preview (SQL-O10; the old per-cursor preview round trip auto-floated every table on ERP-sized schemas). `PgDn`/`PgUp` walk that preview in 100-row server-side windows (SQL-O11) — forward only while the current page is full, and the status line counts 'page X (rows a–b)'.
6. **Export/import lines** — `Ctrl+S`/`x` (export) and `i` (import) open a file line (SQL-O07); while it is open the line owns the keyboard the same way the filter does — `Enter` is its only submit key, `Esc` closes it without quitting, `q` is a path letter. The export half additionally refuses overwrite: an existing destination arms a `REPLACE …?` confirm that `Enter` accepts and any edit disarms. A result emptied while the line is open (a failed async query landing mid-typing) is refused with a clear status — no empty file is written.
7. **Query pane** — `Ctrl+R`/`Ctrl+E` run the query (both also accept `Ctrl+Enter`) and every other key edits the buffer. A statement carrying `?`/`:name` placeholders opens the per-parameter prompt line first (SQL-O23 — values reach the server bound via `prepare`/`execute`; the prompt owns the keyboard above every chord, `Ctrl+C` included, which cancels the entry rather than quitting). `Ctrl+Space` completes at the caret (SQL-O04): SQL keywords; table names after `FROM`/`JOIN`/`INTO`/`UPDATE`/`TABLE`; columns in context — unqualified columns of the tables the current statement names, `alias.`/`table.` qualified columns (aliases resolved from `FROM t a` / `JOIN t AS a`), and the `INSERT INTO t (…)` column list — read lazily from the loaded schema; quoted identifiers and spellings that need quoting are handled per flavor, strings and comments never complete, and with no schema loaded every context falls back to the keyword roster. One candidate completes outright, a shared longest prefix advances in one press, otherwise the status line lists candidates; legacy terminals that report Ctrl+Space as a bare space just keep typing. A leading `EXPLAIN` is answered with the `ExplainView` color tree in the Rows pane (SQL-O09; an `ANALYZE` modifier is stripped because PostgreSQL's `EXPLAIN ANALYZE` would execute the statement) — bound statements skip that interception and reach the server as a prepared EXPLAIN.
8. **Destructive statements** — the arm/disarm discipline is its own procedure (below).
9. **Admin chords** — `App::handleAdminKey()` intercepts the page picker (`1`–`{n}`, `p`, `r`, `q`→return to Tables); `r` additionally forwards to the active page after dropping the shared `AdminQueryCache`.
10. **Row-navigable pages** — pages listed in `RowNavigable` (Variables, Connections, Reports, PerfSchema, Debug) keep their own `j`/`k`/`↑`/`↓` row cursors; on non-row-navigable pages (ServerStatus, Dashboard) those same keys walk the sidebar.
11. **Delegation** — all remaining keys go to the active page's `update()` method.

**Arming a destructive run.** Statements matching `DROP`/`TRUNCATE`/`DELETE`/`ALTER`/`RENAME`/`GRANT`/`REVOKE` never execute on the first press:

1. The first run-key press only arms a warning and stages the statement's trimmed SQL.
2. A second consecutive run whose trimmed statement **equals the staged SQL** confirms and executes.
3. Any other query run — or an edit whose trimmed text differs from the staged SQL — disarms the arm; a whitespace-only edit trims to the same statement and leaves the arm standing.

`H` records no new rule here (it is step 11's page-less browser chord, SQL-O13), but `:tx rollback` (SQL-O12) reuses this exact two-press discipline.

## Connection factory

`ConnectionFactory` provides four static methods for turning connection parameters into a usable connection — or into a value object that describes one:

```php
use SugarCraft\Sql\Db\ConnectionFactory;
use SugarCraft\Sql\Db\ConnectionConfig;

// From a DSN string -> a ConnectionConfig value object (parsing only; nothing is dialed)
$config = ConnectionFactory::fromDsn('mysql://user:pass@localhost:3306/dbname?ssl-mode=REQUIRED');

// From a ConnectionConfig (the constructor requires all eight fields; ::new() takes seven and computes the dsn itself)
$config = ConnectionConfig::new(
    driver: 'mysql',
    host: 'localhost',
    port: 3306,
    user: 'user',
    pass: 'secret',
    dbname: 'dbname',
    sslMode: 'REQUIRED',
);
$db = ConnectionFactory::fromConfig($config);   // -> DatabaseInterface

// From command-line arguments (--driver, --host, --port, --user, --pass, --db, --ssl-mode, --dsn; --key=value form only)
$db = ConnectionFactory::fromArgv($argv);        // -> DatabaseInterface

// From a bare SQLite file path (the CLI's default argument shape) -> connects immediately
$db = ConnectionFactory::fromPath('app.sqlite');   // -> SqliteDatabase
```

> **Performance posture (user databases)** — every SQLite connection candy-sql opens on a database it does not own arms
> exactly two per-connection pragmas at the one chokepoint every handle passes through (`SqliteDatabase::__construct`):
> `busy_timeout=5000` (pdo_sqlite's own build default would otherwise wait out a full 60 seconds on a file locked
> elsewhere; five seconds is the house cap, the same figure the history store's `\SQLite3::busyTimeout` uses) and
> `cache_size=-64000` (a 64,000 KiB / 62.5 MiB page cache living only in this connection's memory). It deliberately sends **no**
> `journal_mode`, `synchronous`, or `foreign_keys`: WAL is persistent in the file header and opening someone's database
> must not rewrite it; `synchronous` would silently change the durability of the user's own writes; and turning
> `foreign_keys` ON starts rejecting statements the user already runs (SQLite and the sqlite3 CLI both default it OFF).
> The library's own history store — the one database it owns — is the exception; see Status-Snapshot History below.

### DSN format

```text
driver://[user][:pass]@host[:port]/dbname[?query]
```

| Part     | Description                                                           |
|----------|-----------------------------------------------------------------------|
| driver   | `mysql`, `pgsql`, `sqlite`                                            |
| user     | Database username (URL-encoded via `rawurlencode()` if contains `@` or `:`) |
| pass     | Database password — URL-encoded if it contains special chars; never echoed |
| host     | Server hostname or IP; IPv6 addresses use brackets: `[::1]`           |
| port     | Server port (default varies by driver)                                |
| dbname   | Database name                                                         |
| query    | Optional query string — `ssl-mode=MODE` is parsed and stored in `ConnectionConfig.sslMode`. At connect time each driver carries TLS its own way: MySQL applies it as PDO driver options (never a DSN parameter), PostgreSQL folds it into libpq's `sslmode=` DSN parameter — the two mechanisms are named in the notes below |

> **MySQL SSL** — `ssl-mode` is parsed from the query string (e.g. `?ssl-mode=require`) and stored in `ConnectionConfig.sslMode`; matching is case-insensitive and accepts the hyphenated/underscored spellings (`verify-ca` == `verify_ca`). It is **never** embedded in the MySQL DSN string (PDO mysql does not support `ssl-mode` as a DSN parameter). `MysqlDatabase::connect()`/`reconnect()` apply it via `sslDriverOptions()`:
>
> | Mode | Effect |
> |------|--------|
> | unconfigured | The effective default is `prefer` — `ConnectionFactory::fromDsn()` seeds `sslMode = 'prefer'` when the query string names no mode and `fromArgv()` applies `?? 'prefer'`. So a plain `mysql://` DSN or flag set already rides the opportunistic-TLS row below; the empty cell applies only to a hand-built `ConnectionConfig`. |
> | `` (empty) / `disable` | Plain TCP, no TLS options. |
> | `allow` / `prefer` / `preferred` | Opportunistic TLS: `MYSQL_ATTR_SSL_CA=null`, `SSL_VERIFY_SERVER_CERT=false` — encrypts when the server supports it, verifies nothing (a downgraded connection is not reported). |
> | `require` / `required` / `verify_ca` / `verify_identity` | TLS enforced with `SSL_VERIFY_SERVER_CERT=true`. Because no client CA is configured, verification runs against the server's system CA trust store. |
> | anything else | Rejected with `InvalidArgumentException: Unknown MySQL ssl-mode` (from `MysqlDatabase::sslDriverOptions()`). |
>
> **Async policy (TLS gate)** — the ReactPHP transport (`ReactMysqlConnection`) builds a `mysql://` URI that carries no TLS material. Rather than let `--ssl-mode=require`/`verify_*` silently run background status/processlist fetches over plaintext, the app **refuses that transport** in any TLS-verifying mode (one predicate, `MysqlDatabase::requiresVerifiedTls()`, mirroring the sync-path table above): queries and table loads fall back to the synchronous TLS-speaking PDO connection, the admin live-refresh tick stands down, and both a one-time launcher notice (stderr, before the alt screen) and a standing in-app status line say so. The plaintext-by-agreement modes (empty / `disable` / `allow` / `prefer` / `preferred`) keep the async path exactly as before — opportunistic TLS there is the mode the caller chose.

> **PostgreSQL SSL** — the `sslmode=` DSN parameter follows one verification doctrine across drivers (src/Db/ConnectionConfig.php, `pgsqlSslModeSuffix()`): `disable`, `allow` and `prefer`/`preferred` map one-to-one, while every verification-demanding spelling — `require`, `required`, `verify-ca`, `verify-full`, `verify_identity` — folds onto libpq's strongest mode, `verify-full`. The fold is deliberate: a bare libpq `require` means "encrypted, certificate unchecked" and pgasync's `verify-ca` skips CA-chain verification, so passing those words through would keep the MITM-able reading the MySQL side rejects as its original downgrade bug. Unknown spellings throw an `InvalidArgumentException` — a typo never silently inherits anything on either driver. An empty `sslMode` omits the parameter and inherits libpq's default (`prefer`) — though via the factory paths an empty `sslMode` never arises anyway: `fromDsn()`/`fromArgv()` seed `prefer`, so the parameter reaches the DSN explicitly. The async admin transport honours the same setting: `ReactPostgresConnection` threads the DSN's `sslmode` into PgAsync's `tls` parameter, and PgAsync refuses the connection (rather than downgrading to plaintext) when `verify-full` cannot negotiate TLS — so unlike the MySQL gate above, PostgreSQL needs no sync-only stand-down. The former parity footguns (encrypt-only `require`, chain-unverified `verify-ca`) are unreachable from this app because the fold never emits them; they remain live hazards only for raw-pgsql consumers outside the `ConnectionConfig` builder.

### DSN parsing: `parse_url()` over manual `explode()`

`ConnectionFactory::fromDsn()` uses `parse_url()` (with a SQLite-specific regex fallback) instead of manual `explode('@'|':')` splitting. This correctly handles:
- Passwords containing `@` or `:` — URL-encode them (`p%40ss%3Dword` → `p@ss:word` via `rawurldecode()`)
- Passwordless users — `mysql://user@host/db` (no `:` required, user without password)
- IPv6 hosts — `mysql://u:p@[::1]:3306/db` (brackets stripped from host, port preserved)
- SQLite — handled via direct regex since `parse_url()` returns `false` for `sqlite:///path`


## Schema introspection

`SchemaBrowser` uses a strategy pattern based on `Flavor` to delegate schema introspection to the appropriate `SchemaProviderInterface` implementation:

```php
use SugarCraft\Sql\SchemaBrowser;
use SugarCraft\Sql\Db\ConnectionFactory;
use SugarCraft\Sql\Db\DatabaseInterface;
use SugarCraft\Sql\Db\Flavor;

// The browser needs a DatabaseInterface (any driver impl) and the flavor
$config = ConnectionFactory::fromDsn('sqlite:///var/data/app.sqlite');  // -> ConnectionConfig (no connect)
$db = ConnectionFactory::fromConfig($config);                           // -> DatabaseInterface

$browser = SchemaBrowser::new($db, Flavor::Sqlite)->refresh();

foreach ($browser->tables as $table) {
    echo $table->name;
    foreach ($table->columns as $col) {
        echo $col->name, ' ', $col->type, $col->primaryKey ? ' PK' : '';
    }
}
```

Available providers:
- **`SqliteSchemaProvider`** — PRAGMA queries (`table_info`, `index_list`, `foreign_key_list`)
- **`MysqlSchemaProvider`** — `INFORMATION_SCHEMA` queries
- **`PostgresSchemaProvider`** — `pg_catalog` + `information_schema` queries

Schema value objects (`SchemaTable`, `SchemaColumn`, `SchemaIndex`, `SchemaForeignKey`) are all `readonly` classes with bare accessors.

## Query plan viewer

`ExplainView` uses a strategy pattern based on `Flavor` to delegate EXPLAIN parsing to the appropriate `ExplainProviderInterface` implementation. Since SQL-O09 it also has a production route inside the TUI: a statement typed with a leading `EXPLAIN` in the Query editor is intercepted by `dispatchRunQuery()`, answered through `run()` + `render()` as a color tree in the Rows pane (`ANALYZE`/`FORMAT` modifiers stripped — the inspector never executes what it inspects), and replaced by the next query run or table preview:

```php
use SugarCraft\Sql\ExplainView;
use SugarCraft\Sql\Db\DatabaseInterface;

// run() takes a DatabaseInterface and detects the flavor/provider itself
$view = ExplainView::run($db, 'SELECT * FROM users JOIN orders ON users.id = orders.user_id');
echo $view->render();        // ANSI colored tree
print_r($view->toArray());   // JSON-serializable structure
```

Each detail line is classified by op type: `SEARCH` (cyan), `SCAN` (yellow), `USING` (green), `JOIN` (purple), `SUBQUERY` (pink), `COMPOUND` (orange).

Available providers:
- **`SqliteExplainProvider`** — `EXPLAIN QUERY PLAN`; raw rows only — the tree-prefix (`|--`, `` `-- ``) depth parsing happens in `ExplainView::depthFromDetail()`
- **`MysqlExplainProvider`** — `EXPLAIN` formatted rows with tag/parent/detail/indent
- **`PostgresExplainProvider`** — `EXPLAIN (FORMAT JSON)`, parses JSON structure for tree hierarchy; `ANALYZE` is deliberately absent (it would execute the inspected statement)

> **EXPLAIN safety guard** — `ConnectionDetailTabs::explain()` (Connections page, MDL detail tab — `[Enter]` then `[3]` selects it) will not run `EXPLAIN` on a thread's query unless it is a single `SELECT` statement. Multi-statement queries (containing `;`) and any non-SELECT statement (INSERT/UPDATE/DELETE/DROP/etc.) are rejected before execution. This prevents accidental execution of write/cleanup statements when inspecting a thread's current query. Returns `null` when the query is ineligible or explain fails.

## Admin providers

`AdminProviderInterface` is the flavor-agnostic port for admin panel data. It exposes eight methods —
`flavor()`, `fetchStatusVariables()`, `fetchServerVariables()`, `fetchProcesslist()`, `maxConnections()`,
`statusVariablesTs()`, `wasReset()`, `refresh()` — returning structured data the admin UI renders for either flavor.
Providers are adapters built over a `ServerContextInterface`: `MysqlAdminProvider::new($context)` wraps the
MySQL context, while the app constructs `PostgresAdminProvider` from the connection and drives it through
`PostgresServerContext`.

```php
use SugarCraft\Sql\Admin\Providers\MysqlAdminProvider;
use SugarCraft\Sql\Admin\ServerContext;

$context  = new ServerContext($db);             // MySQL introspection handle
$status   = $context->statusVariables();        // SHOW GLOBAL STATUS
$provider = MysqlAdminProvider::new($context);  // the AdminProviderInterface port
$rows     = $provider->fetchProcesslist();      // performance_schema.threads, SHOW FULL PROCESSLIST fallback
```

Available providers:
- **`MysqlAdminProvider`** — adapter over `ServerContext`: `SHOW GLOBAL STATUS`, `SHOW GLOBAL VARIABLES`, and `SHOW PLUGINS` are issued by the context; the provider adds `fetchProcesslist()` (Performance Schema `performance_schema.threads`, falling back to `SHOW FULL PROCESSLIST`)
- **`PostgresAdminProvider`** — `pg_stat_database`, `pg_settings`, `pg_stat_activity`. `fetchStatusVariables()` maps `pg_stat_database` fields (`numbackends`, `xact_commit`, `xact_rollback`, `blks_read`, `blks_hit`, `tup_returned`, `tup_fetched`, `tup_inserted`, `tup_updated`, `tup_deleted`) into prefixed keys alongside a derived `pg_settings.shared_buffers` byte count. Alerting is not done in the provider: the dashboard reads its maps through `AlertManager::withFlavor(Flavor::Postgres)` (the former `checkAllMetrics()`/`checkConnectionUsage()` island was deleted).

## Result table

`ResultTable` renders a SQL result set with horizontal scrolling, JSON pretty-print, and a styled NULL token
(the horizontal-scroll viewer is the EXECUTED-query path — a table *browsed* from the sidebar renders through the sugar-table
grid, whose columns share a fixed per-pane budget and truncate instead of scrolling; run `SELECT * FROM …` for the scrollable
view):

```php
$table = ResultTable::fromRows($rows)
    ->withVisibleWidth(80)
    ->withJsonPretty(true)
    ->withNullToken('∅');

echo $table->render();       // ANSI colored
echo $table->renderPlain();  // plain text for copy/export

if ($table->canScrollRight()) {
    $table = $table->scrollRight();
}
```

Columns auto-size to the widest value; cells exceeding `maxCellWidth` (default 40) are truncated with `…`. Array/object values are JSON-encoded with 2-space indent when `visibleWidth >= 80`, collapsed to a single line otherwise.

## Server Status page

`ServerStatusPage` displays a comprehensive overview of the MySQL/MariaDB server:

| Panel | Content |
|-------|---------|
| **Info Card** | Host, socket, port, MySQL version, uptime (formatted as duration + running-since timestamp) |
| **Features** | InnoDB, SSL, Fulltext, Events, Stored Programs, Partitioning, X Plugin — tristate: Yes/No/Unknown |
| **Directories** | datadir, tmpdir, log_error, pid_file |
| **SSL** | have_ssl, ssl_cipher, tls_version, ssl_ca, ssl_cert, ssl_key |
| **Replication** | Per-channel cards: Master Host/Port, IO/SQL Running state, Seconds Behind, Relay Log File/Pos. Gracefully shows distinct panels for each state: configured (channels returned), not configured (empty), permission denied (error 1227), or error. Multi-channel replication supported (MariaDB `SHOW ALL SLAVES STATUS` returns all channels as separate cards; MySQL 8+ uses `SHOW REPLICA STATUS`; MySQL 5.x uses `SHOW SLAVE STATUS`). |
| **Firewall** | MySQL Enterprise Firewall via `mysql_firewall_mode` status variable (ON/OFF); falls back to AUDIT plugin detection on managed/cloud instances. AWS RDS firewall is no longer detected via Aurora_lwm sentinel. |

```php
use SugarCraft\Sql\Admin\ServerStatus\ServerStatusPage;
use SugarCraft\Sql\Admin\ServerContextInterface;

$page = ServerStatusPage::new($context);
echo $page->render();
```

`ReplicaStatusProvider::fetchStatus()` returns `list<array<string, scalar>>` — all replica channels. `ReplicaStatusProvider::lastFetchKind()` returns a `ReplicaStatusKind` enum value (`Configured`, `NotConfigured`, `PermissionDenied`, `Error`) to distinguish the specific condition. Flavor-aware queries: MariaDB uses `SHOW ALL SLAVES STATUS` (multi-channel); MySQL 8+ uses `SHOW REPLICA STATUS`; MySQL 5.x uses `SHOW SLAVE STATUS`. Error 1227 (REPLICATION CLIENT privilege denied) is detected by both PDO error code and message pattern matching.

**Key bindings:**

| Key | Action |
|-----|--------|
| `[r]` | Refresh data |
| `[q]` | Return to the Tables browser |
| `[g]` | Open GTID mode selector dialog (MySQL-family ≥ 5.7.6 only — MariaDB has no `gtid_mode`) |

GTID dialog: press `[c]` to cycle through `OFF → OFF_PERMISSIVE → ON_PERMISSIVE → ON` — the four values the server accepts (`OFF_SECURE` is not a `gtid_mode` value; the server refuses it with ERROR 1231) — then `[Enter]` to execute `SET @@GLOBAL.GTID_MODE = <mode>` or `[Esc]` to cancel. The dialog is only active when the server is MySQL-family at version 5.7.6 or newer: MariaDB has no `gtid_mode` variable at all, and pressing `[g]` there names the refusal instead of opening a dialog whose applies would all die with ERROR 1193.

**Sidebar gauges:** The right-hand gauge panel displays five metrics — Connections (`threads_connected/max_connections`), Traffic (per-second bytes rate via Sampler delta), Key Efficiency (`Key_reads / (Key_reads + Key_read_requests)`), QPS (`Questions/Uptime`), and InnoDB Buffer Pool utilization. The Traffic gauge uses sampled per-second deltas from `ServerStatusSnapshotAdapter` bridging `ServerContextInterface` to `StatusSnapshotProviderInterface`, so the displayed ratio reflects actual throughput changes between poll cycles (baseline-corrected) rather than cumulative byte counts. Key-efficiency ratio of 0.0 means all key reads were served from memory; higher values indicate cache misses requiring disk I/O. There is no CPU gauge — MySQL exposes no CPU status variable; the former "CPU" gauge was a mislabeled connections ratio and has been removed.

## Performance Reports

The Performance Reports pages (`[5]` Query Stats / `[7]` Table Stats in admin) display data from MySQL's `sys` schema views — grouped by category (problems, schema, IO, memory, etc.). Report queries are fully asynchronous: `validate()` acquires the connection handle and calls `Catalog::load()` (file I/O) but issues no query, then `App` dispatches `ReloadReportMsg` after the admin data tick, queuing the report query via `AdminQueryCache` for the next event-loop tick. This means the page never blocks on a slow `SELECT * FROM sys.x$*` query, matching the non-blocking behavior of processlist and replica pages.

**Async flow:**
1. `ReportsPage::validate()` — acquires the `$context->connection()` handle (handle only, no query issued) and loads `Catalog` from `data/sys_reports.json` (file I/O, always sync, never blocks)
2. After admin status/variables data lands, `App` sends `ReloadReportMsg` to `ReportsPage`
3. `ReportsPage::update(ReloadReportMsg)` calls `loadCurrentReport()` — queries are issued through `AdminQueryCache` via `AsyncCachedConnection`, returning `null` immediately
4. `view()` sees `currentResult === null` and renders a loading spinner
5. On the next admin tick the cached result is available and `view()` renders the report grid

**Availability:** `AvailabilityChecker::discoverViews()` runs `SHOW FULL TABLES FROM sys WHERE Table_type='VIEW'` asynchronously and caches the result. Reports whose views are missing on the server are filtered out with graceful degradation. Error handling catches `\Throwable` (not just `\PDOException`) because React/cached connections can surface non-PDO error types.

**Key bindings:**

| Key | Action |
|-----|--------|
| `j/k` or `↑/↓` | Navigate rows down/up |
| `h/l` or `←/→` | Previous/next category (wraps; triggers async load) |
| `[` / `]` | Previous/next report within the current category (wraps) |
| `,` / `.` | Previous/next column index (for future per-column unit cycling; `[c]` is the global unit toggle) |
| `r` | Refresh current report (async — queues a new query) |
| `x` | Build the current report as CSV (RFC-4180, formula-safe) into page state — no file is written |
| `c` | Toggle unit display for time/byte columns (global; `selectedColumnIndex` is tracked for future per-column targeting) |
| `q` | Return to the Tables browser |

> **Category/report navigation** — `h`/`l` and `[`/`]` keys traverse the category tree and the report list within each category respectively. Both wrap around at boundaries. Selecting a category or report triggers `loadCurrentReport()` asynchronously via `AdminQueryCache`, exactly as if the user clicked it in the tree.

> **No DB query in `validate()`** — The requirement for reports is that `validate()`/`view()`/`update()` never issue a synchronous `db->query()`. All DB access flows through `AdminQueryCache` → `Cmd::promise` → async drain tick. If the sys schema is unavailable, `Catalog::load()` still succeeds (it's file I/O); `AvailabilityChecker::discoverViews()` returns `[]` and `view()` shows the empty category tree with no blocking error.

## Performance Schema Setup

The Performance Schema Setup page (`[8]` in admin) provides a tabbed interface for configuring MySQL's `performance_schema`. It is version-aware and adapts its queries and editable fields to the detected MySQL version.

**EasySetupDetector:** The page uses `EasySetupDetector` to detect the current PS setup state as one of four values shown in the header badge. Per arrival the verdict comes from `classifyFromData()` — the same four-state ladder evaluated over the `setup_instruments`/`setup_consumers` rows the page already loaded, with zero extra queries; the server-side aggregate ladder `detect()` (up to seven full-table COUNT/SUM scans) remains the classifier's oracle and an embedder utility:

| State | Badge | Meaning |
|-------|-------|---------|
| `fully` | green FULLY | All consumers enabled AND all instruments enabled+timed (TIMED-off → `custom`) |
| `default` | yellow DEFAULT | Setup matches MySQL default profile for the detected version |
| `custom` | blue CUSTOM | User has customized the PS configuration |
| `disabled` | red DISABLED | Performance Schema is inaccessible |

The detector is wired from `App::adminPage()` into the `PerfSchemaPage` constructor. If no detector is provided, `detectSetupState()` (which uses loaded instrument data only, without checking TIMED or consumers) serves as a fallback — less accurate but sufficient for backward compatibility.

**Frame economics:** the page's data path is arrival-scoped, not per-frame. One `ReloadReportMsg` (the App's admin load/drain signal) re-arms a single batch: access probe, six setup-table pulls, setup classification from those rows, and the instrument tree re-parse — navigation frames and keystrokes reuse the parsed snapshot and the memoized tree. Uncommitted toggles survive frames and arrivals (an arrival while dirty is held; commit/revert reload explicitly). The confirmed commit and the Easy Setup presets run their statements synchronously — they are writes, and the async cache serves reads — but each rides a bounded `StatementTimeout` leg (injectable budget) with stop-position reporting, so a stalled `UPDATE` costs one named timeout instead of a frozen UI, and a mid-batch failure says exactly how much was applied.

**Version-gated default profiles (Appendix C):**

| | MySQL 5.6 | MySQL 5.7+ |
|---|---|---|
| Instruments | `wait/io/file/%`, `wait/io/table/%`, `wait/lock/table/sql/handler`, `statement/%`, `idle` | Same five (stage/% removed in 5.7) |
| Consumers | `events_statements_current`, `events_transactions_current`, `global_instrumentation`, `thread_instrumentation` | Same four + `statements_digest` |

**Version gating:**
- `setup_actors` (Actors tab) is skipped entirely on MySQL <5.6 — the table did not exist until 5.6
- `setup_objects` has an `ENABLED` column only on MySQL ≥5.6.3; on older versions the tab shows `TIMED` only
- Timer configuration (Options tab): on MySQL <8.0, timers are loaded from `setup_timers` and are editable via a fully-literal `UPDATE` generated by `SetupTimers::commitStatements()` (`SET TIMER_NAME = '<timer>' WHERE NAME = '<row>'` with values interpolated as escaped quoted literals — no `?` placeholders, unlike the `CommitPlanner` batch path); on MySQL ≥8.0, timers are loaded from `performance_timers` and are read-only (timer selection is fixed at server build time)

**Tabs:**
| Tab | Content |
|-----|---------|
| Easy Setup | Preset PS configurations — enable full PS, disable PS, reset to defaults (version-appropriate default sets) |
| Instruments | Collapsible tree of all PS instruments with indented display and tri-state badges on group nodes (`[x]` all-enabled, `[~]` mixed, `[ ]` all-disabled) |
| Consumers | List of event consumers with tri-state toggles |
| Actors | Host/user/role filter rules (not available on MySQL <5.6) |
| Objects | Object-level instrumentation rules (ENABLED column only ≥5.6.3) |
| Threads | List of server threads with INSTRUMENTED status (from `performance_schema.threads`) |
| Options | Timer assignments (mutable on <8.0, read-only on ≥8.0) |

**Key bindings:**

| Key | Action |
|-----|--------|
| `j/k` or `↑/↓` | Navigate rows up/down |
| `h/l` or `←/→` | Previous/next tab |
| `Space` or `Enter` | Toggle/select item (Instruments/Consumers/Actors/Objects tabs) |
| `[` / `]` / `.` | Easy Setup actions (enable full / disable / reset to defaults) — on the Easy Setup tab |
| `Tab` / `Shift+Tab` | Next/previous tab — standalone only: `App` consumes `Tab` for the pane cycle |
| `c` | Stage commit of pending changes (when dirty) — `y` fires the prepared statements, any other key cancels |
| `r` | Revert pending changes (when dirty) — `App` additionally drops the shared `AdminQueryCache` and re-fetches |
| `q` | Return to the Tables browser (`App` intercepts `q` before the page) |

> **Timer mutation safety** — on MySQL ≥8.0 the Options tab renders `performance_timers` as read-only instances. `SetupTimers::commitStatements()` returns `[]` for these because they carry `dirty=false`. Only timers loaded from `setup_timers` on <8.0 generate `UPDATE` statements.

> **Threads INSTRUMENTED** — the Threads tab reads the `INSTRUMENTED` column from `performance_schema.threads`. Per-thread toggling via `withInstrumented()` is tracked but the batch `UPDATE ... WHERE THREAD_ID IN (...)` commit is a planned follow-up.

> **Instrument RLIKE anchoring** — `UPDATE ... WHERE NAME RLIKE '...'` patterns are now anchored (`^name$`) and regex-escaped via `preg_quote()` so metacharacters like `.` `/` `(` `)` are matched literally. Backtick-wrapping (which caused the pattern to match literal backtick chars) is removed. The CommitPlanner generates fully parameterized statements (`sql` + `params` tuple structure) — no value string-interpolation.

> **Tree rendering** — the Instruments tab now renders an indented tree with group nodes (path prefixes like `wait/`) showing tri-state badges (`[x]`/`[~]`/`[ ]`) representing the aggregate enabled state of their subtrees. `InstrumentTree::flattenTree()` returns `[nodeOrInstrument, depth, isGroup]` triples consumed by the renderer. Group toggle cascade methods `setChildrenEnabled()`/`setChildrenTimed()` exist on `InstrumentTree` but are not yet wired to keyboard input (planned follow-up).

> **Hub-admin privileges** — modifying PS setup tables requires the `PROCESS` privilege on MySQL. `PerfSchemaPage::hasUpdatePrivilege()` tests this with a no-op `UPDATE ... SET ENABLED=ENABLED WHERE 1=0`. When the privilege is absent the page renders in read-only mode and all write actions are disabled.

## Alerting

`AlertManager` evaluates metrics against configurable thresholds and fires `Alert` value objects, which `AlertNotifier` renders as toast notifications via `sugar-toast`:

```php
use SugarCraft\Sql\Admin\Alerts\AlertManager;
use SugarCraft\Sql\Admin\Alerts\AlertThresholds;
use SugarCraft\Sql\Admin\Alerts\AlertNotifier;

// AlertNotifier::withDefaults() is MUTED by default (muted: true), so an
// un-advertised call wires a no-op notifier — pass muted: false (or see
// Toast degradation below) for toasts that actually surface.
$manager = AlertManager::new()
    ->withThresholds(AlertThresholds::standard())
    ->withNotifier(AlertNotifier::withDefaults(muted: false));

// Evaluate the wired metric set and dispatch — the manual loop is the
// whole story (the manager owns the notifier: there is no standalone
// $notifier in scope and AlertManager has no notify() method; seed it
// from the manager (nullable) and carry it through notify(), which
// returns a new AlertNotifier rather than mutating):
$statusVars = $context->statusVariables();   // SHOW GLOBAL STATUS rows
$serverVars = $context->serverVariables();   // SHOW GLOBAL VARIABLES rows
$alerts = $manager->checkAllMetrics($statusVars, $serverVars);
$notifier = $manager->notifier() ?? AlertNotifier::new();
foreach ($alerts as $alert) {
    $notifier = $notifier->notify($alert);
}

// checkConnectionUsage($counters) and checkAndDispatch($counters) remain
// public until their 2.0.0 horizon — the unwired counters pair, deprecated
// per the Watched metrics note below.
```

### Severity levels

`Severity` enum maps to `ToastType` for display:

| Severity | ToastType | Use case |
|----------|-----------|----------|
| `Info` | `ToastType::Info` | Informational notices |
| `Warning` | `ToastType::Warning` | Elevated metrics, non-critical |
| `Critical` | `ToastType::Error` | Threshold exceeded, action needed |

### Threshold presets

- **`AlertThresholds::new()`** — bare instance, all defaults
- **`AlertThresholds::standard()`** — 60% warning / 80% critical / 5% aborted rate / 5s slow query / 50% thread running
- **`AlertThresholds::strict()`** — 50% warning / 70% critical / 1% aborted rate / 1s slow query / 30% thread running (production-sensitive)

### Watched metrics

| Metric | What it checks | Reachable through |
|--------|----------------|-------------------|
| `slow_query` | `long_query_time` server variable (pg: `log_min_duration_statement`) | `AlertManager::checkAllMetrics()` — the dashboard tick |
| `connection_errors` | `Connection_errors_total` status variable | `AlertManager::checkAllMetrics()` — the dashboard tick |
| `max_connections` | `threads_connected / max_connections` (pg: `numbackends / max_connections`) | `AlertManager::checkAllMetrics()` — the dashboard tick |
| `connection_usage` | `threads_connected / max_connections` from a live `ConnectionCounters` | `checkConnectionUsage()`/`checkAndDispatch()` — **unwired**, deprecated toward 2.0.0 (no candy-sql caller ever supplies counters; the dashboard covers the same signal via `max_connections`) |
| `aborted_rate` | `aborted_connects / total_connections` | same unwired counters pair — deprecated toward 2.0.0 |
| `thread_running` | `threads_running / max_connections` | same unwired counters pair — deprecated toward 2.0.0 |

**Flavour arms:** `AlertManager::withFlavor(Flavor::Postgres)` (the dashboard passes its connection's
flavor) reads the pg shapes: `slow_query` from `log_min_duration_statement` (ms; `-1`/`0` never alert),
`max_connections` from `pg_stat_database.numbackends` over the `max_connections` setting (no setting ->
the watch skips, nothing is fabricated). `connection_errors` has no pg analogue and stays silent there.
Both arms use the user's `AlertThresholds` and the same `Alert` value objects.

### DashboardPage integration

`DashboardPage` runs its own private `checkAlerts()` inside the poll loop — it drives `AlertManager` for the metric evaluation but keeps alert state on the page:

```php
// Inside DashboardPage's private checkAlerts(), called from the poll
// (cadence: the 1s admin tick, throttled to CacheTtl::DASHBOARD = 1.0s in
// handleAdminTick). The page seeds the manager with its own notifier and
// folds the returned alerts into page state.
$manager = AlertManager::new()
    ->withThresholds(AlertThresholds::standard())
    ->withNotifier($this->alertNotifier);

$alerts = $manager->checkAllMetrics($statusVars, $serverVars);
// newly-breached keys are dispatched to the notifier; every current alert
// is merged into $this->pendingAlerts, which renderFooter() renders.
```

**The in-app channel is the footer badge.** The constructor installs `AlertNotifier::withDefaults(muted: true)` (`DashboardPage::__construct()`), so toasts are no-ops in-app; while alerts are pending, `renderFooter()` draws an amber `[!] N alert(s)  [a] dismiss` strip, and `[a]` (`withClearAlerts()`) clears them. Toasts are the embedder opt-in: pass a live notifier via `withAlertNotifier(AlertNotifier::withDefaults(muted: false))`, or drive `AlertManager::checkAllMetrics()` against a notifier yourself as in the example above.

**Alert dedup (state-transition only):** `checkAlerts()` maintains a `$breachedAlertKeys` array tracking which alert keys were breached at the last poll. It computes `array_diff_key` between current and previous breach keys and only fires a toast for newly-breached entries — a threshold that persists across poll ticks does **not** re-fire the toast. This prevents alert storms for continuously-breached thresholds (e.g., a stuck connection at 90% utilization). The `[a]` key dismisses all pending alerts and resets the breach-tracking state so the same alert can re-fire if the threshold is cleared and breached again. `AlertNotifier` is mute-safe by default — running without a toast factory is a silent no-op. The live predicate is `hasActiveAlert()` (there is no `hasAlerts()`).

### Performance Dashboard

`DashboardPage` renders a 3-column live monitoring view (Network / MySQL / InnoDB panels) updated every second via `ServerContext` polling (`AdminTickMsg` at 1.0s, throttled by `CacheTtl::DASHBOARD`). Each panel shows timeline sparklines, counter values, and meters.

**Architecture:**
- the rate denominator in `pollAndUpdateCells()` is true wall-clock since the last **committed snapshot** (`$elapsed = max(0.001, $now - $lastSnapshotAt)`), never the gate stamp — the `ReloadReportMsg` arm nulls only `lastPollAt` (a throttle bypass), so a poll arriving long after the last frame divides by the real gap. Only the very first poll (no previous snapshot) falls back, to `CacheTtl::DASHBOARD` (1.0s).
- Per-section widget lists are built once in the constructor via `buildSectionWidgetCache()` and cached in `$this->sectionWidgetCache`. Previously, `getWidgetsForSection()` called `WidgetRegistry::*()` on every render frame, causing repeated version checks.
- Three cell types render widgets: `TimeSeriesCell` (sparkline), `CounterCell` (K/M/G-scaled counter), `MeterCell` (round/level gauge with optional value readout).

**Tuple timeline rendering:** When a `Widget::compute()` returns an associative per-series array (e.g. `['Com_select' => 10.0, 'Com_insert' => 5.0]` from `MakeTuple`), `TimeSeriesCell::ingest()` uses `max($array)` to show the dominant series rather than summing unrelated counters. `CounterCell` still uses `array_sum()` since counters are additive by design.

**Meter readout:** Level-kind `MeterCell` widgets with a non-trivial format string (e.g. `'%d / %d'`) render a value/max readout after the gauge bar via `sprintf($format, (int)$value, (int)$max)`. The `Connections` level meter uses this to show `X / Y` connections.

**InnoDB buffer pool formula:** `InnoDBBufferPoolUsageBytes` uses the MySQL Workbench Appendix A formula: `(Innodb_buffer_pool_bytes_data / Innodb_page_size) / Innodb_buffer_pool_pages_total * 100`. This is more accurate than the older `(total - free) / total` page-count approximation and correctly handles partially-filled pages.

**InnoDB panel widgets (19 entries, 17 distinct names):** Buffer Pool Usage, Buffer Pool Read Reqs, Buffer Pool Write Reqs, Disk Reads (not from pool), InnoDB Disk Writes (timeline + counter twin), Disk Write Requests, InnoDB Disk Reads (timeline + counter twin), Row Lock Waits, Row Lock Time, Pages Flushed, Pages Created, Pages Read, Insert Buffer, Read Ahead, Redo Log Bytes Written, Redo Log Writes, Doublewrite Writes.

**Dashboard keys:**

| Key | Action |
|-----|--------|
| `p` | Pause/resume the 1-second auto-refresh |
| `r` | Reset all timeline/counter/meter history |
| `a` | Dismiss all pending alert toasts |

### Toast degradation

`AlertNotifier` is mute-safe by default. When no toast factory is provided, all `notify*()` calls are no-ops. This allows the alerting system to run in non-TUI contexts without errors:

```php
// Safe to call even without sugar-toast available
$notifier = AlertNotifier::new();  // muted by default
$notifier->notifyWarning('High memory');  // no-op

// Enable with a factory
$notifier = AlertNotifier::withDefaults(
    toastFactory: fn(): Toast => Toast::new(50)->withPosition(Position::TopRight)->withDuration(5.0),
    muted: false,
);
```

## Resilience

`MysqlDatabase` integrates resilience primitives to handle transient MySQL failures gracefully:

### Reconnect on connection loss

`ReconnectManager` detects MySQL error codes 2002 (Can't connect to local MySQL server), 2003 (Can't connect to MySQL server), and 2013 (Lost connection during query). When `MysqlDatabase::query()` encounters one of these, it returns `null` to signal the caller that a reconnect is needed:

```php
use SugarCraft\Sql\Db\ConnectionFactory;
use SugarCraft\Sql\Db\MysqlDatabase;
use SugarCraft\Sql\Admin\Resilience\ReconnectManager;

$config = ConnectionFactory::fromDsn('mysql://app:secret@db.internal:3306/shop');
$db = MysqlDatabase::connect($config);
$db->setReconnectManager(new ReconnectManager());
// On error 2002/2003/2013 the driver detaches the PDO handle, lets the
// manager retry the connect, and returns null — the caller should re-run
// the statement against the (possibly restored) connection, never treat
// null as an empty result set.
```

### Restart detection

`ServerContext::detectReset()` is the single authoritative owner of restart detection. It compares the current `Uptime` status variable against the last observed value after each **successful** `statusVariables()` fetch (a failed fetch keeps the previous verdict rather than inventing one); a lower uptime indicates a restart and sets `wasResetCache = true`. `Sampler` consumes this via `StatusSnapshotProviderInterface::wasReset()` (delegating to `ServerContext::wasReset()`), keeping restart detection logic centralized in one place.

`App::subscriptions()` declares a plain 1s admin tick (it also gates on the active pane and the TLS transport refusal — facts immutable per decision, safe to test at declaration time). The refresh throttle is applied **per fire** in `App::handleAdminTick()`: the elapsed window is measured against `AdminState::$lastFetchAt`, a public readonly property on the per-App state value object (carried via `withLastFetchAt()` — no static, so concurrent App instances cannot stomp each other's cadence), and compared to `CacheTtl::DASHBOARD` (1.0s, the Workbench dashboard rate). The guard is per-fire rather than declaration-time because `Program::reconcileSubscriptions()` diffs subscriptions by tick id and would lock whichever closure installed first; `AsyncOps::throttle()` returns a void callable that cannot be awaited as a Promise in the `Cmd::promise` flow, so an elapsed-time guard is used instead.

### Bounded sync transport

Every synchronous database leg runs under a wall-clock budget (SQL-C11). The bound lives at two layers so no single mechanism's absence means an unbounded freeze:

- **Transport level (always on):** `MysqlDatabase` dials with `PDO::ATTR_TIMEOUT` (connect) and the mysqlnd `MYSQL_ATTR_READ_TIMEOUT`/`WRITE_TIMEOUT` network attrs (`MysqlDatabase::NETWORK_TIMEOUT_SECONDS` = 30 s per network leg). `PostgresDatabase` dials with libpq's `connect_timeout` (`CONNECT_TIMEOUT_SECONDS`). These work with or without `pcntl`.
- **Application level (`pcntl` hosts):** `StatementTimeout::run()` caps whole synchronous calls via `pcntl_alarm()` — `App`'s TLS-refused run/browse legs and the boot table list, and `AsyncCachedConnection`'s synchronous write-throughs (`exec`/`prepare`/`rows`). On expiry it throws `StatementTimeoutException` naming the budget; the pane shows it as an error line. On non-pcntl hosts (the Windows rider) this alarm layer is transparent and the transport timeouts are the remaining bound — the failure then surfaces as a `PDOException` from the driver rather than a named timeout error.

```php
use SugarCraft\Sql\Admin\Resilience\StatementTimeout;
use SugarCraft\Sql\Admin\Resilience\StatementTimeoutException;

$timeout = new StatementTimeout(timeoutSeconds: 60);
try {
    $rows = $timeout->run(fn (): array => $db->query('SELECT * FROM big_table WHERE conditions'));
} catch (StatementTimeoutException) {
    echo 'Query exceeded its 60 s budget';
}
```

`StatementTimeout` is production-wired: the seams above are its consumers. The `execute(PDOStatement)` form remains for hosts that hold a raw statement.

## Status-Snapshot History (default-on in the launcher)

The launcher records the admin poll snapshots to SQLite — on by default, opt out with `--no-history`. Default location is
`$HOME/.candy-sql/history.db` (created with dir 0700 / file 0600; if `HOME` is unset the recorder stays disabled);
`--history=<path>` relocates it. The recorded unit is a `StatusSnapshot` (a timestamped map of server status variables) —
SQL statement text is never persisted. The in-memory query history stores SQL statement TEXT — trimmed, with consecutive
repeats de-duped at the record site (`App::runQuery()`; the second record site in `App::beginRunQuery()` shares the law) —
never result rows, and it is session-scoped only.
**Recording is MySQL/Postgres-only:** a snapshot is appended when an admin poll returns server status, and a SQLite session has no
status feed — so the store you open on the flagship `app.sqlite` demo stays empty by design, not by misconfiguration.
**Retention is bounded** (`SqliteHistoryStore::RETENTION_*`): the newest `RETENTION_MAX_ROWS` = 10 000 rows AND everything newer than
`RETENTION_HOURS` = 72 h — whichever limit discards more wins. The sweep runs at open and after every insert (both legs indexed),
so the file cannot grow past roughly a few hundred MB no matter how long panes stay open; at the pane-open cadence (≈1 row/3 s)
10 000 rows is ≈8 h of history — 24 h rate windows therefore degrade to computing from the oldest retained boundary, never an error.
The store speaks through the core `SQLite3` class, so `ext-sqlite3` is a hard requirement alongside `ext-pdo_sqlite`. Faults
degrade through two channels, never a crash: at launch a corrupt or unwritable file warns loudly on stderr (`history recording
DISABLED`, the `bin/candy-sql` launch-time history probe) and the session runs history-less; a persist that fails mid-session drops to the in-app query
log instead (`HistoryRecorder::record()` catches the store failure and logs it via `QueryLogger`, so the live dashboard and
in-memory snapshots stay authoritative — the catch arm in `HistoryRecorder::record()`).

> **History-store posture** — this is the one database the library owns, so it chooses beyond the neutral client set:
> WAL plus its companion `PRAGMA synchronous = NORMAL` (commits stay durable into the WAL; only the checkpoint window
> could be re-lost, on a fail-soft ~1-INSERT/3s poll snapshot log of transient server-variable shapes). `NORMAL` is
> per-connection like `busy_timeout` and creates no new sidecar files, so the chmod-after-WAL mode-settling sweep in
> `SqliteHistoryStore::__construct` is unaffected.

```php
use SugarCraft\Sql\Admin\History\SqliteHistoryStore;
use SugarCraft\Sql\Admin\History\HistoryRecorder;
use SugarCraft\Sql\Admin\History\HistoryQuery;

$historyPath = sys_get_temp_dir() . '/candy-sql-doc-history-' . getmypid() . '.sqlite';
$store    = new SqliteHistoryStore($historyPath);  // WAL + synchronous=NORMAL, busy timeout 5s
$recorder = new HistoryRecorder($store);

// One snapshot per admin poll tick; the recorder never writes on its own initiative
$recorder->record(new \SugarCraft\Sql\Admin\StatusSnapshot(['Queries' => '4242'], microtime(true)));

// Read historical patterns
$query     = new HistoryQuery($store);
$snapshots = $query->querySince(microtime(true) - 3600.0);
$qps        = $query->rate('Queries', microtime(true) - 3600.0, microtime(true)); // ?float per-second

// Pruning is manual
$removed = $store->prune(new DateTimeImmutable('-30 days'));

$store->close();
foreach (glob($historyPath . '*') ?: [] as $residue) {  // db + WAL/SHM files
    unlink($residue);
}
unset($snapshots, $qps, $removed);
```

## Accessor deprecation (2026-10-24)

The house convention is bare accessors (`$user->name()`, never `$user->getName()`).
The public `get`-prefixed accessors below were renamed to their bare twins and the
old names remain available as one-line BC forwarders, each carrying a
`@deprecated` docblock marked `REMOVED-IN: 2.0.0`. New code must call the bare
name; the forwarders exist so pre-2.0 callers keep working unchanged. The
window is closed at these 22 members: it admits no new `get`-prefixed twin —
the roster, the src census, and this table are pinned equal by
`AccessorDeprecationTest`, so any drift goes red.

| Namespace | Class | Deprecated | Use instead |
| --- | --- | --- | --- |
| `Admin` | `AdminQueryCache` | `getStatusVariables()` | `statusVariables()` |
| `Admin` | `AdminQueryCache` | `getServerVariables()` | `serverVariables()` |
| `Admin` | `QueryLogger` | `getEntries()` | `entries()` |
| `Admin` | `QueryLogger` | `getDisplayLines()` | `displayLines()` |
| `Admin` | `StatusSnapshot` | `getInt()` | `int()` |
| `Admin` | `StatusSnapshot` | `getFloat()` | `float()` |
| `Admin\Connections` | `ConnectionsPage` | `getTable()` | `table()` |
| `Admin\Connections` | `ConnectionDetailTabs` | `getDetails()` | `details()` |
| `Admin\Connections` | `ConnectionDetailTabs` | `getAttributes()` | `attributes()` |
| `Admin\Connections` | `ConnectionDetailTabs` | `getMdlLocks()` | `mdlLocks()` |
| `Admin\Connections` | `ConnectionDetailTabs` | `getThreadStack()` | `threadStack()` |
| `Admin\Connections` | `ConnectionDetailTabs` | `getExplain()` | `explain()` |
| `Admin\History` | `HistoryQuery` | `getRate()` | `rate()` |
| `Admin\PerfSchema` | `SetupActors` | `getChangeType()` | `changeType()` |
| `Admin\PerfSchema` | `SetupObjects` | `getChangeType()` | `changeType()` |
| `Admin\PerfSchema` | `SetupTimers` | `getChangeType()` | `changeType()` |
| `Admin\Variables` | `VariableEditor` | `getEditPreview()` | `editPreview()` |
| `Db` | `ReconnectException` | `getOriginal()` | `original()` |
| `Explain` | `MysqlExplainProvider` | `getDriverName()` | `driverName()` |
| `Explain` | `PostgresExplainProvider` | `getDriverName()` | `driverName()` |
| `Explain` | `SqliteExplainProvider` | `getDriverName()` | `driverName()` |
| `(root)` | `Renderer` | `getTerminalSize()` | `terminalSize()` |

The 20th census member, `Explain\ExplainProviderInterface::getDriverName()`, is an
interface declaration, not a class accessor: it was renamed to `driverName()`
outright (no forwarder is possible on an interface, and the repo-wide consumer
census found no implementations outside the lib — the three providers above are
its only implementors). `tests/AccessorDeprecationTest.php` pins every row, the
src census, and the table's agreement with it.

## Deprecations and 2.0.0 removals

Upgrade policy: every deprecated forwarder keeps its behavior stable until
2.0.0 — each is a one-line delegator whose replacement is the bare twin or the
named successor below, and callers may keep using it unchanged until the
horizon. Every deprecation in `src/` carries a machine-readable `REMOVED-IN`
tag in its docblock; the tag is what the guard and this table enumerate.

The 22 `get`-prefixed BC forwarders are listed in the dated
[Accessor deprecation](#accessor-deprecation-2026-10-24) section above. The
table below covers the remaining live markers — the classes, aliases and
non-`get` members carrying the same removal horizon. `Use instead` names the
successor from the marker's own docblock; `—` means the docblock offers no
drop-in replacement (the verdict explains why). The Marker file column names
the file carrying the docblock (no line numbers — `CitationProvenanceGuardTest`
bans rottable `file:line` cites in this README); the guard pins membership,
not placement.

| Symbol | Marker file | Use instead | Removed in |
| --- | --- | --- | --- |
| `SugarCraft\Sql\Database` (class) | `src/Database.php` | `SqliteDatabase` (or `ConnectionFactory`) | 2.0.0 |
| `SugarCraft\Sql\Database::open()` | `src/Database.php` | `SqliteDatabase::open()` | 2.0.0 |
| `SugarCraft\Sql\Database::csvExporter()` | `src/Database.php` | — | 2.0.0 |
| `SugarCraft\Sql\Database::sqlExporter()` | `src/Database.php` | — | 2.0.0 |
| `SugarCraft\Sql\Database::importCsv()` | `src/Database.php` | `CsvExporter` via `csvExporter()` | 2.0.0 |
| `SugarCraft\Sql\Database::exportCsv()` | `src/Database.php` | `CsvExporter` via `csvExporter()` | 2.0.0 |
| `SugarCraft\Sql\Database::exportSql()` | `src/Database.php` | `SqlExporter` via `sqlExporter()` | 2.0.0 |
| `SugarCraft\Sql\Admin\Alerts\AlertManager::checkConnectionUsage()` | `src/Admin/Alerts/AlertManager.php` | — | 2.0.0 |
| `SugarCraft\Sql\Admin\Alerts\AlertManager::checkAndDispatch()` | `src/Admin/Alerts/AlertManager.php` | — | 2.0.0 |
| `SugarCraft\Sql\Admin\Connections\ProcesslistResult::isBackground()` | `src/Admin/Connections/ProcesslistResult.php` | the `$isBackground` property | 2.0.0 |
| `SugarCraft\Sql\Db\Version` (alias) | `src/Db/Version.php` | `SugarCraft\Sql\Db\ServerVersion` | 2.0.0 |

The two `Database` exporter accessors and the two `AlertManager` rows are
honest `—` entries: `csvExporter()`/`sqlExporter()` name themselves (no
delegate-side twin exists on `SqliteDatabase`), and the `AlertManager` pair is
an unwired convenience surface (adminpages-012) whose docblocks explain the
verdict rather than name a successor. `tests/Support/DeprecationDocDriftTest.php`
enumerates the live markers under `src/` and asserts this table plus the
accessor table cover exactly that set — both directions, fail-closed, no
frozen count anywhere.

## Internationalization

`src/Lang.php` is a thin facade over the shared sugar-core translation registry with the `sql` namespace baked in, and `lang/` ships 16 locales (`ar cs de en es fr it ja ko nl pl pt-br pt ru tr zh-cn`) with identical key sets and placeholders.

Translated surface: pane titles, the per-pane help footers, the status bar and its `[PAUSED]` badge, every `App` status/error line (query run, history, favorites, export/import prompts, destructive-statement confirmation, EXPLAIN, paging), the connection picker, the cell-edit and completion copy, the admin pages' chrome (pane labels, dashboard header, loading/error screens, Debug, Reports, Connections, Variables) and the error lines raised by `ConnectionFactory`, `CsvExporter`, `SqlExporter` and `DmlRunner`.

Four tests hold the line: `tests/LocaleParityTest.php` (every locale has en's keys and `{placeholders}`, and every `Lang::t()` key in `src/`/`bin/` exists), `tests/NoRawLiteralsGuardTest.php` (a token-level census of raw English literals under `src/`; the ratchet baseline `tests/Support/raw-literals-baseline.json` is now empty, so any new two-word sentence in `src/` fails), `tests/LangCaptionTest.php`, and `tests/LocalePrefixTest.php`.

What stays English is not prose and is listed per file, with a dated rationale and an exact occurrence count, in `tests/Support/raw-literals-exempt.json`: SQL fragments, protocol and option tokens (`ssl-mode` spellings, `connections.json` field names), `serverVersion()` strings that `Flavor` parses back, server error substrings matched by the reconnect/processlist logic, programmer-error `LogicException`s, and the metric-widget captions. Captions are English identity tokens (counter ids and panel compositions key on them); what is drawn goes through `Widget::title()` / `Lang::caption()`, which look up `caption.*` keys in all 16 files. The one remaining English surface is the `bin/candy-sql` `--help` flag reference (a nowdoc, outside the census); the launcher's runtime messages are translated.

## Accessibility

What works today:

- **Color is a signal nobody has to see.** The focus marker is the bold ▶ glyph on the pane's frame title, which survives the `NO_COLOR` reduced profile where the hue swap collapses; the legends and the `error:` word prefixes carry the same facts in text. `NO_COLOR`, `CLICOLOR` and `COLORTERM` are honored for *color only* through sugar-core's profile detection — alt-screen, cursor and paste-bracketing modes still go out (the non-tty contract lives under [Terminals and non-tty use](#terminals-and-non-tty-use)).
- **Nothing on screen can paint the terminal.** Driver, server and cell-supplied strings pass through `CellValue::sanitize` before any line renders them.
- **`[p]` (pause)** is the motion brake for the admin auto-refresh tick.

What is not offered: no high-contrast mode, no reduced-motion toggle (the 2-second admin poll, loading spinner and Dashboard gauges keep running with no off switch), and no screen-reader pass — the truecolor borders, `│`/`─` grids and four simultaneous panes are a visual layout.

Plain-text alternative: embed the library instead of driving the TUI — `ResultTable::renderPlain()` is the escape-sequence-free grid, and the runnable demos under `examples/` need no terminal or server: `php examples/headless.php` renders with no database at all, `php examples/export.php` writes a CSV and a SQL dump through `Db\Export\CsvExporter` and `Db\Export\SqlExporter`, and `php examples/history.php` records and reads back status snapshots through `Admin\History\SqliteHistoryStore` and `Admin\History\HistoryRecorder`.

## Known limitations

Pre-1.0 gaps to be aware of, mostly on the async (ReactPHP) query path:

- **No connection pooling.** One async connection per flavor+DSN+user is
  cached and reused (`AdminQueryCache::connection()`); concurrent admin
  queries are serialized onto that single connection rather than spread
  across a pool.
- **Async transactions ride a pinned connection, not the pool.** D26
  (option A, 2026-12-10): `:tx` on the async transport dials a **dedicated**
  `ReactMysqlConnection` / `ReactPostgresConnection` for the transaction's
  lifetime — `BEGIN`, every query-pane statement issued while the `[TX]`
  badge is open, and the closing `COMMIT`/`:tx rollback` all run on that one
  pinned session, isolated from the shared one-second admin tick, which keeps
  riding the pooled wrapper and sees only committed state. Placeholder-bound
  statements (SQL-O23 runs them synchronously) are **refused by name** while
  the pin is live rather than silently executing outside the transaction.
  A failed begin closes its dead dial and keeps the badge shut; a failed
  commit or rollback leaves both badge and pin standing for a retry. The
  synchronous PDO path (SQLite, and the TLS-refused MySQL-family sessions
  that fall back to it) is unchanged: `:tx` / `:tx begin` open the session
  behind the `[TX]` status badge, `:tx commit` closes it, and `:tx rollback`
  discards it behind the same two-press confirm destructive SQL gets.
  The colon namespace carries no other verbs: a leading-colon statement
  outside this grammar (`:help`, a typo like `:hepl`, any `:foo`) is refused
  client-side — the run consumes the editor line and answers on the status
  line with the `tx.unknown` message — so it never reaches the
  destructive-statement gate, history, or the server as SQL.
- **No prepared-statement cache.** Every query is sent as raw SQL text;
  repeated statements are re-parsed by the server each time.
- **Async cancellation is cooperative and driver-dependent.**
  `AsyncConnection::query()` accepts an optional sugar-async
  `CancellationToken`; cancelling it (or hitting the configurable per-query
  timeout, default 30s, see `QueryTimeout`) rejects the caller's promise
  immediately and drops a late result. What actually stops **server-side**
  differs per driver:
  - *MySQL* (`ReactMysqlConnection`): the wrapper learns its connection's
    thread id via `SELECT CONNECTION_ID()` (dispatched as the connection's
    first command) and, on cancel or timeout, issues `KILL QUERY <id>` on a
    separate short-lived connection. Until the thread id has resolved — or if
    the `PROCESS`/owner privilege for `KILL` is missing — cancellation is
    client-side only and the server finishes the statement.
  - *PostgreSQL* (`ReactPostgresConnection`): cancellation disposes the
    underlying PgAsync subscription, which sends a wire-protocol
    `CancelRequest` (the `pg_cancel_backend()` equivalent) on a separate
    socket. This is genuinely server-side for both explicit cancels and
    timeouts, subject to the usual PostgreSQL caveat that a cancel request is
    advisory — the backend interrupts the statement at its next safe point.
- **Cancellation reaches the UI too.** All of the above describes the
  `AsyncConnection` API, and the TUI uses it: each query-pane dispatch mints a
  per-dispatch cancel handle and threads its token into the connection.
  `Esc` cancels the in-flight run from any pane, unless an open parameter
  prompt, admin page on the Admin pane, `/` filter, export/import file or edit
  line holds the keyboard, or the `?` overlay is open (the next key, `Esc` included, only
  closes it). `Ctrl+C` cancels it too, except while the `?` overlay or the
  parameter prompt holds the keyboard (the `?` overlay's next key, `Ctrl+C`
  included, only closes it). The parameter prompt
  answers `Esc` and `Ctrl+C` by cancelling the prepared run before it starts.
  `Ctrl+C` quits the app only when nothing is in flight (SQL-O08, see the key
  table above). A superseded run is cancelled when the next query or
  table-preview load dispatches (both dispatch paths cancel the in-flight
  handle), and the per-query timeout
  (`QueryTimeout`, default 30 s) still bounds every leg, rejecting its promise
  when it fires.
- **Query-pane results are buffered in full.** A `SELECT` executed from the
  editor materialises every returned row into the in-process result table.
  The schema-browse preview pages instead: `PreviewQuery` fetches 100 rows per
  window and `PgDn`/`PgUp` walk the table in those windows (SQL-O11) — but a
  hand-typed unbounded `SELECT` still lands entirely in memory. Project what
  you need on huge tables.
- **In-grid editing is single-row, primary-key addressed, and table-preview only**
  (SQL-O03). `e`/`o`/`D` in the Rows pane edit, insert and delete ONE row of a
  table preview; they refuse on query results, tables without a primary key,
  rows whose key is NULL or a binary placeholder, and binary/large cells (the
  browse preview shows those as `[blob N bytes]`, so overwriting would destroy
  the real bytes) — each with a named status line, and the Query pane remains
  the road for everything else. MySQL/PostgreSQL writes run synchronously on
  the UI loop under the shared stall cap (a single-row write is cheap; the
  async admin transport is not involved). `--read-only` turns the chords off
  but does not filter Query-pane SQL — connect as a read-only database user
  for a hard guarantee. An empty entry in the insert walk means DEFAULT, so
  inserting an empty string needs a Query-pane statement.
- **The EXPLAIN guard restricts shape, not side effects.** The Connections
  MDL-tab guard (see *EXPLAIN safety guard* above) only runs `EXPLAIN` on
  single `SELECT` statements, which stops accidental writes — but MySQL can
  still const-evaluate what the statement contains: `EXPLAIN SELECT
  SLEEP(60)` sleeps, a user-defined function in the projection runs, and
  `INTO OUTFILE`/`INTO DUMPFILE` clauses reach the filesystem. Inspecting a
  hostile thread's query text is not a neutral act.
- **`--history=<path>` opens and appends wherever you point it — it never
  overwrites.** The flag accepts any path: a fresh file is created (dir 0700 /
  file 0600), and an **existing** file is reopened in place and appended to
  (`CREATE TABLE IF NOT EXISTS history` — `SqliteHistoryStore`'s own open
  path). The real hazard is therefore not lost data but foreign files: point
  the flag at a valid SQLite database that belongs to something else and the
  recorder silently adds a `history` table (plus its WAL sidecar files) to
  it. A pre-existing file that carries group/world permission bits is
  mode-TIGHTENED (those bits cleared), never loosened. The flag is a
  user-owned CLI choice — do not point it at a database you do not own.
- **Reconnect automation is MySQL-only.** `ReconnectManager` folds the
  2002/2003/2013 error codes for MySQL sessions; a PostgreSQL or SQLite
  handle that drops stays dropped until the process relaunches.
- **One connection per process.** The TUI runs on a single pooled
  connection; `DatabaseInterface::databases()` has no UI caller, and admin
  fetches, queries, and page drains all serialize onto that one handle.
- **Sync and async runs behave differently on success.** A synchronous
  (SQLite/TLS-verified MySQL) run clears the editor once results land, while
  an async run preserves the drafted SQL so it can be edited and re-run.
- **There is no in-app help pane.** The help surfaces are `--help` and this
  README; nothing inside the TUI renders a key reference beyond the per-pane
  footer legends.

The `HistoryRecorder` implements `StatusSnapshotProviderInterface`, so it slots into the existing polling loop without coupling to the UI. The `SqliteHistoryStore` uses WAL mode for safe concurrent reads during writes.

## Demos

### SQL query execution

![play](.vhs/play.gif)

## DatabaseInterface

`App` depends on `DatabaseInterface` rather than a concrete PDO/SQLite implementation. This decouples the UI from the database driver, enabling MySQL and Postgres support without changing application logic.

The interface defines 14 methods:

| Method | Description |
|--------|-------------|
| `tables()` | List all tables/views |
| `rows()` | Fetch rows from a table |
| `query()` | Execute a SQL query; returns `list<array<string,mixed>>|null` — `null` signals a reconnectable connection error (caller should retry) |
| `lastInsertId()` | Return the last insert ID |
| `quote()` | Quote a string for safe SQL |
| `exec()` | Execute SQL without results |
| `close()` | Close the connection |
| `serverVersion()` | Get database server version |
| `driverName()` | Get the driver name (e.g., `sqlite`, `mysql`) |
| `ping()` | Check connection is alive |
| `databases()` | List available databases |
| `prepare()` | Prepare a SQL statement; returns `PreparedStatementInterface|null` — a driver-neutral wrapper around PDOStatement |
| `dsn()` | The DSN string this connection was opened with |
| `username()` | The user the connection authenticated as |

### Deprecated: `Database` class

`src/Database.php` is deprecated — it is a thin alias to `SqliteDatabase`. New code should use `DatabaseInterface` directly:

```php
use SugarCraft\Sql\Db\DatabaseInterface;

// Type-hint against the interface for driver-agnostic code
function processDb(DatabaseInterface $db): void { /* works with any driver */ }
```

### PreparedStatementInterface

`DatabaseInterface::prepare()` returns a `PreparedStatementInterface` — a driver-neutral wrapper around the native PDOStatement. This keeps caller code free of driver-specific statement types:

```php
use SugarCraft\Sql\Db\DatabaseInterface;
use SugarCraft\Sql\Db\PreparedStatementInterface;

function runQuery(DatabaseInterface $db, string $sql, array $params = []): array
{
    $stmt = $db->prepare($sql);
    if ($stmt === null) {
        return [];  // connection error — caller should reconnect and retry
    }
    $stmt->execute($params);
    return $stmt->fetchAll();
}
```

The interface exposes five methods:

| Method | Description |
|--------|-------------|
| `execute(?array $params)` | Execute with bound parameters; returns `bool` |
| `fetch()` | Fetch next row; returns `array<string,mixed>|false` |
| `fetchAll()` | Fetch all rows; returns `list<array<string,mixed>>` |
| `rowCount()` | Rows affected by last query |
| `closeCursor()` | Close cursor, enabling re-execution |

All three database implementations (`MysqlDatabase`, `PostgresDatabase`, `SqliteDatabase`) now wrap their PDOStatement in `PdoPreparedStatement` before returning from `prepare()`.

### Exporters

`Db\Export\CsvExporter` and `Db\Export\SqlExporter` provide driver-agnostic export to file or string:

```php
use SugarCraft\Sql\Db\Export\CsvExporter;
use SugarCraft\Sql\Db\Export\SqlExporter;

(new CsvExporter($db))->exportCsv('/tmp/users.csv', 'users');   // returns void, writes the file
(new SqlExporter($db))->exportSql('/tmp/dump.sql');              // returns void; dumps ALL tables, not just one
$csvString = (new CsvExporter($db))->exportReportResultsToString($columns, $rows);
```

#### CsvExporter

- **`exportCsv(path, table)`** — writes table rows to a CSV file (RFC-4180 compliant)
- **`exportReportResults(path, columns, rows)`** — writes arbitrary result set to a CSV file
- **`exportReportResultsToString(columns, rows)`** — returns CSV as a string (used by ReportsPage)
- **`importCsv(path, table)`** — imports a CSV file into a table (flavor-quoted identifiers — backticks on MySQL, double-quotes on PostgreSQL/SQLite)

#### In-app CSV (TUI, SQL-O07)

The exporters spent their life as a library with zero TUI callers; the app now
ships the missing half:

- **`Ctrl+S` or `x`** (Tables/Rows panes, or `Ctrl+S` from anywhere) opens the
  `to CSV →` line **when a result or preview is live**: type a path, `Enter`
  writes the current result set through `exportReportResults(path, columns,
  rows)`, and the status echoes `exported N rows to <path>`. An existing file
  is refused: the line arms a `REPLACE <path>?` confirm — `Enter` accepts, any
  edit disarms.
- **`i`** (Tables/Rows panes) opens the `import CSV ←` line: `Enter` only
  advances onto a file that exists (a typo cannot silently name an unreadable
  source), then a second line names the target table and `Enter` runs
  `importCsv` — transaction-staged by the importer, so a mid-file failure
  never leaves a partial import. Importing the table currently on screen
  reloads its preview window.
- While a line is open it owns the keyboard (the browser-pane quit keys defer
  to it, `q` is just a path letter), and `Enter` is the only submit key.

Reports-page `[x]` keeps its narrower meaning: it builds the report CSV into
page state only and never touches disk.

**Complete exports** — `exportCsv` pages the table through `rows(table, 500, offset)` until it
reaches the row count, so a 100 000-row table exports in full (it no longer stops at the `rows()`
default of 100). Each page streams straight to the destination handle, so peak memory is one page.
A `COUNT(*)` verify runs first: if the table changed mid-export or the driver ignored the paging
offset, the partial file is **deleted** and a `RuntimeException` is raised — a refused export never
masquerades as a complete one. This assumes a quiescent table (no concurrent writers); a dump
taken mid-transaction may trip the refuse leg by design.

**Formula injection guard** — headers and cell values starting with `=`, `+`, `-`, `@`, tab (`\t`), or carriage return (`\r`) are prefixed with `'` to prevent spreadsheet applications from interpreting them as formulas. Leading spaces are trimmed before the guard check so `  =SUM(...)` is also protected.

**Column detection** — uses `SELECT * FROM table LIMIT 0` followed by `SELECT * FROM table LIMIT 1` to extract column names driver-neutrally. Does not use SQLite PRAGMA queries.

**Limitation** — empty tables (0 rows) cannot have their columns detected driver-neutrally; exporting an empty table produces a blank file.

#### SqlExporter

- **`exportSql(path)`** — writes all tables as INSERT statements to a SQL dump file

**Complete dumps** — `exportSql` pages each table through `rows(table, 500, offset)` to the full
row count (no more silent 100-row cap) and streams each row straight to the file. A `COUNT(*)`
verify guards every table: a mid-dump change or a driver that dropped the paging offset deletes
the partial file and raises `RuntimeException` rather than shipping an incomplete "complete" dump.

**No CREATE TABLE** — the full CREATE TABLE statement requires driver-specific queries (`sqlite_master` for SQLite, `SHOW CREATE TABLE` for MySQL), which are not driver-neutral. The INSERT data is the primary value for data portability.

**Quoting** — uses `$db->quote()` for strings (returns a complete quoted literal); numbers are cast to string unquoted. No double-quoting: `db::quote()` already returns a complete quoted literal and must not be wrapped in extra quotes.

**Column detection** — uses `SELECT * FROM table LIMIT 1` to extract column names driver-neutrally.

To add a NEW driver (or replace one of the shipped ones), implement `DatabaseInterface` and pass your implementation to `App::builder()->withDb($yourImpl)->build()`.

## Test

```bash
composer install
vendor/bin/phpunit
```

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

Design antecedent: [`jorgerojas26/lazysql`](https://github.com/jorgerojas26/lazysql); dashboard pages follow the MySQL Workbench status/dashboard spec.
