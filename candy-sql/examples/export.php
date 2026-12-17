<?php

declare(strict_types=1);

/**
 * The exporter story, end to end: seed an in-memory SQLite, page one table
 * out through `CsvExporter::exportCsv()` and the whole database through
 * `SqlExporter::exportSql()` into a temp directory, print the produced file
 * paths with the row counts that actually landed in them, and remove the
 * directory. No TTY, no network, no arguments — the same headless contract
 * as examples/headless.php.
 *
 *   php examples/export.php
 */
require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Sql\Db\Export\CsvExporter;
use SugarCraft\Sql\Db\Export\SqlExporter;
use SugarCraft\Sql\Db\SqliteDatabase;

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT)');
$pdo->exec("INSERT INTO users (name, role) VALUES
    ('alice', 'admin'),
    ('bob',   'editor'),
    ('carol', 'viewer')");

$db = new SqliteDatabase($pdo);

$dir = sys_get_temp_dir() . '/candy-sql-example-export-' . getmypid();
if (!mkdir($dir, 0700) && !is_dir($dir)) {
    fwrite(STDERR, 'could not create temp dir ' . $dir . PHP_EOL);
    exit(1);
}

$csvPath = $dir . '/users.csv';
(new CsvExporter($db))->exportCsv($csvPath, 'users');

$sqlPath = $dir . '/database.sql';
(new SqlExporter($db))->exportSql($sqlPath);

// Count what landed in the files, not what the fixture intended: a silently
// short export is exactly the bug this demo would otherwise hide.
$csvRows = max(0, count(file($csvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) - 1);
$sqlRows = count(array_filter(
    file($sqlPath, FILE_IGNORE_NEW_LINES) ?: [],
    static fn(string $line): bool => str_starts_with($line, 'INSERT INTO'),
));

printf('CsvExporter  %s  %d rows%s', $csvPath, $csvRows, PHP_EOL);
printf('SqlExporter  %s  %d INSERT statements%s', $sqlPath, $sqlRows, PHP_EOL);

foreach ([$csvPath, $sqlPath] as $produced) {
    unlink($produced);
}
rmdir($dir);
