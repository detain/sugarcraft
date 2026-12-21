<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Contract;

use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Contract\Process;
use SugarCraft\Pty\Contract\PtyPair;
use SugarCraft\Pty\Contract\PtySystem;
use SugarCraft\Pty\Contract\Pump;
use SugarCraft\Pty\Contract\SlavePty;
use SugarCraft\Pty\Contract\Termios;
use SugarCraft\Pty\Capability;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\PosixTermios;
use SugarCraft\Pty\Windows\ConPtyChild;
use SugarCraft\Pty\Windows\ConPtyMasterPty;
use SugarCraft\Pty\Windows\ConPtyPair;
use SugarCraft\Pty\Windows\ConPtySlavePty;
use SugarCraft\Pty\Windows\ConPtySystem;
use PHPUnit\Framework\TestCase;

final class InterfacesTest extends TestCase
{
    /**
     * @dataProvider interfaceProvider
     * @phpstan-template T
     * @phpstan-param class-string<T> $fqcn
     */
    public function testInterfaceAutoloads(string $fqcn): void
    {
        $this->assertTrue(
            \interface_exists($fqcn),
            "Interface {$fqcn} must be autoloadable",
        );
    }

    /**
     * @dataProvider interfaceProvider
     * @param class-string $fqcn
     */
    public function testNoMethodsAreStatic(string $fqcn): void
    {
        $reflection = new \ReflectionClass($fqcn);
        foreach ($reflection->getMethods() as $method) {
            $this->assertFalse(
                $method->isStatic(),
                "Method {$fqcn}::{$method->getName()} must not be static",
            );
        }
    }

    /**
     * @dataProvider interfaceProvider
     * @param class-string $fqcn
     */
    public function testAllMethodsHaveReturnType(string $fqcn): void
    {
        $reflection = new \ReflectionClass($fqcn);
        foreach ($reflection->getMethods() as $method) {
            $this->assertTrue(
                $method->hasReturnType(),
                "Method {$fqcn}::{$method->getName()} must have a return type",
            );
        }
    }

    /**
     * @dataProvider interfaceProvider
     * @param class-string $fqcn
     */
    public function testAllMethodsArePublic(string $fqcn): void
    {
        $reflection = new \ReflectionClass($fqcn);
        foreach ($reflection->getMethods() as $method) {
            $this->assertTrue(
                $method->isPublic(),
                "Method {$fqcn}::{$method->getName()} must be public",
            );
        }
    }

    /**
     * @dataProvider interfaceProvider
     * @param class-string $fqcn
     */
    public function testDocCommentCitesUpstream(string $fqcn): void
    {
        $reflection = new \ReflectionClass($fqcn);
        $doc = $reflection->getDocComment();
        $this->assertNotFalse($doc, "{$fqcn} must have a doc-comment");
        $this->assertMatchesRegularExpression(
            '/@(see|mirrors)\\s+(creack|portable-pty|charmbracelet)/i',
            $doc,
            "{$fqcn} doc-comment must cite an upstream library",
        );
    }

    /**
     * @return iterable<string, array{class-string}>
     */
    public static function interfaceProvider(): iterable
    {
        yield 'PtySystem' => [PtySystem::class];
        yield 'PtyPair' => [PtyPair::class];
        yield 'MasterPty' => [MasterPty::class];
        yield 'SlavePty' => [SlavePty::class];
        yield 'Child' => [Child::class];
        yield 'Process' => [Process::class];
        yield 'Termios' => [Termios::class];
        yield 'Pump' => [Pump::class];
    }

    public function testPtySystemHasExpectedMethods(): void
    {
        $methods = self::methodNames(PtySystem::class);
        $this->assertContains('open', $methods);
        $this->assertContains('capabilities', $methods);
        // sp-S11: supports() is on the two shipped backends, NOT on this
        // contract. An interface method is required, and the contract has
        // in-tree stub implementers (sugar-pty's PtyLimiter fakes,
        // sugar-ssh-server's transport fakes, candy-code's PtyBackend test
        // double) that a new abstract method would fatal — widening here is
        // a break for implementers, not an addition. Pin the absence so it
        // stays a deliberate, fleet-side decision.
        $this->assertNotContains('supports', $methods);
    }

    /**
     * sp-S11 set-equality pin: `Capability` IS the alphabet the two shipped
     * maps emit — no emitted key without a case, no case no map emits. A
     * future capabilities() key that lands without a case (or a case invented
     * for a key nobody answers) goes red here, not in a consumer's `??`.
     */
    public function testCapabilityEnumIsTheEmittedAlphabet(): void
    {
        $emitted = \array_values(\array_unique(\array_merge(
            \array_keys((new PosixPtySystem())->capabilities()),
            \array_keys((new ConPtySystem())->capabilities()),
        )));
        \sort($emitted);

        $cases = \array_map(
            static fn (Capability $cap): string => $cap->value,
            Capability::cases(),
        );
        \sort($cases);

        $this->assertSame(
            $emitted,
            $cases,
            'Capability must cover every key capabilities() emits, and no key it does not emit',
        );
    }

    /**
     * sp-S11: the controllingTerminal asymmetry that produced the LANE-CC
     * Windows red is now the library's answer, not the caller's guess. POSIX
     * says true because its map omits the key and the fallback states the
     * historical true; ConPTY says false because its map says so. Both routes
     * agree — the backend's own supports(), and the contract-typed
     * Capability::ask() a consumer holding a PtySystem must use.
     */
    public function testControllingTerminalAnswersDifferPerBackend(): void
    {
        $posix = new PosixPtySystem();
        $conpty = new ConPtySystem();

        $this->assertTrue($posix->supports(Capability::ControllingTerminal));
        $this->assertFalse($conpty->supports(Capability::ControllingTerminal));

        $this->assertTrue(Capability::ControllingTerminal->ask($posix));
        $this->assertFalse(Capability::ControllingTerminal->ask($conpty));

        // The differ comes from two different mechanisms, and the raw view
        // must stay exactly as BC requires: POSIX still omits the key,
        // ConPTY still states it false.
        $this->assertArrayNotHasKey('controllingTerminal', $posix->capabilities());
        $this->assertFalse($conpty->capabilities()['controllingTerminal']);

        // The merge is array_key_exists, NOT `??`: a present `false` is an
        // answer, and only an absent key falls back.
        $this->assertFalse(Capability::ControllingTerminal->readFrom(['controllingTerminal' => false]));
        $this->assertTrue(Capability::ControllingTerminal->readFrom([]));
    }

    /**
     * sp-S11: supports() is real public surface on both backends, with the
     * signature the alphabet implies — Capability in, bool out.
     */
    public function testBothBackendsDeclareSupportsWithTheAlphabetSignature(): void
    {
        foreach ([PosixPtySystem::class, ConPtySystem::class] as $backend) {
            $method = (new \ReflectionClass($backend))->getMethod('supports');

            $this->assertTrue($method->isPublic(), $backend . '::supports() must be public');
            $this->assertSame('bool', (string) $method->getReturnType());

            $params = $method->getParameters();
            $this->assertCount(1, $params);
            $this->assertSame(Capability::class, (string) $params[0]->getType());
        }
    }

    public function testPtyPairHasExpectedMethods(): void
    {
        $methods = self::methodNames(PtyPair::class);
        $this->assertContains('master', $methods);
        $this->assertContains('slave', $methods);
    }

    public function testMasterPtyHasExpectedMethods(): void
    {
        $methods = self::methodNames(MasterPty::class);
        $this->assertContains('read', $methods);
        $this->assertContains('write', $methods);
        $this->assertContains('resize', $methods);
        $this->assertContains('size', $methods);
        $this->assertContains('stream', $methods);
        $this->assertContains('setBlocking', $methods);
        $this->assertContains('close', $methods);
    }

    /**
     * MasterPty never had kill() — its three signal constants were a dead
     * third copy of the Child/Process family, declaring a relationship to
     * signalling that the contract cannot act on. They are gone; pin the
     * absence (and that the widening did not accidentally re-declare them
     * anywhere on the master side).
     */
    public function testMasterPtyCarriesNoSignalSurface(): void
    {
        $consts = \array_map(
            static fn (\ReflectionClassConstant $c): string => $c->getName(),
            (new \ReflectionClass(MasterPty::class))->getReflectionConstants(),
        );
        $this->assertSame([], $consts, 'MasterPty must declare no constants: ' . \implode(',', $consts));
    }

    /**
     * PTY-11: Process extends Child — a Process IS-A Child, constants and
     * lifecycle included, so `instanceof Child` finally answers true for
     * non-PTY children and callers stop needing the union dance.
     */
    public function testProcessExtendsChild(): void
    {
        $this->assertTrue(
            (new \ReflectionClass(Process::class))->implementsInterface(Child::class),
            'Process must extend Child so instanceof Child answers true',
        );
        $this->assertSame(15, Process::SIGTERM, 'the shared constants are inherited, not redeclared');
        $this->assertSame(2, Process::SIGINT);
        $this->assertSame(9, Process::SIGKILL);
    }

    public function testSlavePtyHasExpectedMethods(): void
    {
        $methods = self::methodNames(SlavePty::class);
        $this->assertContains('path', $methods);
        $this->assertContains('spawn', $methods);
    }

    public function testChildHasExpectedMethods(): void
    {
        $methods = self::methodNames(Child::class);
        $this->assertContains('pid', $methods);
        $this->assertContains('exited', $methods);
        $this->assertContains('wait', $methods);
        $this->assertContains('exitCode', $methods);
        $this->assertContains('kill', $methods);
    }

    public function testChildHasSignalConstants(): void
    {
        $this->assertSame(15, Child::SIGTERM);
        $this->assertSame(9, Child::SIGKILL);
        $this->assertSame(2, Child::SIGINT);
    }

    public function testProcessHasExpectedMethods(): void
    {
        $methods = self::methodNames(Process::class);
        $this->assertContains('pid', $methods);
        $this->assertContains('exited', $methods);
        $this->assertContains('wait', $methods);
        $this->assertContains('exitCode', $methods);
        $this->assertContains('kill', $methods);
        $this->assertContains('stdoutBytes', $methods);
        $this->assertContains('stderrBytes', $methods);
    }

    public function testProcessHasSignalConstants(): void
    {
        $this->assertSame(15, Process::SIGTERM);
        $this->assertSame(9, Process::SIGKILL);
        $this->assertSame(2, Process::SIGINT);
    }

    public function testTermiosHasExpectedMethods(): void
    {
        $methods = self::methodNames(Termios::class);
        $this->assertContains('current', $methods);
        $this->assertContains('makeRaw', $methods);
        $this->assertContains('apply', $methods);
        $this->assertContains('restore', $methods);
        $this->assertContains('isAtty', $methods);
    }

    public function testTermiosHasTcsanowConstant(): void
    {
        $this->assertSame(0, Termios::TCSANOW);
    }

    public function testTermiosDeclaresTheRealTrio(): void
    {
        // PTY-12: the contract itself must name every action apply()
        // accepts — drain and flush included — so a contract-typed
        // caller can express them without touching an implementation.
        $constants = (new \ReflectionClass(Termios::class))->getConstants();
        $this->assertArrayHasKey('TCSADRAIN', $constants);
        $this->assertArrayHasKey('TCSAFLUSH', $constants);
        $this->assertSame(1, Termios::TCSADRAIN);
        $this->assertSame(2, Termios::TCSAFLUSH);
    }

    public function testPosixTermiosInheritsTheTrioWithoutRedeclaringIt(): void
    {
        foreach (['TCSANOW', 'TCSADRAIN', 'TCSAFLUSH'] as $name) {
            $const = (new \ReflectionClass(PosixTermios::class))->getReflectionConstant($name);
            $this->assertNotFalse($const, $name . ' must resolve on PosixTermios');
            $this->assertSame(
                Termios::class,
                (string) $const->getDeclaringClass()?->getName(),
                $name . ' must be declared once — on the contract'
            );
        }
    }

    public function testPumpHasExpectedMethods(): void
    {
        $methods = self::methodNames(Pump::class);
        $this->assertContains('run', $methods);
    }

    public function testConPtyAdaptersImplementTheContracts(): void
    {
        // The Windows namespace is a pure adapter layer over the primitives —
        // each class must satisfy the SAME contract its POSIX sibling does, so
        // factory-resolved call sites type-check identically on both backends.
        $contractFor = [
            ConPtySystem::class => PtySystem::class,
            ConPtyPair::class => PtyPair::class,
            ConPtyMasterPty::class => MasterPty::class,
            ConPtySlavePty::class => SlavePty::class,
            ConPtyChild::class => Child::class,
        ];

        foreach ($contractFor as $adapter => $contract) {
            $this->assertTrue(
                \is_subclass_of($adapter, $contract),
                'ConPTY adapter ' . $adapter . ' must implement ' . $contract,
            );
        }

        $this->assertSame(
            ['conpty', 'controllingTerminal', 'signals', 'fd'],
            \array_keys((new ConPtySystem())->capabilities()),
        );
    }

    /**
     * sp-S23 docblock-drift pin: resize()/size() must stay
     * backend-neutral. The retired resize() summary ("Send TIOCSWINSZ
     * to resize the slave's terminal") claimed a POSIX mechanism for
     * every master, which the ConPTY leg never honours; the neutral
     * posture, the ConPTY cache-only note and the per-platform
     * geometry windows (ConPTY 1..32767 via
     * Kernel32ConPty::checkGeometry, POSIX 0..65535 via
     * SizeIoctl::pack()) must not be dropped by a future rewrite.
     */
    public function testMasterPtyGeometryDocblocksStayBackendNeutral(): void
    {
        $reflection = new \ReflectionClass(MasterPty::class);
        $resize = (string) $reflection->getMethod('resize')->getDocComment();
        $size = (string) $reflection->getMethod('size')->getDocComment();

        $this->assertStringNotContainsString('Send TIOCSWINSZ to resize', $resize);
        $this->assertStringNotContainsString('via TIOCGWINSZ.', $size);
        $this->assertMatchesRegularExpression('/\*\*\n\s+\*\s+Request the slave/', $resize);

        $this->assertStringContainsString('cache-only, no external-resize re-query', $size);
        $this->assertStringContainsString('checkGeometry', $resize);
        $this->assertStringContainsString('32767', $resize);
        $this->assertStringContainsString('65535', $resize);
        $this->assertStringContainsString('src/SizeIoctl.php:110-129', $resize);
    }

    /**
     * @param class-string $fqcn
     * @return list<string>
     */
    private static function methodNames(string $fqcn): array
    {
        return \array_map(
            fn (\ReflectionMethod $m) => $m->getName(),
            (new \ReflectionClass($fqcn))->getMethods(),
        );
    }
}
