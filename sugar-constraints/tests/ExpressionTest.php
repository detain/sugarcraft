<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Constraints\Expression;

/**
 * Tests for Expression linear expression class.
 * Mirrors charmbracelet/charm-input library Expression handling.
 */
final class ExpressionTest extends TestCase
{
    public function testZeroFactory(): void
    {
        $expr = Expression::zero();
        $this->assertSame([], $expr->terms());
        $this->assertSame(0.0, $expr->constant());
    }

    public function testOfConstantFactory(): void
    {
        $expr = Expression::ofConstant(42.0);
        $this->assertSame([], $expr->terms());
        $this->assertSame(42.0, $expr->constant());
    }

    public function testVariableFactory(): void
    {
        $expr = Expression::variable('x', 2.0);
        $this->assertSame(['x' => 2.0], $expr->terms());
        $this->assertSame(0.0, $expr->constant());
    }

    public function testVariableFactoryDefaultCoefficient(): void
    {
        $expr = Expression::variable('y');
        $this->assertSame(['y' => 1.0], $expr->terms());
        $this->assertSame(0.0, $expr->constant());
    }

    public function testPlus(): void
    {
        $a = Expression::variable('x', 2.0);
        $b = Expression::variable('y', 3.0);
        $result = $a->plus($b);

        $this->assertSame(['x' => 2.0, 'y' => 3.0], $result->terms());
        $this->assertSame(0.0, $result->constant());
    }

    public function testPlusWithConstant(): void
    {
        $a = Expression::ofConstant(10.0);
        $b = Expression::ofConstant(5.0);
        $result = $a->plus($b);

        $this->assertSame([], $result->terms());
        $this->assertSame(15.0, $result->constant());
    }

    public function testMinus(): void
    {
        $a = Expression::variable('x', 5.0);
        $b = Expression::variable('y', 3.0);
        $result = $a->minus($b);

        $this->assertSame(['x' => 5.0, 'y' => -3.0], $result->terms());
        $this->assertSame(0.0, $result->constant());
    }

    public function testMinusWithConstant(): void
    {
        $a = Expression::ofConstant(10.0);
        $b = Expression::ofConstant(3.0);
        $result = $a->minus($b);

        $this->assertSame([], $result->terms());
        $this->assertSame(7.0, $result->constant());
    }

    public function testTimes(): void
    {
        $expr = Expression::variable('x', 3.0);
        $expr = $expr->plus(Expression::ofConstant(6.0));

        $result = $expr->times(2.0);

        $this->assertSame(['x' => 6.0], $result->terms());
        $this->assertSame(12.0, $result->constant());
    }

    public function testTimesWithZero(): void
    {
        $expr = Expression::variable('x', 5.0);
        $expr = $expr->plus(Expression::ofConstant(10.0));

        $result = $expr->times(0.0);

        // Terms with 0.0 coefficient still exist (PHP array behavior)
        $this->assertArrayHasKey('x', $result->terms());
        $this->assertSame(0.0, $result->terms()['x']);
        $this->assertSame(0.0, $result->constant());
    }

    public function testTimesWithNegativeScalar(): void
    {
        $expr = Expression::variable('x', 2.0);

        $result = $expr->times(-3.0);

        $this->assertSame(['x' => -6.0], $result->terms());
        $this->assertSame(0.0, $result->constant());
    }

    public function testPlusMergesTerms(): void
    {
        $a = Expression::variable('x', 2.0);
        $b = Expression::variable('x', 3.0);
        $result = $a->plus($b);

        $this->assertSame(['x' => 5.0], $result->terms());
    }

    public function testExpressionImmutability(): void
    {
        $original = Expression::variable('x', 2.0);
        $originalConstant = $original->constant();

        $doubled = $original->times(2.0);

        // Original should be unchanged
        $this->assertSame(['x' => 2.0], $original->terms());
        $this->assertSame($originalConstant, $original->constant());

        // New expression should be different
        $this->assertSame(['x' => 4.0], $doubled->terms());
    }

    public function testWithConstantIsFluentAndLeavesOriginalFrozen(): void
    {
        $base = Expression::ofConstant(1.0)->plus(Expression::variable('x', 2.0));
        $changed = $base->withConstant(9.0);

        $this->assertSame(1.0, $base->constant(), 'the fluent door returns a new instance; the original is untouched');
        $this->assertSame(9.0, $changed->constant());
        $this->assertSame($base->terms(), $changed->terms(), 'only the scalar term moves');
    }

    public function testDirectConstantWriteIsRefusedAtTheBoundary(): void
    {
        $expr = Expression::ofConstant(2.0);

        // The 2026-11 freeze made the last public field private readonly —
        // the class-boundary refusal is the pin that the "half-immutable"
        // asymmetry cannot come back silently.
        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Cannot access private property SugarCraft\Constraints\Expression::$constant');
        $expr->constant = 3.0;
    }

    public function testBothFieldsAreCompileShapeFrozen(): void
    {
        // Shape-pin (SC-16): the freeze promise on Expression is structural,
        // not merely behavioural — README's Shared foundations section states
        // the class is fully immutable. Reflection pins the storage shape so a
        // future relaxation (a re-opened public field, or a non-readonly prop
        // mutated in place from inside the class) fails here even while every
        // runtime accessor test stays green.
        $constant = new \ReflectionProperty(Expression::class, 'constant');
        $terms = new \ReflectionProperty(Expression::class, 'terms');

        $this->assertTrue($constant->isPrivate(), 'Expression::$constant must stay private');
        $this->assertTrue($constant->isReadOnly(), 'Expression::$constant must stay readonly');
        $this->assertTrue($terms->isPrivate(), 'Expression::$terms must stay private');
        $this->assertTrue($terms->isReadOnly(), 'Expression::$terms must stay readonly');
    }

    public function testFromTermsCarriesPreparedMapAndConstantUntouched(): void
    {
        // sc-S09 seam contract: the prepared coefficient map rides through
        // byte-for-byte — keys, values and insertion order — so the encode
        // path's single allocation is the whole row.
        $terms = [0 => 1.0, 7 => -2.5, 3 => 4.0];
        $expr = Expression::fromTerms($terms, -100.0);

        $this->assertSame($terms, $expr->terms(), 'the map must not be re-keyed, re-sorted or re-evaluated');
        $this->assertSame([0, 7, 3], array_keys($expr->terms()), 'insertion order is the map the caller prepared');
        $this->assertSame(-100.0, $expr->constant());
    }

    public function testFromTermsDefaultsToZeroConstantAndAcceptsEmptyMap(): void
    {
        $expr = Expression::fromTerms([]);

        $this->assertSame([], $expr->terms());
        $this->assertSame(0.0, $expr->constant());
    }

    public function testFromTermsPreservesIntegerKeysAsIntegers(): void
    {
        // The encode path indexes columns as integers; PHP silently casts
        // numeric *string* keys to int, but never the reverse. A map built
        // with int keys must read back with int keys, or the pivot loop's
        // strict `!== 0.0` int-keyed lookups would miss.
        $expr = Expression::fromTerms([5 => 1.0, 9 => -1.0]);

        foreach (array_keys($expr->terms()) as $key) {
            $this->assertIsInt($key, 'integer column indices must survive the seam as integers');
        }
    }

    public function testEncodePathHasExactlyOneExpressionConstructionSite(): void
    {
        // Counted probe (sc-S09, sugar-constraints-009/-002): a t-term row
        // must no longer allocate t throwaway Expressions. The instrumented
        // before/after figures live in the step log; this is the durable
        // in-suite half — the encode path's Expression construction sites
        // are counted through reflection over the source, and the count is
        // exactly one (the fromTerms() seam). Chained arithmetic anywhere in
        // encode() or its row-shape helpers would re-introduce the
        // O(t²) assembly and reddens here.
        $construction = '/Expression::(variable|zero|ofConstant|fromTerms)\s*\(/';
        $chained = '/->(plus|minus|times|withConstant)\s*\(/';

        $encodeBody = self::methodBody('encode');
        preg_match_all($construction, $encodeBody, $built);
        $this->assertSame(
            ['Expression::fromTerms('],
            $built[0],
            'encode() must construct rows only through the single-allocation fromTerms() seam'
        );
        preg_match_all($chained, $encodeBody, $chainedMatches);
        $this->assertSame(
            [],
            $chainedMatches[0],
            'encode() must not chain immutable arithmetic — that is the throwaway-Expression shape sc-S09 killed'
        );

        foreach (['preferenceRow', 'floorRow', 'capRow', 'fillRow'] as $helper) {
            $body = self::methodBody($helper);
            $this->assertMatchesRegularExpression(
                '/self::column\s*\(/',
                $body,
                "{$helper}() must register its columns through the integer-index seam"
            );
            $this->assertStringNotContainsString('Expression::', $body, "{$helper}() must not construct Expressions at all");
            preg_match_all($chained, $body, $helperChained);
            $this->assertSame(
                [],
                $helperChained[0],
                "{$helper}() must not chain immutable arithmetic onto the encode path"
            );
        }
    }

    public function testEncodePathUsesNoStringKeyedCoefficientLookups(): void
    {
        // Counted probe (sc-S09, -002 encode half): string-key hashtable ops
        // per arithmetic touch are gone from the encode path — coefficient
        // maps are integer-indexed once at column registration, so the only
        // name→index door is the column() seam's own $indexOf bookkeeping.
        // A row coefficient write keyed by a variable NAME (e.g.
        // $coefs['dm' . $tag]) would mean the string-key merge is back.
        foreach (['encode', 'preferenceRow', 'floorRow', 'capRow', 'fillRow'] as $method) {
            $body = self::methodBody($method);
            preg_match_all('/\$coefs\[[^\]]*\'/', $body, $nameKeyed);
            $this->assertSame(
                [],
                $nameKeyed[0],
                "{$method}() must key coefficient writes by integer column index, never by name"
            );
        }
    }

    /**
     * Reflection source-shape helper (house style of
     * CassowarySolverTest::testUnreachableRuntimeExceptionGuardsKeepTheirShape):
     * the exact method body of CassowarySolver, so the counted probes above
     * read the shipped bytes rather than a remembered copy.
     */
    private function methodBody(string $method): string
    {
        $reflection = new \ReflectionMethod(\SugarCraft\Constraints\CassowarySolver::class, $method);
        $lines = file((string) $reflection->getFileName());
        $this->assertIsArray($lines);

        return implode('', array_slice(
            $lines,
            $reflection->getStartLine() - 1,
            $reflection->getEndLine() - $reflection->getStartLine() + 1
        ));
    }
}
