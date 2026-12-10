<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Foundation;

/**
 * @deprecated The shared Foundation identity was fused onto the canonical
 *             sugar-charts copy (P3-12, owner GAP-2 ruling 2026-12-10);
 *             sugar-dashboard now consumes the canonical interface. The alias
 *             keeps old `use SugarCraft\Dashboard\Foundation\...` lines
 *             resolving unchanged; new code names
 *             {@see \SugarCraft\Charts\Plot\Foundation\SizedItem}. Removal at 2.0.
 */
class_alias(\SugarCraft\Charts\Plot\Foundation\SizedItem::class, 'SugarCraft\Dashboard\Foundation\SizedItem');
