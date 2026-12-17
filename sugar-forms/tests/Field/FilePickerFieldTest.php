<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Field;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\FilePicker;
use PHPUnit\Framework\TestCase;

final class FilePickerFieldTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'candyprompt-fp-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        file_put_contents($this->root . '/a.txt', 'a');
        file_put_contents($this->root . '/b.txt', 'b');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') as $f) {
            if (is_file($f)) unlink($f);
        }
        rmdir($this->root);
    }

    public function testKeyAndInitialValue(): void
    {
        $f = FilePicker::new('file', $this->root);
        $this->assertSame('file', $f->key());
        $this->assertNull($f->value());
    }

    public function testEnterSelectsFile(): void
    {
        [$f, ] = FilePicker::new('file', $this->root)->focus();
        [$f, ] = $f->update(new KeyMsg(KeyType::Enter));
        $this->assertSame(rtrim($this->root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'a.txt', $f->value());
    }

    public function testConsumesEnterAndBackspaceWhenFocused(): void
    {
        [$f, ] = FilePicker::new('file', $this->root)->focus();
        $this->assertTrue($f->consumes(new KeyMsg(KeyType::Enter)));
        $this->assertTrue($f->consumes(new KeyMsg(KeyType::Backspace)));
        $this->assertFalse($f->consumes(new KeyMsg(KeyType::Char, 'a')));
    }

    public function testDoesNotConsumeWhenUnfocused(): void
    {
        $f = FilePicker::new('file', $this->root);
        $this->assertFalse($f->consumes(new KeyMsg(KeyType::Enter)));
    }

    public function testTitleInView(): void
    {
        $f = FilePicker::new('file', $this->root)->withTitle('Choose a file');
        $this->assertStringContainsString('Choose a file', $f->view());
    }

    public function testAllowedExtensionsForwarded(): void
    {
        $f = FilePicker::new('file', $this->root)->withAllowedExtensions(['md']);
        // Only .md files would be visible — we put none, so list is empty.
        $this->assertSame([], $f->picker->entries);
    }

    public function testMaxEntriesReachesWidgetWalk(): void
    {
        $f = FilePicker::new('file', $this->root);
        $g = $f->withMaxEntries(1);
        // Round-trip: the cap lands on the widget and binds its walk —
        // two files in the directory, one kept in scan order, the other
        // counted as truncated rather than stat-ed.
        $this->assertSame(1, $g->picker->maxEntries);
        $this->assertCount(1, $g->picker->entries);
        $this->assertSame(1, $g->picker->truncated);
        // The proxy returns a new instance; the original keeps the widget
        // default (FilePicker::DEFAULT_MAX_ENTRIES).
        $this->assertNotSame($f, $g);
        $this->assertSame(512, $f->picker->maxEntries);
    }

    public function testMaxEntriesZeroMeansUnbounded(): void
    {
        // 0 is the documented escape hatch, forwarded unchanged.
        $f = FilePicker::new('file', $this->root)->withMaxEntries(0);
        $this->assertSame(0, $f->picker->maxEntries);
        $this->assertCount(2, $f->picker->entries);
        $this->assertSame(0, $f->picker->truncated);
    }

    public function testMaxEntriesNegativeRejectedByUnderlyingWidget(): void
    {
        // The proxy adds no coercion of its own: a negative cap is refused
        // by src/FilePicker/FilePicker.php::withMaxEntries() before any
        // new instance is built, and the exception surfaces unchanged.
        $this->expectException(\InvalidArgumentException::class);
        FilePicker::new('file', $this->root)->withMaxEntries(-1);
    }
}
