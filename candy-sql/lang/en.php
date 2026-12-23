<?php

/**
 * English (default) translations for candy-sql.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.no_file' => 'no such SQLite file: {path}',
    'complete.in_literal' => 'nothing to complete inside a string or comment',
    'complete.nothing' => 'nothing to complete — type the start of a keyword',
    'complete.none_keyword' => 'no keyword completes "{word}"',
    'complete.none_table' => 'no table completes "{word}"',
    'complete.none_column' => 'no column completes "{word}"',
    'complete.none_qualified' => 'no column of {qualifier} completes "{word}"',
    'complete.list' => '{count} complete "{word}": {list}{more}',
    'complete.done' => 'completed {word} → {insert}',
    'complete.inserted' => 'inserted {insert}',
    'edit.refuse_readonly' => 'read-only session — editing is disabled',
    'edit.refuse_no_table' => 'open a table preview first — query results cannot be edited in place',
    'edit.refuse_no_rows' => 'no row under the cursor',
    'edit.refuse_no_pk' => 'this table has no primary key — rows cannot be addressed safely; write the statement in the Query pane',
    'edit.refuse_pk_hidden' => 'this row\'s primary key is NULL or a binary placeholder — it cannot be addressed',
    'edit.refuse_binary' => 'binary or large cells are not editable here — use a statement in the Query pane',
    'edit.refuse_schema' => 'cannot read the schema of {table} — editing refused',
    'edit.prompt_cell' => 'edit {table}.{column} = {value}  (enter previews · ctrl+n NULL · esc cancels)',
    'edit.prompt_insert' => 'new row in {table} — {column} ({type}) [{n}/{total}] = {value}  (enter next · empty = DEFAULT · ctrl+n NULL · esc cancels)',
    'edit.prompt_confirm' => '{sql}  (enter commits · esc cancels)',
    'edit.cancelled' => 'edit cancelled',
    'edit.unchanged' => 'value unchanged — nothing written',
    'edit.done_update' => 'updated 1 row in {table}',
    'edit.done_insert' => 'inserted 1 row into {table}',
    'edit.done_delete' => 'deleted 1 row from {table}',
    'edit.none_changed' => 'no row changed — the value was already there or the row is gone; preview refreshed',
    'edit.failed' => 'write failed — rolled back, nothing changed: {reason}',
    'edit.too_many' => 'refused: the statement would touch {count} rows — rolled back, nothing changed',
    'ui.title.tables' => ' tables ',
    'ui.title.rows' => ' rows ',
    'ui.title.query' => ' query ',
    'ui.title.admin' => ' admin ',
    'ui.title.explain' => ' explain ',
    'ui.help.query' => 'tab  switch pane  ·  ctrl+r / ctrl+e / ctrl+enter  run  ·  enter  newline  ·  ↑/↓  recall history  ·  esc / ctrl+c  cancel running  ·  ctrl+c  quit when idle',
    'ui.help.rows' => 'tab  switch pane  ·  j/k  row  ·  h/l  cell  ·  e  edit  ·  o  new row  ·  D  delete  ·  y  yank  ·  x  export  ·  q / esc  quit',
    'ui.help.browse' => 'tab  switch pane  ·  enter  load table  ·  x  export  ·  i  import  ·  q / esc  quit',
    'ui.help.empty' => 'tab  switch pane  ·  q / esc  quit',
    'param.prompt' => 'placeholder {index}/{total} ({label}) - type the value, Enter binds it (empty = NULL), Esc cancels the run',
    'param.line' => 'param {label} ({index}/{total}) = {value} · empty = NULL · Enter next · Esc cancels',
    'param.cancel' => 'parameter entry cancelled - query not run',
    'param.mixed' => 'mixing ? and :name placeholders is not supported - use one style',
    'help.title' => 'key help - {pane} pane',
    'help.close' => 'any key closes',
    'help.cycle' => 'cycle pane (Tables / Rows / Query / Admin)',
    'help.list_cursor' => 'move the cursor in the active list',
    'help.editor_cursor' => 'move the editor cursor between lines',
    'help.cell_cursor' => 'move the cell cursor between columns',
    'help.page_browse' => 'page the table preview in 100-row windows (Tables / Rows)',
    'help.edit_cell' => 'edit the cell under the cursor (Rows pane)',
    'help.insert_row' => 'insert a row: Enter steps the columns',
    'help.delete_row' => 'delete the row under the cursor (Rows pane)',
    'help.yank_cell' => 'yank the cell to the clipboard (Rows pane)',
    'help.load_table' => 'load the highlighted table (Tables pane)',
    'help.newline' => 'insert a newline in the query editor',
    'help.run' => 'run the query (aliases)',
    'help.fav_add' => 'save the query to favorites',
    'help.fav_remove' => 'remove the query from favorites',
    'help.backspace' => 'delete the previous character (query pane)',
    'help.file_line' => 'export / import file line (Enter submits, Esc closes)',
    'help.history_trend' => 'status-history trend (Tables / Rows / Admin)',
    'help.tx' => 'session transaction: :tx, :tx commit, :tx rollback',
    'help.param_prompt' => 'run with ? / :name placeholders (prompted)',
    'help.overlay' => 'toggle this key-help overlay',
    'help.quit' => 'quit from the Tables / Rows panes',
    'help.cancel_quit' => 'cancel a running query, or quit when idle',
    'help.ad_pause' => 'pause / resume the auto-refresh timer',
    'help.ad_reset' => 'drop the shared query cache and forward',
    'help.ad_rows' => 'navigate rows (row-navigable pages)',
    'help.ad_edit' => 'edit the selected variable (Variables page)',
    'help.ad_rw_filter' => 'toggle the read / write filter (Variables)',
    'help.ad_search' => 'focus the search input (Variables)',
    'help.ad_sleeping_filter' => 'toggle the hide-sleeping filter (Connections)',
    'help.ad_background_filter' => 'toggle the hide-background filter (Connections)',
    'help.ad_info_filter' => 'toggle the skip-full-info footer (Connections)',
    'help.ad_kill' => 'arm KILL CONNECTION / KILL QUERY (Connections)',
    'help.ad_detail_tabs' => 'focus the detail tabs; Tab / 1 - 3 switch, Esc leaves (Connections)',
    'help.ad_confirm' => 'fire an armed action; any other key cancels',
    'help.ad_stage' => 'stage a commit of pending changes (Performance Schema)',
    'help.ad_units' => 'toggle column unit formatting (Reports)',
    'help.ad_csv' => 'build a CSV of the current report (Reports)',
    'help.ad_alerts' => 'dismiss all pending alerts (Dashboard)',
    'help.ad_debug' => 'clear the query log / toggle the error lane (Debug)',
    'help.ad_pages' => 'switch admin page (1 - 8)',
    'yank.refuse_no_cell' => 'no cell under the cursor - nothing to yank',
    'yank.osc52' => 'cell yanked to clipboard - terminal may ignore OSC 52',
    'yank.plain' => 'no OSC 52 in this terminal - cell text: {text}',
    'yank.plain_null' => 'no OSC 52 in this terminal - the cell is NULL',
    'yank.too_big' => 'cell is {bytes} bytes - beyond the OSC 52 clipboard limit',
    'ui.help.result' => 'tab  switch pane  ·  j/k  row  ·  h/l  cell  ·  y  yank  ·  x  export  ·  q / esc  quit',
    'ui.help.admin' => '1-{count}  select page  ·  j/k  navigate  ·  p  pause  ·  r  reset  ·  tab  switch pane  ·  q  back  ·  esc  cancel dialog or running query',
    'ui.no_tables' => '(no tables)',
    'ui.no_match' => '(no match)',
    'ui.loading' => 'loading…',
    'ui.empty' => '(empty)',
    'ui.admin_unavailable' => 'admin page unavailable: {reason}',
    'ui.error' => 'error: {message}',
    'io.prompt_export' => 'to CSV → {path}  (enter writes · esc cancels)',
    'io.prompt_replace' => 'REPLACE {path}?  (enter confirms · esc cancels)',
    'io.prompt_import_path' => 'import CSV ← {path}  (enter · esc cancels)',
    'io.prompt_import_table' => 'importing {source} → table {table}  (enter · esc cancels)',
    'bar.tables' => 'Tables: {count}',
    'bar.cycle' => 'Tab:cycle',
    'bar.navigate' => '↑↓:navigate',
    'bar.load' => 'Enter:load',
    'bar.run' => 'Ctrl+R:run',
    'bar.select' => '1-{count}:select',
    'bar.nav' => 'j/k:nav',
    'bar.quit' => 'q:quit',
    'bar.paused' => '[PAUSED]',
    'bar.tx' => '[TX]',
    'picker.title' => 'saved connections',
    'picker.help' => '[↑↓/j/k] choose   [Enter] connect   [q] cancel',
    'result.empty' => '(empty result set)',
    'explain.no_plan' => '(no query plan — query returned no rows)',
    'explain.title' => ' QUERY PLAN ',
    'status.live_refresh_off' => 'admin live-refresh disabled — TLS-verified ssl-mode (sync transport only)',
    'status.async_failed' => 'Async command failed: {message}',
    'status.file_cancelled' => 'file line cancelled',
    'status.path_required' => 'a path is required — esc cancels',
    'status.no_such_file' => 'no such file — keep typing or esc cancels',
    'status.table_required' => 'name the target table — esc cancels',
    'status.export_failed' => 'export failed: {message}',
    'status.exported' => 'exported {count} rows to {path}',
    'status.export_nothing' => 'nothing to export — run a query or pick a table first',
    'status.import_failed' => 'import failed: {message}',
    'status.imported' => 'imported {path} into {table}',
    'status.history' => 'history {pos}/{count}',
    'status.conn_lost' => 'connection lost; retry',
    'status.destructive' => '⚠ destructive statement — ctrl+r again (unmodified) to confirm',
    'status.running' => 'running query…',
    'status.explain_failed' => 'EXPLAIN failed: {message}',
    'status.explain_plan' => 'explain plan — any query run or table preview replaces it',
    'status.end_of_table' => 'end of table — no further page',
    'status.first_page' => 'already at the first page',
    'status.nothing_to_save' => 'nothing to save',
    'status.saved' => 'saved ({count})',
    'status.removed' => 'removed ({count})',
    'status.affected_one' => '1 row affected',
    'status.affected' => '{count} rows affected',
    'status.row_one' => '1 row',
    'status.rows' => '{count} rows',
    'status.page' => 'page {page} (rows {first}–{last})',
    'editor.placeholder' => '-- type SQL, ctrl+r to run --',
    'err.async_query_unsupported' => 'This driver does not support async queries',
    'err.async_browse_unsupported' => 'Async browse unsupported for this driver',
    'dash.title' => 'Performance Dashboard',
    'dash.fetching' => 'Fetching server metrics...',
    'dash.back_hint' => 'Press [q] to return to the Tables view',
    'dash.recent_queries' => 'Recent Queries',
    'dash.no_queries' => '(no queries yet)',
    'dash.header_pg' => 'Performance Dashboard{status} | PostgreSQL {version}{uptime}',
    'dash.header_mysql' => 'Performance Dashboard{status} | MySQL {version} | Uptime: {uptime}',
    'dash.uptime_segment' => ' | Uptime: {uptime}',
    'pane.process_list' => 'Process List',
    'pane.variables' => 'Variables',
    'pane.status' => 'Status',
    'pane.query_stats' => 'Query Stats',
    'pane.dashboard' => 'Dashboard',
    'pane.table_stats' => 'Table Stats',
    'pane.perf_schema' => 'Performance Schema',
    'pane.debug' => 'Debug',
    'page.no_data' => 'No data available yet.',
    'page.error' => 'Error: {message}',
    'page.loading' => 'Loading…',
    'page.fetching' => 'Fetching data from the server.',
    'debug.title' => 'Debug Log',
    'debug.entries' => ' ({count} entries)',
    'debug.errors_only' => '[errors only]',
    'debug.empty' => '(no log entries)',
    'debug.more' => '↑ {count} more entries',
    'debug.help' => '[j/k] nav  [f] errors-only  [c] clear  [q] back',
    'reports.cannot_access' => 'Cannot access Performance Reports: {message}',
    'reports.title' => 'Performance Reports',
    'reports.categories' => 'Categories',
    'reports.no_data' => '(no data)',
    'reports.loading' => 'Loading reports…',
    'reports.loading_one' => 'Loading {caption}…',
    'reports.no_data_for' => 'No data available for {caption}',
    'reports.help' => '[j/k] nav rows  [h/l] category  [[]/[]] report  [,/.] column  [c] unit  [r] refresh  [x] export  [q] back',
    'reports.unavailable' => 'Performance Reports Unavailable',
    'reports.ensure' => 'Ensure MySQL 5.6.6+ with performance_schema=enabled and the sys schema installed.',
    'conn.kill_cancelled' => 'Kill cancelled',
    'conn.none_selected' => 'No connection selected',
    'conn.refuse_background' => 'Refusing to kill a background thread',
    'conn.verb_kill_query' => 'Kill query',
    'conn.verb_kill' => 'Kill',
    'conn.sent' => '{verb} sent to connection {id}',
    'conn.failed' => '{verb} failed for connection {id}',
    'conn.confirm_verb_query' => 'Cancel running query on',
    'conn.confirm_verb_kill' => 'KILL',
    'conn.confirm' => '{verb} connection {id} ({user}@{host})?  [y] confirm   [any other key] cancel',
    'conn.help_empty' => '[j/k] nav  [f] filter  [r] refresh',
    'conn.help_full' => '[j/k] nav  [K] kill  [X] kill-query  [f] filter  [r] refresh',
    'conn.help_tabs' => '[tab/1-3] detail tab  [esc] done',
    'conn.footer_rows' => '{total} connections',
    'conn.tab_details' => 'Details',
    'conn.tab_attributes' => 'Attributes',
    'conn.tab_mdl' => 'MDL',
    'conn.detail_none' => 'No {tab} data for thread {id}',
    'conn.detail_pending' => 'Thread {id}: press [enter] to load {tab}',
    'conn.vars_fail' => 'Unable to fetch server variables',
    'vars.load_fail' => 'Unable to load variables: {message}',
    'vars.unknown_error' => 'Unknown error',
    'vars.not_dynamic' => 'Error 1238: \'{name}\' is not dynamic — press [p] to use PERSIST_ONLY',
    'vars.new_value' => 'new value > ',
    'vars.edit_head' => 'Edit ({mode}) {name} (current: {current})',
    'vars.scope_explain' => 'GLOBAL = runtime only (lost on restart) · PERSIST = runtime + config file · PERSIST_ONLY = config file only (applies at next restart)',
    'vars.edit_help' => 'Enter new value, [p] toggle mode, [Enter] confirm, [Esc] cancel',
    'reports.back' => '[q] back',
    'err.dsn_empty' => 'DSN cannot be empty',
    'err.dsn_no_separator' => 'Invalid DSN: missing "://" separator',
    'err.driver_unsupported' => 'Unsupported driver: {driver}',
    'err.dsn_sqlite_invalid' => 'Invalid SQLite DSN',
    'err.dsn_parse_failed' => 'Invalid DSN: parse_url() failed',
    'err.dsn_no_host' => 'Invalid DSN: missing host',
    'err.driver_choose' => 'Unsupported driver: {driver} — choose one of {list}',
    'err.args_missing' => 'Missing required arguments: pass both --driver and --db (or use --dsn)',
    'err.opt_needs_value' => 'Option --{name} requires a value',
    'err.opt_unknown' => 'Unknown option: --{name}',
    'err.csv_not_found' => 'CSV file not found: {path}',
    'err.csv_unreadable' => 'The CSV file \'{path}\' cannot be read: check that it exists and is readable',
    'err.csv_no_headers' => 'Cannot read CSV headers from: {path}',
    'err.csv_no_columns' => 'CSV file has no columns: {path}',
    'err.dest_unwritable' => 'The destination \'{path}\' cannot be opened for writing: check that the directory exists and is writable',
    'err.export_buffer' => 'The export buffer could not be created',
    'err.csv_partial' => 'CSV export of {table} wrote {written} of {expected} rows — the table changed mid-export or the driver ignored the paging window; refusing to present a partial file as complete',
    'err.sql_partial' => 'SQL dump of {table} wrote {written} of {expected} rows — the table changed mid-dump or the driver ignored the paging window; refusing to present a partial file as complete',
    'err.table_unreadable' => 'Table not found or unreadable: {table} ({message})',
    'err.dml_no_prepare' => 'this connection cannot execute prepared statements',
    'err.dml_refused' => 'the server refused the statement',
    'alert.connection_critical' => 'Connection usage critically high',
    'alert.connection_elevated' => 'Connection usage elevated',
    'alert.aborted_elevated' => 'Aborted connection rate elevated',
    'alert.thread_elevated' => 'Thread running count elevated',
    'alert.slow_query_time' => 'Slow query time set to {seconds}s',
    'alert.connections_at' => 'Connections at {pct}% of max ({connected}/{max})',
    'alert.connection_error_one' => '{count} connection error detected',
    'alert.connection_error_other' => '{count} connection errors detected',
    'alert.threshold_ratio_connection_warning' => 'Connection warning threshold must be between 0.0 and 1.0',
    'alert.threshold_ratio_connection_critical' => 'Connection critical threshold must be between 0.0 and 1.0',
    'alert.threshold_ratio_thread_running' => 'Thread running threshold must be between 0.0 and 1.0',
    'alert.threshold_aborted_rate' => 'Aborted rate threshold must be >= 0.0',
    'alert.threshold_slow_query' => 'Slow query threshold must be >= 0.0',
    'alert.threshold_connection_errors' => 'Connection errors threshold must be >= 0',
    'history.err_mkdir' => 'Cannot create history directory: {dir}',
    'history.err_chmod' => 'Cannot secure history store file: {path} (mode {mode})',
    'history.err_unusable' => 'History store is unusable: {error} — delete the history file or fix its permissions to recover.',
    'query.cancelled' => 'Async query cancelled',
    'tx.unknown' => 'Unknown command {command} — :tx starts, commits or rolls back a transaction',
    'tx.async_refusal' => ':tx is pinned to an async connection — a placeholder-bound statement cannot ride it. Commit or roll back the transaction first, or run the bound statement while no async :tx is open.',
    'tx.already_open' => 'A transaction is already open — :tx commit or :tx rollback',
    'tx.no_tx' => 'No transaction is open — :tx starts one',
    'tx.opened' => 'Transaction started — statements ride it until :tx commit or :tx rollback',
    'tx.committed' => 'Transaction committed',
    'tx.rolled_back' => 'Transaction rolled back',
    'tx.arm_rollback' => 'ROLLBACK discards every change since BEGIN — press the run key again to confirm',
    'tx.failed' => 'Transaction command failed: {message}',
    'history.none' => 'Nothing to read — status history records MySQL-family sessions only (opt-in with --history)',
    'history.empty' => 'No samples in the last {minutes} minutes — the trend needs at least two',
    'history.unreadable' => 'History store unreadable: {message}',
    'history.status' => 'History trend — {samples} rows over the last {minutes} minutes',
    'query.timed_out' => 'Async query timed out after {seconds}s',
    'reports.err_meta_missing' => 'Report metadata file not found: {path}',
    'reports.err_meta_read' => 'Failed to read report metadata file: {path}',
    'reports.err_not_in_catalog' => 'Report not found in catalog: {name}',
    'reports.err_view_unavailable' => 'View not available on this server: {name}',
    'reports.err_loading' => 'Error loading report: {error}',
    'variables.err_meta_missing' => 'Variable metadata file not found: {path}',
    'variables.err_meta_read' => 'Failed to read variable metadata file: {path}',
    'resilience.statement_timeout_default' => 'Statement execution timed out',
    'resilience.statement_timeout_after' => 'Statement execution timed out after {seconds} s',
    'variables.err_prepare' => 'Could not prepare the statement on this connection',
    'variables.err_not_editable' => 'Variable not editable',
    'variables.err_persist_mariadb' => 'Persisting requires MariaDB 11.1+ — this server does not implement SET PERSIST.',
    'variables.err_persist_mysql' => 'Persisting requires MySQL 8.0.16+ — this server does not implement SET PERSIST.',
    'conn.err_empty_user_mysql' => 'ReactMysqlConnection: empty username — refusing to dial MySQL as the guessed "root" identity; pass an explicit user',
    'conn.err_empty_user_pg' => 'ReactPostgresConnection: empty username — refusing to dial PostgreSQL as the guessed "postgres" identity; pass an explicit user',
    'conn.err_sslmode_unrecognised' => 'ReactPostgresConnection: unrecognised sslmode "{mode}"; expected one of {allowed} — silently dropping a typo would downgrade to plaintext-capable "prefer"',
    'store.err_read' => 'Cannot read the connections file: {path} (delete it or fix its permissions to recover)',
    'store.err_json' => 'The connections file is not valid JSON ({error}): {path}',
    'store.err_shape' => 'The connections file must be a JSON object with a "connections" map: {path}',
    'store.err_connections_type' => 'The "connections" value must be a JSON object of name -> settings: {path}',
    'store.err_unknown' => 'Unknown connection \'{name}\' — saved connections: {saved}',
    'store.none' => '(none)',
    'store.err_pass_env_unset' => 'Connection \'{name}\' reads its password from ${var} — export it before dialing',
    'store.err_mkdir' => 'Cannot create the connections directory: {dir}',
    'store.err_write' => 'Cannot write the connections file: {path}',
    'store.err_replace' => 'Cannot replace the connections file: {path}',
    'store.err_entry_type' => 'Connection \'{name}\' must map to a JSON object of settings',
    'store.err_plaintext_pass' => 'Connection \'{name}\' stores a plaintext \'pass\' — connections.json never holds secrets: replace it with "pass-env": "VAR_NAME"',
    'store.err_unknown_setting' => 'Connection \'{name}\' has an unknown setting \'{field}\' — allowed: {allowed}',
    'store.err_setting_type' => 'Setting \'{field}\' of connection \'{name}\' must be a string or number',
    'store.err_setting_empty' => 'Setting \'{field}\' of connection \'{name}\' must not be empty',
    'store.err_needs_driver' => 'Connection \'{name}\' needs a \'driver\'',
    'store.err_driver' => 'Connection \'{name}\' uses an unsupported driver \'{driver}\' — choose one of: {allowed}',
    'store.err_port' => 'Setting \'port\' of connection \'{name}\' must be a number',
    'store.err_pass_env' => 'Setting \'pass-env\' of connection \'{name}\' must be an environment variable name',
    'store.err_name' => 'Invalid connection name \'{name}\' — use letters, digits, dot, dash or underscore (1-64 chars)',
    'store.err_secure' => 'Cannot secure {path} (mode {mode})',
    'db.err_dsn_semicolon' => 'Database host and name must not contain \';\' — it is the PDO DSN option separator',
    'db.err_unknown_pg_ssl' => 'Unknown PostgreSQL ssl-mode: {mode}',
    'db.err_unknown_mysql_ssl' => 'Unknown MySQL ssl-mode: {mode}',
    'db.err_pg_driver' => 'Cannot connect to non-PostgreSQL driver using PostgreSQL connector',
    'db.err_mysql_driver' => 'The MySQL connector only accepts the mysql driver (got \'{driver}\')',
    'db.err_reconnect' => 'Failed to reconnect after connection error: {error}',
    'db.err_quote_no_connection' => 'Cannot quote without connection',
    'dml.err_key_required' => 'a row key is required: refusing a statement that could touch more than one row',
    'dml.err_key_null' => 'key column {column} is NULL: the row cannot be addressed',
    'dml.err_empty_table' => 'table name must not be empty',
    'dml.err_empty_column' => 'column name must not be empty',
    'dml.err_empty_key_column' => 'key column name must not be empty',
    'status.already_saved' => 'already saved ({count})',
    'status.not_in_favorites' => 'not in favorites ({count})',
    'status.gtid_mariadb' => 'GTID_MODE is not available: MariaDB has no gtid_mode variable.',
    'status.gtid_version' => 'GTID_MODE requires MySQL 5.7.6 or newer (server is {version}).',
    'caption.blocks_hit' => 'Blocks Hit',
    'caption.blocks_read' => 'Blocks Read',
    'caption.buffer_pool_read_reqs' => 'Buffer Pool Read Reqs',
    'caption.buffer_pool_usage' => 'Buffer Pool Usage',
    'caption.buffer_pool_write_reqs' => 'Buffer Pool Write Reqs',
    'caption.bytes_in' => 'Bytes In',
    'caption.bytes_out' => 'Bytes Out',
    'caption.cache_hit_rate' => 'Cache Hit Rate',
    'caption.commits' => 'Commits',
    'caption.connections' => 'Connections',
    'caption.deadlocks' => 'Deadlocks',
    'caption.disk_reads_not_from_pool' => 'Disk Reads (not from pool)',
    'caption.disk_write_requests' => 'Disk Write Requests',
    'caption.doublewrite_writes' => 'Doublewrite Writes',
    'caption.innodb_disk_reads' => 'InnoDB Disk Reads',
    'caption.innodb_disk_writes' => 'InnoDB Disk Writes',
    'caption.insert_buffer' => 'Insert Buffer',
    'caption.pages_created' => 'Pages Created',
    'caption.pages_flushed' => 'Pages Flushed',
    'caption.pages_read' => 'Pages Read',
    'caption.read_ahead' => 'Read Ahead',
    'caption.redo_log_bytes_written' => 'Redo Log Bytes Written',
    'caption.redo_log_writes' => 'Redo Log Writes',
    'caption.rollbacks' => 'Rollbacks',
    'caption.row_lock_time' => 'Row Lock Time',
    'caption.row_lock_waits' => 'Row Lock Waits',
    'caption.shared_buffers' => 'Shared Buffers',
    'caption.sql_statements' => 'SQL Statements',
    'caption.table_open_cache' => 'Table Open Cache',
    'caption.temp_bytes' => 'Temp Bytes',
    'caption.temp_files' => 'Temp Files',
    'caption.transactions' => 'Transactions',
    'caption.tuples_fetched' => 'Tuples Fetched',
    'caption.tuples_returned' => 'Tuples Returned',
    'caption.traffic' => 'Traffic',
    'caption.key_efficiency' => 'Key Efficiency',
    'caption.selects_per_second' => 'Selects per Second',
    'caption.innodb_buffer_usage' => 'InnoDB Buffer Usage',
    'caption.innodb_reads_per_second' => 'InnoDB Reads per Second',
    'caption.innodb_writes_per_second' => 'InnoDB Writes per Second',
    'widget.tip.bytes_in' => 'Incoming traffic: {Bytes_received} bytes total',
    'widget.tip.bytes_out' => 'Outgoing traffic: {Bytes_sent} bytes total',
    'widget.tip.client_connections' => 'Client connections: {Threads_connected}',
    'widget.tip.connections_level' => 'Connections level vs max_connections',
    'widget.tip.table_open_cache' => 'Table open cache hit ratio',
    'widget.tip.sql_statements' => 'SQL statement rates: select / insert / update / delete / create / alter / drop',
    'widget.tip.buffer_pool_usage' => 'InnoDB buffer pool usage percentage (bytes-based)',
    'widget.tip.buffer_pool_read_reqs' => 'InnoDB buffer pool read requests per second',
    'widget.tip.buffer_pool_write_reqs' => 'InnoDB buffer pool write requests per second',
    'widget.tip.disk_reads_not_from_pool' => 'InnoDB buffer pool reads from disk per second',
    'widget.tip.innodb_disk_writes' => 'InnoDB data bytes written to disk per second',
    'widget.tip.disk_write_requests' => 'InnoDB data file write requests per second',
    'widget.tip.innodb_disk_reads' => 'InnoDB data bytes read from disk per second',
    'widget.tip.row_lock_waits' => 'InnoDB row lock waits per second',
    'widget.tip.row_lock_time' => 'InnoDB row lock time per second (milliseconds)',
    'widget.tip.pages_flushed' => 'InnoDB pages flushed per second',
    'widget.tip.pages_created' => 'InnoDB pages created per second',
    'widget.tip.pages_read' => 'InnoDB pages read per second',
    'widget.tip.insert_buffer' => 'InnoDB insert buffer size (pages)',
    'widget.tip.read_ahead' => 'InnoDB buffer pool read-ahead per second',
    'widget.tip.redo_log_bytes_written' => 'InnoDB redo log bytes written per second',
    'widget.tip.redo_log_writes' => 'InnoDB redo log writes per second',
    'widget.tip.doublewrite_writes' => 'InnoDB doublewrite writes per second',
    'widget.tip.alter_rate' => 'ALTER command rate (all Com_alter_* verbs)',
    'widget.tip.create_rate' => 'CREATE command rate (all Com_create_* verbs)',
    'widget.tip.drop_rate' => 'DROP command rate (all Com_drop_* verbs)',
    'widget.tip.select_rate' => 'SELECT rate',
    'widget.tip.insert_rate' => 'INSERT rate',
    'widget.tip.update_rate' => 'UPDATE rate',
    'widget.tip.delete_rate' => 'DELETE rate',
    'widget.tip.tuples_fetched_total' => 'Rows fetched from DB: {tup_fetched} total',
    'widget.tip.tuples_fetched_rate' => 'Row fetch rate',
    'widget.tip.tuples_returned_total' => 'Rows returned to client: {tup_returned} total',
    'widget.tip.tuples_returned_rate' => 'Row return rate',
    'widget.tip.blocks_read_total' => 'Disk blocks read: {blks_read} total',
    'widget.tip.blocks_hit_total' => 'Buffer cache hits: {blks_hit} total',
    'widget.tip.active_backends' => 'Active backends: {numbackends}',
    'widget.tip.transaction_rates' => 'Transaction rates: commits / rollbacks',
    'widget.tip.commit_rate' => 'Transaction commit rate',
    'widget.tip.rollback_rate' => 'Transaction rollback rate',
    'widget.tip.tuple_insert_rate' => 'Tuple insert rate',
    'widget.tip.tuple_update_rate' => 'Tuple update rate',
    'widget.tip.tuple_delete_rate' => 'Tuple delete rate',
    'widget.tip.deadlock_rate' => 'Deadlock rate',
    'widget.tip.shared_buffers' => 'PostgreSQL shared_buffers configuration (buffer pool size)',
    'widget.tip.cache_hit_rate' => 'Buffer cache hit ratio: blks_hit / (blks_hit + blks_read)',
    'widget.tip.temp_files' => 'Temp file creation rate',
    'widget.tip.temp_bytes' => 'Bytes written to temp files per second',
    'dash.data_written' => 'data written {kb} kB/s',
    'dash.writes_ops' => 'writes {n} ops/s',
    'dash.log_written' => 'log written {kb} kB/s',
    'dash.read_reqs' => 'read reqs {n} pages/s',
    'dash.write_reqs' => 'write reqs {n} pages/s',
    'dash.disk_reads' => 'disk reads {n} /s',
    'metrics.busy_proxy' => 'busy proxy {pct}%',
    'metrics.cpu_load' => 'cpu load {load}',
    'metrics.no_samples' => 'no samples yet',
    'metrics.connections_count' => '{count} connections',
    'metrics.traffic_rate' => '{kb} kb/s',
    'metrics.server_metrics' => 'Server Metrics',
    'explain.query_block' => 'QUERY BLOCK #{id} (cost: {cost})',
    'variables.footer_tree' => '[j/k] tree',
    'variables.footer_rows' => '[j/k] rows',
    'variables.footer_categories' => '[c] categories',
    'variables.footer_edit' => '[Enter/e] edit(dynamic)',
    'variables.footer_rw_filter' => '[w] rw filter',
    'variables.footer_search' => '[s] search',
    'variables.footer_back' => '[q] back',
    'srv.title' => 'Server Status',
    'srv.features' => 'Features',
    'srv.stored_programs' => 'Stored Programs',
    'srv.directories' => 'Directories',
    'srv.data_directory' => 'Data Directory',
    'srv.temp_directory' => 'Temp Directory',
    'srv.log_directory' => 'Log Directory',
    'srv.pid_file' => 'PID File',
    'srv.tls_active' => 'TLS Active',
    'srv.tls_cipher' => 'TLS Cipher',
    'srv.tls_version' => 'TLS Version',
    'srv.ssl_support' => 'SSL support',
    'srv.ssl_ca' => 'SSL CA',
    'srv.ssl_cert' => 'SSL Cert',
    'srv.ssl_key' => 'SSL Key',
    'srv.tls_secure' => 'TLS / Secure Connection',
    'srv.replication' => 'Replication',
    'srv.repl_denied' => 'Insufficient privileges (REPLICATION CLIENT)',
    'srv.repl_error' => 'Error accessing replication status',
    'srv.not_configured' => 'Not configured',
    'srv.channel' => 'Channel',
    'srv.source_host' => 'Source Host',
    'srv.source_port' => 'Source Port',
    'srv.replica_io' => 'Replica IO Running',
    'srv.replica_sql' => 'Replica SQL Running',
    'srv.seconds_behind' => 'Seconds Behind Source',
    'srv.relay_log_file' => 'Relay Log File',
    'srv.relay_pos' => 'Relay Pos',
    'srv.repl_channel_title' => 'Replication › {channel}',
    'srv.default' => 'Default',
    'srv.firewall' => 'Firewall',
    'srv.mysql_firewall' => 'MySQL Firewall',
    'srv.caught_up' => '0s (caught up)',
    'srv.host' => 'Host',
    'srv.socket' => 'Socket',
    'srv.port' => 'Port',
    'srv.version' => 'Version',
    'srv.uptime' => 'Uptime',
    'srv.running_since' => 'Running Since',
    'srv.unknown' => 'Unknown',
    'srv.server_information' => 'Server Information',
    'perf.tab_easy_setup' => 'Easy Setup',
    'perf.tab_instruments' => 'Instruments',
    'perf.tab_consumers' => 'Consumers',
    'perf.tab_actors' => 'Actors',
    'perf.tab_objects' => 'Objects',
    'perf.tab_threads' => 'Threads',
    'perf.tab_options' => 'Options',
    'perf.title' => 'Performance Schema',
    'perf.read_only' => '[READ ONLY]',
    'perf.nothing_to_commit' => 'Nothing to commit',
    'perf.commit_planning_failed' => 'Commit planning failed: {error}',
    'perf.err_prepare' => 'Failed to prepare statement: {sql}',
    'perf.committed_one' => 'Committed {count} statement',
    'perf.committed_other' => 'Committed {count} statements',
    'perf.applied_one' => '{label} applied — {count} statement',
    'perf.applied_other' => '{label} applied — {count} statements',
    'perf.commit_failed' => '{label} failed at statement {position} of {total}: {error} — earlier statements were applied, server state is partial.',
    'perf.err_access_denied' => 'Access denied: missing required privileges',
    'perf.err_not_enabled' => 'Performance Schema is not enabled',
    'perf.err_cannot_connect' => 'Cannot connect to database',
    'perf.state_fully' => 'Fully Enabled',
    'perf.state_default' => 'Default Setup',
    'perf.state_custom' => 'Custom Setup',
    'perf.state_disabled' => 'Disabled',
    'perf.state_unknown' => 'Unknown',
    'perf.current_state' => 'Current State: {state}',
    'perf.readonly_note' => '(Read-only mode - no privileges to modify)',
    'perf.keys_hint' => 'Key "[" Enable Full Performance Schema   Key "]" Disable   Key "." Reset to Defaults',
    'perf.default_instruments' => 'Default instruments: stage/%, statement/%, wait/%',
    'perf.default_consumers' => 'Default consumers: events_statements_history, events_waits_history, etc.',
    'perf.none_instruments' => '(no instruments available)',
    'perf.none_consumers' => '(no consumers available)',
    'perf.none_actors' => '(no actors configured)',
    'perf.none_objects' => '(no object rules configured)',
    'perf.none_threads' => '(no threads available)',
    'perf.total_instruments_one' => 'Total: {count} instrument',
    'perf.total_instruments_other' => 'Total: {count} instruments',
    'perf.total_consumers_one' => 'Total: {count} consumer',
    'perf.total_consumers_other' => 'Total: {count} consumers',
    'perf.total_actors_one' => 'Total: {count} actor',
    'perf.total_actors_other' => 'Total: {count} actors',
    'perf.total_objects_one' => 'Total: {count} object rule',
    'perf.total_objects_other' => 'Total: {count} object rules',
    'perf.total_threads_one' => 'Total: {count} thread',
    'perf.total_threads_other' => 'Total: {count} threads',
    'perf.col_thread_id' => 'Thread ID',
    'perf.col_name' => 'Name',
    'perf.col_type' => 'Type',
    'perf.col_user' => 'User',
    'perf.timer_options' => 'Timer Options',
    'perf.none_timers' => '(no timers available - read-only)',
    'perf.col_timer_name' => 'Timer Name',
    'perf.col_implementation' => 'Implementation',
    'perf.col_scale_factor' => 'Scale Factor',
    'perf.timer_readonly_note' => 'Timer configuration is read-only (determined by server build)',
    'perf.footer_nav' => '[j/k] nav  [Space] toggle',
    'perf.footer_actions' => '  [c] stage commit ([y] to fire)  [r] revert',
    'perf.footer_back' => '  [q] back',
    'perf.pending_one' => 'Pending: {count} change',
    'perf.pending_other' => 'Pending: {count} changes',
    'cli.err_not_tty' => 'this launcher drives an interactive terminal and refuses to stream ANSI onto a pipe (exit 2) — run it under a pty (e.g. script -qec \'candy-sql app.sqlite\' /dev/null), or render headless from library code (ResultTable::renderPlain()).',
    'cli.history_disabled' => 'history recording DISABLED ({path}): {error}',
    'cli.tls_sync' => 'ssl-mode \'{mode}\' demands verified TLS — the ReactPHP admin transport cannot honour it, so admin live-refresh is DISABLED and queries/table loads run synchronously over the TLS connection.',
    'cli.no_connection_selected' => 'no connection selected — pass a path, a DSN or --connect=<name>',
    'cli.usage_line' => 'USAGE: candy-sql [OPTIONS] [path-or-dsn]',
    'cli.usage_help_line' => '       candy-sql --help   # for full usage information',
    'cli.tip_saved_connections' => '       Tip: save named connections in {path} and launch with --connect=<name>.',
    'help.summary' => 'candy-sql - Terminal SQL client for SQLite, MySQL and PostgreSQL',
    'help.usage' => 'USAGE
  candy-sql [OPTIONS] [path-or-dsn]',
    'help.arguments' => 'ARGUMENTS
  path-or-dsn
    SQLite database file path, e.g.: app.sqlite
    Or a DSN string, e.g.:  mysql://user:pass@localhost:3306/dbname

  When omitted entirely: on an interactive terminal with saved
  connections, a picker offers them; otherwise a short usage line is
  printed and the process exits with status 2 (bad invocation) — run
  --help for this full screen.',
    'help.options' => 'OPTIONS
  --help, -h
    Show this help screen.

  --version, -V
    Show the version number.

  --connect=<name>
    Dial the named entry from the saved-connections file
    ($XDG_CONFIG_HOME/candy-sql/connections.json, defaulting to
    $HOME/.config/candy-sql/connections.json). Cannot be combined
    with explicit connection arguments. Passwords are never stored
    on disk: an entry names its secret via "pass-env" and the
    variable is read at dial time. See SAVED CONNECTIONS below.',
    'help.option_dsn' => '  --dsn=<dsn>
    Full DSN connection string.
    Format: <driver>://<user>:<pass>@<host>:<port>/<dbname>[?ssl-mode=<mode>]
    Examples:
      mysql://root:secret@localhost:3306/mydb?ssl-mode=require
      pgsql://postgres:pass@db.example.com:5432/production
      sqlite:///var/data/app.sqlite
      sqlite://:memory:',
    'help.option_params' => '  --driver=<driver>
  --db=<dbname>
  --host=<host>
  --port=<port>
  --user=<user>
  --pass=<pass>
  --ssl-mode=<mode>
    Individual connection parameters (all except --driver and --db are optional).
    --driver must be one of: sqlite, mysql, pgsql
    --ssl-mode defaults to "prefer" for MySQL. "require" and "verify_*" enforce
    TLS with server-certificate verification; CA trust must be configured
    server-side or via my.cnf (see README). In those verified modes the
    plaintext-capable ReactPHP transport is refused — queries run
    synchronously over the TLS connection and admin live-refresh is disabled
    (a startup notice and the in-app status line say so).
    Prefer CANDY_SQL_PASS over --pass= to keep the password out of the
    process command line (visible in ps).',
    'help.examples' => 'EXAMPLES
  # SQLite (default — bare path or DSN)
  candy-sql app.sqlite
  candy-sql sqlite:///var/data/app.sqlite
  candy-sql sqlite://:memory:

  # MySQL via DSN
  candy-sql mysql://root:secret@localhost:3306/mydb
  candy-sql --dsn=mysql://root:secret@localhost:3306/mydb

  # MySQL via individual flags
  CANDY_SQL_PASS=secret candy-sql --driver=mysql --host=localhost --port=3306 --user=root --db=mydb

  # PostgreSQL
  candy-sql pgsql://postgres:pass@db.example.com:5432/mydb
  candy-sql --driver=pgsql --host=db.example.com --port=5432 --user=postgres --pass=pass --db=mydb',
    'help.saved_intro' => 'SAVED CONNECTIONS
  List named servers once, dial them forever:

    $HOME/.config/candy-sql/connections.json  (dir 0700, file 0600)',
    'help.saved_fields' => '  Fields: driver (sqlite|mysql|pgsql), host, port, user, db, ssl-mode,
  pass-env. Any other field is refused, and a plaintext "pass" field
  is always refused — point pass-env at a variable instead. A launch
  with no arguments on an interactive terminal presents these entries
  as a picker; --connect=<name> dials one directly.',
    'help.editing' => 'EDITING
  The Rows pane of a TABLE preview is an editable grid: h/l (or ←/→) move
  a cell cursor, and three chords change data — each shows the exact
  statement on the status line and writes nothing until Enter confirms:

    e   edit the cell under the cursor (Ctrl+N sets NULL)
    o   insert a row (Enter steps through the columns; an empty entry
        leaves the column to its DEFAULT, Ctrl+N stores NULL)
    D   delete the row under the cursor

  Rows are addressed by their full PRIMARY KEY only: a table without one,
  a NULL/binary key, a binary cell and any query result refuse with a
  named status line. Values are bound parameters; each write runs in a
  transaction that rolls back unless exactly one row was touched (an
  UPDATE that writes the value already there is reported as no change).
  Esc cancels an open edit line.',
    'help.editing_readonly' => '  --read-only
    Turn the edit chords off for the session. This guards against a slip;
    it does not filter Query-pane statements — for a hard guarantee
    connect as a read-only database user.',
    'help.history' => 'HISTORY
  By default every admin poll snapshot is recorded to
  $HOME/.candy-sql/history.db (0700 dir / 0600 file) as an offline
  audit trail. The in-app Dashboard and Reports pages do not read
  from this file — they poll the live server.',
    'help.history_flags' => '  --no-history
    Disable recording entirely (nothing is written to disk).

  --history=<path>
    Store snapshots at <path> instead of the default location.',
    'help.keyboard' => 'KEYBOARD SHORTCUTS (TUI)
  Tab          Cycle focus through panes (Tables → Rows → Query → Admin)
  ↑ / ↓        Navigate list rows (or j/k) — in the Tables pane a move is
               local only; it never fetches a preview
  /            (Tables pane) open a live filter line over table names;
               letters extend it, ↑/↓ move the cursor, Enter commits and
               loads, Backspace edits, Esc abandons and clears
  Enter        Load selected table\'s rows
  Space        Load selected table\'s rows (alias for Enter)
  PgDn / PgUp  (Tables/Rows pane, on a table preview) page the preview in
               100-row windows — the browse cap became a page size
  Ctrl+Enter   Execute the current query
  Ctrl+R       Execute the current query
  Ctrl+E       Execute the current query
  EXPLAIN …    (Query editor, leading keyword) a typed EXPLAIN runs through
               ExplainView: the Rows pane shows the colour-coded plan tree,
               not the flat provider grid — and any ANALYZE modifier is
               STRIPPED, the inspector never executes what it inspects
  e / o / D    (Rows pane, table preview) edit the cell / insert a row /
               delete the row — see EDITING; h/l move the cell cursor
  Ctrl+Space   Complete at the caret (Query editor): SQL keywords, table
               names after FROM/JOIN/INTO/UPDATE, and columns in context
               (WHERE/SELECT/ORDER BY, `alias.` / `table.` qualified, the
               INSERT INTO t (...) list) from the loaded schema. One
               candidate completes, a shared prefix advances, otherwise the
               status line lists candidates
  Ctrl+F       Add the current query to the favorites list (session
               state only — no pane browses it, and it is not persisted)
  Ctrl+Shift+F Remove the current query from the favorites list
  1-8          Jump to an admin pane (only while the Admin pane is focused)
  q            Quit from the Tables/Rows panes; returns to Tables from Admin
  x            (Tables/Rows, live result) export the current rows to a CSV
               path — refuse-overwrite arms until Enter confirms
  i            (Tables/Rows) import a CSV file into a named table
  Ctrl+S       Export the live result/preview to CSV from any pane
  Esc          Quit from the Tables/Rows panes; cancels an open Admin dialog
  Backspace    Delete the character before the cursor (Query editor)',
    'help.see_also' => 'SEE ALSO
  https://github.com/sugarcraft/candy-sql',
];
