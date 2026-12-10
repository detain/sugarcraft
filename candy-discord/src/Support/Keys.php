<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * Session-key grammar now lives in the sugar-plugins library (P4-10C) —
 * the two channel bundles carried prose-only twins of this class, and the
 * grammar was already platform-neutral (every helper takes $platform).
 * The bundle autoloader loads this file on first reference; the alias
 * re-binds the historic bundle name onto the canonical class so call
 * sites and type checks keep working without edits.
 *
 * @see \SugarCraft\Plugins\Support\Keys
 */
\class_alias(\SugarCraft\Plugins\Support\Keys::class, Keys::class);
