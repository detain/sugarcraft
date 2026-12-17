<?php

declare(strict_types=1);

namespace SugarCraft\Mouse;

/**
 * Dated back-compat alias for the renamed primitive action enum.
 *
 * The type now ships as {@see PrimitiveAction}: its old name collided with
 * {@see \SugarCraft\Core\MouseAction} in every file that needed both
 * vocabularies (sugar-mouse-009). This file declares no type — the
 * autoloader lands here when a stale consumer names the old symbol, and
 * class_alias resolves it to the very same enum, cases and constants
 * included, so `MouseAction::Press === PrimitiveAction::Press` holds.
 *
 * @deprecated Since 2026-12-17, renamed to {@see PrimitiveAction}; this
 *             alias stays loadable for one release cycle of the rename
 *             wave. Identity-pinned by tests/MouseActionAliasTest.php per
 *             the project's façade law (no copied suite).
 */

class_alias(PrimitiveAction::class, 'SugarCraft\Mouse\MouseAction');
