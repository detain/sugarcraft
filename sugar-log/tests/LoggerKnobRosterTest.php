<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use SugarCraft\Log\Logger;

/**
 * Reflection roster guard for the Logger knob names (finding -068).
 *
 * The README advertises the Logger knobs twice over: as named parameters in
 * `Logger::new(...)` / `new Logger(...)` calls (quick start, Error section,
 * Rotation section), and as mutator stems in the '## Configuration mutators'
 * table (`withPrefix(`, `setStyles(`, ...). The constructor is the single
 * source of truth — this guard derives its named-parameter roster via
 * reflection and demands that the two README surfaces set-match it, so a
 * knob renamed in source without a docs edit, or a docs row promising a knob
 * that source never gained, fails the suite instead of the reader.
 *
 * Bridging rules (both deliberate, both pinned here):
 *  - table stems alias onto ctor params: `withMinLevel()` drives the `level`
 *    param (the property is named minLevel), `withOutput()` drives `stream`;
 *  - `errorStreamAt` has no table row by design and sits in the documented
 *    exception list below; `rotation` has one since sugar-log-STEP-08
 *    (`withRotation()`/`setRotation()` survive together under a dated
 *    exemption), so the table-row arm pins it, and its named-argument
 *    spelling in the Error and Rotation fences stays pinned too — rotation
 *    must keep both README surfaces (NAMED_ARG_REQUIRED below);
 *  - `styles` is a table knob outside the ctor roster (a rendering-process
 *    knob, not construction state) — Arm C keeps that exception from going
 *    stale in either direction.
 */
final class LoggerKnobRosterTest extends TestCase
{
    /** Table stems that intentionally name a ctor parameter differently. */
    private const STEM_ALIASES = ['minLevel' => 'level', 'output' => 'stream'];

    /** Ctor knobs carried through the named-argument surface only:
     *    `errorStreamAt` is table-less by design. `rotation` is NOT listed —
     *    since sugar-log-STEP-08 it carries a table row and the table-row arm
     *    must pin it. */
    private const NAMED_ARG_ONLY = ['errorStreamAt'];

    /** Ctor knobs that must keep their named-argument README spelling
     *    alongside a table row: `rotation` since sugar-log-STEP-08 — both
     *    README surfaces document it, so neither may go stale silently. */
    private const NAMED_ARG_REQUIRED = ['rotation'];

    /** README table knobs that intentionally live outside the ctor roster. */
    private const OUT_OF_ROSTER = ['styles'];

    public function testReadmeKnobSpellingsSetMatchTheLoggerConstructorRoster(): void
    {
        $derived = $this->derivedReadmeKnobs();

        // Fail loud before comparing shapes: if either extraction ever
        // degenerates (fence or table grammar changed), an empty set must
        // not masquerade as agreement.
        self::assertGreaterThanOrEqual(9, count($this->tableMutatorStems()), 'Configuration mutators table extraction found too few stems — did the table shape change?');
        self::assertGreaterThanOrEqual(6, count($this->namedArgumentKnobs()), 'Logger::new( named-argument extraction found too few knobs — did the call shape change?');

        $expected = array_merge($this->constructorParameterNames(), self::OUT_OF_ROSTER);

        sort($derived);
        sort($expected);
        self::assertSame(
            $expected,
            $derived,
            'README knob spellings and the Logger constructor named-parameter roster diverged (finding -068): every ctor param must be spelled by a table stem (via the documented alias bridge) or by a Logger::new() named argument, and every README knob must map back to a param or the documented out-of-roster list.'
        );
    }

    public function testEveryConstructorKnobHasATableRowUnlessDocumentedNamedArgOnly(): void
    {
        $table = $this->tableMutatorStems();

        foreach ($this->constructorParameterNames() as $param) {
            if (in_array($param, self::NAMED_ARG_ONLY, true)) {
                // The exception only earns its keep while a named argument
                // still spells the knob somewhere in the README.
                self::assertContains($param, $this->namedArgumentKnobs(), sprintf('Knob "%s" is exempt from the mutator table but no longer spelled as a Logger::new() named argument.', $param));

                continue;
            }

            $carried = false;
            foreach (self::STEM_ALIASES as $stem => $target) {
                if ($target === $param && in_array($stem, $table, true)) {
                    $carried = true;
                }
            }

            self::assertTrue(
                $carried || in_array($param, $table, true),
                sprintf('Ctor param "%s" lost its README "Configuration mutators" table row — restore the row or document it as named-argument-only in LoggerKnobRosterTest::NAMED_ARG_ONLY.', $param)
            );
        }

        foreach (self::NAMED_ARG_REQUIRED as $param) {
            self::assertContains($param, $this->namedArgumentKnobs(), sprintf('Knob "%s" lost its Logger::new() named-argument README spelling — sugar-log-STEP-08 pins it alongside its table row.', $param));
        }
    }

    public function testTheOutOfRosterKnobIsStillADocumentedTableKnob(): void
    {
        foreach (self::OUT_OF_ROSTER as $knob) {
            self::assertContains($knob, $this->tableMutatorStems(), sprintf('Out-of-roster knob "%s" vanished from the README table — update LoggerKnobRosterTest::OUT_OF_ROSTER alongside the docs edit.', $knob));
        }
    }

    /**
     * @return list<string>
     */
    private function constructorParameterNames(): array
    {
        $ctor = new ReflectionMethod(Logger::class, '__construct');

        return array_map(
            static fn (ReflectionParameter $param): string => $param->getName(),
            $ctor->getParameters()
        );
    }

    /**
     * @return list<string>
     */
    private function derivedReadmeKnobs(): array
    {
        $knobs = $this->namedArgumentKnobs();

        foreach ($this->tableMutatorStems() as $stem) {
            $knobs[] = self::STEM_ALIASES[$stem] ?? $stem;
        }

        return array_values(array_unique($knobs));
    }

    /**
     * Named arguments passed to Logger::new(...) / new Logger(...) anywhere
     * in the README, at call depth one (nested Rotator::new(...) keys like
     * `keep:` stay out; php line comments are blanked before scanning).
     *
     * @return list<string>
     */
    private function namedArgumentKnobs(): array
    {
        $text = (string) preg_replace_callback(
            '/\/\/[^\n]*/',
            static fn (array $m): string => str_repeat(' ', strlen($m[0])),
            $this->readmeText()
        );

        $names = [];
        if (!preg_match_all('/(?:Logger::new|new\s+Logger)\s*(?=\()/', $text, $anchors, PREG_OFFSET_CAPTURE)) {
            return $names;
        }

        foreach ($anchors[0] as $anchor) {
            $open = $anchor[1] + strlen($anchor[0]); // index of '('
            $depth = 0;
            $length = strlen($text);
            $segmentStart = $open + 1;

            for ($i = $open; $i < $length; $i++) {
                $char = $text[$i];

                if ($char === '(' || $char === '[') {
                    $depth++;

                    continue;
                }

                if ($depth === 0) {
                    break;
                }

                if ($char === ')' || $char === ']') {
                    $depth--;

                    if ($depth === 0) {
                        $this->harvestNamedArgs(substr($text, $segmentStart, $i - $segmentStart), $names);
                        $segmentStart = $i + 1;

                        break;
                    }

                    continue;
                }

                if ($char === ',' && $depth === 1) {
                    $this->harvestNamedArgs(substr($text, $segmentStart, $i - $segmentStart), $names);
                    $segmentStart = $i + 1;
                }
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $names
     */
    private function harvestNamedArgs(string $segment, array &$names): void
    {
        if (preg_match('/(?:^|[\s(])((?!function\s)[a-zA-Z_]\w*)\s*:(?!:)/', $segment, $match)) {
            $names[] = $match[1];
        }
    }

    /**
     * @return list<string>
     */
    private function tableMutatorStems(): array
    {
        $readme = $this->readmeText();

        if (!preg_match('/^## Configuration mutators$(.*?)(?=^## |\z)/ms', $readme . "\n", $section)) {
            self::fail('README lost its "## Configuration mutators" heading — the knob table has no home.');
        }

        $stems = [];
        if (preg_match_all('/^\|[^|]*\|[^|]*\|?[^|]*`(?:with|set)([A-Z]\w*)\(/m', $section[1], $found)) {
            foreach ($found[1] as $stem) {
                $stems[] = lcfirst($stem);
            }
        }

        return array_values(array_unique($stems));
    }

    private function readmeText(): string
    {
        return (string) file_get_contents(__DIR__ . '/../README.md');
    }
}
