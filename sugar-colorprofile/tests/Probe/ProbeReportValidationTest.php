<?php

declare(strict_types=1);

namespace SugarCraft\ColorProfile\Tests\Probe;

use PHPUnit\Framework\TestCase;
use SugarCraft\ColorProfile\Probe\Capability;
use SugarCraft\ColorProfile\Probe\InfocmpBinary;
use SugarCraft\ColorProfile\Probe\ProbeReport;

/**
 * Audit #4-C fix pins: ProbeReport parses capability keys at the boundary
 * (constructor), and the infocmp sniff lives in exactly one class.
 */
final class ProbeReportValidationTest extends TestCase
{
    public function testConstructorRejectsUnknownCapabilityKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown capability key(s): not-a-capability');

        new ProbeReport(['not-a-capability' => 'env:WHATEVER']);
    }

    public function testConstructorNamesEveryUnknownKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown capability key(s): bogus-one, bogus-two');

        new ProbeReport(['bogus-one' => 'fallback', 'bogus-two' => 'fallback']);
    }

    public function testConstructorAcceptsAllKnownCapabilities(): void
    {
        $caps = [];
        foreach (Capability::cases() as $case) {
            $caps[$case->value] = 'env:TEST';
        }

        $report = new ProbeReport($caps);

        $this->assertSame(array_values(Capability::cases()), $report->all());
    }

    public function testAllNeverThrowsOnceConstructed(): void
    {
        // Parse-don't-validate: if the ctor accepted the map, all() cannot explode later.
        $report = new ProbeReport([Capability::TrueColor->value => 'terminfo:Tc']);

        $this->assertSame([Capability::TrueColor], $report->all());
    }

    public function testEmptyReportConstructsAndEnumerates(): void
    {
        $this->assertSame([], (new ProbeReport([]))->all());
    }

    /**
     * cp-S07 (sugar-colorprofile-002): a boolean value has no honest encoding
     * in a source-string map — presence is the report's only "detected"
     * signal, so `false` used to sanitize to '' and {@see ProbeReport::has()}
     * still reported DETECTED (a silent false positive at the boundary,
     * base-red proven at the parent). The ctor now refuses and names the key
     * plus the remedy.
     */
    public function testConstructorRefusesBooleanFalseWithKeyAndRemedy(): void
    {
        try {
            new ProbeReport([Capability::Sixel->value => false]);
            $this->fail('a boolean value must throw InvalidArgumentException at the boundary');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString(
                Capability::Sixel->value,
                $e->getMessage(),
                'the refusal must name the offending capability key',
            );
            $this->assertStringContainsString(
                'pass a source string or omit the key',
                $e->getMessage(),
                'the refusal must carry the remedy',
            );
        }
    }

    public function testConstructorRefusesBooleanTrueToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('pass a source string or omit the key');

        new ProbeReport([Capability::TrueColor->value => true]);
    }

    public function testInfocmpBinaryAnswersConsistentlyAcrossCalls(): void
    {
        InfocmpBinary::reset();

        $first = InfocmpBinary::path();
        $this->assertContains($first, [null, '/usr/bin/infocmp', '/bin/infocmp']);
        $this->assertSame($first, InfocmpBinary::path(), 'memoised answer must not drift');

        if ($first !== null) {
            $this->assertFileExists($first);
        }
    }

    public function testSingleSniffLaw(): void
    {
        // The two hardcoded candidate paths may appear only inside InfocmpBinary.
        $sources = [
            __DIR__ . '/../../src/Probe.php',
            __DIR__ . '/../../src/AsyncProbe.php',
            __DIR__ . '/../../src/Probe/TerminalProbe.php',
        ];

        foreach ($sources as $file) {
            $body = (string) file_get_contents($file);
            $this->assertStringNotContainsString(
                '/usr/bin/infocmp',
                $body,
                basename($file) . ' must delegate to InfocmpBinary::path() instead of sniffing itself',
            );
        }

        $helper = (string) file_get_contents(__DIR__ . '/../../src/Probe/InfocmpBinary.php');
        $this->assertStringContainsString('/usr/bin/infocmp', $helper);
        $this->assertStringContainsString('/bin/infocmp', $helper);

        // The admission RULE is part of the single-sniff law: this gate
        // and sugar-image's Renderer\ChafaBinary roster gate are the same
        // class of candidate — a fixed roster of absolute
        // paths — and both admit on is_file() AND is_executable(). The
        // functional answer cannot pin this on a normal box (every real
        // /usr/bin/infocmp is executable, so an is_file-only drift answers
        // identically); the shape is pinned from source, host-independent.
        $this->assertSame(
            1,
            preg_match('/if \(\s*\\\\is_file\(\$candidate\)\s*&&\s*\\\\is_executable\(\$candidate\)\s*\)/', $helper),
            'the infocmp roster gate must stay conjunctive — the executable leg is the shared rule with ChafaBinary',
        );
    }
}
