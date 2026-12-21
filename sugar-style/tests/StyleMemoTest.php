<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Style\Renderer;
use SugarCraft\Style\Style;

/**
 * Pins for the {@see Renderer::styleFor()} keyed style memo — the mechanical
 * seam behind the README's "build once, render many" rule (finding
 * sugar-style-006, st-S10).
 */
final class StyleMemoTest extends TestCase
{
    public function testIdenticalBuildRunsOncePerKey(): void
    {
        $r = Renderer::new();
        $builds = 0;
        $build = function () use (&$builds): Style {
            $builds++;

            return Style::new()->bold();
        };

        $first = $r->styleFor('heading', $build);
        $second = $r->styleFor('heading', $build);

        $this->assertSame(1, $builds);
        $this->assertSame($first, $second, 'the memo must hand out the identical Style instance');
    }

    public function testDistinctKeysBuildSeparately(): void
    {
        $r = Renderer::new();
        $builds = 0;
        $build = function () use (&$builds): Style {
            $builds++;

            return Style::new()->italic();
        };

        $a = $r->styleFor('a', $build);
        $b = $r->styleFor('b', $build);

        $this->assertSame(2, $builds);
        $this->assertNotSame($a, $b, 'a second key must not alias the first key entry');
    }

    public function testMemoIsPerRendererInstance(): void
    {
        $builds = 0;
        $build = function () use (&$builds): Style {
            $builds++;

            return Style::new()->underline();
        };

        $r1 = Renderer::new();
        $r2 = Renderer::new();

        $this->assertNotSame($r1->styleFor('shared-key', $build), $r2->styleFor('shared-key', $build));
        $this->assertSame(2, $builds, 'a second renderer must not read the first renderer memo');
    }

    public function testDerivedRendererStartsWithFreshMemo(): void
    {
        // Phase-5 row D:sugar-style:sugar-style-STEP-10 (Renderer-carried
        // over a static Style::cache()): a derived renderer must not inherit
        // a style built under the profile it was derived away from.
        $builds = 0;
        $build = function () use (&$builds): Style {
            $builds++;

            return Style::new()->colorProfile(ColorProfile::Ansi256);
        };

        $r = Renderer::new();
        $r->styleFor('k', $build);
        $r->withColorProfile(ColorProfile::TrueColor)->styleFor('k', $build);

        $this->assertSame(2, $builds);
    }

    public function testEvictionDropsOldestEntryBeyondCap(): void
    {
        $r = Renderer::new();
        $builds = 0;
        $build = function () use (&$builds): Style {
            $builds++;

            return Style::new()->bold();
        };

        /** @var array<string, Style> $stored */
        $stored = [];
        for ($i = 0; $i < 33; $i++) {
            $stored["k$i"] = $r->styleFor("k$i", $build);
        }
        $this->assertSame(33, $builds);

        // The newest entry is still memoised (the working set survives)...
        $this->assertSame($stored['k32'], $r->styleFor('k32', $build));
        $this->assertSame(33, $builds);

        // ...while the coldest (first inserted) was evicted and rebuilds.
        $rebuilt = $r->styleFor('k0', $build);
        $this->assertSame(34, $builds);
        $this->assertNotSame($stored['k0'], $rebuilt);
    }
}
