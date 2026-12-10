<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * The redaction guard now lives in the sugar-plugins library (P4-10C):
 * the bundles shipped copies that differed only in construction shape,
 * and the msteams-24 mutate funnel plus the restored best-effort redact
 * rationale ride the canonical class. The bundle autoloader loads this
 * file on first reference; the alias below re-binds the historic bundle
 * name onto the canonical class, so every call site keeps resolving and
 * the bridge TextGuard type checks hold across both names.
 *
 * @see \SugarCraft\Plugins\Support\TextSafety
 */
\class_alias(\SugarCraft\Plugins\Support\TextSafety::class, TextSafety::class);
