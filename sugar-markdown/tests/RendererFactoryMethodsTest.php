<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests;

use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use PHPUnit\Framework\TestCase;

final class RendererFactoryMethodsTest extends TestCase
{
    public function testAnsiFactory(): void
    {
        $r = Renderer::ansi();
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render('# Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testPlainFactory(): void
    {
        $r = Renderer::plain();
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render('# Hello');
        $this->assertSame('# Hello', $out);
    }

    public function testAsciiFactory(): void
    {
        $r = Renderer::ascii();
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render('# Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testFromEnvironmentFactory(): void
    {
        $r = Renderer::fromEnvironment();
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render('# Hello');
        $this->assertStringContainsString('Hello', $out);
    }

    public function testBaseURLChain(): void
    {
        $r = Renderer::plain()->baseURL('https://example.com/');
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->withHyperlinks(false)->render('[home](readme.md)');
        $this->assertStringContainsString('(https://example.com/readme.md)', $out);
    }

    public function testInlineTableLinksChain(): void
    {
        $r = Renderer::plain()->inlineTableLinks(false);
        $this->assertInstanceOf(Renderer::class, $r);
    }

    public function testPreservedNewLinesChain(): void
    {
        $r = Renderer::plain()->preservedNewLines(true);
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render("first\n\n\n\n\nlast");
        $this->assertStringContainsString('first', $out);
        $this->assertStringContainsString('last', $out);
    }

    public function testStandardStyleChain(): void
    {
        $r = Renderer::ansi()->standardStyle('plain');
        $this->assertInstanceOf(Renderer::class, $r);
        $out = $r->render('# Hello');
        $this->assertSame('# Hello', $out);
    }

    /**
     * SM-S48: the refusal carries the glamour-faithful canonical slug
     * (the message derives from Theme::names(); this pin keeps a
     * reintroduced literal 'tokyonight' list from silently returning),
     * while the alias spelling still resolves through normalisation.
     */
    public function testStandardStyleRefusalSpellsTokyoNightCanonically(): void
    {
        try {
            Renderer::plain()->withStandardStyle('nope');
            $this->fail('unknown standard style must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('tokyo-night', $e->getMessage());
            $this->assertStringNotContainsString('tokyonight', $e->getMessage());
        }
        $this->assertInstanceOf(
            Renderer::class,
            Renderer::plain()->withStandardStyle('tokyonight'),
            'the alias spelling stays accepted'
        );
    }

    /**
     * SM-S35 + sugar-markdown-027: the factory set covers every theme
     * Theme can mint, so the shortcut door can never be named
     * differently from the long door. Identity of the supplied theme
     * pins each wiring. The roster is derived live — Theme::names() ∪
     * the private BUNDLED_THEMES const read back by reflection, the
     * same union Theme::catalog() and Theme::resolve() are built from
     * — and pair-completeness is asserted both ways: the zero-arg
     * static factory arms of Theme and Renderer must be exact twins of
     * names(), and every roster name answers at its short arm and its
     * with* arm with the identical theme. Planting a one-sided factory
     * (a Theme::nord() with no Renderer::nord(), or either without a
     * names() entry) reddens this test instead of drifting untested.
     */
    public function testThemeFactoriesCoverTheWholeStockSet(): void
    {
        $stock = Theme::names();
        $bundled = (new \ReflectionClass(Theme::class))->getConstant('BUNDLED_THEMES');
        $this->assertIsArray($bundled, 'the bundled roster must stay a class constant');

        $expected = array_map(self::factoryNameFor(...), $stock);
        sort($expected);
        $this->assertSame($expected, self::shortFactoryArms(Theme::class), 'Theme stock factories must be exactly names()');
        $this->assertSame(
            $expected,
            self::shortFactoryArms(Renderer::class),
            'every Theme stock factory needs its Renderer twin, and Renderer mints no arm Theme lacks'
        );

        foreach (array_merge($stock, $bundled) as $name) {
            $theme = Theme::resolve($name);
            $this->assertNotNull($theme, "Theme::resolve() must answer roster name {$name}");

            if (!in_array($name, $stock, true)) {
                // Bundled glamour files mint no short arm — they ride
                // the catalog door, and withTheme() is their long wiring.
                $this->assertArrayHasKey($name, Theme::catalog(), $name);
                $this->assertSame(Theme::catalog()[$name], $theme, $name);
                $this->assertFalse(
                    method_exists(Renderer::class, self::factoryNameFor($name)),
                    "bundled slug {$name} must not grow a shortcut arm"
                );
                $this->assertSame($theme, Renderer::plain()->withTheme($theme)->theme, $name);
                continue;
            }

            $arm = self::factoryNameFor($name);
            // Short door: the Renderer shortcut carries the identical
            // memoised stock theme.
            $this->assertInstanceOf(Renderer::class, Renderer::$arm());
            $this->assertSame(Theme::$arm(), Renderer::$arm()->theme, "Renderer::{$arm}() must carry Theme::{$arm}()");
            // with* door: the long name wiring lands on that same instance.
            $this->assertSame(
                Theme::$arm(),
                Renderer::plain()->withStandardStyle($name)->theme,
                "withStandardStyle('{$name}') must land on Theme::{$arm}()"
            );
        }
    }

    /**
     * SM-S33: the (Theme $default) call shape was a TypeError — the
     * caller's fallback could only be ansi. Unset, recognised and
     * unrecognised env spellings must all keep the documented law:
     * env wins, else the caller's theme, else ansi.
     */
    public function testFromEnvironmentForwardsTheDefaultTheme(): void
    {
        $style = getenv('GLAMOUR_STYLE');
        putenv('GLAMOUR_STYLE');
        $fallback = Theme::pink();
        try {
            $this->assertEquals(Theme::ansi(), Renderer::fromEnvironment()->theme, 'no default keeps the historic ansi floor');
            $this->assertEquals($fallback, Renderer::fromEnvironment($fallback)->theme, 'unset env lands on the default');
            putenv('GLAMOUR_STYLE=not-a-theme');
            $this->assertEquals($fallback, Renderer::fromEnvironment($fallback)->theme, 'unrecognised env lands on the default');
            putenv('GLAMOUR_STYLE=notty');
            $this->assertEquals(Theme::notty(), Renderer::fromEnvironment($fallback)->theme, 'the env still wins over the default');
        } finally {
            putenv($style === false ? 'GLAMOUR_STYLE' : "GLAMOUR_STYLE={$style}");
        }
    }

    /**
     * The roster name as its factory method spells it: `tokyo-night`
     * mints `tokyoNight()` (hyphens, underscores and spaces camel-case).
     */
    private static function factoryNameFor(string $name): string
    {
        $parts = preg_split('/[-_ ]/', strtolower(trim($name))) ?: [];
        $first = (string) array_shift($parts);

        return $first . implode('', array_map('ucfirst', $parts));
    }

    /**
     * Every public zero-arg static that returns its own class — the
     * short factory arms, enumerated live off the class, no hand-list
     * to drift.
     *
     * @param class-string $class
     *
     * @return list<string> method names, sorted
     */
    private static function shortFactoryArms(string $class): array
    {
        $short = (new \ReflectionClass($class))->getShortName();
        $arms = [];
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_STATIC) as $method) {
            $return = $method->getReturnType();
            if ($method->getNumberOfParameters() === 0
                && $return instanceof \ReflectionNamedType
                && in_array($return->getName(), ['self', 'static', $short, $class], true)
            ) {
                $arms[] = $method->getName();
            }
        }
        sort($arms);

        return $arms;
    }
}
