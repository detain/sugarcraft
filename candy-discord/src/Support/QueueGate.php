<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * The debounce gate now lives in the sugar-plugins library (P4-10C): the
 * bundles' copies differed only in that Teams had hoisted the shipped
 * defaults into the msteams-27 constants, and the lib adopted that shape
 * for both — the same 500 ms / 20-pending defaults the Discord literals
 * spelled. The bundle autoloader loads this file on first reference; the
 * alias re-binds the historic bundle name onto the canonical class (which
 * still implements the bridge's QueueGate contract).
 *
 * @see \SugarCraft\Plugins\Support\QueueGate
 */
\class_alias(\SugarCraft\Plugins\Support\QueueGate::class, QueueGate::class);
