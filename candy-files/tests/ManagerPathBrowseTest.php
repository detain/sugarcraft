<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Files\ConfirmState;
use SugarCraft\Files\Manager;
use PHPUnit\Framework\TestCase;

/**
 * D27 (UPSTREAM-PLAN ruling A, converged leg): the `Ctrl+O` Open prompt's
 * browse half rides the sugar-forms FilePicker widget instead of a second
 * hand-rolled browse mode. These pins exercise the REAL widget (consumer
 * evidence, not a double of its own suite): arming, file selection,
 * directory-under-browse via Escape, descend-then-escape, and the two
 * negative doors (idle Tab still swaps panes; Tab never hijacks the other
 * prompts).
 */
final class ManagerPathBrowseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candyfiles-d27browse-' . getmypid() . '+' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700);
        mkdir($this->dir . '/gamma', 0700);
        file_put_contents($this->dir . '/a.txt', 'aa');
        file_put_contents($this->dir . '/b.txt', 'bbb');
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    private function start(): Manager
    {
        return Manager::start($this->dir, $this->dir);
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

    public function testTabInsideTheOpenPromptArmsTheFilePicker(): void
    {
        $m = $this->armOpen($this->start());
        $b = $this->key($m, KeyType::Tab);
        self::assertSame(ConfirmState::PathBrowse, $b->confirm);
        self::assertNotNull($b->picker);
        self::assertSame($this->dir, $b->picker->cwd);
        self::assertStringContainsString('browsing', $b->status);
    }

    public function testEnterOnAFilePicksItsPathIntoTheOpenLine(): void
    {
        // directoryFirst: gamma/ is row 0, a.txt row 1.
        $b = $this->key($this->armOpen($this->start()), KeyType::Tab);
        $b = $this->key($b, KeyType::Down);
        $done = $this->key($b, KeyType::Enter);
        self::assertSame(ConfirmState::PathPrompt, $done->confirm);
        self::assertNull($done->picker);
        self::assertSame($this->dir . '/a.txt', $done->inputBuffer);
    }

    public function testEscapeTakesTheViewedDirectoryNotTheHighlightedRow(): void
    {
        $b = $this->key($this->armOpen($this->start()), KeyType::Tab);
        $b = $this->key($b, KeyType::Down); // cursor onto gamma/ — view unchanged
        $out = $this->key($b, KeyType::Escape);
        self::assertSame(ConfirmState::PathPrompt, $out->confirm);
        // The shipped browse law: Escape lands the VIEWED directory (what
        // is currently listed), not the highlighted row — to pick gamma
        // you descend into it first (Enter), then Escape. Pinned by
        // testDescendIntoDirectoryThenEscapeLandsIt.
        self::assertSame($this->dir, $out->inputBuffer);
    }

    public function testDescendIntoDirectoryThenEscapeLandsIt(): void
    {
        $b = $this->key($this->armOpen($this->start()), KeyType::Tab);
        $b = $this->key($b, KeyType::Enter); // dirAllowed off: Enter on gamma DESCENDS
        self::assertSame(ConfirmState::PathBrowse, $b->confirm);
        self::assertSame($this->dir . '/gamma', $b->picker?->cwd);
        $out = $this->key($b, KeyType::Escape);
        self::assertSame($this->dir . '/gamma', $out->inputBuffer);
    }

    public function testASelectedPathCommitsThroughTheExistingPathDoor(): void
    {
        // The convergence is honest only if the picked path behaves like a
        // typed one: Enter commits via performPathOpen (a file is refused,
        // the pane stays put; a directory opens it).
        $m = $this->start();
        $b = $this->key($this->armOpen($m), KeyType::Tab);
        $b = $this->key($b, KeyType::Enter); // descend into gamma/
        $typed = $this->key($b, KeyType::Escape); // lands gamma on the Open line
        $committed = $this->key($typed, KeyType::Enter);
        self::assertSame(ConfirmState::None, $committed->confirm);
        self::assertSame($this->dir . '/gamma', $committed->activePane()->cwd);
    }

    public function testIdleTabStillSwapsPanesAndNeverArmsBrowse(): void
    {
        $swapped = $this->key($this->start(), KeyType::Tab);
        self::assertSame(ConfirmState::None, $swapped->confirm);
        self::assertNull($swapped->picker);
    }

    public function testTabDoesNotHijackTheMkdirPrompt(): void
    {
        $mkdir = $this->start()->update(new KeyMsg(KeyType::Char, 'N'))[0];
        self::assertSame(ConfirmState::MkdirPrompt, $mkdir->confirm);
        $still = $this->key($mkdir, KeyType::Tab);
        self::assertSame(ConfirmState::MkdirPrompt, $still->confirm);
        self::assertNull($still->picker);
    }

    public function testBrowseFrameIsThePickerNotTheDualPane(): void
    {
        $b = $this->key($this->armOpen($this->start()), KeyType::Tab);
        $frame = $b->view();
        self::assertStringContainsString('a.txt', $frame);
        self::assertStringContainsString('browsing', $frame);
    }
}
