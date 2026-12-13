<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Interactive;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Interactive\InteractiveChart;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;

final class InteractiveChartTest extends TestCase
{
    /** A stand-in chart: the model only ever needs view(): string. */
    private static function probe(): object
    {
        return new class {
            public function view(): string
            {
                return 'BODY';
            }
        };
    }

    private static function key(KeyType $type): KeyMsg
    {
        return new KeyMsg($type);
    }

    public function testItIsAModelContractCitizen(): void
    {
        $model = InteractiveChart::new(self::probe(), 3);

        $this->assertInstanceOf(Model::class, $model);
        $this->assertNull($model->init());
        $this->assertNull($model->subscriptions());
    }

    public function testTheArrowKeysMoveTheCursorImmutably(): void
    {
        $model = InteractiveChart::new(self::probe(), 3, cursor: 1);

        [$left, $cmd] = $model->update(self::key(KeyType::Left));
        $this->assertNull($cmd);
        $this->assertNotSame($model, $left);
        $this->assertSame(0, $left->cursor);
        $this->assertSame(1, $model->cursor, 'the original never mutates');

        [$right, ] = $model->update(self::key(KeyType::Right));
        $this->assertSame(2, $right->cursor);

        [$home, ] = $model->update(self::key(KeyType::Home));
        $this->assertSame(0, $home->cursor);

        [$end, ] = $model->update(self::key(KeyType::End));
        $this->assertSame(2, $end->cursor);
    }

    public function testTheCursorIsClampedAtBothEnds(): void
    {
        $model = InteractiveChart::new(self::probe(), 3);

        [$atFloor, ] = $model->update(self::key(KeyType::Left));
        $this->assertSame(0, $atFloor->cursor, 'walking left off the front parks at 0');

        $last = InteractiveChart::new(self::probe(), 3, cursor: 2);
        [$atCeil, ] = $last->update(self::key(KeyType::Right));
        $this->assertSame(2, $atCeil->cursor, 'walking right off the end parks at count - 1');
    }

    public function testUnconsumedMessagesPassThroughWithIdentity(): void
    {
        $model = InteractiveChart::new(self::probe(), 3, cursor: 1);

        [$same, $cmd] = $model->update(self::key(KeyType::Up));
        $this->assertSame($model, $same, 'handled keys build new instances; unhandled ride through');
        $this->assertNull($cmd);

        [$sameToo, ] = $model->update(new class implements Msg {});
        $this->assertSame($model, $sameToo, 'non-key messages are never consumed');
    }

    public function testEdgesAreNormalisedNotThrown(): void
    {
        $over = InteractiveChart::new(self::probe(), 3, cursor: 99);
        $this->assertSame(2, $over->cursor);

        $under = InteractiveChart::new(self::probe(), 3, cursor: -5);
        $this->assertSame(0, $under->cursor);

        $negativeCount = InteractiveChart::new(self::probe(), -2);
        $this->assertSame(0, $negativeCount->count);

        // Moving an empty model stays legal and stays at 0.
        [$still, ] = $negativeCount->update(self::key(KeyType::Right));
        $this->assertSame(0, $still->cursor);
    }

    public function testTheViewIsTheWrappedChartPlusTheSelectionRow(): void
    {
        $model = InteractiveChart::new(self::probe(), 3, cursor: 2);

        $this->assertSame("BODY\n· · ▶", $model->view());
    }

    public function testLabelsPrefixTheSelectionRowWhenSupplied(): void
    {
        $model = InteractiveChart::new(self::probe(), 3, ['a', 'b', 'c'], 2);
        $this->assertSame("BODY\nc · · ▶", $model->view());

        // A short label list falls back to the positional index, never a crash.
        $short = InteractiveChart::new(self::probe(), 3, ['only'], 2);
        $this->assertSame("BODY\n#2 · · ▶", $short->view());
    }

    public function testAnEmptyModelStillRendersTheChartBodyWithABlankRow(): void
    {
        $model = InteractiveChart::new(self::probe(), 0);

        $this->assertSame("BODY\n", $model->view());
    }

    public function testTheDotRowTracksTheCursorAfterMoves(): void
    {
        $model = InteractiveChart::new(self::probe(), 3);

        [$moved, ] = $model->update(self::key(KeyType::Right));

        $this->assertSame("BODY\n· ▶ ·", $moved->view());
    }
}
