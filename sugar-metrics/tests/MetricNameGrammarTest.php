<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\InMemoryBackend;
use SugarCraft\Metrics\Descriptor;
use SugarCraft\Metrics\Registry;

/**
 * Pins for sugar-metrics-STEP-03 (sugar-metrics-054): one grammar for
 * metric-name validation. The charset lives exactly once — inside
 * Descriptor::isValidName() — and both doors (the constructor and
 * Registry::register) must answer through it, so a future charset edit
 * can never fork into two divergent checks.
 */
final class MetricNameGrammarTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function nameGrammarProvider(): array
    {
        return [
            // the colon's whole reason to exist: the namespace:subsystem family
            'plain' => ['http_requests_total', true],
            'colon-form' => ['job:seconds_total', true],
            'leading-colon' => [':metric', true],
            'underscore-first' => ['_internal', true],
            'digit-after-first' => ['m1', true],
            'double-colon' => ['a::b', true],
            // refusals — both doors must agree on every one of these
            'empty' => ['', false],
            'trailing-newline' => ["foo\n", false],
            'leading-space' => [' foo', false],
            'digit-first' => ['9foo', false],
            'hyphen' => ['a-b', false],
            'space-inside' => ['foo bar', false],
        ];
    }

    /**
     * @dataProvider nameGrammarProvider
     */
    public function testTheGrammarTruthTable(string $name, bool $expected): void
    {
        $this->assertSame($expected, Descriptor::isValidName($name), var_export($name, true));
    }

    /**
     * @dataProvider nameGrammarProvider
     */
    public function testTheConstructorDoorAgreesWithTheGrammar(string $name, bool $expected): void
    {
        try {
            new Descriptor($name, 'help', 'counter');
            $threw = false;
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $this->assertSame($expected, ! $threw, 'the constructor door disagrees with isValidName()');
    }

    /**
     * @dataProvider nameGrammarProvider
     */
    public function testTheRegisterDoorAgreesWithTheGrammar(string $name, bool $expected): void
    {
        // The instrument verbs never construct a Descriptor, so the only
        // way to feed register() a name the grammar refuses is to forge
        // the DTO past its constructor — exactly what the door defends.
        $forged = unserialize($this->forgedDescriptorPayload($name));
        self::assertInstanceOf(Descriptor::class, $forged);
        $registry = new Registry(new InMemoryBackend());
        try {
            $registry->register($forged);
            $threw = false;
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $this->assertSame($expected, ! $threw, 'the register() door disagrees with isValidName()');
    }

    public function testTheGrammarLiteralLivesInExactlyOneSourceOfTruth(): void
    {
        $descriptor = (string) file_get_contents(__DIR__ . '/../src/Descriptor.php');
        $registry = (string) file_get_contents(__DIR__ . '/../src/Registry.php');
        $this->assertSame(
            1,
            substr_count($descriptor, 'a-zA-Z_:'),
            'the metric-name charset literal must appear exactly once in Descriptor.php'
        );
        $this->assertSame(
            0,
            substr_count($registry, 'a-zA-Z_:'),
            'Registry.php must not carry its own copy of the metric-name charset'
        );
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function labelKeyGrammarProvider(): array
    {
        return [
            'plain' => ['route', true],
            'underscore-first' => ['_le', true],
            'digit-after-first' => ['k1', true],
            // the label grammar is STRICTER than the name grammar: the
            // colon is legal in a metric name, never in a label key
            'colon' => ['a:b', false],
            // refusals — both doors must agree on every one of these
            'empty' => ['', false],
            'digit-first' => ['9l', false],
            'hyphen' => ['a-b', false],
            'space-inside' => ['foo bar', false],
            'trailing-newline' => ["foo\n", false],
        ];
    }

    /**
     * @dataProvider labelKeyGrammarProvider
     */
    public function testTheLabelKeyGrammarTruthTable(string $key, bool $expected): void
    {
        $this->assertSame($expected, Descriptor::isValidLabelKey($key), var_export($key, true));
    }

    /**
     * @dataProvider labelKeyGrammarProvider
     */
    public function testTheDescriptorCtorLabelDoorAgreesWithTheGrammar(string $key, bool $expected): void
    {
        // The DTO door: sugar-metrics-STEP-04 routed the ctor's inline
        // charset check through the SSOT, so the two can never diverge.
        // (The Registry emit door adds the deliberate digit-only
        // exception — pinned in RegistryTest, not here.)
        try {
            new Descriptor('m', 'help', 'counter', [$key]);
            $threw = false;
        } catch (\InvalidArgumentException) {
            $threw = true;
        }
        $this->assertSame($expected, ! $threw, 'the Descriptor ctor label door disagrees with isValidLabelKey()');
    }

    public function testTheLabelKeyGrammarLiteralLivesInExactlyOneSourceOfTruth(): void
    {
        $descriptor = (string) file_get_contents(__DIR__ . '/../src/Descriptor.php');
        $registry = (string) file_get_contents(__DIR__ . '/../src/Registry.php');
        // The label charset [a-zA-Z_][a-zA-Z0-9_] (no colon — the name
        // grammar's [a-zA-Z_:] brackets cannot match this substring) may
        // appear exactly once, inside isValidLabelKey(). Registry's
        // digit-only exception is a permissive [0-9] regex, not a fork.
        $this->assertSame(
            1,
            substr_count($descriptor, '[a-zA-Z_][a-zA-Z0-9_]'),
            'the label-key charset literal must appear exactly once in Descriptor.php'
        );
        $this->assertSame(
            0,
            substr_count($registry, '[a-zA-Z_][a-zA-Z0-9_]'),
            'Registry.php must not carry its own copy of the label-key charset'
        );
    }

    private function forgedDescriptorPayload(string $name): string
    {
        return sprintf(
            'O:29:"SugarCraft\\Metrics\\Descriptor":4:{s:4:"name";s:%d:"%s";s:4:"help";s:4:"help";s:4:"type";s:7:"counter";s:9:"labelKeys";a:0:{}}',
            strlen($name),
            $name
        );
    }
}
