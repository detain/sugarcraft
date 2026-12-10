<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * The logging machinery lives in the sugar-plugins library now (P4-10C):
 * Discord and Teams shipped drift-identical copies of this class, so the
 * lib owns the single implementation. The bundle autoloader loads this
 * file on first reference; the alias below re-binds the historic bundle
 * name onto the canonical class, so every call site in this tree keeps
 * resolving untouched and instanceof/type checks hold across both names.
 * This bundle's JWT discipline sentence already rides the lib docblock;
 * no platform logic needed keeping bundle-side.
 *
 * @see \SugarCraft\Plugins\Support\Log
 */
\class_alias(\SugarCraft\Plugins\Support\Log::class, Log::class);
