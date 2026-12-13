<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Files\ConfirmState;
use SugarCraft\Files\Manager;
use PHPUnit\Framework\TestCase;

/**
 * D27 (WAVE2, UPSTREAM-PLAN.md :898 dual-pane browse): on a terminal at or
 * above Manager::DUAL_BROWSE_MIN_COLS the Ctrl+O browse overlay hosts BOTH
 * panes — the left side is the active pane's directory (focused), the right
 * side is the inactive pane's, unfocused until Tab flips them. These pins
 * exercise the REAL sugar-forms widget through the Manager (consumer
 * evidence): both-side arming, the Tab focus flip, right-side selection,
 * focused-side Escape, the unfocused-side no-op, the tiled frame, and the
 * narrow-terminal fallback that keeps the chain-72 single-side shape.
 */
final class ManagerDualBrowseTest extends TestCase
{
    private string $left;
    private string $right;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/candyfiles-d27dual-' . getmypid() . '+' . bin2hex(random_bytes(4));
        $this->left = $base . '/l';
        $this->right = $base . '/r';
        mkdir($this->left, 0700, true);
        mkdir($this->right, 0700, true);
        mkdir($this->left . '/gamma', 0700);
        file_put_contents($this->left . '/a.txt', 'aa');
        file_put_contents($this->left . '/b.txt', 'bbb');
        file_put_contents($this->right . '/m.txt', 'mm');
        file_put_contents($this->right . '/z.txt', 'zzz');
    }

    protected function tearDown(): void
    {
        foreach ([$this->left, $this->right] as $dir) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        }
        @rmdir(dirname($this->left));
    }

    /** Wide terminal: the dual shape is defined by the frame size, not by the mode. */
    private function startSized(int $cols = 120, int $rows = 40): Manager
    {
        return Manager::start($this->left, $this->right)
            ->update(new WindowSizeMsg($cols, $rows))[0];
    }

    /** Chain-72 shape: never sized (termCols=0), the single-side fallback. */
    private function startBare(): Manager
    {
        return Manager::start($this->left, $this->right);
    }

    private function key(Manager $m, KeyType $type, string $rune = ''): Manager
    {
        [$next] = $m->update(new KeyMsg($type, $rune));
        return $next;
    }

    private function armOpen(Manager $m): Manager
    {
        $armed = $m->update(new KeyMsg(KeyType::Char, 'o', ctrl: true))[0];
        self::assertSame(ConfirmState::PathPrompt, $armed->confirm);
        return $armed;
    }

    public function testWideArmSeedsTheSecondBrowseSideAtTheInactivePane(): void
    {
        $b = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        self::assertSame(ConfirmState::PathBrowse, $b->confirm);
        self::assertNotNull($b->picker);
        self::assertNotNull($b->pickerB, 'a wide terminal must host both browse sides');
        self::assertSame($this->left, $b->picker->cwd);
        self::assertSame($this->right, $b->pickerB->cwd);
        self::assertTrue($b->picker->focused);
        self::assertFalse($b->pickerB->focused);
    }

    public function testNarrowArmKeepsTheChain72SingleSideShape(): void
    {
        $b = $this->key($this->armOpen($this->startBare()), KeyType::Tab);
        self::assertSame(ConfirmState::PathBrowse, $b->confirm);
        self::assertNotNull($b->picker);
        self::assertNull($b->pickerB, 'below DUAL_BROWSE_MIN_COLS the second side must not exist');
        self::assertStringNotContainsString(' | ', $b->view());
    }

    public function testTabInsideDualBrowseFlipsTheFocusedSideAndBack(): void
    {
        $b = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        $t = $this->key($b, KeyType::Tab);
        self::assertSame(ConfirmState::PathBrowse, $t->confirm);
        self::assertFalse($t->picker->focused);
        self::assertTrue($t->pickerB?->focused);
        self::assertStringContainsString('browsing', $t->status);
        $back = $this->key($t, KeyType::Tab);
        self::assertTrue($back->picker->focused);
        self::assertFalse($back->pickerB?->focused);
    }

    public function testRightSideSelectionCommitsTheRightPanePath(): void
    {
        $b = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        $b = $this->key($b, KeyType::Tab); // focus the right side
        $b = $this->key($b, KeyType::Down); // m.txt row 0 -> z.txt row 1
        $done = $this->key($b, KeyType::Enter);
        self::assertSame(ConfirmState::PathPrompt, $done->confirm);
        self::assertNull($done->picker);
        self::assertNull($done->pickerB, 'both browse sides drop together on commit');
        self::assertSame($this->right . '/z.txt', $done->inputBuffer);
    }

    public function testEscapeAfterToggleLandsTheFocusedRightSide(): void
    {
        $b = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        $b = $this->key($b, KeyType::Tab);
        $out = $this->key($b, KeyType::Escape);
        self::assertSame(ConfirmState::PathPrompt, $out->confirm);
        self::assertSame($this->right, $out->inputBuffer);
    }

    public function testKeysBeforeToggleNeverMoveTheRightSide(): void
    {
        $b = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        $b = $this->key($b, KeyType::Down);
        $b = $this->key($b, KeyType::Down);
        // directoryFirst, name order: gamma/ row 0, a.txt row 1, b.txt row 2.
        self::assertSame($this->left . '/b.txt', $b->picker?->highlightedPath());
        // The unfocused side is a total no-op for keys (widget focused guard):
        self::assertSame($this->right . '/m.txt', $b->pickerB?->highlightedPath());
    }

    public function testDualFrameTilesBothListingsBehindTheDivider(): void
    {
        $frame = $this->key($this->armOpen($this->startSized()), KeyType::Tab)->view();
        self::assertStringContainsString(' | ', $frame, 'both sides ride one tiled frame');
        self::assertStringContainsString('a.txt', $frame);
        self::assertStringContainsString('z.txt', $frame);
        foreach (explode("\n", $frame) as $line) {
            self::assertLessThanOrEqual(120, Width::of($line),
                'the belt must never be the reason a line wraps');
        }
    }

    public function testSingleModeTabInsideBrowseIsBehaviourEquivalent(): void
    {
        $b = $this->key($this->armOpen($this->startBare()), KeyType::Tab);
        $t = $this->key($b, KeyType::Tab);
        self::assertSame(ConfirmState::PathBrowse, $t->confirm);
        self::assertNull($t->pickerB);
        self::assertSame($this->left, $t->picker?->cwd);
        self::assertSame($this->left . '/gamma', $t->picker?->highlightedPath());
    }

    /**
     * D27 FIX (MINOR-1, REV-1 §6): arm wide, flip focus to the right side,
     * then SHRINK below the dual threshold. The frame falls back to the
     * single LEFT side — the state machine must agree: focus returns to the
     * visible side, a further Tab cannot flip to the invisible one, and
     * Enter acts on the LEFT listing (descending into gamma/) instead of
     * committing a path out of the hidden right pane.
     */
    public function testMidBrowseShrinkKeepsFocusOnTheVisibleSide(): void
    {
        $m = $this->key($this->armOpen($this->startSized()), KeyType::Tab);
        $m = $this->key($m, KeyType::Tab);
        self::assertTrue($m->pickerB?->focused ?? false, 'wide flip focuses the right side');
        [$m] = $m->update(new WindowSizeMsg(40, 20));
        self::assertTrue($m->picker?->focused ?? false, 'MINOR-1: shrink must return focus to the visible left side');
        self::assertFalse($m->pickerB?->focused ?? false, 'the right side goes unfocused with the frame');
        $m = $this->key($m, KeyType::Tab);
        self::assertTrue($m->picker?->focused ?? false, 'narrow Tab must not flip to an invisible side');
        self::assertFalse($m->pickerB?->focused ?? false);
        $done = $this->key($m, KeyType::Enter);
        self::assertSame(ConfirmState::PathBrowse, $done->confirm,
            'Enter belongs to the visible left side: it descends, never commits the hidden right pane');
        self::assertSame($this->left . '/gamma', $done->picker?->cwd);
    }
}
