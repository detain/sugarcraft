<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\TreeList\DefaultPrefixer;
use SugarCraft\TreeList\DefaultSuffixer;
use SugarCraft\TreeList\FuzzyMatch;
use SugarCraft\TreeList\ScoringProfile;

/**
 * Local S-X06 guard pin (sugar-treelist-008): every `with*()` on the gutter
 * knob classes and FuzzyMatch must return a NEW instance — the receiver is
 * never the product. candy-code's MutateDriftGuardTest is scoped to that
 * package and disclaims this one, so without a roster here a future
 * copy-paste wither that mutates $this would pass unnoticed. The ===
 * comparison runs over the full 14-wither roster: a wither that starts
 * returning its receiver reddens immediately.
 */
final class WitherRosterTest extends TestCase
{
    /**
     * The full with*() roster: [class, method, call args].
     *
     * @return iterable<string, array{0: class-string, 1: string, 2: array}>
     */
    public static function witherRoster(): iterable
    {
        yield 'DefaultPrefixer::withNumber'        => [DefaultPrefixer::class, 'withNumber', [false]];
        yield 'DefaultPrefixer::withNumberRelative' => [DefaultPrefixer::class, 'withNumberRelative', [true]];
        yield 'DefaultPrefixer::withNumberZeroBased' => [DefaultPrefixer::class, 'withNumberZeroBased', [true]];
        yield 'DefaultPrefixer::withPrefixWrap'    => [DefaultPrefixer::class, 'withPrefixWrap', [false]];
        yield 'DefaultPrefixer::withFirstSep'      => [DefaultPrefixer::class, 'withFirstSep', ['X']];
        yield 'DefaultPrefixer::withSeparator'     => [DefaultPrefixer::class, 'withSeparator', ['X']];
        yield 'DefaultPrefixer::withLastSep'       => [DefaultPrefixer::class, 'withLastSep', ['X']];
        yield 'DefaultPrefixer::withSeparatorWrap' => [DefaultPrefixer::class, 'withSeparatorWrap', ['X']];
        yield 'DefaultPrefixer::withCurrentMarker' => [DefaultPrefixer::class, 'withCurrentMarker', ['X']];
        yield 'DefaultPrefixer::withEmptyMarker'   => [DefaultPrefixer::class, 'withEmptyMarker', ['X']];
        yield 'DefaultSuffixer::withCurrentMarker' => [DefaultSuffixer::class, 'withCurrentMarker', ['X']];
        yield 'FuzzyMatch::withProfile'            => [FuzzyMatch::class, 'withProfile', [ScoringProfile::canonical()]];
        yield 'FuzzyMatch::withCandidateCap'       => [FuzzyMatch::class, 'withCandidateCap', [128]];
        yield 'FuzzyMatch::withStrictMode'         => [FuzzyMatch::class, 'withStrictMode', [true]];
    }

    #[DataProvider('witherRoster')]
    public function testWitherReturnsANewInstance(string $class, string $method, array $args): void
    {
        $subject = $class::new();
        $result  = $subject->{$method}(...$args);
        $this->assertNotSame(
            $subject,
            $result,
            "{$class}::{$method}() must return a NEW instance (S-X06)",
        );
        $this->assertInstanceOf($class, $result);
    }

    #[DataProvider('witherRoster')]
    public function testWitherLeavesTheReceiverUntouched(string $class, string $method, array $args): void
    {
        $subject = $class::new();
        $before  = self::observableState($subject);
        $subject->{$method}(...$args);
        $this->assertSame(
            $before,
            self::observableState($subject),
            "{$class}::{$method}() mutated the receiver",
        );
    }

    /**
     * Public knob values for the gutter classes; the observable derived
     * state for FuzzyMatch (whose fields are private).
     *
     * @return array<array-key, mixed>
     */
    private static function observableState(object $subject): array
    {
        if ($subject instanceof FuzzyMatch) {
            return [$subject->candidateCap(), $subject->isStrictMode()];
        }

        return get_object_vars($subject);
    }
}
