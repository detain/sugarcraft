<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Exception;

/**
 * Dated back-compat alias for the renamed limiter exhaustion type.
 *
 * The type now ships as {@see LimiterExhaustedException}: its old name
 * outlived the `PtyPool` → `PtyLimiter` rename and still said "Pool" in the
 * one place the library had disavowed the word (sugar-pty-031). This file
 * declares no type — the autoloader lands here when a stale consumer names
 * the old symbol, and `class_alias` resolves it to the very same class, so
 * `catch (PoolExhaustedException)` keeps catching what
 * {@see \SugarCraft\Pty\PtyLimiter::acquire()} throws and `atCapacity()`
 * reached through either spelling returns the identical type.
 *
 * @deprecated Since 2026-12-21, renamed to {@see LimiterExhaustedException};
 *             this alias stays loadable for one release cycle of the rename
 *             wave. Identity-pinned by
 *             tests/Exception/PoolExhaustedExceptionTest.php per the
 *             project's façade/alias law (no copied suite).
 */

class_alias(LimiterExhaustedException::class, 'SugarCraft\Pty\Exception\PoolExhaustedException');
