<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * The debounce gate now lives in the sugar-plugins library (P4-10C): the
 * bundles shipped drift-identical copies once the msteams-27 constants
 * (the shipped defaults hoisted so boot seams can never drift) landed
 * lib-side for both platforms. The bundle autoloader loads this file on
 * first reference; the alias below re-binds the historic bundle name onto
 * the canonical class, so every call site keeps resolving and the bridge
 * type checks hold across both names.
 *
 * @see \SugarCraft\Plugins\Support\QueueGate
 */
\class_alias(\SugarCraft\Plugins\Support\QueueGate::class, QueueGate::class);
