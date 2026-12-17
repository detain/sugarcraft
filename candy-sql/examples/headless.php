<?php

declare(strict_types=1);

/**
 * The headless grid: `ResultTable::renderPlain()` with no database and no
 * terminal — the escape-sequence-free path the bin's non-tty refusal and
 * the README's "Terminals and non-tty use" section point embedders at.
 * Rows are a fixed in-file array, so this runs anywhere `php` runs.
 *
 *   php examples/headless.php
 */
require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Sql\ResultTable;

$rows = [
    ['id' => 1, 'name' => 'alice', 'role' => 'admin'],
    ['id' => 2, 'name' => 'bob', 'role' => 'editor'],
    ['id' => 3, 'name' => 'carol', 'role' => null],
];

echo ResultTable::fromRows($rows)->withVisibleWidth(80)->renderPlain(), PHP_EOL;
