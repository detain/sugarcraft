<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Foundation;

/**
 * @deprecated The shared Foundation identity was fused onto the canonical
 *             sugar-charts copy (P3-12, owner GAP-2 ruling 2026-12-10);
 *             sugar-dashboard now consumes the canonical class. The alias keeps
 *             old `use SugarCraft\Dashboard\Foundation\...` lines resolving
 *             unchanged; new code names
 *             {@see \SugarCraft\Charts\Plot\Foundation\GradientStore}. Removal at 2.0.
 *
 * Boundary note: the canonical copy expands through the charts Gradient101,
 * which is byte-identical to the dashboard one (namespace line aside); dash
 * callers only ever pass Color pairs into this API, never a Gradient101
 * instance, so the fusion moves no values across a type boundary.
 */
class_alias(\SugarCraft\Charts\Plot\Foundation\GradientStore::class, 'SugarCraft\Dashboard\Foundation\GradientStore');
