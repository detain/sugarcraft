<?php

declare(strict_types=1);

namespace SugarCraft\Sql;

use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\ColorProfileMsg;
use SugarCraft\Core\Msg\ExceptionMsg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Forms\TextArea\TextArea;
use SugarCraft\Forms\Util\Clusters;
use SugarCraft\Sql\Admin\AdminPane;
use SugarCraft\Sql\Admin\AdminQueryCache;
use SugarCraft\Sql\Admin\AsyncConnection;
use SugarCraft\Sql\Admin\CacheTtl;
use SugarCraft\Sql\Admin\AsyncCachingServerContext;
use SugarCraft\Sql\Admin\EmptyServerContext;
use SugarCraft\Sql\Admin\Connections\ConnectionsPage;
use SugarCraft\Sql\Admin\Dashboard\DashboardPage;
use SugarCraft\Sql\Admin\Debug\DebugPage;
use SugarCraft\Sql\Admin\PageBase;
use SugarCraft\Sql\Admin\PostgresServerContext;
use SugarCraft\Sql\Admin\ReactMysqlConnection;
use SugarCraft\Sql\Admin\ReactPostgresConnection;
use SugarCraft\Sql\Admin\Reports\ReportsPage;
use SugarCraft\Sql\Admin\RowNavigable;
use SugarCraft\Sql\Admin\Providers\PostgresAdminProvider;
use SugarCraft\Sql\Admin\PerfSchema\EasySetupDetector;
use SugarCraft\Sql\Admin\PerfSchema\PerfSchemaPage;
use SugarCraft\Sql\Admin\Sampler;
use SugarCraft\Sql\Admin\ServerContext;
use SugarCraft\Sql\Admin\ServerContextInterface;
use SugarCraft\Sql\Admin\ServerStatus\ServerStatusPage;
use SugarCraft\Sql\Admin\ServerStatusSnapshotAdapter;
use SugarCraft\Sql\Admin\Resilience\StatementTimeout;
use SugarCraft\Sql\Admin\Resilience\StatementTimeoutException;
use SugarCraft\Sql\Admin\Variables\Catalog;
use SugarCraft\Sql\Admin\Variables\VariableEditor;
use SugarCraft\Sql\Admin\Variables\VariablesPage;
use SugarCraft\Style\Style;
use SugarCraft\Sql\Db\DatabaseInterface;
use SugarCraft\Sql\Db\DmlBuilder;
use SugarCraft\Sql\Db\DmlRunner;
use SugarCraft\Sql\Db\DmlStatement;
use SugarCraft\Sql\Db\Flavor;
use SugarCraft\Sql\Db\MysqlDatabase;
use SugarCraft\Sql\Db\PreviewQuery;
use SugarCraft\Sql\Db\QueryResult;
use SugarCraft\Sql\Db\Export\CsvExporter;
use SugarCraft\Sql\Db\ReconnectException;
use SugarCraft\Sql\App\AdminState;
use SugarCraft\Sql\App\AppBuilder;
use SugarCraft\Sql\App\BrowseState;
use SugarCraft\Sql\App\ConnectionState;
use SugarCraft\Sql\App\EditPlanner;
use SugarCraft\Sql\App\EditState;
use SugarCraft\Sql\App\ExportState;
use SugarCraft\Sql\App\ParamPrompt;
use SugarCraft\Sql\App\QueryState;
use SugarCraft\Sql\App\UiState;
use SugarCraft\Sql\Admin\History\HistoryRecorder;
use SugarCraft\Sql\Admin\QueryLogger;
use SugarCraft\Sql\Admin\StatusSnapshot;
use SugarCraft\Sql\QueryParams;
use SugarCraft\Sql\Core\Msg\AdminDataLoadedMsg;
use SugarCraft\Sql\Core\Msg\AdminDrainCompletedMsg;
use SugarCraft\Sql\Core\Msg\AdminFetchStartedMsg;
use SugarCraft\Sql\Core\Msg\AdminTickMsg;
use SugarCraft\Sql\Core\Msg\QueryRowsLoadedMsg;
use SugarCraft\Sql\Core\Msg\ReloadReportMsg;
use SugarCraft\Sql\Core\Msg\TxStateMsg;
use SugarCraft\Sql\Core\Msg\TableRowsLoadedMsg;

/**
 * SQL client as a SugarCraft Model - speaks SQLite, MySQL, MariaDB and
 * PostgreSQL through the PDO drivers, with Workbench-style admin panels.
 * Four focus panes:
 *
 *   - Tables: a list of tables. `/` opens a live name filter; Enter loads
 *             the selected table's rows into the rows pane (movement is
 *             local — SQL-O10 retired the per-cursor preview fetch); the
 *             rows pane's title updates accordingly.
 *   - Rows:   a paginated peek at the selected table's contents.
 *   - Query:  an editor — type SQL, Ctrl+Enter to run. Errors land
 *             on a status line; the rowset replaces the rows pane.
 *
 *   - Admin:  server-introspection dashboard pages (process list,
 *             variables, status, query stats, dashboard, table stats,
 *             Performance Schema, debug). Needs a MySQL or PostgreSQL
 *             server; on SQLite the server context is empty.
 *
 * Tab cycles focus; j/k or arrows move the cursor in list panes;
 * `q` quits from the Tables and Rows panes and returns to Tables
 * from the Admin pane (App::handleKey routing).
 * File lines (SQL-O07): `Ctrl+S`/`x` export the live result to a CSV path,
 * `i` imports one into a named table — the open line owns the keyboard,
 * Enter is the only submit key, and an existing destination arms a
 * refuse-overwrite confirm before anything is replaced.
 *
 * Query editor:
 *   - The Query pane is backed by a sugar-forms {@see TextArea} — it owns
 *     the cursor and UTF-8 editing. Up/Down move the cursor inside a draft;
 *     in an empty editor they instead recall executed statements from
 *     {@see QueryState::$history} (SQL-O01a walk, status-line readout).
 *   - Ctrl+R / Ctrl+E run the query; Ctrl+F favorites it; Ctrl+Shift+F
 *     unfavorites. Executed queries are recorded in {@see QueryState::$history}.
 *
 * Model state is grouped into cohesive value objects (plan 3.3) instead of a
 * ~29-parameter constructor: {@see ConnectionState} (db/flavor/context),
 * {@see BrowseState} (tables + row preview), {@see QueryState} (editor +
 * history), {@see UiState} (focus + status line), {@see AdminState}
 * (admin pane, caches, polling bookkeeping).
 */
final class App implements Model
{
    use Mutable;

    public function __construct(
        public readonly ConnectionState $connection,
        public readonly BrowseState $browse = new BrowseState(),
        public readonly QueryState $query = new QueryState(),
        public readonly UiState $ui = new UiState(),
        public readonly AdminState $admin = new AdminState(),
        public readonly ExportState $io = new ExportState(),
        public readonly EditState $edit = new EditState(),
    ) {}

    /**
     * Shared wall-clock cap for the synchronous remote legs (SQL-C11).
     *
     * Transport policy, not user state. The TLS-refused run/browse legs and
     * the boot table list execute on the UI loop, and before this seam a
     * stalled server froze the app indefinitely; now each leg fails with a
     * named StatementTimeoutException inside
     * {@see StatementTimeout::DEFAULT_SECONDS} (or, without pcntl, at the
     * driver's network timeout — see {@see MysqlDatabase::NETWORK_TIMEOUT_SECONDS}).
     * AdminState carries an injected instance as the test seam.
     */
    /**
     * SQL-O03: browse-only session. The in-grid edit chords (e / o / D)
     * refuse with a named status line while it is set. Query-pane statements
     * are NOT filtered by it — for a hard guarantee connect as a read-only
     * database user — so the flag is a guard rail against a slip, not a
     * permission system.
     */
    public function withReadOnly(bool $readOnly): self
    {
        return $this->mutate(['connection' => $this->connection->withReadOnly($readOnly)]);
    }

    private function syncTimeout(): StatementTimeout
    {
        return $this->admin->syncTimeoutGuard ?? new StatementTimeout();
    }

    /**
     * @param Flavor::* $flavor Database flavor for driver-specific behavior
     * @param HistoryRecorder|null $historyRecorder When set, admin polls append
     *     snapshots to the history store (wired by bin/candy-sql; the matching
     *     fluent path is AppBuilder::withHistoryDbPath()).
     * @param string|null $sslMode MySQL ssl-mode carried into ConnectionState
     *     for the async-transport TLS gate ({@see App::asyncTransportRefusedByTls()}).
     *     Null (production) derives it from a real MysqlDatabase handle; any
     *     other connection carries ''. An explicit string is the test seam —
     *     MysqlDatabase is final with a private constructor, so doubles cannot
     *     report a mode on their own.
     */
    public static function start(
        DatabaseInterface $db,
        Flavor $flavor = Flavor::Sqlite,
        ?HistoryRecorder $historyRecorder = null,
        ?string $sslMode = null,
    ): self {
        $sslMode ??= ($db instanceof MysqlDatabase ? $db->sslMode() : '');
        // SQL-C11: bootstrap reads the table list on the UI loop too — the
        // first screen must inherit the same stall bound as every later leg.
        $tables = (new StatementTimeout())->run(
            static fn (): array => $db->tables(),
        );
        $a = new self(
            ConnectionState::new($db, $flavor, null, $sslMode),
            BrowseState::new()->withTables($tables),
            admin: new AdminState(historyRecorder: $historyRecorder),
        );
        if ($tables !== []) {
            $a = $a->loadTable($tables[0]);
        }
        if ($a->asyncTransportRefusedByTls()) {
            // Standing status line so the disabled refresh is visible in-app,
            // not just in the launcher's one-time stderr notice.
            $a = $a->mutate([
                'ui' => $a->ui->withStatus(Lang::t('status.live_refresh_off')),
            ]);
        }
        return $a;
    }

    public function init(): ?\Closure
    {
        return null;
    }

    /**
     * Create an App via a fluent builder.
     */
    public static function builder(): AppBuilder
    {
        return new AppBuilder();
    }

    public function update(Msg $msg): array
    {
        if ($msg instanceof WindowSizeMsg) {
            // The Program is the single source of truth for terminal size:
            // it emits this at startup and on every SIGWINCH. Forward it to
            // the renderer so our layout always matches the screen the
            // framework's own renderer is driving (no stale/independent
            // detection, and resizes are honored).
            Renderer::setSize($msg->cols, $msg->rows);
            return [$this, null];
        }
        if ($msg instanceof AdminFetchStartedMsg) {
            // client-027: the throttle stamp belongs to DISPATCH, not to the
            // !loading edge it used to sit behind. Any start dispatched while
            // a fetch was already in flight (Admin entry's batch arms included)
            // left lastFetchAt stale, so the next due tick re-pulled the full
            // STATUS/VARIABLES pair that very window had already paid for.
            return [$this->mutate([
                'admin' => $this->admin->withLoading(true)->withLastFetchAt(microtime(true)),
            ]), null];
        }
        if ($msg instanceof AdminDataLoadedMsg) {
            // After status/server vars are cached, trigger report reload for
            // ReportsPage so its async query is queued for the next tick.
            $newApp = $this->withAdminCachedData($msg->statusVars, $msg->serverVars, $msg->fetchedAt);
            // Pin the lazily-built page into model state the moment data
            // arrives, not merely when a keypress happened to delegate first:
            // adminPage() never persisted its build, so an un-touched pane
            // minted a throwaway page per render — rolling-window widgets
            // (Server Status graphs, Sampler rates) could never accumulate.
            $page = $newApp->admin->page ?? $newApp->adminPage();
            try {
                [$newPage,] = $page->update(new ReloadReportMsg());
                assert($newPage instanceof PageBase);
                $newApp = $newApp->withAdminPage($newPage);
            } catch (\Throwable) {
                // SQL-C01 fold seam: a page-level reload failure must never
                // kill the TUI — drop the reload, keep the arrived data.
            }
            return [$newApp, null];
        }
        if ($msg instanceof TableRowsLoadedMsg) {
            // An async browse fetch finished — fold its rows (or error) in.
            return $this->applyLoadedRows($msg);
        }
        if ($msg instanceof QueryRowsLoadedMsg) {
            // An async query finished — fold its rows (or error) into the result table.
            return [$this->applyQueryRows($msg), null];
        }
        if ($msg instanceof TxStateMsg) {
            // D26: an async :tx leg settled — badge, pin and editor fold here.
            return [$this->applyTxState($msg), null];
        }
        if ($msg instanceof AdminTickMsg) {
            return $this->handleAdminTick();
        }
        if ($msg instanceof AdminDrainCompletedMsg) {
            // Page-driven rows landed in the cache during the status cooldown.
            // Only the page is told to re-read (memo invalidation) — never
            // AdminDataLoadedMsg, whose empty arrays would wipe the cached vars.
            if ($this->admin->page !== null) {
                try {
                    [$newPage,] = $this->admin->page->update(new ReloadReportMsg());
                    assert($newPage instanceof PageBase);
                    return [$this->withAdminPage($newPage), null];
                } catch (\Throwable) {
                    // SQL-C01 fold seam: see AdminDataLoadedMsg above.
                    return [$this, null];
                }
            }
            return [$this, null];
        }
        // SQL-O23: while the parameter prompt is open it owns the keyboard
        // above every chord — even Ctrl+C answers the ENTRY (it cancels the
        // run preparation), never the app.
        if ($this->query->paramPrompt !== null
            && ($msg instanceof KeyMsg || $msg instanceof PasteMsg)) {
            return $this->handleParamKey($msg);
        }
        // SQL-O21: while the `?` overlay is open the next key CLOSES it and
        // is swallowed (btop's contract) — including Ctrl+C, which must not
        // quit through the help screen.
        if ($this->ui->helpOverlay && ($msg instanceof KeyMsg || $msg instanceof PasteMsg)) {
            return [$this->mutate(['ui' => $this->ui->withHelpOverlay(false)]), null];
        }
        if ($msg instanceof PasteMsg) {
            // D-M13: bracketed paste (enabled by bin) arrives as a PasteMsg,
            // which the sugar-forms TextArea already understands — it inserts
            // the text at the caret (replacing a selection) instead of letting
            // embedded ESC bytes decode as keys. Route it to the editor the
            // same way ordinary character keys reach it below.
            [$editor,] = $this->editor()->update($msg);
            assert($editor instanceof TextArea);
            return [$this->mutate(['query' => $this->query->withEditor($editor)]), null];
        }
        if ($msg instanceof ColorProfileMsg) {
            // D-M14: sugar-core's ColorProfile::detect is the fleet colour
            // authority (NO_COLOR, CLICOLOR=0, TERM=dumb, COLORTERM, pipes).
            // The Program dispatches this once at startup; honouring it pins
            // the process-ambient profile so every Style::new() minted
            // afterwards renders within the terminal's real capability.
            Style::setDefaultProfile($msg->profile);
            return [$this, null];
        }
        if ($msg instanceof ExceptionMsg) {
            // client-026: sugar-core's Program surfaces every command-handler
            // failure here (rejected promises AND factory throws). The arm was
            // absent, so the failure fell into the non-KeyMsg silence — the
            // admin tick then retried on its 1 s cadence with zero tell. Fold
            // the named cause to the error line; the TUI survives the fault.
            try {
                QueryLogger::log('error', 'command', 0, $msg->exception->getMessage());
            } catch (\Throwable) {
                // Logging must never turn a surfaced fault back into silence-loss.
            }
            return [$this->mutate([
                'ui' => $this->ui->withError(Lang::t('status.async_failed', ['message' => $msg->exception->getMessage()])),
            ]), null];
        }
        if ($msg instanceof MouseClickMsg) {
            return $this->routeAdminClick($msg);
        }
        if (!$msg instanceof KeyMsg) {
            return [$this, null];
        }
        // D-C5: the quit keys must not hijack the layers below them.
        // Ctrl+C is the unconditional escape hatch. Escape/q quit only from
        // the browser panes — in the Query pane Escape must not silently
        // discard a drafted query, and on the Admin pane a modal page
        // (variable editor dialog, GTID dialog, kill confirmation) owns
        // every key while open, while a plain q returns to Tables via
        // handleAdminKey() (previously dead code behind this guard).
        if ($msg->ctrl && $msg->rune === 'c') {
            // SQL-O08: while a user leg is genuinely in flight, Ctrl+C
            // answers it with a cancel instead of quitting — the escape
            // hatch never used to strand the user behind a 30 s wait they
            // could not stop. Quit-on-idle is exactly as documented.
            if ($this->ui->inFlight !== null) {
                return [$this->cancelInFlightAndRearm(rearmWith: null), null];
            }
            return [$this, Cmd::quit()];
        }
        if ($this->ui->pane === Pane::Admin) {
            $page = $this->admin->page;
            // A page may also claim individual keys ahead of the pane cycle
            // and the page picker (PageBase::claimsKey()): the Connections
            // detail-tab bar, once focused, takes Tab and 1-3 (AUD §2 #19).
            // An open export/import or edit line outranks that claim: its
            // digits are path or value characters, never tab switches.
            if ($page !== null
                && ($msg->type === KeyType::Escape
                    || $page->isModal()
                    || (!$this->io->isPromptOpen() && !$this->edit->isOpen() && $page->claimsKey($msg)))) {
                try {
                    [$newPage, $cmd] = $page->update($msg);
                    assert($newPage instanceof PageBase);
                } catch (\Throwable) {
                    // SQL-C01 fold seam, as on the delegated-key and click
                    // paths: a claimed key can fetch (a detail-tab switch
                    // reads the new tab's data), and a stalled server's
                    // StatementTimeoutException degrades to "key ignored".
                    return [$this, null];
                }
                return [$this->withAdminPage($newPage), $cmd];
            }
        }
        // SQL-O08: Escape is the primary in-flight cancel chord from any
        // pane (the Query pane included — the user keeps typing while a
        // leg runs). The open-line owners keep priority: while the `/`
        // filter, a file line or an edit line holds the keyboard, Escape
        // belongs to the line, never to the leg behind it.
        if ($msg->type === KeyType::Escape
            && $this->ui->inFlight !== null
            && !($this->ui->pane === Pane::Tables && $this->browse->filterMode)
            && !$this->io->isPromptOpen()
            && !$this->edit->isOpen()) {
            return [$this->cancelInFlightAndRearm(rearmWith: null), null];
        }
        if (($msg->type === KeyType::Escape
            || ($msg->type === KeyType::Char && $msg->rune === 'q'))
            && ($this->ui->pane === Pane::Tables || $this->ui->pane === Pane::Rows)
            // SQL-O10: while the `/` line is open it owns the keyboard —
            // Escape abandons the line, and 'q' is just a filter letter.
            && !($this->ui->pane === Pane::Tables && $this->browse->filterMode)
            // SQL-O07: same law for an open export/import file line.
            && !$this->io->isPromptOpen()
            // SQL-O03: and for an open in-grid edit line.
            && !$this->edit->isOpen()) {
            return [$this, Cmd::quit()];
        }
        // SQL-O03: an open edit line owns the keyboard outright — Tab included,
        // so a half-typed cell value can never be stranded behind a pane switch.
        if ($this->edit->isOpen()) {
            return $this->handleEditKey($msg);
        }
        if ($msg->type === KeyType::Tab) {
            $nextPane = $this->ui->pane->next();
            if ($nextPane === Pane::Admin) {
                // client-027: enter through the same batch the tick uses — its
                // first Msg (AdminFetchStartedMsg) now folds the loading flag
                // AND stamps lastFetchAt at dispatch. The old direct
                // withAdminLoading(true) set the flag but never stamped, so the
                // first due tick re-pulled the full STATUS/VARIABLES pair the
                // entry fetch had just paid for (duplicate pull every entry).
                return [
                    $this->withPane($nextPane),
                    Cmd::batch(
                        static fn (): Msg => new AdminFetchStartedMsg(),
                        Cmd::promise(fn () => $this->createAdminFetchPromise($this->admin->historyRecorder)),
                    ),
                ];
            }
            return [$this->withPane($nextPane), null];
        }
        // SQL-O07: while a file line is open it owns the keyboard, whichever
        // pane raised it — printable runes build the path, Enter advances.
        if ($this->io->isPromptOpen()) {
            return $this->handleIoKey($msg);
        }
        // Openers: Ctrl+S works from any pane that can hold a result; the
        // letter chords x (export) and i (import) are browser-pane-only so
        // the Query editor keeps typing those letters. Export needs live
        // rows; import starts from a path, not from a result.
        if ($msg->ctrl && $msg->type === KeyType::Char && $msg->rune === 's' && $this->browse->rows !== []) {
            return $this->openIoLine(ExportState::STAGE_EXPORT_PATH);
        }
        if (!$msg->ctrl
            && $msg->type === KeyType::Char
            // SQL-O10 law: an open '/' filter line owns printable letters —
            // 'i'/'x' mid-filter are filter runes, not opener chords.
            && !$this->browse->filterMode
            && ($this->ui->pane === Pane::Tables || $this->ui->pane === Pane::Rows)) {
            if ($msg->rune === 'x' && $this->browse->rows !== []) {
                return $this->openIoLine(ExportState::STAGE_EXPORT_PATH);
            }
            if ($msg->rune === 'i') {
                return $this->openIoLine(ExportState::STAGE_IMPORT_PATH);
            }
        }
        // SQL-O03: in-grid editing chords, Rows pane only — e (edit the cell
        // under the cursor), o (new row), D (delete the row). Capital D keeps
        // the destructive one off a one-finger slip.
        if ($this->ui->pane === Pane::Rows
            && !$msg->ctrl
            && $msg->type === KeyType::Char
            && ($msg->rune === 'e' || $msg->rune === 'o' || $msg->rune === 'D')) {
            return $this->openEdit($msg->rune);
        }
        // SQL-O20 (once-027): `y` yanks the cell under the Rows-pane cursor —
        // the cell, not the row, the same resolution the edit chords use.
        if ($this->ui->pane === Pane::Rows
            && !$msg->ctrl
            && $msg->type === KeyType::Char
            && $msg->rune === 'y') {
            return $this->yankCell();
        }
        // SQL-O11: PgDn/PgUp page the TABLE PREVIEW (the browse window), in
        // either browser pane. A query-pane result is a full buffer, not a
        // preview — the sentinel selection '(query)' marks exactly that case
        // and the keys stay inert for it.
        if (($msg->type === KeyType::PageDown || $msg->type === KeyType::PageUp)
            && ($this->ui->pane === Pane::Tables || $this->ui->pane === Pane::Rows)
            && $this->browse->selectedTable !== null
            && !$this->browse->holdsSyntheticResult()
            && !$this->browse->rowsLoading
            && !$this->browse->filterMode) {
            return $this->beginPageShift($msg->type === KeyType::PageDown);
        }
        // SQL-O13: `H` (shifted h — the Query editor keeps lowercase, and an
        // open filter line owns the keyboard) reads the recorded status
        // history as a trend folded into the Rows pane.
        if (!$msg->ctrl && $msg->type === KeyType::Char && $msg->rune === 'H'
            && !$this->browse->filterMode
            && ($this->ui->pane === Pane::Tables || $this->ui->pane === Pane::Rows || $this->ui->pane === Pane::Admin)) {
            return $this->historyTrend();
        }
        // SQL-O21 (once-028): `?` toggles the key-help overlay in every pane
        // EXCEPT the Query editor, where '?' is a typeable rune (and the
        // SQL-O23 placeholder mark). The overlay is generated from KeyMap at
        // render time, so it can never advertise a stale roster; an open '/'
        // filter line keeps priority exactly like the H chord above.
        if (!$msg->ctrl
            && $msg->type === KeyType::Char
            && $msg->rune === '?'
            && !$this->browse->filterMode
            && $this->ui->pane !== Pane::Query) {
            return [$this->mutate(['ui' => $this->ui->withHelpOverlay(true)->withError(null)]), null];
        }
        if ($this->ui->pane === Pane::Query) {
            if (($msg->ctrl && ($msg->rune === 'r' || $msg->rune === 'e'))
                || ($msg->type === KeyType::Enter && $msg->ctrl)) {
                return $this->beginRunQuery();
            }
            // SQL-O04: Ctrl+Space completes at the caret — keywords, and
            // schema tables/columns by statement context. The chord rides the modern terminal's ctrl-decoded
            // Space (kitty protocol); legacy terminals that report
            // Ctrl+Space as a bare space simply keep typing — the key is
            // inert there, never a wrong insert.
            if ($msg->type === KeyType::Space && $msg->ctrl) {
                return $this->completeKeyword();
            }
            return [$this->editQuery($msg), null];
        }
        if ($this->ui->pane === Pane::Tables) {
            return $this->handleTablesKey($msg);
        }
        if ($this->ui->pane === Pane::Admin) {
            return $this->handleAdminKey($msg);
        }
        return [$this->handleRowsKey($msg), null];
    }

    public function view(): string
    {
        return Renderer::render($this);
    }

    /**
     * The mouse-tracking mode this frame wants: cell motion only while the
     * Connections page is on screen (Admin pane, no help overlay), the one
     * surface that answers clicks; off everywhere else.
     *
     * A terminal that reports the mouse stops native drag-selection, so
     * tracking app-wide would cost every pane plain-drag copy of SQL and
     * result text for a feature only the detail-tab bar uses. The binary
     * runs App through {@see App\MouseScopedApp}, which hands this to the
     * runtime on each frame.
     */
    public function frameMouseMode(): MouseMode
    {
        return $this->ui->pane === Pane::Admin
            && !$this->ui->helpOverlay
            && $this->admin->pane === AdminPane::ProcessList
            ? MouseMode::CellMotion
            : MouseMode::Off;
    }

    /**
     * Tables-pane navigation. SQL-O10: cursor movement is LOCAL-only — the
     * old arm round-tripped a row-preview fetch for every hovered table,
     * which auto-floated every table on ERP-sized schemas (one server trip
     * per arrow press). Only Enter/Space loads the highlighted table.
     * `/` opens a live type-to-filter line over the names (jorgerojas26/lazysql parity).
     *
     * @return array{self, ?Cmd}
     */
    private function handleTablesKey(KeyMsg $msg): array
    {
        if ($this->browse->filterMode) {
            return $this->handleTablesFilterKey($msg);
        }
        if ($msg->type === KeyType::Char && $msg->rune === '/') {
            return [$this->mutate(['browse' => $this->browse->withFilterMode(true)]), null];
        }
        if ($msg->type === KeyType::Up
            || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return [$this->withTableCursor($this->browse->tableCursor - 1), null];
        }
        if ($msg->type === KeyType::Down
            || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return [$this->withTableCursor($this->browse->tableCursor + 1), null];
        }
        if ($msg->type === KeyType::Enter
            || $msg->type === KeyType::Space) {
            $name = $this->browse->visibleTables()[$this->browse->tableCursor] ?? null;
            return $name === null ? [$this, null] : $this->beginLoadTable($name);
        }
        return [$this, null];
    }

    /**
     * Key handling while the `/` filter line is open. Printable runes extend
     * the filter (the line owns k/j too — it is a text field), Backspace
     * deletes one codepoint, arrows move the cursor through the filtered
     * view, Enter commits and loads the highlighted table (the pane's
     * load-on-Enter law holding through the filter), Escape abandons the
     * line and clears the filter without quitting the app.
     *
     * @return array{self, ?Cmd}
     */
    private function handleTablesFilterKey(KeyMsg $msg): array
    {
        $browse = $this->browse;
        if ($msg->type === KeyType::Escape) {
            return [$this->mutate([
                'browse' => $browse->withFilterMode(false)->withFilterText(''),
            ]), null];
        }
        if ($msg->type === KeyType::Backspace) {
            if ($browse->filterText === '') {
                return [$this, null];
            }
            return [$this->filteredTo(
                mb_substr($browse->filterText, 0, mb_strlen($browse->filterText) - 1),
            ), null];
        }
        if ($msg->type === KeyType::Enter || $msg->type === KeyType::Space) {
            $closed = $this->mutate(['browse' => $browse->withFilterMode(false)]);
            $name = $closed->browse->visibleTables()[$closed->browse->tableCursor] ?? null;
            return $name === null ? [$closed, null] : $closed->beginLoadTable($name);
        }
        if ($msg->type === KeyType::Up) {
            return [$this->withTableCursor($browse->tableCursor - 1), null];
        }
        if ($msg->type === KeyType::Down) {
            return [$this->withTableCursor($browse->tableCursor + 1), null];
        }
        if ($msg->type === KeyType::Char && !$msg->ctrl && $msg->rune !== '') {
            return [$this->filteredTo($browse->filterText . $msg->rune), null];
        }
        return [$this, null];
    }

    /**
     * Replace the filter text and pin the cursor to the top of the newly
     * narrowed list — keeping a stale index would point at a different row
     * than the user just typed toward.
     */
    private function filteredTo(string $filterText): self
    {
        return $this->mutate([
            'browse' => $this->browse
                ->withFilterText($filterText)
                ->withTableCursor(0),
        ]);
    }

    /**
     * Raise a file line (SQL-O07). The hint lands on the status line but the
     * prompt renderer owns the visible text while the line is open.
     *
     * @return array{self, ?Cmd}
     */
    private function openIoLine(string $stage): array
    {
        return [$this->mutate([
            'io' => ExportState::new()->withStage($stage),
            'ui' => $this->ui->withError(null)->withStatus(null),
        ]), null];
    }

    /**
     * Key handling while an export/import line is open. Enter advances the
     * stage machine (it is the ONLY submit key — spaces are reserved for
     * future path input, so no letter or the space bar can fire a write);
     * Escape closes the line without quitting; printable runes extend the
     * buffer, and on the refuse-overwrite arm any edit disarms back to
     * plain path input.
     *
     * @return array{self, ?Cmd}
     */
    private function handleIoKey(KeyMsg $msg): array
    {
        $io = $this->io;
        if ($msg->type === KeyType::Escape) {
            return [$this->mutate([
                'io' => $io->closed(),
                'ui' => $this->ui->withStatus(Lang::t('status.file_cancelled')),
            ]), null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->ioAdvance();
        }
        if ($msg->type === KeyType::Backspace) {
            if ($io->stage === ExportState::STAGE_EXPORT_OVERWRITE) {
                return [$this->mutate(['io' => $io->withStage(ExportState::STAGE_EXPORT_PATH)]), null];
            }
            if ($io->buffer === '') {
                return [$this, null];
            }

            return [$this->mutate(['io' => $io->withBuffer(mb_substr($io->buffer, 0, mb_strlen($io->buffer) - 1))]), null];
        }
        if ($msg->type === KeyType::Char && !$msg->ctrl && $msg->rune !== '') {
            if ($io->stage === ExportState::STAGE_EXPORT_OVERWRITE) {
                // Any edit disarms the overwrite confirm, char included.
                return [$this->mutate(['io' => $io
                    ->withStage(ExportState::STAGE_EXPORT_PATH)
                    ->withBuffer($io->buffer . $msg->rune),
                ]), null];
            }

            return [$this->mutate(['io' => $io->withBuffer($io->buffer . $msg->rune)]), null];
        }

        return [$this, null];
    }

    /**
     * SQL-O23 (once-030): keys while the parameter prompt is open.
     *
     * Enter commits the buffer — an EMPTY submit binds NULL, the same unset-
     * means-NULL mental model the cell editor's Ctrl+N leg carries; the raw
     * text is never quoted or escaped, the driver does the value leg. Esc and
     * Ctrl+C cancel the prepared run (never quit — the intercept rides above
     * the quit chord). Backspace edits, printables and bracketed paste
     * append. After the last label the collected bind rides beginRunQuery()
     * again — which skips detection because paramValues is set — so the D-M27
     * destructive gate and history still see the original statement text.
     *
     * @return array{0:self, 1:?Cmd}
     */
    private function handleParamKey(KeyMsg|PasteMsg $msg): array
    {
        $prompt = $this->query->paramPrompt;
        if ($prompt === null) {
            return [$this, null];
        }
        if ($msg instanceof PasteMsg) {
            return [$this->mutate([
                'query' => $this->query->withParamPrompt($prompt->withBuffer($prompt->buffer . $msg->content)),
            ]), null];
        }
        if ($msg->type === KeyType::Escape || ($msg->ctrl && $msg->rune === 'c')) {
            return [$this->mutate([
                'query' => $this->query->withParamPrompt(null)->withParamValues(null),
                'ui' => $this->ui->withError(null)->withStatus(Lang::t('param.cancel')),
            ]), null];
        }
        if ($msg->type === KeyType::Enter) {
            $values = [...$prompt->values, $prompt->buffer === '' ? null : $prompt->buffer];
            if ($prompt->index + 1 < count($prompt->labels)) {
                $next = $prompt->withStepped($values);

                return [$this->mutate([
                    'query' => $this->query->withParamPrompt($next),
                    'ui' => $this->ui->withError(null)->withStatus(self::paramStatus($next)),
                ]), null];
            }

            return $this->mutate([
                'query' => $this->query
                    ->withParamPrompt(null)
                    ->withParamValues($prompt->bindForm($values)),
            ])->beginRunQuery();
        }
        if ($msg->type === KeyType::Backspace) {
            if ($prompt->buffer === '') {
                return [$this, null];
            }

            return [$this->mutate(['query' => $this->query->withParamPrompt(
                $prompt->withBuffer(mb_substr($prompt->buffer, 0, mb_strlen($prompt->buffer) - 1)),
            )]), null];
        }
        if ($msg->type === KeyType::Char && !$msg->ctrl && $msg->rune !== '') {
            return [$this->mutate(['query' => $this->query->withParamPrompt(
                $prompt->withBuffer($prompt->buffer . $msg->rune),
            )]), null];
        }

        return [$this, null];
    }

    private static function paramStatus(ParamPrompt $prompt): string
    {
        return Lang::t('param.prompt', [
            'label' => $prompt->labels[$prompt->index],
            'index' => (string) ($prompt->index + 1),
            'total' => (string) count($prompt->labels),
        ]);
    }

    /**
     * Enter on a file line: the stage machine.
     *
     * @return array{self, ?Cmd}
     */
    private function ioAdvance(): array
    {
        $io = $this->io;
        if ($io->stage === ExportState::STAGE_EXPORT_PATH) {
            if ($io->buffer === '') {
                return [$this->mutate(['ui' => $this->ui->withStatus(Lang::t('status.path_required'))]), null];
            }
            if (is_file($io->buffer)) {
                return [$this->mutate([
                    'io' => $io->withStage(ExportState::STAGE_EXPORT_OVERWRITE),
                    'ui' => $this->ui->withStatus(null),
                ]), null];
            }

            return $this->doExport($io->buffer);
        }
        if ($io->stage === ExportState::STAGE_EXPORT_OVERWRITE) {
            return $this->doExport($io->buffer);
        }
        if ($io->stage === ExportState::STAGE_IMPORT_PATH) {
            // The picker is file-gated: advance only onto something real,
            // so a typo cannot silently name an unreadable source.
            if ($io->buffer === '' || !is_file($io->buffer)) {
                return [$this->mutate(['ui' => $this->ui->withStatus(Lang::t('status.no_such_file'))]), null];
            }

            return [$this->mutate([
                'io' => $io->withStage(ExportState::STAGE_IMPORT_TABLE)->withPath($io->buffer)->withBuffer(''),
                'ui' => $this->ui->withStatus(null),
            ]), null];
        }
        if ($io->stage === ExportState::STAGE_IMPORT_TABLE) {
            if ($io->buffer === '') {
                return [$this->mutate(['ui' => $this->ui->withStatus(Lang::t('status.table_required'))]), null];
            }

            return $this->doImport($io->path, $io->buffer);
        }

        return [$this, null];
    }

    /**
     * @return array{self, ?Cmd}
     */
    private function doExport(string $path): array
    {
        $rows = $this->browse->rows;
        if ($rows === []) {
            // P4-5: the result can empty AFTER the line opened — an async
            // query error landing mid-typing stores rows = [] (the
            // applyQueryRows error arm). Refuse at the confirm arm instead
            // of writing a headerless empty file and claiming zero rows.
            return [$this->mutate([
                'io' => $this->io->closed(),
                'ui' => $this->ui->withError(null)->withStatus(Lang::t('status.export_nothing')),
            ]), null];
        }
        $columns = array_map('strval', array_keys((array) $rows[0]));
        try {
            (new CsvExporter($this->connection->db))->exportReportResults($path, $columns, $rows);
        } catch (\RuntimeException | \PDOException $e) {
            return [$this->mutate([
                'io' => $this->io->closed(),
                'ui' => $this->ui->withError(Lang::t('status.export_failed', ['message' => $e->getMessage()]))->withStatus(null),
            ]), null];
        }

        return [$this->mutate([
            'io' => $this->io->closed(),
            'ui' => $this->ui->withError(null)->withStatus(Lang::t('status.exported', ['count' => count($rows), 'path' => $path])),
        ]), null];
    }

    /**
     * @return array{self, ?Cmd}
     */
    private function doImport(string $path, string $table): array
    {
        try {
            (new CsvExporter($this->connection->db))->importCsv($path, $table);
        } catch (\RuntimeException | \PDOException $e) {
            return [$this->mutate([
                'io' => $this->io->closed(),
                'ui' => $this->ui->withError(Lang::t('status.import_failed', ['message' => $e->getMessage()]))->withStatus(null),
            ]), null];
        }

        $done = $this->mutate([
            'io' => $this->io->closed(),
            'ui' => $this->ui->withError(null)->withStatus(Lang::t('status.imported', ['path' => $path, 'table' => $table])),
        ]);
        if ($done->browse->selectedTable === $table) {
            // The table on screen IS the import target — re-show its window.
            return [$done->loadTable($table), null];
        }

        return [$done, null];
    }

    // ─── SQL-O03: in-grid editing ──────────────────────────────────────────

    /**
     * Open the edit line for chord `e` (cell), `o` (new row) or `D` (delete
     * row). Every refusal is a named status line, never a silent no-op, and
     * is decided BEFORE any state opens: read-only session, a non-table
     * grid (query result / plan view), no row, a table without a primary
     * key, a hidden key, a binary cell. Rows are addressed by their full
     * primary key only; nothing is written until the exact statement has
     * been shown and confirmed.
     *
     * @return array{self, ?Cmd}
     */
    private function openEdit(string $rune): array
    {
        $refuse = fn (string $key, array $params = []): array => [$this->mutate([
            'ui' => $this->ui->withError(null)->withStatus(Lang::t($key, $params)),
        ]), null];

        if ($this->connection->readOnly) {
            return $refuse('edit.refuse_readonly');
        }
        $table = $this->browse->selectedTable;
        if ($table === null || $this->browse->holdsSyntheticResult() || $this->query->plan !== null) {
            return $refuse('edit.refuse_no_table');
        }
        if ($this->browse->rowsLoading) {
            return $refuse('edit.refuse_no_rows');
        }
        $row = $this->browse->rows[$this->browse->rowCursor] ?? null;
        if ($rune !== 'o' && $row === null) {
            return $refuse('edit.refuse_no_rows');
        }

        $db = $this->connection->db;
        $flavor = $this->connection->flavor;
        try {
            $schema = $this->syncTimeout()->run(
                static fn (): array => SchemaBrowser::providerFor($db, $flavor)->columns($table),
            );
        } catch (\Throwable) {
            return $refuse('edit.refuse_schema', ['table' => $table]);
        }
        if ($schema === []) {
            return $refuse('edit.refuse_schema', ['table' => $table]);
        }

        if ($rune === 'o') {
            $names = array_map(static fn ($c): string => $c->name, $schema);
            $types = [];
            foreach ($schema as $c) {
                $types[$c->name] = $c->type;
            }
            return [$this->mutate([
                'edit' => new EditState(
                    stage: EditState::STAGE_INSERT,
                    table: $table,
                    insertColumns: $names,
                    insertTypes: $types,
                ),
                'ui' => $this->ui->withError(null)->withStatus(null),
            ]), null];
        }

        assert(is_array($row));
        $addr = EditPlanner::key($flavor, $schema, $row);
        if (isset($addr['refusal'])) {
            return $refuse($addr['refusal'], ['table' => $table]);
        }

        if ($rune === 'D') {
            $stmt = DmlBuilder::new($flavor)->delete($table, $addr['key']);
            return [$this->mutate([
                'edit' => new EditState(stage: EditState::STAGE_CONFIRM, table: $table, key: $addr['key'], statement: $stmt),
                'ui' => $this->ui->withError(null)->withStatus(null),
            ]), null];
        }

        $cols = array_map('strval', array_keys($row));
        $column = $cols[min($this->browse->colCursor, max(0, count($cols) - 1))] ?? '';
        $why = EditPlanner::cellRefusal($flavor, $schema, $column);
        if ($why !== null) {
            return $refuse($why, ['table' => $table]);
        }
        $current = $row[$column] ?? null;
        $original = $current === null ? null : (is_scalar($current) ? (string) $current : (string) json_encode($current));

        return [$this->mutate([
            'edit' => new EditState(
                stage: EditState::STAGE_CELL,
                table: $table,
                column: $column,
                key: $addr['key'],
                buffer: $original ?? '',
                isNull: $original === null,
                original: $original,
            ),
            'ui' => $this->ui->withError(null)->withStatus(null),
        ]), null];
    }

    /**
     * SQL-O20 (once-027): yank the cell under the Rows-pane cursor.
     *
     * Two honest layers (the shape candy-files' CF-50 clipboard leg shipped):
     * a TERM that cannot carry OSC 52 (dumb, the Linux console, an unset
     * TERM) never sees the bytes — they would print as garbage — and the
     * status line shows the cell's plain text instead, the same stringification
     * the edit chords display; everywhere else the OSC 52 frame goes out and
     * the status says so plainly, because tmux defaults and many emulators
     * drop the write without telling the application. The payload is size-
     * checked against the core emitter's own cap before the Cmd is built —
     * Ansi::setClipboard throws on over-long payloads and a key press must
     * never fatal the app. The yanked content is the CELL, never the row.
     *
     * @return array{0:self, 1:?\Closure}
     */
    private function yankCell(): array
    {
        $status = fn (string $key, array $params = []): array => [$this->mutate([
            'ui' => $this->ui->withError(null)->withStatus(Lang::t($key, $params)),
        ]), null];

        $row = $this->browse->rows[$this->browse->rowCursor] ?? null;
        if ($row === null) {
            return $status('yank.refuse_no_cell');
        }
        $cols = array_map('strval', array_keys($row));
        $column = $cols[min($this->browse->colCursor, max(0, count($cols) - 1))] ?? '';
        $raw = $row[$column] ?? null;
        $text = $raw === null ? '' : (is_scalar($raw) ? (string) $raw : (string) json_encode($raw));

        $term = strtolower((string) getenv('TERM'));
        if ($term === '' || $term === 'dumb' || $term === 'linux') {
            return $raw === null
                ? $status('yank.plain_null')
                : $status('yank.plain', ['text' => $text]);
        }
        if (strlen($text) > \SugarCraft\Core\Util\Ansi::MAX_CLIPBOARD_BYTES) {
            return $status('yank.too_big', ['bytes' => (string) strlen($text)]);
        }
        return [$this->mutate([
            'ui' => $this->ui->withError(null)->withStatus(Lang::t('yank.osc52')),
        ]), Cmd::setClipboard($text)];
    }

    /**
     * Keys while an edit line is open: Escape cancels (never quits), Enter
     * advances the stage machine, printable runes and Backspace edit the
     * buffer, Ctrl+N toggles NULL. The confirm stage accepts Enter/Escape
     * only, so a stray letter can never fire or alter the staged write.
     *
     * @return array{self, ?Cmd}
     */
    private function handleEditKey(KeyMsg $msg): array
    {
        $edit = $this->edit;
        if ($msg->type === KeyType::Escape) {
            return [$this->mutate([
                'edit' => $edit->closed(),
                'ui' => $this->ui->withError(null)->withStatus(Lang::t('edit.cancelled')),
            ]), null];
        }
        if ($msg->type === KeyType::Enter) {
            return $this->editAdvance();
        }
        if ($edit->stage === EditState::STAGE_CONFIRM) {
            return [$this, null];
        }
        if ($msg->ctrl && $msg->type === KeyType::Char && $msg->rune === 'n') {
            return [$this->mutate(['edit' => $edit->withNull(!$edit->isNull)]), null];
        }
        if ($msg->type === KeyType::Backspace) {
            return [$this->mutate(['edit' => $edit->withBuffer(
                $edit->isNull ? '' : mb_substr($edit->buffer, 0, max(0, mb_strlen($edit->buffer) - 1)),
            )]), null];
        }
        if ($msg->type === KeyType::Char && !$msg->ctrl && $msg->rune !== '') {
            return [$this->mutate(['edit' => $edit->withBuffer(($edit->isNull ? '' : $edit->buffer) . $msg->rune)]), null];
        }

        return [$this, null];
    }

    /**
     * Enter on an edit line. cell -> stage the UPDATE (or say nothing changed);
     * insert -> record the column and step on, staging the INSERT after the
     * last; confirm -> run the staged statement.
     *
     * @return array{self, ?Cmd}
     */
    private function editAdvance(): array
    {
        $edit = $this->edit;
        $builder = DmlBuilder::new($this->connection->flavor);

        if ($edit->stage === EditState::STAGE_CELL) {
            $value = $edit->isNull ? null : $edit->buffer;
            if ($value === $edit->original) {
                return [$this->mutate([
                    'edit' => $edit->closed(),
                    'ui' => $this->ui->withError(null)->withStatus(Lang::t('edit.unchanged')),
                ]), null];
            }
            $stmt = $builder->update($edit->table, $edit->key, $edit->column, $value);

            return [$this->mutate([
                'edit' => $edit->withStage(EditState::STAGE_CONFIRM)->withStatement($stmt),
            ]), null];
        }

        if ($edit->stage === EditState::STAGE_INSERT) {
            $column = $edit->insertColumns[$edit->insertIndex] ?? null;
            $values = $edit->values;
            if ($column !== null) {
                if ($edit->isNull) {
                    $values[$column] = null;
                } elseif ($edit->buffer !== '') {
                    $values[$column] = $edit->buffer;
                }
                // An empty buffer is DEFAULT: the column is simply left out.
            }
            $next = $edit->insertIndex + 1;
            if ($next < count($edit->insertColumns)) {
                return [$this->mutate([
                    'edit' => $edit->withValues($values)->withInsertIndex($next)->withBuffer(''),
                ]), null];
            }

            return [$this->mutate([
                'edit' => $edit->withValues($values)->withBuffer('')
                    ->withStage(EditState::STAGE_CONFIRM)
                    ->withStatement($builder->insert($edit->table, $values)),
            ]), null];
        }

        if ($edit->stage === EditState::STAGE_CONFIRM && $edit->statement !== null) {
            return $this->commitEdit($edit->statement);
        }

        return [$this, null];
    }

    /**
     * Run the confirmed statement under the shared stall cap and the
     * DmlRunner's BEGIN/verify/COMMIT-or-ROLLBACK, then re-show the preview
     * window with the cursors kept where they were.
     *
     * @return array{self, ?Cmd}
     */
    private function commitEdit(DmlStatement $stmt): array
    {
        $table = $this->edit->table;
        $closed = $this->mutate(['edit' => $this->edit->closed()]);
        $db = $this->connection->db;
        try {
            $touched = $this->syncTimeout()->run(static fn (): int => DmlRunner::run($db, $stmt));
        } catch (\RangeException $e) {
            if ($e->getMessage() !== '0') {
                return [$closed->mutate([
                    'ui' => $this->ui->withStatus(null)->withError(Lang::t('edit.too_many', ['count' => $e->getMessage()])),
                ]), null];
            }
            // The row vanished between preview and confirm (another client):
            // nothing was written, so re-read the window and say so.
            $touched = 0;
        } catch (\Throwable $e) {
            return [$closed->mutate([
                'ui' => $this->ui->withStatus(null)->withError(Lang::t('edit.failed', [
                    'reason' => $e->getMessage() !== '' ? $e->getMessage() : $e::class,
                ])),
            ]), null];
        }

        $rowCursor = $this->browse->rowCursor;
        $colCursor = $this->browse->colCursor;
        $reloaded = $closed->loadTable($table, $this->browse->pageOffset);
        $rows = count($reloaded->browse->rows);
        $reloaded = $reloaded->mutate([
            'browse' => $reloaded->browse
                ->withRowCursor(max(0, min($rowCursor, $rows - 1)))
                ->withColCursor($colCursor),
        ]);
        $key = match (true) {
            $touched === 0 => 'edit.none_changed',
            $stmt->kind === DmlStatement::INSERT => 'edit.done_insert',
            $stmt->kind === DmlStatement::DELETE => 'edit.done_delete',
            default => 'edit.done_update',
        };
        // loadTable's own error (a failed re-read) must not be papered over.
        if ($reloaded->ui->error !== null) {
            return [$reloaded, null];
        }

        return [$reloaded->mutate([
            'ui' => $reloaded->ui->withError(null)->withStatus(Lang::t($key, ['table' => $table])),
        ]), null];
    }

    private function handleRowsKey(KeyMsg $msg): self
    {
        if ($msg->type === KeyType::Up
            || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
            return $this->mutate([
                'browse' => $this->browse->withRowCursor(max(0, $this->browse->rowCursor - 1)),
            ]);
        }
        if ($msg->type === KeyType::Down
            || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
            return $this->mutate([
                'browse' => $this->browse->withRowCursor(
                    min(max(0, count($this->browse->rows) - 1), $this->browse->rowCursor + 1),
                ),
            ]);
        }
        // Wide results move a COLUMN cursor with h/l + ←/→ and scroll to keep it
        // in view — query runs AND table previews alike ride the same
        // ResultTable (SQL-C14/client-014); the cursor cell is what the SQL-O03
        // edit chords act on.
        if ($this->browse->resultTable !== null) {
            $lastCol = max(0, count($this->browse->resultTable->columns()) - 1);
            $step = 0;
            if ($msg->type === KeyType::Left
                || ($msg->type === KeyType::Char && $msg->rune === 'h')) {
                $step = -1;
            } elseif ($msg->type === KeyType::Right
                || ($msg->type === KeyType::Char && $msg->rune === 'l')) {
                $step = 1;
            }
            if ($step !== 0) {
                $col = max(0, min($lastCol, $this->browse->colCursor + $step));
                return $this->mutate([
                    'browse' => $this->browse
                        ->withColCursor($col)
                        ->withResultTable($this->browse->resultTable->revealColumn($col)),
                ]);
            }
        }
        return $this;
    }

    /**
     * Handle keyboard input while the Admin pane is focused.
     *
     * App-level keys handled here first: digits 1-8 (pane select), q (back
     * to Tables), p (pause polling), r (drop the query cache), and sidebar
     * j/k/arrows — but only when the focused page does NOT implement
     * {@see RowNavigable}; row-navigable pages receive j/k/arrows through
     * the delegation below so their in-table cursors work. Keys that are
     * globally consumed in update() BEFORE reaching this method at all:
     * Tab (pane cycle) and Escape/Ctrl+C (quit), plus any key the page
     * claims through {@see PageBase::claimsKey()} (sent straight to it). Everything else — Space,
     * 'a', 'w', 's', 'h', 'l', '/' and any other editing keys — is
     * delegated to the active page's update() so pages like VariablesPage
     * and PerfSchemaPage can respond. The page returned by update() is
     * stored back in App, preserving in-memory state (cursor, active tab,
     * pending edits) across refresh cycles.
     *
     * @return array{App, ?Cmd} [updated App, optional command to execute]
     */
    private function handleAdminKey(KeyMsg $msg): array
    {
        $allPanes = AdminPane::orderedCases();
        $count = count($allPanes);

        // Number keys directly select an admin pane (1 = first pane). The range
        // spans every pane. Uses orderedCases() so digit N selects the same
        // pane that appears at row N in the sidebar (section-grouped display
        // order: Management first, then Performance). The isset() guard below
        // ignores digits with no matching pane.
        if ($msg->type === KeyType::Char && $msg->rune >= '1' && $msg->rune <= '9') {
            $index = (int) $msg->rune - 1;
            if (isset($allPanes[$index]) && $allPanes[$index] !== $this->admin->pane) {
                $newApp = $this->withAdminCursor($index)->withAdminPane($allPanes[$index])->withAdminLoading(true);
                return [$newApp, Cmd::promise(fn() => $this->createAdminFetchPromise($this->admin->historyRecorder))];
            }
            if (isset($allPanes[$index])) {
                return [$this->withAdminCursor($index), null];
            }
        }
        // [q] returns to Tables pane
        if ($msg->type === KeyType::Char && $msg->rune === 'q') {
            return [$this->withPane(Pane::Tables), null];
        }
        // j/k or arrows navigate — but a RowNavigable page owns these keys:
        // its cursor lives inside the table, and intercepting them here made
        // the page handlers dead code (review M8). The sidebar is
        // still fully reachable via digits, and arrow navigation is kept for
        // pages without row navigation (ServerStatus, Dashboard).
        if (!$this->adminPage() instanceof RowNavigable) {
            if ($msg->type === KeyType::Down || ($msg->type === KeyType::Char && $msg->rune === 'j')) {
                $newCursor = ($this->admin->cursor + 1) % $count;
                $newPane = $allPanes[$newCursor];
                if ($newPane !== $this->admin->pane) {
                    $newApp = $this->withAdminCursor($newCursor)->withAdminPane($newPane)->withAdminLoading(true);
                    return [$newApp, Cmd::promise(fn() => $this->createAdminFetchPromise($this->admin->historyRecorder))];
                }
                return [$this->withAdminCursor($newCursor), null];
            }
            if ($msg->type === KeyType::Up || ($msg->type === KeyType::Char && $msg->rune === 'k')) {
                $newCursor = ($this->admin->cursor - 1 + $count) % $count;
                $newPane = $allPanes[$newCursor];
                if ($newPane !== $this->admin->pane) {
                    $newApp = $this->withAdminCursor($newCursor)->withAdminPane($newPane)->withAdminLoading(true);
                    return [$newApp, Cmd::promise(fn() => $this->createAdminFetchPromise($this->admin->historyRecorder))];
                }
                return [$this->withAdminCursor($newCursor), null];
            }
        }
        // [p] pause/resume polling (sync with DashboardPage if present)
        if ($msg->type === KeyType::Char && $msg->rune === 'p') {
            $newPaused = !$this->admin->paused;
            $page = $this->adminPage();
            if ($page instanceof \SugarCraft\Sql\Admin\Dashboard\DashboardPage) {
                $page = $page->withPaused($newPaused);
                return [$this->withPaused($newPaused)->withAdminPage($page), null];
            }
            return [$this->withPaused($newPaused), null];
        }
        // [r] reset — drop cached query results so the next tick re-fetches
        // everything immediately, then delegate to the admin page's update.
        if ($msg->type === KeyType::Char && $msg->rune === 'r') {
            AdminQueryCache::instance()->forget();
            $page = $this->adminPage();
            try {
                [$newPage, ] = $page->update($msg);
                assert($newPage instanceof PageBase);
            } catch (\Throwable) {
                // SQL-C01 fold seam: a page reacting to reset must not kill the TUI.
                return [$this, null];
            }
            if ($newPage !== $page) {
                return [$this->withAdminPage($newPage), null];
            }
            return [$this, null];
        }

        // Delegate unhandled keys to the active page's update(), following the
        // precedence documented on handleAdminKey(): app-level digits, q, p,
        // r (and sidebar j/k for non-RowNavigable pages) are handled above;
        // page keys (j/k/arrows on RowNavigable pages, w, s, /, Space, etc.)
        // reach the page here. This ensures pages like VariablesPage can
        // respond to their own keys while preserving the returned page state
        // across poll-tick refreshes.
        $page = $this->adminPage();
        try {
            [$newPage, $cmd] = $page->update($msg);
            assert($newPage instanceof PageBase);
        } catch (\Throwable) {
            // SQL-C01 fold seam: page-level key handling failures degrade to
            // "key ignored", never to a dead TUI.
            return [$this, null];
        }
        return [$this->withAdminPage($newPage), $cmd];
    }

    /**
     * SQL-O04: Ctrl+Space completion at the caret. The context classifier
     * ({@see Completer::complete()}) decides keyword vs table vs column vs
     * qualified (`alias.`) from the statement text and the loaded schema; the
     * replacement is driven through the widget's own doors (Backspace KeyMsgs
     * + insertString) so cursor and surrounding text stay the widget's
     * business — no cross-lib edit of sugar-forms. One candidate completes
     * outright; several advance the caret word to their longest common prefix
     * when that is longer, otherwise the status lists them (capped — the
     * roster is a floor, not a ceiling to show). Columns are read lazily, once
     * per distinct table the statement names, under the same stall bound as
     * every other synchronous introspection leg.
     */
    private function completeKeyword(): array
    {
        $editor = $this->editor();
        $sql = $editor->value();
        $caret = 0;
        foreach ($editor->lines as $row => $text) {
            if ($row >= $editor->line()) {
                break;
            }
            $caret += mb_strlen((string) $text) + 1;
        }
        $caret += $editor->column();

        $db = $this->connection->db;
        $flavor = $this->connection->flavor;
        $provider = null;
        $columnsOf = static function (string $table) use ($db, $flavor, &$provider): array {
            $provider ??= SchemaBrowser::providerFor($db, $flavor);
            try {
                $cols = (new StatementTimeout())->run(static fn (): array => $provider->columns($table));
            } catch (\Throwable) {
                return [];
            }
            return array_values(array_map(static fn ($c): string => $c->name, $cols));
        };

        $c = Completer::complete($sql, $caret, $this->browse->tables, $columnsOf, $flavor);
        $word = $c->prefix;

        if ($c->kind === 'none') {
            return [$this->withQueryStatus(Lang::t('complete.in_literal')), null];
        }
        if ($c->kind === 'keyword' && $word === '') {
            return [$this->withQueryStatus(Lang::t('complete.nothing')), null];
        }
        if ($c->candidates === []) {
            $key = match ($c->kind) {
                'table' => 'complete.none_table',
                'column' => 'complete.none_column',
                'qualified' => 'complete.none_qualified',
                default => 'complete.none_keyword',
            };
            return [$this->withQueryStatus(Lang::t($key, ['word' => $word, 'qualifier' => $c->qualifier])), null];
        }
        $insert = Completer::insertion($c);
        if ($insert === '') {
            $listed = array_slice($c->candidates, 0, 8);
            $more = count($c->candidates) - count($listed);
            return [$this->withQueryStatus(Lang::t('complete.list', [
                'count' => (string) count($c->candidates),
                'word' => $word,
                'list' => implode(', ', $listed),
                'more' => $more > 0 ? ' …' : '',
            ])), null];
        }
        $next = $editor;
        // One Backspace takes one whole glyph, so count glyphs: a codepoint
        // count would also eat what stands before a word with a combining mark.
        for ($i = 0, $n = count(Clusters::runs($word)); $i < $n; $i++) {
            [$next, ] = $next->update(new KeyMsg(KeyType::Backspace, ''));
            assert($next instanceof TextArea);
        }
        // An unterminated identifier quote is closed once the name is whole
        // (a lone candidate); a partial LCP advance leaves the quote open.
        $whole = count($c->candidates) === 1;
        $next = $next->insertString($insert . ($whole ? $c->closeQuote : ''));
        return [$this->mutate([
            'query' => $this->query->withEditor($next)->withRecallIndex(null),
            'ui'    => $this->ui->withStatus($word === ''
                ? Lang::t('complete.inserted', ['insert' => $insert])
                : Lang::t('complete.done', ['word' => $word, 'insert' => $insert])),
        ]), null];
    }

    /** Completion echoes ride the query pane's status channel. */
    private function withQueryStatus(string $status): self
    {
        return $this->mutate(['ui' => $this->ui->withStatus($status)->withError(null)]);
    }

    private function editQuery(KeyMsg $msg): self
    {
        // Ctrl+F / Ctrl+Shift+F favorite/unfavorite shortcuts are intercepted
        // before the widget sees them.
        if ($msg->ctrl && !$msg->shift && $msg->rune === 'f') {
            return $this->favoriteQuery();
        }
        if ($msg->ctrl && $msg->shift && $msg->rune === 'f') {
            return $this->unfavoriteQuery();
        }
        // SQL-O01a: bare Up/Down recall executed history instead of moving
        // the cursor — in an EMPTY editor (the sync-run path clears it, so
        // ↑ after a run restages the statement that just executed) or while
        // a recall walk still matches the editor text verbatim. A drafted
        // query is never clobbered: once the text diverges, Up/Down revert
        // to plain cursor movement in the widget.
        if (($msg->type === KeyType::Up || $msg->type === KeyType::Down)
            && !$msg->ctrl && !$msg->shift
            && $this->recallApplies()) {
            return $this->recallHistory($msg->type === KeyType::Up);
        }
        // Everything else drives the editor: chars, backspace, space,
        // Enter→newline, and Up/Down move the cursor between lines. Direct
        // input ends any recall walk (SQL-O01a).
        [$editor, ] = $this->editor()->update($msg);
        assert($editor instanceof TextArea);
        return $this->mutate(['query' => $this->query->withEditor($editor)->withRecallIndex(null)]);
    }

    /**
     * SQL-O01a guard: recall applies when the editor is empty or still holds
     * the walked history entry verbatim — the check that keeps the walk from
     * overwriting a modified draft.
     */
    private function recallApplies(): bool
    {
        if ($this->query->history === []) {
            return false;
        }
        if ($this->editor()->value() === '') {
            return true;
        }
        $index = $this->query->recallIndex;
        return $index !== null
            && $this->editor()->value() === ($this->query->history[$index] ?? null);
    }

    /**
     * SQL-O01a: stage the next-older (Up) or next-newer (Down) entry of the
     * capped history into the editor and move the walk cursor, with a
     * position readout on the status line. The cap lives in
     * {@see QueryState::HISTORY_MAX} alone — this surface never renumbers it.
     */
    private function recallHistory(bool $older): self
    {
        $count = count($this->query->history);
        $current = $this->query->recallIndex;
        $next = $older
            ? min(($current ?? -1) + 1, $count - 1)
            : max(($current ?? 1) - 1, 0);
        $sql = $this->query->history[$next];
        return $this->mutate([
            'query' => $this->query
                ->withEditor($this->editor()->setValue($sql))
                ->withRecallIndex($next),
            'ui' => $this->ui->withStatus(Lang::t('status.history', ['pos' => $next + 1, 'count' => $count]))->withError(null),
        ]);
    }

    private function runQuery(): self
    {
        $sql = $this->editor()->value();
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return $this;
        }
        // Record in history (front = newest); dedupe + cap live in one
        // place, QueryState::withRecordedQuery (client-016). A plain run
        // also replaces any live EXPLAIN plan (SQL-O09).
        $query = $this->query->withRecordedQuery($trimmed)->withPlan(null)->withParamValues(null);
        try {
            // SQL-C11: the sync leg runs on the UI loop (that is what "sync
            // transport" means here) — the shared wall-clock cap turns an
            // unbounded server stall into a named error inside 30 s.
            // SQL-O23: a collected bind runs the statement through
            // prepare/execute — the values never touch the statement text.
            $bound = $this->query->paramValues;
            $rows = $this->syncTimeout()->run(
                function () use ($sql, $bound): ?array {
                    if ($bound === null) {
                        return $this->connection->db->query($sql);
                    }
                    $stmt = $this->connection->db->prepare($sql);
                    if ($stmt === null) {
                        // Same closed-connection shape the plain leg reports.
                        return null;
                    }
                    $stmt->execute($bound);

                    return $stmt->fetchAll();
                },
            );
            // Guard against null (e.g., connection lost after handled reconnect).
            if ($rows === null) {
                return $this->mutate([
                    'query' => $query,
                    'ui' => $this->ui->withError(Lang::t('status.conn_lost'))->withStatus(null),
                ]);
            }
            // P4-5: the answer is parsed once here; DML pseudo-answers carry an
            // affected count instead of masquerading as a single result row.
            $result = QueryResult::fromAnswer($rows);
            return $this->mutate([
                'browse' => $this->browse
                    ->withSelectedTable(BrowseState::SENTINEL_QUERY)
                    ->withRows($result->rows)
                    ->withRowCursor(0)->withColCursor(0)
                    // Query results render through ResultTable (horizontal scroll,
                    // JSON pretty, styled NULL). Cleared again on table browse.
                    ->withResultTable(ResultTable::fromRows($result->rows)),
                'query' => $query->withEditor($this->editor()->reset()),
                'ui' => $this->ui->withError(null)->withStatus($result->summary()),
            ]);
        } catch (\PDOException | ReconnectException | StatementTimeoutException $e) {
            return $this->mutate([
                'query' => $query,
                'ui' => $this->ui->withError($e->getMessage())->withStatus(null),
            ]);
        }
    }

    /**
     * SQL-O13: window and shape of the `H` history reader. The retention
     * bound landed with SQL-P02 is what makes a window read cheap; the row
     * cap keeps the pane a trend, not a dump.
     */
    private const HISTORY_TREND_WINDOW = 900.0;
    private const HISTORY_TREND_MAX_ROWS = 30;

    /**
     * Curated counters rendered as per-second rates and instant gauges.
     * MySQL-family names first (Questions is the once-014 headline), PG
     * equivalents second; a key absent (or non-numeric) anywhere in the
     * window drops its column rather than rendering a half-truth.
     */
    private const HISTORY_RATE_COUNTERS = ['Questions', 'Com_select', 'Slow_queries', 'xact_commit', 'xact_rollback'];
    private const HISTORY_GAUGES = ['Threads_connected', 'numbackends'];

    /**
     * SQL-O13: fold the recorded status-history stream into the Rows pane.
     * The store had a full query API with ZERO production readers — disk
     * writes paying for a file the user could not interpret in-app ("when
     * did Questions spike?"). The trend rides the same synthetic-result seam
     * a query answer uses (one object, no new chrome), and reads the store
     * fresh at press time. A session with no recorder (SQLite records
     * nothing — the once-034 truth) answers with the named note, never a
     * silent empty pane.
     *
     * @return array{self, ?Cmd}
     */
    private function historyTrend(): array
    {
        $recorder = $this->admin->historyRecorder;
        if ($recorder === null) {
            return [$this->mutate(['ui' => $this->ui->withError(null)->withStatus(Lang::t('history.none'))]), null];
        }
        $minutes = (string) (int) round(self::HISTORY_TREND_WINDOW / 60);
        try {
            $samples = $recorder->historyQuery()->querySince(microtime(true) - self::HISTORY_TREND_WINDOW);
        } catch (\Throwable $e) {
            return [$this->mutate(['ui' => $this->ui->withError(Lang::t('history.unreadable', ['message' => $e->getMessage()]))->withStatus(null)]), null];
        }
        if (count($samples) < 2) {
            // One sample carries no delta; a rate needs two boundaries.
            return [$this->mutate(['ui' => $this->ui->withError(null)->withStatus(Lang::t('history.empty', ['minutes' => $minutes]))]), null];
        }

        $rows = self::trendRows($samples);
        return [$this->mutate([
            'browse' => $this->browse
                ->withSelectedTable(BrowseState::SENTINEL_HISTORY)
                ->withRows($rows)
                ->withRowCursor(0)->withColCursor(0)
                ->withRowsLoading(false)
                ->withResultTable(ResultTable::fromRows($rows)),
            'ui' => $this->ui->withError(null)->withStatus(Lang::t('history.status', [
                'samples' => (string) count($rows),
                'minutes' => $minutes,
            ])),
        ]), null];
    }

    /**
     * Display rows for the newest tail of the window: one row per interval,
     * Time + a per-second rate per curated cumulative counter + the instant
     * gauges. A counter reset between samples shows as a negative rate —
     * the driver's own truth, honestly surfaced (server restarts do this).
     *
     * @param array<StatusSnapshot> $samples ascending by timestamp
     * @return list<array<string, string>>
     */
    private static function trendRows(array $samples): array
    {
        $tail = array_slice($samples, -self::HISTORY_TREND_MAX_ROWS - 1);
        $rateKeys = array_values(array_filter(
            self::HISTORY_RATE_COUNTERS,
            static fn (string $key): bool => self::numericAcross($tail, $key),
        ));
        $gaugeKeys = array_values(array_filter(
            self::HISTORY_GAUGES,
            static fn (string $key): bool => self::numericAcross($tail, $key),
        ));

        $rows = [];
        for ($i = 1; $i < count($tail); $i++) {
            $current = $tail[$i];
            $previous = $tail[$i - 1];
            $elapsed = $current->ts - $previous->ts;
            if ($elapsed <= 0.0) {
                continue;
            }
            $row = ['Time' => date('H:i:s', (int) $current->ts)];
            foreach ($rateKeys as $key) {
                $row[$key . '/s'] = sprintf('%.2f', ((float) $current->int($key) - (float) $previous->int($key)) / $elapsed);
            }
            foreach ($gaugeKeys as $key) {
                $row[$key] = (string) $current->int($key);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** @param array<StatusSnapshot> $samples */
    private static function numericAcross(array $samples, string $key): bool
    {
        foreach ($samples as $snapshot) {
            if ($snapshot->int($key) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Statements that destroy data or privileges irreversibly (D-M27). The
     * match is anchored on the leading keyword of the trimmed statement; a
     * multi-statement script that hides a DROP behind a leading SELECT is
     * outside this gate (the editor runs single statements in practice).
     */
    private static function isDestructiveStatement(string $sql): bool
    {
        return preg_match('/^(DROP|TRUNCATE|DELETE|ALTER|RENAME|GRANT|REVOKE)\b/i', $sql) === 1;
    }

    /**
     * Begin executing a query, either synchronously (SQLite) or asynchronously
     * (MySQL/Postgres).
     *
     * For SQLite: runs the query immediately and returns the updated model
     * with no pending command. For async flavors: marks the model as loading,
     * records history immediately, and returns a promise that resolves to a
     * {@see QueryRowsLoadedMsg} which is folded back via applyQueryRows().
     *
     * @return array{self, ?Cmd}
     */
    private function beginRunQuery(): array
    {
        $sql = $this->editor()->value();
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return [$this, null];
        }

        // SQL-O12: the run-key colon grammar. Caught HERE, before the D-M27
        // gate, history recording and the server, so a leading ':' never
        // reaches any SQL path (a `:tx` is a command, not a statement).
        if (str_starts_with($trimmed, ':')) {
            return $this->handleColonCommand($trimmed);
        }

        // SQL-O23 (once-030): placeholders prompt. The statement travels to
        // the server BOUND (prepare/execute) instead of shipping a hand-
        // interpolated literal, so hostile input rides the value leg. The
        // prompt re-entering beginRunQuery() carries paramValues and skips
        // this arm, letting the collected bind reach the D-M27 gate below.
        if ($this->query->paramValues === null) {
            $detected = QueryParams::detect($trimmed);
            if ($detected !== []) {
                if (QueryParams::isMixed($detected)) {
                    return [$this->mutate([
                        'ui' => $this->ui->withError(null)->withStatus(Lang::t('param.mixed')),
                    ]), null];
                }
                $labels = [];
                foreach ($detected as $pos => $name) {
                    // A repeated :name prompts once (unique labels).
                    $label = $name === null ? '#' . ($pos + 1) : $name;
                    if (!in_array($label, $labels, true)) {
                        $labels[] = $label;
                    }
                }
                $prompt = new ParamPrompt($trimmed, $labels);

                return [$this->mutate([
                    'query' => $this->query->withParamPrompt($prompt),
                    'ui' => $this->ui->withError(null)->withStatus(self::paramStatus($prompt)),
                ]), null];
            }
        }

        // D-M27: the editor's run keys used to fire DROP/TRUNCATE/… with zero
        // confirmation while KILL and SET GLOBAL gated behind prompts. First
        // press on a destructive statement only WARNS and arms; a second
        // consecutive press whose trimmed statement equals the staged SQL
        // confirms. Any other query run, or an edit whose trimmed text differs
        // from the staged SQL, disarms — a whitespace-only edit trims to the
        // same statement and leaves the arm standing.
        if (self::isDestructiveStatement($trimmed)) {
            if ($this->ui->armedDestructive !== $trimmed) {
                return [$this->mutate(['ui' => $this->ui
                    ->withArmedDestructive($trimmed)
                    ->withError(null)
                    ->withStatus(Lang::t('status.destructive'))]), null];
            }
            return $this->mutate(['ui' => $this->ui->withArmedDestructive(null)])->dispatchRunQuery();
        }
        if ($this->ui->armedDestructive !== null) {
            // A different (safe) statement ran — the armed one is stale.
            return $this->mutate(['ui' => $this->ui->withArmedDestructive(null)])->dispatchRunQuery();
        }
        return $this->dispatchRunQuery();
    }

    /**
     * SQL-O12 / D26: the transaction workflow. Every statement used to
     * autocommit while the session was already one shared connection —
     * BEGIN…COMMIT typed as plain SQL was uncoordinated. `:tx` (or `:tx
     * begin`) opens the transaction behind a [TX] status badge, `:tx commit`
     * closes it, and `:tx rollback` discards it behind the same two-press
     * exact-text confirm D-M27 gives destructive SQL (the arm stages the
     * pseudo-text ':tx rollback' in the same slot — one arm, one law).
     *
     * D26 resolved to option A: when the async transport is available the
     * transaction rides a DEDICATED pinned connection (see
     * {@see asyncTxCommand()}), never the pooled admin wrapper — the
     * one-second admin tick shares the pool, and the earlier SQL-O12 answer
     * was to refuse async `:tx` outright (option B). Dedication is what makes
     * the pin honest: only query-pane statements issued while the badge is
     * open ride it, so no admin or browse leg can interleave into the
     * transaction. A bound-parameter statement cannot ride the pin (React
     * transports have no bound leg — SQL-O23) and is refused BY NAME while a
     * pin is live rather than silently escaping onto the sync session.
     *
     * @return array{self, ?Cmd}
     */
    private function handleColonCommand(string $trimmed): array
    {
        // STEP-03 seat law: the refusal names the typed token — the
        // statement's first whitespace-delimited word — so the operator's
        // own typo is echoed back instead of a generic hint.
        $token = preg_split('/\s+/', $trimmed, 2)[0];
        if (preg_match('/^:tx(?:\s+(begin|commit|rollback))?$/i', $trimmed, $m) !== 1) {
            return [$this->consumeColonCommand(Lang::t('tx.unknown', ['command' => $token])), null];
        }

        $command = strtolower($m[1] ?? 'begin');
        // D26: once a pin is live EVERY verb rides it — commit and rollback
        // must close the pinned session, not the sync one (dispatching the
        // closers on pin presence, not the door, keeps a sync-opened
        // transaction's legs byte-identical even if flavor settings changed).
        if ($this->ui->txConnection !== null) {
            return $this->asyncTxCommand($command);
        }
        if ($command === 'begin' && $this->asyncTransportAvailable()) {
            return $this->asyncTxCommand($command);
        }
        if ($command === 'begin') {
            return $this->txBegin();
        }
        if ($command === 'commit') {
            return $this->txCommit();
        }
        if ($command === 'rollback') {
            return $this->txRollback();
        }
        // Unreachable by construction — the regex above enumerates exactly
        // these arms; kept as the guard-clause shape for any future grammar.
        return [$this->consumeColonCommand(Lang::t('tx.unknown', ['command' => $token])), null];
    }

    /**
     * @return array{self, ?Cmd}
     */
    private function txBegin(): array
    {
        if ($this->ui->txOpen) {
            return [$this->consumeColonCommand(Lang::t('tx.already_open')), null];
        }
        if (($failure = $this->sessionExec('BEGIN')) !== null) {
            // A driver-side collision (BEGIN inside an already-open session
            // transaction) surfaces honestly; the badge stays closed because
            // this leg never opened anything.
            return [$this->mutate(['ui' => $this->txFailed($failure)]), null];
        }
        return [$this->mutate([
            'query' => $this->query->withEditor($this->editor()->reset()),
            'ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t('tx.opened'))
                ->withArmedDestructive(null)
                ->withTxOpen(true),
        ]), null];
    }

    /**
     * @return array{self, ?Cmd}
     */
    private function txCommit(): array
    {
        if (!$this->ui->txOpen) {
            return [$this->consumeColonCommand(Lang::t('tx.no_tx')), null];
        }
        if (($failure = $this->sessionExec('COMMIT')) !== null) {
            // A failed COMMIT leaves the session INSIDE the transaction —
            // the badge keeps standing, claiming closure would lie.
            return [$this->mutate(['ui' => $this->txFailed($failure)]), null];
        }
        return [$this->mutate([
            'query' => $this->query->withEditor($this->editor()->reset()),
            'ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t('tx.committed'))
                ->withArmedDestructive(null)
                ->withTxOpen(false),
        ]), null];
    }

    /**
     * @return array{self, ?Cmd}
     */
    private function txRollback(): array
    {
        if (!$this->ui->txOpen) {
            return [$this->consumeColonCommand(Lang::t('tx.no_tx')), null];
        }
        if ($this->ui->armedDestructive !== ':tx rollback') {
            // First press warns and arms; the editor keeps the command text
            // so the confirming second press matches it exactly (D-M27 law).
            return [$this->mutate(['ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t('tx.arm_rollback'))
                ->withArmedDestructive(':tx rollback')]), null];
        }
        if (($failure = $this->sessionExec('ROLLBACK')) !== null) {
            // A failed ROLLBACK leaves the session state unknown — the badge
            // stands and the arm is consumed (this press already fired).
            return [$this->mutate(['ui' => $this->txFailed($failure)]), null];
        }
        return [$this->mutate([
            'query' => $this->query->withEditor($this->editor()->reset()),
            'ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t('tx.rolled_back'))
                ->withArmedDestructive(null)
                ->withTxOpen(false),
        ]), null];
    }

    /** The consumed-command fold: editor reset, armed SQL stale, status line speaks. */
    private function consumeColonCommand(string $status): self
    {
        return $this->mutate([
            'query' => $this->query->withEditor($this->editor()->reset()),
            'ui' => $this->ui
                ->withError(null)
                ->withStatus($status)
                ->withArmedDestructive(null),
        ]);
    }

    /** A transaction command failed: the driver's own message rides the error line. */
    private function txFailed(string $message): UiState
    {
        return $this->ui
            ->withError(Lang::t('tx.failed', ['message' => $message]))
            ->withStatus(null)
            ->withArmedDestructive(null);
    }

    /** Run one session-level statement on the sync connection; null = success, else the driver message. */
    private function sessionExec(string $sql): ?string
    {
        try {
            $this->syncTimeout()->run(fn (): int => $this->connection->db->exec($sql));
            return null;
        } catch (\PDOException | ReconnectException | StatementTimeoutException $e) {
            return $e->getMessage();
        }
    }

    /**
     * D26 (option A): the async leg of the `:tx` grammar. The closers are
     * NOT cancellable (killing a COMMIT mid-flight invites an undefined
     * server state, and a rolled-back arm would silently un-fire D-M27),
     * so no cancellation token is threaded and no in-flight slot is armed —
     * Escape stays free while the transaction itself simply waits. The two
     * guards before dispatch (already_open / no_tx) and the rollback ARM are
     * synchronous folds, identical text and slot to the sync legs; only the
     * dispatched statement rides the promise. The pin's connection dials
     * FRESH per transaction ({@see createAsyncTxPromise()}) and closes on the
     * first leg that succeeds — a failed closer leaves BOTH badge and pin
     * standing, because the session is demonstrably still inside the
     * transaction (or its state is unknown), and claiming closure would lie.
     *
     * @return array{self, ?Cmd}
     */
    private function asyncTxCommand(string $command): array
    {
        if ($command === 'begin') {
            if ($this->ui->txOpen) {
                return [$this->consumeColonCommand(Lang::t('tx.already_open')), null];
            }
            return [$this, Cmd::promise(fn () => $this->createAsyncTxPromise('begin'))];
        }
        if (!$this->ui->txOpen) {
            return [$this->consumeColonCommand(Lang::t('tx.no_tx')), null];
        }
        if ($command === 'commit') {
            return [$this, Cmd::promise(fn () => $this->createAsyncTxPromise('commit'))];
        }
        if ($this->ui->armedDestructive !== ':tx rollback') {
            // First press warns and arms; the editor keeps the command text
            // so the confirming second press matches it exactly (D-M27 law).
            return [$this->mutate(['ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t('tx.arm_rollback'))
                ->withArmedDestructive(':tx rollback')]), null];
        }
        return [$this, Cmd::promise(fn () => $this->createAsyncTxPromise('rollback'))];
    }

    /**
     * D26: build the promise for one async `:tx` leg. Always resolves (never
     * rejects) — the same fold-safe contract as {@see createQueryPromise()}:
     * a construction door (A07 fail-fast), a missing context, or a driver
     * error arrives as `succeeded: false` carrying the message, so the loop
     * can never see an unhandled rejection from a keystroke.
     *
     * @return \React\Promise\PromiseInterface<TxStateMsg>
     */
    private function createAsyncTxPromise(string $leg): \React\Promise\PromiseInterface
    {
        if ($leg === 'begin') {
            try {
                $context = $this->connection->serverContext ?? $this->createContext();
            } catch (\Throwable $e) {
                return \React\Promise\resolve(new TxStateMsg(null, 'begin', false, $e->getMessage()));
            }
            if ($context === null) {
                return \React\Promise\resolve(
                    new TxStateMsg(null, 'begin', false, Lang::t('err.async_query_unsupported')),
                );
            }
            try {
                $dial = $this->connection->asyncConnectionDial;
                $connection = $dial !== null ? $dial($context) : self::defaultAsyncConnectionDial($context);
            } catch (\Throwable $e) {
                // A07 fail-fast doors throw at construction; the badge never
                // opens and nothing is pinned — the refusal is the fold.
                return \React\Promise\resolve(new TxStateMsg(null, 'begin', false, $e->getMessage()));
            }
            return $connection->query('BEGIN')
                ->then(
                    static fn (array $rows): TxStateMsg => new TxStateMsg($connection, 'begin', true),
                )
                ->otherwise(
                    static function (\Throwable $e) use ($connection): TxStateMsg {
                        // BEGIN answered an error: the dial is dead — close it
                        // here so the model never stores a broken handle.
                        $connection->close();
                        return new TxStateMsg(null, 'begin', false, $e->getMessage());
                    },
                );
        }

        $pinned = $this->ui->txConnection;
        if ($pinned === null) {
            // Unreachable from the dispatch arm (pin presence routes here);
            // the guard keeps the method total and folds honestly anyway.
            return \React\Promise\resolve(new TxStateMsg(null, $leg, false, Lang::t('tx.no_tx')));
        }
        $closer = $leg === 'commit' ? 'COMMIT' : 'ROLLBACK';
        return $pinned->query($closer)
            ->then(
                static fn (array $rows): TxStateMsg => new TxStateMsg($pinned, $leg, true),
            )
            ->otherwise(
                static fn (\Throwable $e): TxStateMsg => new TxStateMsg($pinned, $leg, false, $e->getMessage()),
            );
    }

    /** D26: the real dial — a dedicated React client per async transaction. */
    private static function defaultAsyncConnectionDial(ServerContextInterface $context): AsyncConnection
    {
        $dsn = $context->connection()->dsn();
        $username = $context->connection()->username();
        $password = $context->password();
        return $context instanceof PostgresServerContext
            ? new ReactPostgresConnection($dsn, $username, $password)
            : new ReactMysqlConnection($dsn, $username, $password);
    }

    /**
     * D26: fold a settled async `:tx` leg. The badge/pin law mirrors the
     * sync legs exactly: BEGIN failure leaves the badge closed (this leg
     * opened nothing); a successful closer closes the connection LAST —
     * only once the server answered — and a failed closer leaves BOTH the
     * badge and the pin standing so the verb can be retried. A reply whose
     * connection is not the live pin is superseded and dropped.
     */
    private function applyTxState(TxStateMsg $msg): self
    {
        if ($msg->leg === 'begin') {
            if (!$msg->succeeded) {
                return $this->mutate(['ui' => $this->txFailed($msg->errorMessage ?? '')]);
            }
            $connection = $msg->connection;
            if ($connection === null) {
                return $this;
            }
            if ($this->ui->txConnection !== null && $this->ui->txConnection !== $connection) {
                // A second in-flight BEGIN lost the race for the badge; its
                // dial is dead weight — close it, keep the winner pinned.
                $connection->close();
                return $this;
            }
            return $this->mutate([
                'query' => $this->query->withEditor($this->editor()->reset()),
                'ui' => $this->ui
                    ->withError(null)
                    ->withStatus(Lang::t('tx.opened'))
                    ->withArmedDestructive(null)
                    ->withTxOpen(true)
                    ->withTxConnection($connection),
            ]);
        }

        if ($this->ui->txConnection !== $msg->connection) {
            // Staleness: the pin this reply answered is not the live one.
            return $this;
        }
        if (!$msg->succeeded) {
            return $this->mutate(['ui' => $this->txFailed($msg->errorMessage ?? '')]);
        }
        $connection = $msg->connection;
        $connection?->close();
        return $this->mutate([
            'query' => $this->query->withEditor($this->editor()->reset()),
            'ui' => $this->ui
                ->withError(null)
                ->withStatus(Lang::t($msg->leg === 'commit' ? 'tx.committed' : 'tx.rolled_back'))
                ->withArmedDestructive(null)
                ->withTxOpen(false)
                ->withTxConnection(null),
        ]);
    }

    /**
     * The actual run dispatch, split out of beginRunQuery() so the D-M27
     * confirm arm can be consumed on a fresh model (PHP forbids rebinding
     * $this inside a method).
     *
     * @return array{self, ?Cmd}
     */
    private function dispatchRunQuery(): array
    {
        $sql = $this->editor()->value();
        $trimmed = trim($sql);

        // SQL-O23: a leading EXPLAIN is answered with the coloured plan tree,
        // not the flat provider grid the statement used to produce. The
        // inspector never executes what it inspects: an 'ANALYZE' modifier
        // (and any explicit FORMAT clause — the providers speak their own
        // dialect) is STRIPPED here, never honoured, because PostgreSQL's
        // EXPLAIN ANALYZE RUNS the statement. The plan fetch is the
        // statement-analysis leg, so it rides the same bounded sync path the
        // MDL-tab [3] explain already uses. Bound statements (SQL-O23) skip
        // the interception and reach the server as a prepared EXPLAIN —
        // the provider's plan fetch has no parameter surface.
        if (($inner = self::explainInner($trimmed)) !== null && $this->query->paramValues === null) {
            return $this->runExplainPlan($inner, $this->query->withRecordedQuery($trimmed));
        }

        // Record in history immediately for the async leg; the sync leg
        // falls through to runQuery(), which records there. Both arms
        // dedupe+cap through the same QueryState::withRecordedQuery
        // (client-016) on the same trimmed text, so neither path can
        // append the statement twice. A plain run also replaces any live
        // EXPLAIN plan (SQL-O09: the tree yields to whatever answers next).
        $query = $this->query->withRecordedQuery($trimmed)->withPlan(null);

        // SQLite runs synchronously — a local file cannot freeze the event loop
        // and there is no React driver for it. A TLS-verified MySQL-family
        // connection runs synchronously too: the React mysql:// transport
        // cannot carry TLS, so the sync PDO session (which can) is the only
        // honest path — see asyncTransportRefusedByTls(). SQL-O23 v1: a
        // placeholder-bound statement always runs on the sync session — the
        // React transports have no bound-parameter leg yet, and shipping a
        // silently-unbound statement would be worse than a slower honest one.
        if (!$this->asyncTransportAvailable() || $this->query->paramValues !== null) {
            // D26: a placeholder-bound statement cannot ride the pinned async
            // connection (the React transports have no bound-parameter leg)
            // and running it on the sync session while an async :tx is open
            // would silently execute OUTSIDE the transaction. Refuse it by
            // name; a bound statement with no pin live still runs sync.
            if ($this->query->paramValues !== null && $this->ui->txConnection !== null) {
                return [$this->mutate(['ui' => $this->ui->withError(Lang::t('tx.async_refusal'))->withStatus(null)]), null];
            }

            // Run synchronously and return without a pending command.
            // runQuery() handles null-safety, error state and its own
            // history recording — beginRunQuery() already refused the
            // empty editor, so the old "unchanged model, restore history"
            // arm was unreachable and is gone (client-016).
            return [$this->runQuery(), null];
        }

        // Async flavor (MySQL/Postgres): mark loading and dispatch promise.
        // rowsLoading must be TRUE while the promise is in flight — the Rows
        // pane renders 'loading…' from it; a false here painted "(empty)" over
        // a still-running query (review C3), indistinguishable from a real
        // zero-row result.
        //
        // client-012: bump the query generation BEFORE dispatch so the in-flight
        // reply carries a number the fold can compare. The old staleness arm
        // matched SQL TEXT (history[0] === $msg->sql), so SELECT → write →
        // re-SELECT re-admitted the FIRST leg's pre-write rows over the fresh
        // run. A monotonic gen makes superseded legs unconditionally droppable.
        $query = $query->withIncrementedQueryGen();
        // SQL-O08: mint a per-dispatch cancel handle and retire the
        // superseded leg through the shared sequence (its token would
        // otherwise ride to the 30 s deadline while the fold is already
        // gen-dropped — cancelling frees the server thread now, the A04
        // lifecycle retires the killer leg). candy-sql-009: the re-arm
        // rides the same helper the user chord uses, with this dispatch's
        // source as the re-arm value.
        $source = CancellationSource::new();
        $rearmed = $this->cancelInFlightAndRearm(rearmWith: $source);
        $loading = $rearmed->mutate([
            'browse' => $rearmed->browse
                ->withSelectedTable(BrowseState::SENTINEL_QUERY)
                ->withRows([])
                ->withRowCursor(0)->withColCursor(0)
                ->withResultTable(null)
                ->withRowsLoading(true),
            'query' => $query,
            'ui' => $rearmed->ui->withError(null)->withStatus(Lang::t('status.running')),
        ]);
        return [$loading, Cmd::promise(fn () => $this->createQueryPromise($trimmed, $query->queryGen, $source->token()))];
    }

    /**
     * Cache key for the pooled async admin/query connection.
     *
     * The credential belongs in the identity (admindata-010): flavor, DSN and
     * user can all survive a password rotation while the old authenticated
     * session they warmed must not — without the fingerprint every post-
     * rotation leg rode the stale session. sha256 of the secret, never the
     * secret: the key can surface in a dump without leaking the credential.
     */
    private static function adminConnKey(bool $isPostgres, string $dsn, string $username, string $password): string
    {
        return ($isPostgres ? 'pgsql' : 'mysql') . '|' . $dsn . '|' . $username . '|' . hash('sha256', $password);
    }

    /**
     * SQL-O08 + candy-sql-009: the single cancel→release→re-arm sequence
     * every in-flight retirement rides. The outgoing leg's token fires
     * first (the connection's CancellableQuery rejects it with the named
     * QueryCancelledException, driver-side KILL/CancelRequest included —
     * A04's leak-free lifecycle), then the slot is re-armed with whatever
     * the caller leaves behind. `rearmWith: null` retires to idle — the
     * Escape/Ctrl+C chord, so a second press is the ordinary pane chord
     * again. A fresh source re-arms for the statement the caller is about
     * to dispatch (supersession: the old leg's reply is already gen-doomed;
     * cancelling frees the server thread now instead of at the deadline).
     * One helper, one order of operations, so the two call topologies
     * cannot drift apart again. Idempotent: the slot may already be gone
     * when the fold beat the keypress — the null-safe cancel and the
     * re-arm both no-op on an empty slot.
     */
    private function cancelInFlightAndRearm(?CancellationSource $rearmWith): self
    {
        $this->ui->inFlight?->cancel();
        return $this->mutate(['ui' => $this->ui->withInFlight($rearmWith)]);
    }

    /**
     * Build the async query execution promise for MySQL/Postgres.
     *
     * Pin-or-pool (D26, decided: Option A): while an async :tx holds a
     * pinned connection, the statement rides THAT connection — it belongs
     * to the transaction's server session, and answering it from the pool
     * (a different session) would run it outside the transaction the user
     * opened. With no pin live, the statement runs on the React loop via
     * the same pooled async connection used by createRowsPromise/admin
     * (same DSN → same connection key). Always resolves (never rejects)
     * to prevent unhandled promise rejections.
     *
     * @return \React\Promise\PromiseInterface<QueryRowsLoadedMsg>
     */
    private function createQueryPromise(string $sql, int $queryGen, ?CancellationToken $cancellation = null): \React\Promise\PromiseInterface
    {
        // D26: the pinned transaction session answers statements issued
        // while the async :tx is open; the pool is never consulted.
        $pinned = $this->ui->txConnection;
        if ($pinned !== null) {
            return $pinned->query($sql, $cancellation)
                ->then(
                    static fn (array $rows): QueryRowsLoadedMsg => new QueryRowsLoadedMsg($sql, $rows, null, $queryGen),
                )
                ->otherwise(
                    static fn (\Throwable $e): QueryRowsLoadedMsg => new QueryRowsLoadedMsg($sql, [], $e->getMessage(), $queryGen),
                );
        }

        try {
            $context = $this->connection->serverContext ?? $this->createContext();
        } catch (\Throwable $e) {
            return \React\Promise\resolve(new QueryRowsLoadedMsg($sql, [], $e->getMessage(), $queryGen));
        }
        if ($context === null) {
            return \React\Promise\resolve(
                new QueryRowsLoadedMsg($sql, [], Lang::t('err.async_query_unsupported'), $queryGen),
            );
        }

        $dsn = $context->connection()->dsn();
        $username = $context->connection()->username();
        $password = $context->password();
        $isPostgres = $context instanceof PostgresServerContext;

        $cache = AdminQueryCache::instance();
        $connKey = self::adminConnKey($isPostgres, $dsn, $username, $password);
        try {
            $connection = $cache->connection($connKey, static function () use ($isPostgres, $dsn, $username, $password) {
                return $isPostgres
                    ? new ReactPostgresConnection($dsn, $username, $password)
                    : new ReactMysqlConnection($dsn, $username, $password);
            });
        } catch (\Throwable $e) {
            // A07 fail-fast doors (empty user / unrecognised sslmode) throw
            // at construction; this seam keeps the method's documented
            // always-resolves contract — the pane surfaces the refusal as
            // the error text instead of the throw crashing the loop.
            return \React\Promise\resolve(new QueryRowsLoadedMsg($sql, [], $e->getMessage(), $queryGen));
        }

        return $connection->query($sql, $cancellation)
            ->then(
                static fn (array $rows): QueryRowsLoadedMsg => new QueryRowsLoadedMsg($sql, $rows, null, $queryGen),
            )
            ->otherwise(
                static fn (\Throwable $e): QueryRowsLoadedMsg => new QueryRowsLoadedMsg($sql, [], $e->getMessage(), $queryGen),
            );
    }

    /**
     * Fold an async query result into the model.
     *
     * Mirrors applyLoadedRows for the table-browse path. A result whose
     * dispatch generation no longer matches the current one is stale — a
     * fresher query was issued after it was dispatched — and is dropped so an
     * in-flight answer for an old run can never overwrite a newer result. The
     * generation (not the SQL text) is the staleness authority (client-012):
     * running the same statement twice with a write between is exactly the
     * case text comparison got wrong.
     */
    private function applyQueryRows(QueryRowsLoadedMsg $msg): self
    {
        // Stale result: a query with a newer generation was dispatched since.
        if ($msg->queryGen !== $this->query->queryGen) {
            return $this;
        }
        if ($msg->error !== null) {
            return $this->mutate([
                'browse' => $this->browse->withRows([])->withResultTable(null)->withRowsLoading(false),
                'ui' => $this->ui->withError($msg->error)->withStatus(null)->withInFlight(null),
            ]);
        }
        // P4-5: same typed ingestion as the sync leg, so a DML answer run on
        // an async connection cannot report a false row count either.
        $result = QueryResult::fromAnswer($msg->rows);
        return $this->mutate([
            'browse' => $this->browse
                ->withRows($result->rows)
                ->withRowCursor(0)->withColCursor(0)
                ->withResultTable(ResultTable::fromRows($result->rows))
                ->withRowsLoading(false),
            'ui' => $this->ui->withError(null)->withStatus($result->summary())->withInFlight(null),
        ]);
    }

    /**
     * Begin loading a table's row preview.
     *
     * SQLite loads synchronously — a local file can't freeze the event loop and
     * there is no React driver for it. MySQL/Postgres load on the React loop so
     * a large or remote table never blocks the UI: the model is marked loading
     * and the rows arrive later via {@see TableRowsLoadedMsg}. Either way the
     * preview is blob-safe (see {@see PreviewQuery}) — no BLOB bytes cross the
     * wire just to peek at a table.
     *
     * @return array{self, ?Cmd}
     */
    private function beginLoadTable(string $name, int $pageOffset = 0): array
    {
        if (!$this->asyncTransportAvailable()) {
            return [$this->loadTable($name, $pageOffset), null];
        }
        // client-012: bump the load generation before dispatch. Re-selecting the
        // SAME table leaves selectedTable unchanged, so the name guard in the
        // fold cannot see the older leg is now superseded — the gen can.
        $browse = $this->browse
            ->withTableCursor(array_search($name, $this->browse->visibleTables(), true) ?: 0)
            ->withSelectedTable($name)
            ->withRows([])
            ->withRowCursor(0)->withColCursor(0)
            ->withResultTable(null)
            ->withRowsLoading(true)
            ->withIncrementedLoadGen()
            ->withPageOffset($pageOffset);
        // SQL-O08 / candy-sql-009: the same shared cancel→release→re-arm
        // sequence the query dispatch and the user chord ride, re-arming
        // with this load's source.
        $browseSource = CancellationSource::new();
        $rearmed = $this->cancelInFlightAndRearm(rearmWith: $browseSource);
        $loading = $rearmed->mutate([
            'browse' => $browse,
            'query' => $this->query->withPlan(null),
            'ui' => $rearmed->ui->withError(null)->withStatus(Lang::t('ui.loading')),
        ]);
        return [$loading, Cmd::promise(fn () => $this->createRowsPromise($name, $browse->loadGen, $pageOffset, $browseSource->token()))];
    }

    /**
     * SQL-O11: PgDn/PgUp on a live preview. Forward is only possible while the
     * current page is full (a short page IS the table end — claiming more
     * would lie); backward from page 1 says so instead of re-fetching it.
     * The fetch itself reuses the browse load leg, so sync (SQLite) and async
     * (MySQL/Postgres) entry flavors page identically.
     *
     * @return array{self, ?Cmd}
     */
    /**
     * Split a leading-EXPLAIN statement into the plan question it asks
     * (SQL-O09). Returns the inner statement to explain, or null when the
     * text is not a single explainable statement (an embedded semicolon
     * keeps multi-statement batches out of the plan path — they belong to
     * the ordinary run leg and its own guards).
     */
    private static function explainInner(string $trimmed): ?string
    {
        if (preg_match('/^EXPLAIN(?:\s+ANALYZE)?(?:\s*\(\s*FORMAT\s+\w+\s*\)|\s+FORMAT\s*=\s*\w+)?\s+(\S.*)$/is', $trimmed, $m) !== 1) {
            return null;
        }
        $inner = trim($m[1], "; \t\n\r");
        if ($inner === '' || str_contains($inner, ';')) {
            return null;
        }

        return $inner;
    }

    /**
     * Fetch and fold the plan tree. Deliberately synchronous on every
     * flavor: a plan query is an introspection leg, the same cost class as
     * the admin panels' sync introspection, and it stays under the shared
     * StatementTimeout bound.
     *
     * @return array{self, ?Cmd}
     */
    private function runExplainPlan(string $inner, QueryState $query): array
    {
        try {
            $view = $this->syncTimeout()->run(
                fn (): ExplainView => ExplainView::run($this->connection->db, $inner),
            );
        } catch (\PDOException | ReconnectException | StatementTimeoutException $e) {
            return [$this->mutate([
                'query' => $query->withPlan(null),
                'ui' => $this->ui->withError(Lang::t('status.explain_failed', ['message' => $e->getMessage()]))->withStatus(null),
            ]), null];
        }

        return [$this->mutate([
            'browse' => $this->browse
                ->withRows([])
                ->withRowCursor(0)->withColCursor(0)
                ->withResultTable(null)
                ->withSelectedTable(null),
            'query' => $query->withPlan($view->render()),
            'ui' => $this->ui->withError(null)->withStatus(Lang::t('status.explain_plan')),
        ]), null];
    }

    private function beginPageShift(bool $forward): array
    {
        $limit = PreviewQuery::DEFAULT_LIMIT;
        $table = (string) $this->browse->selectedTable;
        if ($forward) {
            if (count($this->browse->rows) < $limit) {
                return [$this->mutate([
                    'ui' => $this->ui->withStatus(Lang::t('status.end_of_table')),
                ]), null];
            }
            return $this->beginLoadTable($table, $this->browse->pageOffset + $limit);
        }
        if ($this->browse->pageOffset === 0) {
            return [$this->mutate([
                'ui' => $this->ui->withStatus(Lang::t('status.first_page')),
            ]), null];
        }
        return $this->beginLoadTable($table, max(0, $this->browse->pageOffset - $limit));
    }

    /**
     * Whether table-row browsing for this flavor must run on the React loop.
     * SQLite is a local file (synchronous is fine and there is no async driver).
     */
    private function isAsyncFlavor(): bool
    {
        return match ($this->connection->flavor) {
            Flavor::MySQL, Flavor::MariaDB, Flavor::Percona, Flavor::Postgres => true,
            Flavor::Sqlite => false,
        };
    }

    /**
     * TLS gate: whether the ReactPHP async transport must NOT be used for
     * this connection.
     *
     * ReactMysqlConnection dials a `mysql://` URI that carries no TLS
     * material, while MysqlDatabase::sslDriverOptions() treats require /
     * verify_ca / verify_identity as a DEMAND for a verified TLS session.
     * Running background or user queries on the async transport under those
     * modes would negotiate plaintext on a connection whose owner asked for
     * verification — a silent security downgrade the caller cannot see.
     * So for MySQL-family flavors in a verified mode the app refuses the
     * async transport outright: queries and table browse fall back to the
     * synchronous TLS-speaking PDO connection ({@see asyncTransportAvailable()}),
     * and the admin live-refresh stands down ({@see subscriptions()} and
     * createAdminFetchPromise()), announced by a one-time launcher notice
     * (bin/candy-sql) plus a standing status line (App::start()).
     *
     * The mode is fixed for the life of the connection (the config is
     * immutable), so this predicate is constant once built — safe to branch
     * at subscription-declaration time, unlike the per-tick throttle decision
     * documented in subscriptions(). PostgreSQL is never gated: its async
     * connector carries TLS natively — {@see ReactPostgresConnection} threads
     * the DSN's libpq sslmode into PgAsync's `tls` parameter, which refuses
     * plaintext when a required mode cannot be negotiated (class docblock
     * there records the verify-ca parity caveat).
     *
     * candy-sql-STEP-01: refusing also RETIRES. The memo a previous
     * opportunistic session dialed can outlive a config flip to a verified
     * mode (identity-equal relaunch keeps the cache key), so on every refusal
     * the door sweeps any still-standing MySQL-family transport memo through
     * the existing eviction seam — see {@see self::retirePlaintextTransportMemo()}.
     * Both halves of the demand are expressed by the single predicate every
     * dialing consumer already consults; no second door is forked.
     */
    private function asyncTransportRefusedByTls(): bool
    {
        $refused = match ($this->connection->flavor) {
            Flavor::MySQL, Flavor::MariaDB, Flavor::Percona
                => MysqlDatabase::requiresVerifiedTls($this->connection->sslMode),
            default => false,
        };

        if ($refused) {
            self::retirePlaintextTransportMemo();
        }

        return $refused;
    }

    /**
     * Close a plaintext async transport memo that outlived the demand.
     *
     * AdminQueryCache's memo is process-global and keyed by flavor + DSN +
     * user + credential hash ({@see self::adminConnKey()}) — sslMode is not
     * part of the key, so a flip from an opportunistic mode to require /
     * verify_ca / verify_identity can leave a live plaintext React session
     * behind. The fresh App's dial never reaches it (every async site goes
     * through the TLS door first), but "never reached" is not the contract:
     * the dropped-but-open client holds an fd and loop watchers on a server
     * whose owner now demands verification. Retire it through the same
     * seam the reconnect path uses — invalidateConnection() CLOSE()s the
     * wrapper and purges the session-derived rows with it (admindata-004/007
     * record why both must go together).
     *
     * The transportKey() presence gate is load-bearing: invalidateConnection()
     * purges the result slots even when no connection is held, and the door
     * is consulted per keystroke/per tick; a no-memo sweep would discard the
     * sync-fetched snapshots A03's adoption path legitimately stores under
     * this same verified config. An empty key also latches the sweep — after
     * the first retirement the memo is gone and every later consult no-ops.
     * PostgreSQL memos are never swept: they carry TLS themselves and their
     * keys ('pgsql|' prefix) are disjoint, so a MySQL demand cannot inherit
     * them as plaintext.
     */
    private static function retirePlaintextTransportMemo(): void
    {
        $cache = AdminQueryCache::instance();
        $key = $cache->transportKey();
        if ($key !== '' && !str_starts_with($key, 'pgsql|')) {
            $cache->invalidateConnection();
        }
    }

    /**
     * Async transport available for this connection: an async-capable flavor
     * whose TLS demand the React transport can honour. The single door all
     * dialing call sites consult (beginRunQuery, beginLoadTable) — the three
     * ReactMysqlConnection/ReactPostgresConnection construction sites live
     * behind promises minted only through these two entry points and the
     * admin fetch, which refuses internally.
     */
    private function asyncTransportAvailable(): bool
    {
        return $this->isAsyncFlavor() && !$this->asyncTransportRefusedByTls();
    }

    /**
     * Fold an async browse result into the model. A result for a table the user
     * has since navigated away from, or a superseded load of the SAME table
     * (out-of-order settle — client-012), is stale and dropped, leaving the
     * current in-flight load's spinner untouched.
     */
    private function applyLoadedRows(TableRowsLoadedMsg $msg): array
    {
        if ($msg->table !== $this->browse->selectedTable) {
            return [$this, null];
        }
        // Re-selecting the same table keeps selectedTable unchanged; only the
        // generation can tell the older in-flight leg from the current one.
        if ($msg->loadGen !== $this->browse->loadGen) {
            return [$this, null];
        }
        if ($msg->error !== null) {
            return [$this->mutate([
                'browse' => $this->browse->withRows([])->withRowsLoading(false),
                'ui' => $this->ui->withError($msg->error)->withStatus(null)->withInFlight(null),
            ]), null];
        }
        // SQL-O11: a PgDn onto an exactly-full last table answers with an
        // empty page. That is the far edge we just walked past — rewind to the
        // last non-empty page and re-fetch it rather than parking the user on
        // an empty pane.
        if ($msg->rows === [] && $this->browse->pageOffset > 0) {
            $lastFull = $this->browse->pageOffset - PreviewQuery::DEFAULT_LIMIT;

            return $this->beginLoadTable($msg->table, max(0, $lastFull));
        }
        return [$this->mutate([
            'browse' => $this->browse
                ->withRows($msg->rows)
                ->withRowCursor(0)->withColCursor(0)
                // SQL-C14/client-014: browse joins the query path on ONE grid
                // object — the old null here meant the Rows pane fell back to
                // the non-scrolling sugar-table arm, so h/l silently died and
                // a wide preview cut mid-word (the capability depended on the
                // ENTRY, not the pane).
                ->withResultTable(ResultTable::fromRows($msg->rows))
                ->withRowsLoading(false),
            'ui' => $this->ui->withError(null)->withStatus(self::browseSummary(count($msg->rows), $this->browse->pageOffset)),
        ]), null];
    }

    /**
     * Build the non-blocking browse fetch: introspect the table's columns then
     * fetch the blob-safe preview, BOTH on the React loop, so neither the (tiny)
     * metadata query nor the row fetch blocks the UI. Reuses the same pooled
     * async connection as the admin pane (same DSN → same connection key).
     * D26 scope law: browse rides the POOL even while an async :tx pins a
     * dedicated connection — the preview shows the pool session's committed
     * view, never the pinned transaction's uncommitted writes. That is the
     * honest server semantics (a second client session would see exactly
     * this), and it keeps the one-second admin tick and the table preview
     * off the transaction the pin reserves.
     */
    private function createRowsPromise(string $name, int $loadGen, int $pageOffset = 0, ?CancellationToken $cancellation = null): \React\Promise\PromiseInterface
    {
        try {
            $context = $this->connection->serverContext ?? $this->createContext();
        } catch (\Throwable $e) {
            return \React\Promise\resolve(new TableRowsLoadedMsg($name, [], $e->getMessage(), $loadGen));
        }
        if ($context === null) {
            return \React\Promise\resolve(
                new TableRowsLoadedMsg($name, [], Lang::t('err.async_browse_unsupported'), $loadGen),
            );
        }

        $dsn = $context->connection()->dsn();
        $username = $context->connection()->username();
        $password = $context->password();
        $isPostgres = $context instanceof PostgresServerContext;
        $flavor = $isPostgres ? Flavor::Postgres : $this->connection->flavor;

        $cache = AdminQueryCache::instance();
        $connKey = self::adminConnKey($isPostgres, $dsn, $username, $password);
        try {
            $connection = $cache->connection($connKey, static function () use ($isPostgres, $dsn, $username, $password) {
                return $isPostgres
                    ? new ReactPostgresConnection($dsn, $username, $password)
                    : new ReactMysqlConnection($dsn, $username, $password);
            });
        } catch (\Throwable $e) {
            // A07: the dial doors throw at construction; the browse seam
            // folds them into the rows-msg error text like any other fetch
            // failure, never a loop-crashing sync throw.
            return \React\Promise\resolve(new TableRowsLoadedMsg($name, [], $e->getMessage(), $loadGen));
        }

        // SQL-O08: both legs ride the same token; a cancel landing between
        // them rejects the second leg BEFORE it dials (CancellableQuery's
        // pre-cancelled arm), so no orphan round-trip outlives the chord.
        return $connection->query(PreviewQuery::columnsSql($flavor, $name), $cancellation)
            ->then(function (array $colRows) use ($connection, $flavor, $name, $pageOffset, $cancellation): \React\Promise\PromiseInterface {
                $columns = PreviewQuery::classify($flavor, $colRows);
                return $connection->query(PreviewQuery::build($flavor, $name, $columns, PreviewQuery::DEFAULT_LIMIT, $pageOffset), $cancellation);
            })
            ->then(
                static fn (array $rows): TableRowsLoadedMsg => new TableRowsLoadedMsg($name, $rows, null, $loadGen),
            )
            ->otherwise(
                static fn (\Throwable $e): TableRowsLoadedMsg => new TableRowsLoadedMsg($name, [], $e->getMessage(), $loadGen),
            );
    }

    /**
     * Synchronously load a blob-safe row preview. Used at startup (no event loop
     * yet) and for SQLite browsing. The preview never selects BLOB/large-text
     * bytes — see {@see PreviewQuery} — so even a media table loads cheaply.
     */
    private function loadTable(string $name, int $pageOffset = 0): self
    {
        try {
            // SQL-C11: the startup/SQLite browse legs join the run leg under
            // the same wall-clock cap — one stall class, one bound.
            $columns = PreviewQuery::classify(
                $this->connection->flavor,
                $this->syncTimeout()->run(
                    fn (): ?array => $this->connection->db->query(PreviewQuery::columnsSql($this->connection->flavor, $name)),
                ) ?? [],
            );
            $rows = $this->syncTimeout()->run(
                fn (): ?array => $this->connection->db->query(
                    PreviewQuery::build($this->connection->flavor, $name, $columns, PreviewQuery::DEFAULT_LIMIT, $pageOffset),
                ),
            ) ?? [];
            return $this->mutate([
                'browse' => $this->browse
                    ->withTableCursor(array_search($name, $this->browse->visibleTables(), true) ?: 0)
                    ->withSelectedTable($name)
                    ->withRows($rows)
                    ->withRowCursor(0)->withColCursor(0)
                    // SQL-C14/client-014: the sync browse arms (SQLite + startup)
                    // join the async one on the SAME grid object — entry flavor
                    // must not decide whether h/l scrolls.
                    ->withResultTable(ResultTable::fromRows($rows))
                    ->withRowsLoading(false)
                    ->withPageOffset($pageOffset),
                'query' => $this->query->withPlan(null),
                'ui' => $this->ui->withError(null)->withStatus(self::browseSummary(count($rows), $pageOffset)),
            ]);
        } catch (\PDOException | ReconnectException | StatementTimeoutException $e) {
            return $this->mutate([
                'browse' => $this->browse->withRowsLoading(false),
                'query' => $this->query->withPlan(null),
                'ui' => $this->ui->withError($e->getMessage())->withStatus(null),
            ]);
        }
    }

    private function withTableCursor(int $i): self
    {
        // SQL-O10: the cursor indexes the FILTERED view — a stale raw-list
        // size would let it point past the end the moment a filter narrows.
        $size = count($this->browse->visibleTables());
        if ($size === 0) {
            return $this;
        }
        // Wrap around: moving up past the top lands on the bottom of the list,
        // and moving down past the bottom lands back on the top. The extra
        // "+ $size" keeps the result non-negative for the up direction (-1).
        return $this->mutate([
            'browse' => $this->browse->withTableCursor((($i % $size) + $size) % $size),
        ]);
    }

    private function withAdminPane(AdminPane $adminPane): self
    {
        // AdminState::withPane resets the page to null, forcing lazy
        // recreation against the new pane.
        return $this->mutate(['admin' => $this->admin->withPane($adminPane)]);
    }

    private function withAdminCursor(int $adminCursor): self
    {
        $allPanes = AdminPane::orderedCases();
        return $this->mutate([
            'admin' => $this->admin->withCursor(max(0, min($adminCursor, count($allPanes) - 1))),
        ]);
    }

    private function withPaused(bool $paused): self
    {
        return $this->mutate(['admin' => $this->admin->withPaused($paused)]);
    }

    private function withAdminPage(PageBase $newPage): self
    {
        return $this->mutate(['admin' => $this->admin->withPage($newPage)]);
    }

    /**
     * Lazily create the admin page for the currently selected admin pane.
     *
     * Uses ServerContext (MySQL) or PostgresServerContext (PostgreSQL) to
     * instantiate the appropriate PageBase subclass. Cache is invalidated
     * when the admin pane changes (via AdminState::withPane resetting the
     * page to null).
     */
    public function adminPage(): PageBase
    {
        if ($this->admin->page !== null) {
            return $this->admin->page;
        }

        $context = $this->connection->serverContext ?? $this->createContext();

        if ($context === null) {
            // Unsupported flavor (e.g., SQLite) - use empty context to avoid render errors
            $context = new EmptyServerContext();
        }

        // Build context with cached data if available
        $context = new AsyncCachingServerContext(
            $context,
            $this->admin->cachedStatusVars,
            $this->admin->cachedServerVars,
            $this->admin->loading,
            // AdminState keeps the payload's true fetchedAt beside the vars;
            // pass it so a pane rebuild stamps the snapshot's real age
            // instead of "now" (review MINOR-1 — false Running on rebuild).
            statusVarsArrivedAt: $this->admin->cacheTs > 0.0 ? $this->admin->cacheTs : null,
        );

        // SQL-C01 fold seam (build leg): a page constructor or its data
        // seed throwing must not escape into the render path and kill the
        // TUI. The Dashboard page over the same (sentinel-safe) context is
        // the floor that provably cannot throw; its empty-state legs paint
        // "no data" honestly.
        try {
            return match ($this->admin->pane) {
                AdminPane::ProcessList => ConnectionsPage::new($context),
                AdminPane::Dashboard => new DashboardPage($context),
                AdminPane::Variables => self::buildVariablesPage($context),
                AdminPane::Status => self::buildServerStatusPage($context),
                // SQL-P14 (adminpages-025): both report panes shared one
                // undifferentiated page; each now seeds its own category and
                // surfaces its pane name in the header.
                AdminPane::QueryStats => ReportsPage::new($context, $context->connection(), ReportsPage::seedCategoryFor(AdminPane::QueryStats), AdminPane::QueryStats->label()),
                AdminPane::TableStats => ReportsPage::new($context, $context->connection(), ReportsPage::seedCategoryFor(AdminPane::TableStats), AdminPane::TableStats->label()),
                AdminPane::PerfSchema => PerfSchemaPage::new($context, EasySetupDetector::fromContext($context)),
                AdminPane::Debug => DebugPage::new($context),
            };
        } catch (\Throwable) {
            return new DashboardPage($context);
        }
    }

    /**
     * Create the appropriate server context based on database flavor.
     * Returns null for unsupported flavors (e.g., SQLite).
     *
     * The built context is memoized per database handle in AdminQueryCache,
     * NOT minted fresh per call (E718): adminPage() re-runs this on every pane
     * reset, and a cold ServerContext means a cold status-variables TTL cache,
     * which means a synchronous SHOW GLOBAL STATUS on the render path on every
     * navigation. One shared instance lets the TTL window actually cover
     * repeated renders.
     */
    private function createContext(): ?ServerContextInterface
    {
        $db = $this->connection->db;
        $flavor = $this->connection->flavor;

        return match ($flavor) {
            Flavor::MySQL, Flavor::MariaDB, Flavor::Percona => AdminQueryCache::instance()->serverContext(
                $db,
                static fn(DatabaseInterface $connection): ServerContextInterface => new ServerContext($connection, $flavor),
            ),
            Flavor::Postgres => AdminQueryCache::instance()->serverContext(
                $db,
                fn(DatabaseInterface $connection): ServerContextInterface => $this->createPostgresContext(),
            ),
            default => null,
        };
    }

    /**
     * Create a PostgresServerContext wrapping PostgresAdminProvider.
     */
    private function createPostgresContext(): ServerContextInterface
    {
        $provider = PostgresAdminProvider::new($this->connection->db);
        return PostgresServerContext::new($this->connection->db, $provider);
    }

    /**
     * Build a VariablesPage with its Catalog and VariableEditor collaborators.
     *
     * SQL-C02 (client-002 + adminpages-030 merged): the collaborators must
     * actually REACH the page — and the edit bridge is MySQL-family only.
     * VariableEditor issues SET GLOBAL / SET PERSIST with backtick names,
     * which PostgreSQL answers 42601; off the MySQL family the page runs in
     * its existing read-only no-edit mode (editor=null), while the Catalog —
     * pure metadata — still powers the category tree and [rw] display.
     *
     * The catalog is loaded eagerly so loadCategories() and isEditable() work
     * immediately. If loading fails (e.g., missing metadata file), the page
     * still renders — it just shows an empty category tree and [rw] will be
     * absent for all variables.
     */
    private static function buildVariablesPage(ServerContextInterface $context): VariablesPage
    {
        $catalog = Catalog::new();
        try {
            $catalog->load();
        } catch (\Throwable) {
            // Missing metadata is non-fatal — page renders without categories.
        }

        $editor = match ($context->flavor()) {
            Flavor::MySQL, Flavor::MariaDB, Flavor::Percona => VariableEditor::new($context, $catalog),
            default => null,
        };

        return new VariablesPage($context, $catalog, $editor);
    }

    /**
     * Build a ServerStatusPage with a Sampler for per-second rate sampling.
     *
     * The Sampler requires a StatusSnapshotProviderInterface, so we wrap
     * the ServerContextInterface in a ServerStatusSnapshotAdapter.
     */
    private static function buildServerStatusPage(ServerContextInterface $context): ServerStatusPage
    {
        $adapter = new ServerStatusSnapshotAdapter($context);
        $sampler = new Sampler($adapter);

        return ServerStatusPage::new($context, $sampler);
    }

    private function withPane(Pane $p): self
    {
        // The editor is focused only while the Query pane is active, so its
        // cursor renders only there (matching the old per-pane cursor mark).
        $editor = $p === Pane::Query ? $this->editor()->focus()[0] : $this->editor()->blur();
        // Leaving the Admin pane drops the page's key claims: a focused
        // Connections detail-tab bar would otherwise still claim Tab and
        // 1-3 when the user cycles back, so the first Tab would switch a
        // detail tab instead of the pane.
        $admin = $this->admin;
        if ($this->ui->pane === Pane::Admin && $p !== Pane::Admin && $admin->page !== null) {
            $admin = $admin->withPage($admin->page->releaseKeys());
        }
        return $this->mutate([
            'ui' => $this->ui->withPane($p),
            'query' => $this->query->withEditor($editor),
            'admin' => $admin,
        ]);
    }

    /**
     * Forward a mouse press to the admin page, in the page's own 1-based
     * coordinates (the screen position minus
     * {@see Renderer::adminPageOrigin()}). Only the Admin pane without the
     * help overlay takes clicks; today the Connections
     * detail-tab bar is the one page that answers them.
     *
     * @return array{self, ?\Closure}
     */
    private function routeAdminClick(MouseClickMsg $msg): array
    {
        if ($this->ui->pane !== Pane::Admin || $this->ui->helpOverlay) {
            return [$this, null];
        }
        [$col, $row] = Renderer::adminPageOrigin($this);
        $local = new MouseClickMsg(
            $msg->x - $col,
            $msg->y - $row,
            $msg->button,
            $msg->action,
            $msg->shift,
            $msg->alt,
            $msg->ctrl,
        );
        $page = $this->adminPage();
        try {
            [$newPage, $cmd] = $page->update($local);
            assert($newPage instanceof PageBase);
        } catch (\Throwable) {
            // SQL-C01 fold seam: a page failing on a click must not kill the TUI.
            return [$this, null];
        }
        return [$newPage === $page && $this->admin->page !== null ? $this : $this->withAdminPage($newPage), $cmd];
    }

    /**
     * The SQL editor, lazily defaulted so a freshly constructed App (e.g. in
     * tests) needn't supply one. {@see withPane()} swaps in the focused
     * instance when the Query pane is entered.
     */
    /**
     * D-M25: count-aware status copy — one row reads "1 row", not "1 rows".
     */
    private static function rowsSummary(int $count): string
    {
        return $count === 1 ? Lang::t('status.row_one') : Lang::t('status.rows', ['count' => $count]);
    }

    /**
     * SQL-O11: the browse status line as a page counter. Small tables (all
     * rows on one unfiltered page) keep the plain 'N rows' summary; anything
     * windowed reads 'page X (rows a–b)' — absolute table coordinates, no
     * claim about the total the page never saw.
     */
    private static function browseSummary(int $count, int $pageOffset): string
    {
        $limit = PreviewQuery::DEFAULT_LIMIT;
        if ($pageOffset === 0 && $count < $limit) {
            return self::rowsSummary($count);
        }
        if ($count === 0) {
            return self::rowsSummary(0);
        }

        $page = intdiv($pageOffset, $limit) + 1;
        $first = $pageOffset + 1;
        $last = $pageOffset + $count;

        return Lang::t('status.page', ['page' => $page, 'first' => $first, 'last' => $last]);
    }

    public function editor(): TextArea
    {
        return $this->query->editor ?? self::newEditor();
    }

    private static function newEditor(): TextArea
    {
        return TextArea::new()->withPlaceholder(Lang::t('editor.placeholder'));
    }

    private function favoriteQuery(): self
    {
        // SQL-O01b: every Ctrl+F chord answers on the status line. The
        // favorites list has no pane yet (the drawer rides a later leg),
        // so without a readout save/duplicate/remove were byte-identical
        // UI — state mutation with zero observability (once-001).
        $trimmed = trim($this->editor()->value());
        if ($trimmed === '') {
            return $this->mutate(['ui' => $this->ui->withStatus(Lang::t('status.nothing_to_save'))->withError(null)]);
        }
        if (in_array($trimmed, $this->query->favorites, true)) {
            return $this->mutate(['ui' => $this->ui->withStatus(
                Lang::t('status.already_saved', ['count' => count($this->query->favorites)])
            )->withError(null)]);
        }
        $favorites = $this->query->favorites;
        array_unshift($favorites, $trimmed);
        return $this->mutate([
            'query' => $this->query->withFavorites($favorites),
            'ui' => $this->ui->withStatus(Lang::t('status.saved', ['count' => count($favorites)]))->withError(null),
        ]);
    }

    private function unfavoriteQuery(): self
    {
        // SQL-O01b: the unfavorite chord reports too — removals and
        // misses are distinguishable without the drawer.
        $trimmed = trim($this->editor()->value());
        if (!in_array($trimmed, $this->query->favorites, true)) {
            return $this->mutate(['ui' => $this->ui->withStatus(
                Lang::t('status.not_in_favorites', ['count' => count($this->query->favorites)])
            )->withError(null)]);
        }
        $favorites = array_values(array_filter(
            $this->query->favorites,
            fn(string $f) => $f !== $trimmed
        ));
        return $this->mutate([
            'query' => $this->query->withFavorites($favorites),
            'ui' => $this->ui->withStatus(Lang::t('status.removed', ['count' => count($favorites)]))->withError(null),
        ]);
    }

    public function subscriptions(): ?\SugarCraft\Core\Subscriptions
    {
        if ($this->ui->pane !== Pane::Admin) {
            return null;
        }

        // TLS gate: no admin fetch can run on the refused transport, so the
        // tick itself stands down. Declaration-time is safe HERE (unlike the
        // throttle decision below): the ssl-mode is immutable for the life of
        // the connection, so this branch cannot need to change its mind
        // across ticks within one pane visit.
        if ($this->asyncTransportRefusedByTls()) {
            return null;
        }

        // ONE stable declaration while the Admin pane is open. The throttle
        // decision (full fetch vs. pending-drain vs. silence) is made per-fire
        // inside update()'s AdminTickMsg arm, NOT here: Program::reconcileSubscriptions()
        // diffs subscriptions only by id, so whichever closure this method
        // returned at install time would be locked in until the pane leaves
        // Admin and re-enters — a declaration-time branch can never change
        // its mind across ticks.
        return (new Subscriptions())->withTick('admin-fetch', 1.0, static fn (): Msg => new AdminTickMsg());
    }

    /**
     * Per-fire admin throttle. Beyond the dashboard refresh window
     * (CacheTtl::DASHBOARD — Workbench's 1s cadence) run the full fetch —
     * fetching inside the window would only refill a still-fresh cache.
     * During cooldown the tick still matters: pages register
     * pending SQL through AdminQueryCache (that is how SHOW FULL PROCESSLIST
     * results ever arrive), so drain it; otherwise emit nothing.
     *
     * @return array{0: self, 1: ?\Closure}
     */
    private function handleAdminTick(): array
    {
        $elapsed = microtime(true) - $this->admin->lastFetchAt;

        // In-flight guard: while a full fetch is still running, the next due
        // tick must not pile a second one onto the same connection — it falls
        // through to drain-only/silence instead. The in-flight fetch drains the
        // pending queue on completion, so nothing starves.
        if ($elapsed >= CacheTtl::DASHBOARD && !$this->admin->loading) {
            return [$this, Cmd::batch(
                static fn (): Msg => new AdminFetchStartedMsg(),
                Cmd::promise(fn () => $this->createAdminFetchPromise($this->admin->historyRecorder)),
            )];
        }

        if (AdminQueryCache::instance()->hasPending()) {
            return [$this, Cmd::promise(fn () => $this->createAdminFetchPromise($this->admin->historyRecorder, drainOnly: true))];
        }

        return [$this, null];
    }

    /**
     * @param bool $drainOnly When true, skip the status/server fetch entirely and
     *        run only the page-registered pending SQL — used by the throttled
     *        ticks inside CacheTtl::DASHBOARD so page queries still land during the
     *        status cooldown. Resolves AdminDrainCompletedMsg (NOT
     *        AdminDataLoadedMsg — empty arrays there would wipe cached vars),
     *        or null when there is nothing pending.
     */
    private function createAdminFetchPromise(?HistoryRecorder $recorder = null, bool $drainOnly = false): \React\Promise\PromiseInterface
    {
        // TLS gate: under a verified ssl-mode the React transport cannot
        // honour the connection's TLS demand, so the admin refresh stands
        // down BEFORE any context/connection resolution — the refusal must
        // be the reason nothing dials, not a side effect of a failed lookup.
        // Same resolve-shape as the null-context arm: the full fetch settles
        // empty (clears loading, stamps lastFetchAt), a drain settles null.
        if ($this->asyncTransportRefusedByTls()) {
            return \React\Promise\resolve($drainOnly ? null : new AdminDataLoadedMsg([], [], microtime(true)));
        }

        // Wrap entire async flow in try-catch to ensure we ALWAYS return a promise.
        // This prevents synchronous exceptions from causing unhandled promise rejections.
        try {
            $context = $this->connection->serverContext ?? $this->createContext();
        } catch (\Throwable $e) {
            // Any exception during context creation (not just RuntimeException)
            $msg = $e->getMessage();
            QueryLogger::log('error', 'createContext', 0, $msg);
            return \React\Promise\resolve($drainOnly ? null : new AdminDataLoadedMsg([], [], microtime(true)));
        }

        // Null context means unsupported flavor
        if ($context === null) {
            return \React\Promise\resolve($drainOnly ? null : new AdminDataLoadedMsg([], [], microtime(true)));
        }

        $dsn = $context->connection()->dsn();
        $username = $context->connection()->username();
        $password = $context->password();

        $isPostgres = $context instanceof PostgresServerContext;

        // Reuse a single async connection across ticks (lazy connect — avoids
        // opening a fresh TCP/auth connection every poll).
        $cache = AdminQueryCache::instance();
        $connKey = self::adminConnKey($isPostgres, $dsn, $username, $password);
        try {
            $connection = $cache->connection($connKey, static function () use ($isPostgres, $dsn, $username, $password) {
                return $isPostgres
                    ? new ReactPostgresConnection($dsn, $username, $password)
                    : new ReactMysqlConnection($dsn, $username, $password);
            });
        } catch (\Throwable $e) {
            // A07: the dial doors (empty user / unrecognised sslmode) throw
            // at construction. Honour the method's "wrap entire async flow"
            // intent here too — a refused dial folds into the same safe
            // empty-data resolution the context-failure arm produces, after
            // a logged reason, instead of escaping the tick into the loop.
            $msg = $e->getMessage();
            QueryLogger::log('error', 'adminDial', 0, $msg);

            return \React\Promise\resolve($drainOnly ? null : new AdminDataLoadedMsg([], [], microtime(true)));
        }

        if ($isPostgres) {
            $statusQuery = "SELECT datname, numbackends, xact_commit, xact_rollback, blks_read, blks_hit, tup_returned, tup_fetched, tup_inserted, tup_updated, tup_deleted, conflicts, temp_files, temp_bytes, deadlocks FROM pg_stat_database";
            $serverQuery = 'SELECT name, setting FROM pg_settings';
        } else {
            $statusQuery = 'SHOW GLOBAL STATUS';
            $serverQuery = 'SHOW GLOBAL VARIABLES';
        }

        // Ternary (not if/else around a 80-line literal) so the status/server
        // queries are never even issued in drain mode — only the selected
        // branch of a ternary is evaluated.
        $promises = $drainOnly ? [] : [
            'status' => $connection->query($statusQuery)
                ->then(function(array $rows) use ($isPostgres): array {
                    if ($isPostgres) {
                        // pg_stat_database returns one row per database with columns like
                        // datname, numbackends, xact_commit, blks_read, etc.
                        // Aggregate all rows by summing numeric columns to produce
                        // a single system-wide snapshot the calc engine can read.
                        // WHY: PostgresWidgetCatalog widgets look up keys like
                        // pg_stat_database.tup_fetched (RatePerSecond) or
                        // pg_stat_database.numbackends (StatusVar) directly.
                        // The aggregated keys take the form pg_stat_database.<column>
                        // (e.g. pg_stat_database.tup_fetched, pg_stat_database.numbackends).
                        // NOTE: we do NOT aggregate shared_buffers here (it's not
                        // in pg_stat_database; it comes from pg_settings server vars).
                        $out = [];
                        foreach ($rows as $row) {
                            foreach ($row as $key => $value) {
                                if ($key === 'datname') {
                                    continue; // skip database name identifier
                                }
                                if (is_numeric($value)) {
                                    $out['pg_stat_database.' . $key] = isset($out['pg_stat_database.' . $key])
                                        ? (string) (((int) $out['pg_stat_database.' . $key]) + ((int) $value))
                                        : (string) ((int) $value);
                                }
                            }
                        }
                        return $out;
                    }
                    // MySQL: SHOW GLOBAL STATUS returns Variable_name/Value pairs
                    $out = [];
                    foreach ($rows as $row) {
                        if (isset($row['Variable_name'], $row['Value'])) {
                            $out[(string)$row['Variable_name']] = (string)$row['Value'];
                        }
                    }
                    return $out;
                }),
            'server' => $connection->query($serverQuery)
                ->then(function(array $rows) use ($isPostgres): array {
                    $out = [];
                    if ($isPostgres) {
                        // pg_settings returns name/setting pairs.
                        // PostgreSQL's shared_buffers is expressed in 8KB blocks (the unit
                        // pg uses internally), but the PostgresWidgetCatalog cache panel
                        // displays it with a byte format string (%.0f B).  We therefore
                        // scale it here: shared_buffers value * block_size = bytes.
                        // pg_settings.block_size is 8192 bytes on all currently supported
                        // PG versions; we read it dynamically in case that ever changes.
                        $blockSize = 8192;
                        foreach ($rows as $row) {
                            if (isset($row['name'], $row['setting'])) {
                                $name = (string) $row['name'];
                                $setting = (string) $row['setting'];
                                if ($name === 'block_size' && is_numeric($setting)) {
                                    $blockSize = (int) $setting;
                                }
                            }
                        }
                        foreach ($rows as $row) {
                            if (isset($row['name'], $row['setting'])) {
                                $name = (string) $row['name'];
                                $value = (string) $row['setting'];
                                if ($name === 'shared_buffers' && is_numeric($value)) {
                                    // shared_buffers is stored in 8KB blocks; convert to bytes
                                    $value = (string) (((int) $value) * $blockSize);
                                }
                                $out[$name] = $value;
                            }
                        }
                    } else {
                        foreach ($rows as $row) {
                            if (isset($row['Variable_name'], $row['Value'])) {
                                $out[(string)$row['Variable_name']] = (string)$row['Value'];
                            } elseif (isset($row['name'], $row['setting'])) {
                                $out[(string)$row['name']] = (string)$row['setting'];
                            }
                        }
                    }
                    return $out;
                }),
        ];

        // Drain page-driven queries (process list, replica status, sys reports,
        // availability) requested during the last render. Each is isolated so a
        // single failing query can't sink the batch, and every result — even an
        // empty one — is cached so the next render renders instead of blocking.
        $pending = $cache->takePending();
        if ($drainOnly && $pending === []) {
            // Guard against a race where the queue emptied between the
            // hasPending() check and takePending() — silently resolve, never
            // emit an empty AdminDataLoadedMsg that would wipe cached vars.
            return \React\Promise\resolve(null);
        }
        foreach ($pending as $sql) {
            // client-012 never-reject law, dispatch side: a dead pooled client
            // can throw synchronously from query() — that must mark the leg
            // errored like any other, never escape the arm into silence.
            try {
                $leg = $connection->query($sql);
            } catch (\Throwable $e) {
                $cache->markError($sql);
                QueryLogger::log('error', $sql, 0, $e->getMessage());
                continue;
            }
            $promises[] = $leg->then(
                static function(array $rows) use ($cache, $sql): void {
                    $cache->store($sql, $rows);
                    QueryLogger::log('query', $sql, count($rows));
                },
                static function(\Throwable $e) use ($cache, $sql): void {
                    // client-012 (:1328): MARK the leg errored instead of
                    // caching an empty list — a stored [] rendered as an
                    // authoritative "No data" grid on the flagship surfaces.
                    $cache->markError($sql);
                    QueryLogger::log('error', $sql, 0, $e->getMessage());
                },
            );
        }

        if ($drainOnly) {
            // client-026: the never-reject law closes here. A throwing leg
            // handler used to reject the whole all(), the promise died in
            // silence, and the tick looped into a 1 s retry with no tell.
            return \React\Promise\all($promises)->then(
                static fn(array $results): Msg => new AdminDrainCompletedMsg(),
            )->otherwise(
                static function(\Throwable $e): Msg {
                    try {
                        QueryLogger::log('error', 'admin drain', 0, $e->getMessage());
                    } catch (\Throwable) {
                        // Logging must not re-break the recovery path.
                    }
                    // The pages still need their re-read signal: stale/absent
                    // cache values will re-pend themselves via lookup().
                    return new AdminDrainCompletedMsg();
                },
            );
        }

        return \React\Promise\all($promises)->then(function(array $results) use ($recorder, $cache): AdminDataLoadedMsg {
            // Record status snapshot to history if recorder is configured
            if ($recorder !== null && isset($results['status'])) {
                $ts = microtime(true);
                $snapshot = new StatusSnapshot($results['status'], $ts);
                $recorder->record($snapshot);
            }

            // Store status and server variables in the shared cache so
            // AsyncCachingServerContext can read them even before the App model
            // is updated with the result.
            if (isset($results['status'])) {
                $cache->storeStatusSnapshot($results['status']);
                QueryLogger::log('status', 'SHOW GLOBAL STATUS', count($results['status']));
            }
            if (isset($results['server'])) {
                $cache->storeServerSnapshot($results['server']);
                QueryLogger::log('server', 'SHOW GLOBAL VARIABLES', count($results['server']));
            }

            return new AdminDataLoadedMsg(
                statusVars: $results['status'] ?? [],
                serverVars: $results['server'] ?? [],
                fetchedAt: microtime(true),
            );
        })->otherwise(function(\Throwable $e): AdminDataLoadedMsg {
            // Defensively wrap QueryLogger in try-catch to prevent logging errors
            // from creating new unhandled rejections
            try {
                QueryLogger::log('error', 'admin fetch', 0, $e->getMessage());
            } catch (\Throwable $logError) {
                // Swallow logging errors to preserve error recovery path
            }
            return new AdminDataLoadedMsg([], [], microtime(true));
        });
    }

    private function withAdminCachedData(array $statusVars, array $serverVars, float $ts): self
    {
        // D-M3 stale-serving: every failure/stand-down arm of the admin fetch
        // resolves AdminDataLoadedMsg with EMPTY arrays, and SHOW GLOBAL
        // STATUS/VARIABLES never come back legitimately empty from a live
        // server — so an empty leg always means "this fetch produced nothing
        // usable". Overwriting the cache with it wiped a healthy dashboard on
        // one transient hiccup. Keep the previous leg instead (candy-query's
        // AsyncCachingServerContext lesson); the new timestamp still advances
        // the fetch cooldown, so retry cadence is unchanged.
        $status = $statusVars !== [] ? $statusVars : ($this->admin->cachedStatusVars ?? []);
        $server = $serverVars !== [] ? $serverVars : ($this->admin->cachedServerVars ?? []);
        return $this->mutate([
            'admin' => $this->admin->withCachedData($status, $server, $ts),
        ]);
    }

    /**
     * Mark admin data fetch as loading or complete.
     *
     * Unlike the old behaviour (which nulled the admin page on every tick),
     * this preserves the existing page instance so that in-memory state —
     * active tab, cursor position, pending edits — survives a poll-tick
     * refresh. The page reads fresh data from the shared AdminQueryCache on
     * the next render. Only AdminState::withPane() resets the page when the
     * pane changes.
     *
     * @see AdminState::withPane() resets the page when the active pane changes.
     */
    private function withAdminLoading(bool $loading): self
    {
        return $this->mutate(['admin' => $this->admin->withLoading($loading)]);
    }
}
