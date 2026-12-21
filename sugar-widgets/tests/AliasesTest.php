<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Census of the in-lib `class_alias` shims that remain in sugar-widgets/src.
 *
 * The sugar-forms façade (22 re-exports of `SugarCraft\Forms\*` under
 * `SugarCraft\Widgets\*` names) was deleted on 2026-12-09 (plan step P2-6):
 * the form/text primitives have a single canonical home in sugar-forms and
 * sugar-widgets no longer references it. What survives are the two internal
 * tick renames from W-11/sugar-widgets-013 — the bare `TickMsg` spellings of
 * the widget-named ticks — and the W-08/sugar-widgets-026 rename of the
 * key-label value object `Key\Help` to `Key\HelpRow`, kept as a deprecated
 * alias (removal at 2.0) inside this package only.
 *
 * The map below is exhaustive over `grep -r "class_alias(" sugar-widgets/src`.
 * Add a row whenever a new alias is introduced. This file is also the ONLY
 * test allowed to reference the aliases (SW-W12 tripwire below) — every
 * other suite names the canonical class, so the 2.0 shim removal cannot
 * fatal any test file.
 */
final class AliasesTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function aliasProvider(): array
    {
        return [
            'Key\\Help'          => [\SugarCraft\Widgets\Key\Help::class,          \SugarCraft\Widgets\Key\HelpRow::class],
            'Timer\\TickMsg'     => [\SugarCraft\Widgets\Timer\TickMsg::class,     \SugarCraft\Widgets\Timer\TimerTick::class],
            'Stopwatch\\TickMsg' => [\SugarCraft\Widgets\Stopwatch\TickMsg::class, \SugarCraft\Widgets\Stopwatch\StopwatchTick::class],
        ];
    }

    /**
     * Each alias name must be a live type that resolves to its canonical
     * in-lib class. `ReflectionClass::getName()` on an alias returns the
     * *original* class name, so a broken/renamed alias target (or a shim
     * pointing at the wrong FQN) fails the `assertSame`.
     */
    #[DataProvider('aliasProvider')]
    public function testAliasResolvesToCanonicalTarget(string $alias, string $target): void
    {
        $this->assertTrue(
            class_exists($alias) || interface_exists($alias) || enum_exists($alias),
            "Alias {$alias} is not a defined type (class_alias shim missing or not autoloadable).",
        );

        $this->assertTrue(
            class_exists($target) || interface_exists($target) || enum_exists($target),
            "Canonical target {$target} does not exist.",
        );

        $this->assertSame(
            $target,
            (new \ReflectionClass($alias))->getName(),
            "Alias {$alias} must resolve to {$target}.",
        );
    }

    /**
     * Fail-closed census (sugar-widgets-023): the provider map must EXACTLY
     * match every `class_alias(` site in src/ — a new shim without a row, or
     * a row whose shim was deleted, fails here at test time rather than in
     * review.
     */
    public function testProviderIsExactlyTheAliasSitesInSrc(): void
    {
        // PSR-4: one alias per shim file, so the file path IS the alias FQN.
        $actual = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__) . '/src'));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php'
                && \strpos((string) file_get_contents($file->getPathname()), 'class_alias(') !== false) {
                $rel = \substr($file->getRealPath(), \strlen(\dirname(__DIR__) . '/src/'), -4);
                $actual[\str_replace('/', '\\', $rel)] = true;
            }
        }

        $expected = \array_keys(self::aliasProvider());
        \sort($expected);
        \ksort($actual);
        $this->assertSame(
            $expected,
            \array_keys($actual),
            'the AliasesTest provider must be exhaustive over the class_alias shims in src/ (both directions)',
        );
    }

    /**
     * Source-scan tripwire (SW-W12, sugar-widgets-013; widened by SW-W08,
     * sugar-widgets-026): no test file other than this one may reference a
     * deprecated alias. The scan is over the alias FQNs, not the bare word —
     * a `use` import, an inline `::class` and a `class_exists()` string all
     * carry the full name, and a bare short name only resolves to the alias
     * through one of those, so no real reference can hide. The match is
     * anchored with a word boundary because an alias can be the prefix of
     * its own canonical target (`Key\Help` before `Key\HelpRow`), and a
     * plain substring scan would report every canonical use as an offender.
     * Canonical spellings (`TimerTick`/`StopwatchTick`/`HelpRow`) and the
     * unrelated `SpringTickMsg` pass.
     */
    public function testNoOtherTestFileReferencesTheDeprecatedAliases(): void
    {
        $self = (new \ReflectionClass($this))->getFileName();
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__) . '/tests'));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php' || $file->getRealPath() === $self) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            foreach (self::aliasProvider() as [$alias, $target]) {
                if (\preg_match('/' . \preg_quote($alias, '/') . '(?![A-Za-z0-9_])/', $src) === 1) {
                    $offenders[] = \basename($file->getPathname()) . ' references ' . $alias;
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'tests outside AliasesTest must import the canonical class behind each deprecated alias '
                . '(sugar-widgets-013, sugar-widgets-026): ' . implode('; ', $offenders),
        );
    }
}
