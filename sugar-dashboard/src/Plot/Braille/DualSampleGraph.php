<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Braille;

/**
 * @deprecated The whole Plot family was absorbed by sugar-charts (P3-11, 2026-12-09);
 *             sugar-dashboard now consumes the canonical classes. The alias keeps old
 *             `use SugarCraft\Dashboard\Plot\...` lines resolving unchanged; new code
 *             names {@see SugarCraft\Charts\Plot\Braille\DualSampleGraph}. Removal at 2.0.
 */
class_alias(\SugarCraft\Charts\Plot\Braille\DualSampleGraph::class, 'SugarCraft\Dashboard\Plot\Braille\DualSampleGraph');
