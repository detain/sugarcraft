<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\Plot\Chart\Meter;

// Meter display
$component = Meter::new(42.5);
$component = $component->setSize(60, 15);
echo $component->render();
