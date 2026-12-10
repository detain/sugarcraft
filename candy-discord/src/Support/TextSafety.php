<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * Redaction and prompt-fencing now live in the sugar-plugins library
 * (P4-10C): the bundles' copies were the same guard (both implement the
 * bridge's TextGuard contract) with only shape drift — the lib carries
 * Teams' mutate() funnel and Discord's fuller redact() rationale, restored
 * in the move. The bundle autoloader loads this file on first reference;
 * the alias re-binds the historic bundle name onto the canonical class.
 *
 * @see \SugarCraft\Plugins\Support\TextSafety
 */
\class_alias(\SugarCraft\Plugins\Support\TextSafety::class, TextSafety::class);
