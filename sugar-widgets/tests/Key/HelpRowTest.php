<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Key;

use PHPUnit\Framework\TestCase;
use SugarCraft\Widgets\Key\HelpRow;

/**
 * Tests for the {@see HelpRow} value object.
 */
final class HelpRowTest extends TestCase
{
    public function testDefaultConstructor(): void
    {
        $h = new HelpRow();
        $this->assertSame('', $h->key);
        $this->assertSame('', $h->desc);
    }

    public function testConstructorWithKeyAndDesc(): void
    {
        $h = new HelpRow('q', 'quit');
        $this->assertSame('q', $h->key);
        $this->assertSame('quit', $h->desc);
    }

    public function testKeyIsReadonly(): void
    {
        $h = new HelpRow('ctrl+c', 'interrupt');
        $this->assertSame('ctrl+c', $h->key);
    }

    public function testDescIsReadonly(): void
    {
        $h = new HelpRow('q', 'quit application');
        $this->assertSame('quit application', $h->desc);
    }

    public function testImmutability(): void
    {
        $h1 = new HelpRow();
        $h2 = new HelpRow('q', 'quit');
        $this->assertNotSame($h1, $h2);
        $this->assertSame('', $h1->key);
        $this->assertSame('', $h1->desc);
    }
}
