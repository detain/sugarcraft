<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Tests;

use SugarCraft\Flexbox\Table\Column;

/**
 * FBX-S34 fixture: one column, one hint, both polarities of the cut.
 *
 * `armed()` is a width-5 column carrying '…'; FITS is a 3-cell value that
 * stays complete, OVERFLOWS an 8-cell value that cannot. The pair lets
 * ColumnTest pin the cell-width law (every padded cell measures exactly
 * the column width) and the hint polarity (the cut cell ends with the
 * hint, the complete cell never gains one) against one fixture, while
 * `plain()` carries the unarmed face proving the `''` default is today's
 * hard clip byte-identical.
 */
final class TruncatedColumn
{
    public const WIDTH = 5;

    public const HINT = '…';

    /** 3 cells — fits the column, must never show the hint. */
    public const FITS = 'abc';

    /** 8 cells — overflows the column, must end with the hint when armed. */
    public const OVERFLOWS = 'abcdefgh';

    public static function armed(): Column
    {
        return Column::new('X', self::WIDTH)->withTruncation(self::HINT);
    }

    public static function plain(): Column
    {
        return Column::new('X', self::WIDTH);
    }
}
