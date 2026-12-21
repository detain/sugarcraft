<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\SlavePty;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Tests\Support\PtyCapability;

/**
 * M21/m17 (round lib-fixes-1103): spawn geometry must never restamp a
 * default window over a size the caller already chose. The contract
 * declares `?int = null` (keep-current), and PosixSlavePty honours it.
 * (Moved here from the deleted `Pty` facade's own geometry test.)
 */
final class SlaveSpawnGeometryTest extends TestCase
{
    public function testContractTeachesKeepCurrentGeometry(): void
    {
        $params = (new \ReflectionMethod(SlavePty::class, 'spawn'))->getParameters();

        $cols = $params[2];
        $rows = $params[3];

        $this->assertTrue($cols->getType()?->allowsNull(), 'SlavePty::spawn $cols must be nullable');
        $this->assertNull($cols->getDefaultValue(), 'SlavePty::spawn $cols must default to null (keep current)');
        $this->assertTrue($rows->getType()?->allowsNull(), 'SlavePty::spawn $rows must be nullable');
        $this->assertNull($rows->getDefaultValue(), 'SlavePty::spawn $rows must default to null (keep current)');
    }

    public function testContractTeachesCwdDefaultNull(): void
    {
        $params = (new \ReflectionMethod(SlavePty::class, 'spawn'))->getParameters();

        $this->assertCount(6, $params, 'SlavePty::spawn must teach a $cwd parameter (sp-S16)');
        $cwd = $params[5];
        $this->assertSame('cwd', $cwd->getName());
        $this->assertTrue($cwd->getType()?->allowsNull(), 'SlavePty::spawn $cwd must be nullable');
        $this->assertNull($cwd->getDefaultValue(), 'SlavePty::spawn $cwd must default to null (inherit the parent cwd)');
    }

    public function testSlaveSpawnKeepsOpenGeometryWhenGeometryOmitted(): void
    {
        if (!PtyCapability::ptySyscallsUsable()) {
            $this->markTestSkipped('Requires usable FFI PTY syscalls.');
        }

        $pair = (new PosixPtySystem())->open(cols: 132, rows: 43);
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'exec sleep 30']);
            try {
                $size = $pty->size();
                $this->assertSame(132, $size['cols'], 'omitted geometry must keep the open() width');
                $this->assertSame(43, $size['rows'], 'omitted geometry must keep the open() height');
            } finally {
                $child->kill(\SugarCraft\Pty\Contract\Child::SIGKILL);
                $child->wait();
            }
        } finally {
            $pty->close();
        }
    }

    public function testSlaveSpawnPartialGeometryKeepsTheOtherDimension(): void
    {
        if (!PtyCapability::ptySyscallsUsable()) {
            $this->markTestSkipped('Requires usable FFI PTY syscalls.');
        }

        $pair = (new PosixPtySystem())->open(cols: 120, rows: 50);
        $pty = $pair->master();
        try {
            $child = $pair->slave()->spawn(['/bin/sh', '-c', 'exec sleep 30'], cols: 90);
            try {
                $size = $pty->size();
                $this->assertSame(90, $size['cols']);
                $this->assertSame(50, $size['rows'], 'rows must ride through untouched');
            } finally {
                $child->kill(\SugarCraft\Pty\Contract\Child::SIGKILL);
                $child->wait();
            }
        } finally {
            $pty->close();
        }
    }
}
