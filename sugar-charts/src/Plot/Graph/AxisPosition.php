<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Graph;

/**
 * Graph axis labels position.
 */
enum AxisPosition: string
{
    case Left = 'left';
    case Right = 'right';
    case Both = 'both';
}
