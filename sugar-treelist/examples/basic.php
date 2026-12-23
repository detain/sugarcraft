<?php

declare(strict_types=1);

/**
 * SugarTreelist basic usage — tree-style list with line numbers.
 *
 * Run: php examples/basic.php
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\TreeList\Model;

// Model::tree() = new() + the Default prefixer/suffixer pair (line-number
// join column and a visible cursor marker). Plain new() stays undecorated
// for custom-gutter consumers.
//
// Resize wiring (README "Resize wiring"): the lib never queries the terminal,
// geometry is host-fed. A TTY host sources the viewport from sugar-core Tty
// and re-clones it before every render:
//
//     use SugarCraft\Core\Util\Tty;
//
//     $tty = new Tty();                      // facade over the platform TTY backends
//     $size = $tty->size();                  // @return array{cols: int, rows: int}
//     $model = $model->withViewport($size['cols'], $size['rows']);
//     echo $model->view();                   // a dimension change repaints the frame
//
// Inside a sugar-core Program there is no poll to write: the runtime emits
// SugarCraft\Core\Msg\WindowSizeMsg (public readonly $cols/$rows) at startup
// and on every resize, and update() re-clones from the message instead.
//
// The (80, 25) below is the non-TTY fallback, kept hardcoded on purpose: run
// under a pipe there is no terminal size this demo's output is read against,
// so pinning the viewport keeps the painted frame reproducible.
$model = Model::tree()->withViewport(80, 25);

$fruits = ['Apple', 'Banana', 'Cherry', 'Dragonfruit', 'Elderberry'];
// Every with*() returns a NEW Model — rebind or the step is lost.
// withItemsFromArray() is the batch door (one clone, one filter re-apply)
// and plain strings are first-class item values.
$model = $model->withItemsFromArray($fruits);

echo "=== SugarTreelist Demo (cursor on: Apple) ===\n";
echo $model->view();

// Move cursor down; reset the diff state so this demo paints a full frame
// under its own header instead of a positional delta.
$model = $model->withCursor(2);
$model->resetPreviousFrame();
echo "=== Cursor moved to Cherry ===\n";
echo $model->view();
