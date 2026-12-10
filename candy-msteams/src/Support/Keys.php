<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * Session-key grammar now lives in the sugar-plugins library (P4-10C):
 * the two channel bundles shipped code-identical copies, platform-neutral
 * by construction since the platform always rode a parameter. The bundle
 * autoloader loads this file on first reference; the alias below re-binds
 * the historic bundle name onto the canonical class, so every call site
 * keeps resolving and instanceof/type checks hold across both names.
 *
 * @see \SugarCraft\Plugins\Support\Keys
 */
\class_alias(\SugarCraft\Plugins\Support\Keys::class, Keys::class);
