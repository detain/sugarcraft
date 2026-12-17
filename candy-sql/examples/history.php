<?php

declare(strict_types=1);

/**
 * Status-snapshot history without the dashboard: open a `SqliteHistoryStore`
 * file in the temp directory, record three `StatusSnapshot` rows through
 * `HistoryRecorder` the way the admin poll tick does, read them back with
 * `HistoryQuery` and take the per-second rate across the window boundaries.
 * The store file and its WAL/SHM sidecars are swept before the script
 * exits. No TTY, no network, no arguments.
 *
 *   php examples/history.php
 */
require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Sql\Admin\History\HistoryQuery;
use SugarCraft\Sql\Admin\History\HistoryRecorder;
use SugarCraft\Sql\Admin\History\SqliteHistoryStore;
use SugarCraft\Sql\Admin\StatusSnapshot;

$path = sys_get_temp_dir() . '/candy-sql-example-history-' . getmypid() . '.sqlite';

$store    = new SqliteHistoryStore($path); // WAL + synchronous=NORMAL, busy timeout 5s
$recorder = new HistoryRecorder($store);

// One record per admin poll tick; the recorder never writes on its own initiative.
$now = microtime(true);
$recorder->record(new StatusSnapshot(['Queries' => '100'], $now - 20.0));
$recorder->record(new StatusSnapshot(['Queries' => '250'], $now - 10.0));
$recorder->record(new StatusSnapshot(['Queries' => '400'], $now));

$query     = new HistoryQuery($store);
$snapshots = $query->querySince($now - 3600.0);
$rate      = $query->rate('Queries', $now - 3600.0, $now);

printf('store        %s%s', $path, PHP_EOL);
printf('recorded     %d snapshots, read back %d%s', $store->count(), count($snapshots), PHP_EOL);
printf('rate         Queries %s per second over the window%s', $rate === null ? 'n/a' : number_format($rate, 2), PHP_EOL);

$store->close();

// The database arrives with WAL/SHM sidecars; sweep the whole family.
foreach (glob($path . '*') ?: [] as $residue) {
    unlink($residue);
}
