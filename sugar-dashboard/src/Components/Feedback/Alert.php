<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Feedback;

/**
 * Dated back-compat alias for the renamed inline alert.
 *
 * The type now ships as {@see InlineAlert}: this package spoke three
 * names for the word "Alert" — the inline feedback alert, Modal\Alert
 * (the bordered overlay variant) and the sugar-toast Alert DTO the toast
 * engine composes — and one name serving three concepts made every
 * same-name import a reader trap (sugar-dashboard-040). This file
 * declares no type — the autoloader lands here when a stale consumer
 * names the old symbol, and class_alias resolves it to the very same
 * class, severity constants included, so an alert built through the old
 * name IS an InlineAlert.
 *
 * @deprecated Since 2026-12-23, renamed to {@see InlineAlert}; this
 *             alias stays loadable for one release cycle of the rename
 *             wave. Identity-pinned by
 *             tests/Components/Feedback/AlertAliasTest.php per the
 *             project's façade law (no copied suite).
 */

class_alias(InlineAlert::class, 'SugarCraft\Dashboard\Components\Feedback\Alert');
