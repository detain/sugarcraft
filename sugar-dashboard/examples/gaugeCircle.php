<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\Plot\Chart\GaugeCircle;

// Circular gauge
$component = GaugeCircle::new(42.5);
$component = $component->setSize(60, 15);
echo $component->render();
