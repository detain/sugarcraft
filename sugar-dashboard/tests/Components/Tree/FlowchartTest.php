<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Tree;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Tree\Flowchart;
use SugarCraft\Dashboard\Components\Tree\FlowchartNode;
use SugarCraft\Dashboard\Components\Tree\FlowchartNodeType;

final class FlowchartTest extends TestCase
{
    public function testNewCreatesDefaultInstance(): void
    {
        $flowchart = Flowchart::new();
        $this->assertInstanceOf(Flowchart::class, $flowchart);
    }

    public function testSetSizeReturnsSizerInterface(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->setSize(65, 18);
        $this->assertInstanceOf(\SugarCraft\Dashboard\Foundation\Sizer::class, $result);
    }

    public function testRenderReturnsNonEmptyString(): void
    {
        $flowchart = Flowchart::new()->setSize(65, 18);
        $rendered = $flowchart->render();
        $this->assertNotEmpty($rendered);
    }

    public function testRenderContainsBorderCharacters(): void
    {
        $flowchart = Flowchart::new()->setSize(65, 18);
        $rendered = $flowchart->render();
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testWithNode(): void
    {
        $flowchart = Flowchart::new();
        $node = FlowchartNode::process('1', 'Start Process');
        $result = $flowchart->withNode($node);
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testAddNode(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->addNode('1', 'Process', FlowchartNodeType::Process);
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithNodes(): void
    {
        $flowchart = Flowchart::new();
        $nodes = [
            '1' => FlowchartNode::process('1', 'Start'),
            '2' => FlowchartNode::decision('2', 'Is Valid?'),
        ];
        $result = $flowchart->withNodes($nodes);
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithConnection(): void
    {
        $flowchart = Flowchart::new();
        $flowchart = $flowchart->addNode('1', 'Start', FlowchartNodeType::StartEnd);
        $flowchart = $flowchart->addNode('2', 'Process', FlowchartNodeType::Process);
        $result = $flowchart->withConnection('1', '2');
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithStartNode(): void
    {
        $flowchart = Flowchart::new();
        $flowchart = $flowchart->addNode('start', 'Start', FlowchartNodeType::StartEnd);
        $result = $flowchart->withStartNode('start');
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithShowArrows(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withShowArrows(false);
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithShowLabels(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withShowLabels(false);
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithFlowDirection(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withFlowDirection('left-right');
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testFlowchartNodeHelpers(): void
    {
        $process = FlowchartNode::process('1', 'Process');
        $this->assertEquals(FlowchartNodeType::Process, $process->type);
        $this->assertEquals('Process', $process->label);

        $decision = FlowchartNode::decision('2', 'Decision?');
        $this->assertEquals(FlowchartNodeType::Decision, $decision->type);

        $startEnd = FlowchartNode::startEnd('3', 'Start');
        $this->assertEquals(FlowchartNodeType::StartEnd, $startEnd->type);

        $inputOutput = FlowchartNode::inputOutput('4', 'Input');
        $this->assertEquals(FlowchartNodeType::InputOutput, $inputOutput->type);
    }

    public function testFlowchartNodeWithNext(): void
    {
        $node = FlowchartNode::process('1', 'Step 1');
        $nodeWithNext = $node->withNext('2');
        $this->assertContains('2', $nodeWithNext->nextIds);
    }

    public function testGetInnerSize(): void
    {
        $flowchart = Flowchart::new()->setSize(65, 18);
        $size = $flowchart->innerSize();
        $this->assertIsArray($size);
        $this->assertCount(2, $size);
        $this->assertEquals(65, $size[0]);
        $this->assertEquals(18, $size[1]);
    }

    public function testSmallDimensionsReturnEmpty(): void
    {
        $flowchart = Flowchart::new()->setSize(10, 5);
        $rendered = $flowchart->render();
        $this->assertSame('', $rendered);
    }

    public function testWithStyle(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withStyle('bold');
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithProcessColor(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withProcessColor(\SugarCraft\Core\Util\Color::hex('#FF0000'));
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithDecisionColor(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withDecisionColor(\SugarCraft\Core\Util\Color::hex('#00FF00'));
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithStartEndColor(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withStartEndColor(\SugarCraft\Core\Util\Color::hex('#0000FF'));
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithIoColor(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withIoColor(\SugarCraft\Core\Util\Color::hex('#FFFF00'));
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    public function testWithArrowColor(): void
    {
        $flowchart = Flowchart::new();
        $result = $flowchart->withArrowColor(\SugarCraft\Core\Util\Color::hex('#FF00FF'));
        $this->assertInstanceOf(Flowchart::class, $result);
    }

    // ─── sugar-dashboard-001: wither survival pins ─────────────────
    //
    // The eight color/style withers used to rebuild via `new self(...)`
    // with only the nine ctor args, silently dropping every non-promoted
    // private slot: accumulated nodes (and their connections), startNodeId,
    // showArrows, showLabels, flowDirection, and the setSize-owned
    // width/height. Control: sibling Network.php where every wither site
    // carries state via `clone $this`. Each pin below loads a distinctive
    // value into EVERY field, withers one thing, and asserts all the other
    // slots survive byte-exact while only the named slot moves.

    /**
     * A flowchart with every private slot at a distinctive non-default value.
     */
    private function loaded(): Flowchart
    {
        return (new Flowchart(
            maxNodes: 7,
            processColor: \SugarCraft\Core\Util\Color::hex('#010203'),
            decisionColor: \SugarCraft\Core\Util\Color::hex('#040506'),
            startEndColor: \SugarCraft\Core\Util\Color::hex('#070809'),
            ioColor: \SugarCraft\Core\Util\Color::hex('#0A0B0C'),
            arrowColor: \SugarCraft\Core\Util\Color::hex('#0D0E0F'),
            textColor: \SugarCraft\Core\Util\Color::hex('#101112'),
            backgroundColor: \SugarCraft\Core\Util\Color::hex('#131415'),
            style: 'double',
        ))
            ->addNode('start', 'Begin', FlowchartNodeType::StartEnd)
            ->addNode('check', 'Is Ready?', FlowchartNodeType::Decision)
            ->addNode('work', 'Do Work', FlowchartNodeType::Process)
            ->withConnection('start', 'check')
            ->withConnection('check', 'work')
            ->withStartNode('check')
            ->withShowArrows(false)
            ->withShowLabels(false)
            ->withFlowDirection('left-right')
            ->setSize(70, 20);
    }

    /**
     * Byte fingerprint of every private slot, via the same reflection idiom
     * as PartitionSegmentTest — these fields have no public readers.
     *
     * @return array<string, string>
     */
    private function stateOf(Flowchart $chart): array
    {
        $state = [];
        foreach ((new \ReflectionClass($chart))->getProperties() as $prop) {
            $state[$prop->getName()] = serialize($prop->getValue($chart));
        }
        return $state;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @param list<string> $moved the slots the wither is allowed to change
     * @param string $wither name for the failure message
     */
    private function assertOnlySlotsMoved(array $before, array $after, array $moved, string $wither): void
    {
        $this->assertSame(array_keys($before), array_keys($after), "$wither sees the same slot roster");
        foreach ($before as $slot => $bytes) {
            if (in_array($slot, $moved, true)) {
                continue;
            }
            $this->assertSame($bytes, $after[$slot], sprintf('%s must preserve $%s byte-exact (sugar-dashboard-001)', $wither, $slot));
        }
    }

    public function testWithProcessColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#AAAAAA');
        $withered = $base->withProcessColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['processColor'], 'withProcessColor');
        $this->assertSame(serialize($next), $after['processColor'], 'the new processColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithDecisionColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#BBBBBB');
        $withered = $base->withDecisionColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['decisionColor'], 'withDecisionColor');
        $this->assertSame(serialize($next), $after['decisionColor'], 'the new decisionColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithStartEndColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#CCCCCC');
        $withered = $base->withStartEndColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['startEndColor'], 'withStartEndColor');
        $this->assertSame(serialize($next), $after['startEndColor'], 'the new startEndColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithIoColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#DDDDDD');
        $withered = $base->withIoColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['ioColor'], 'withIoColor');
        $this->assertSame(serialize($next), $after['ioColor'], 'the new ioColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithArrowColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#EEEEEE');
        $withered = $base->withArrowColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['arrowColor'], 'withArrowColor');
        $this->assertSame(serialize($next), $after['arrowColor'], 'the new arrowColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithTextColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#1A1B1C');
        $withered = $base->withTextColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['textColor'], 'withTextColor');
        $this->assertSame(serialize($next), $after['textColor'], 'the new textColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithBackgroundColorPreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $next = \SugarCraft\Core\Util\Color::hex('#1D1E1F');
        $withered = $base->withBackgroundColor($next);
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['backgroundColor'], 'withBackgroundColor');
        $this->assertSame(serialize($next), $after['backgroundColor'], 'the new backgroundColor lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    public function testWithStylePreservesAllOtherState(): void
    {
        $base = $this->loaded();
        $before = $this->stateOf($base);
        $withered = $base->withStyle('bold');
        $after = $this->stateOf($withered);
        $this->assertOnlySlotsMoved($before, $after, ['style'], 'withStyle');
        $this->assertSame(serialize('bold'), $after['style'], 'the new style lands');
        $this->assertSame($before, $this->stateOf($base), 'the receiver is untouched');
    }

    // ─── sugar-dashboard-230: narrow-width str_repeat floors ───────

    public function testWideDecisionFanOutAtMinimumWidthDoesNotCrash(): void
    {
        // render()'s entry guard bounds the TOTAL width only (>= 20). A
        // decision node fanning out to 8 targets divides the 18-cell chart
        // width to branchWidth = intval(14/8) = 1, so the branch frame's
        // str_repeat('─', $branchWidth - 2) counted -2 and threw ValueError
        // before the max(0,…) floors.
        $chart = Flowchart::new()->addNode('d', 'Branch?', FlowchartNodeType::Decision);
        for ($i = 0; $i < 8; $i++) {
            $chart = $chart->withConnection('d', 't' . $i);
        }
        $chart = $chart->setSize(20, 8);

        $rendered = $chart->render();

        $this->assertNotEmpty($rendered);
        $this->assertStringContainsString('┌┐│Y│└┘', $rendered, 'a zero-width branch frame floors at the empty box');
        foreach (explode("\n", $rendered) as $line) {
            $this->assertSame(20, mb_strlen($line), 'every rendered line stays exactly 20 cells at the minimum width');
        }
    }

    public function testMinimumWidthRenderIsByteStableAcrossColorWithers(): void
    {
        // The floors must not shift a single byte at the smallest legal size:
        // withering a color (a slot render never reads) leaves the frame
        // identical, which the rebuild withers could not claim.
        $chart = $this->loaded()->setSize(20, 8);
        $this->assertSame($chart->render(), $chart->withProcessColor(\SugarCraft\Core\Util\Color::hex('#ABCDEF'))->render());
    }
}