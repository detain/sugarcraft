<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Dashboard\Components\System\NProgress;
use SugarCraft\Charts\Plot\Chart\ChartDataPoint;
use SugarCraft\Dashboard\Layout\Grid\Options;
use SugarCraft\Dashboard\Layout\Grid\ItemOptions;

// Nano progress bar
$component = NProgress::new(0.7);
$component = $component->setSize(60, 15);
echo $component->render();
