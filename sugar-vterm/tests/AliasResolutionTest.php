<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Vterm\Emulator;
use SugarCraft\Vterm\Renderer;

/**
 * The two Terminal facades moved to role-namespaced canonical classes —
 * {@see Renderer} (old root `SugarCraft\Vterm\Terminal`) and {@see Emulator}
 * (old `SugarCraft\Vterm\Terminal\Terminal`) — and the old FQNs stay
 * loadable as class_alias shims for one major (`src/Terminal.php`,
 * `src/Terminal/Terminal.php`).
 *
 * Per the façade rule this file pins ONLY the alias contract: each old name
 * resolves to the canonical class entry, and construction through either
 * vocabulary reaches the same implementation. The real behaviour of both
 * façades stays exercised by the existing suites (TerminalTest, Terminal/*,
 * FacadeContractParityTest) through either name.
 */
final class AliasResolutionTest extends TestCase
{
    public function testRendererAliasResolvesToCanonicalClass(): void
    {
        $canonical = new ReflectionClass(Renderer::class);
        $alias = new ReflectionClass('SugarCraft\\Vterm\\Terminal');

        self::assertSame(Renderer::class, $alias->getName(), 'the root Terminal alias resolves to the canonical Renderer');
        self::assertSame(
            $canonical->getFileName(),
            $alias->getFileName(),
            'both names load from the same file — no duplicated class body',
        );
    }

    public function testEmulatorAliasResolvesToCanonicalClass(): void
    {
        $canonical = new ReflectionClass(Emulator::class);
        $alias = new ReflectionClass('SugarCraft\\Vterm\\Terminal\\Terminal');

        self::assertSame(Emulator::class, $alias->getName(), 'the Terminal\\Terminal alias resolves to the canonical Emulator');
        self::assertSame(
            $canonical->getFileName(),
            $alias->getFileName(),
            'both names load from the same file — no duplicated class body',
        );
    }

    public function testRendererSmokeThroughOldFqn(): void
    {
        /** @var class-string<Renderer> $oldName */
        $oldName = 'SugarCraft\\Vterm\\Terminal';
        $renderer = $oldName::new(10, 3);

        self::assertInstanceOf(Renderer::class, $renderer, 'construction through the alias yields the canonical class');

        $frame = $renderer->feed('hi')->snapshot();
        self::assertSame('h', $frame->grid->cell(0, 0)->char);
        self::assertSame('i', $frame->grid->cell(0, 1)->char);
    }

    public function testEmulatorSmokeThroughOldFqn(): void
    {
        /** @var class-string<Emulator> $oldName */
        $oldName = 'SugarCraft\\Vterm\\Terminal\\Terminal';
        $emulator = $oldName::new(10, 3);

        self::assertInstanceOf(Emulator::class, $emulator, 'construction through the alias yields the canonical class');

        $emulator->feed('ok');
        self::assertSame('o', $emulator->grid()->cell(0, 0)->char);
        self::assertSame('k', $emulator->grid()->cell(0, 1)->char);
    }
}
