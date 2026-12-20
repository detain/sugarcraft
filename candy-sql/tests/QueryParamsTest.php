<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Sql\QueryParams;

/**
 * SQL-O23 (once-030): placeholder detection is the gate into the bind
 * prompt, so its syntax scan is load-bearing security surface — anything it
 * misreads either ships a hand-interpolated literal or refuses a runnable
 * statement. The legs cover every region a `?` or `:name` may legitimately
 * NOT appear in: quoted strings (doubling and backslash escapes), quoted
 * identifiers, line and block comments, PostgreSQL dollar-quoted bodies,
 * the PostgreSQL ::cast, and time literals like ':30'.
 */
final class QueryParamsTest extends TestCase
{
    public function testPositionalPlaceholdersAreDetectedInOrder(): void
    {
        $this->assertSame([null, null], QueryParams::detect('SELECT * FROM t WHERE a = ? AND b = ?'));
    }

    public function testNamedPlaceholdersAreDetectedByName(): void
    {
        $this->assertSame(['alpha', 'b2'], QueryParams::detect('SELECT * FROM t WHERE a = :alpha AND b = :b2'));
    }

    public function testRepeatedNamedPlaceholderYieldsBothOccurrences(): void
    {
        $this->assertSame(['who', 'who'], QueryParams::detect('WHERE name = :who OR alt = :who'));
    }

    public function testQuotedStringsHideTheirQuestionMarks(): void
    {
        $this->assertSame([null], QueryParams::detect("SELECT * FROM t WHERE x = '?' AND y = ?"));
        $this->assertSame([null], QueryParams::detect('SELECT * FROM t WHERE x = "?" AND y = ?'));
    }

    public function testDoubledQuoteEscapeKeepsTheStringOpen(): void
    {
        // The '?' lives INSIDE 'it''s ? still here' — the doubled quote is
        // data, not a close.
        $this->assertSame([null], QueryParams::detect("WHERE x = 'it''s ?' AND y = ?"));
    }

    public function testBackslashEscapeKeepsTheStringOpen(): void
    {
        $this->assertSame([null], QueryParams::detect("WHERE x = 'a\\?b' AND y = ?"));
    }

    public function testQuotedIdentifiersAreOpaque(): void
    {
        $this->assertSame([null], QueryParams::detect('SELECT `a?b`, ? FROM t'));
    }

    public function testCommentsHidePlaceholders(): void
    {
        $this->assertSame([null, null], QueryParams::detect("WHERE a = ? -- ?\nAND b = ?"));
        $this->assertSame([null], QueryParams::detect('SELECT ? # ? trailing'));
        $this->assertSame([null], QueryParams::detect('/* ? */ SELECT ?'));
    }

    public function testPostgresCastIsNotAPlaceholder(): void
    {
        $this->assertSame([], QueryParams::detect('SELECT a::text FROM t WHERE b = NULL'));
    }

    public function testTimeLiteralsAreNotNamedPlaceholders(): void
    {
        $this->assertSame([], QueryParams::detect("SELECT CAST('x' AS TIME) = '12:30'"));
        // A digit-led colon run is a time-ish literal, not a name.
        $this->assertSame([], QueryParams::detect('WHERE t > :30'));
    }

    public function testMixingFormsIsFlagged(): void
    {
        $detected = QueryParams::detect('WHERE a = ? AND b = :x');
        $this->assertSame([null, 'x'], $detected);
        $this->assertTrue(QueryParams::isMixed($detected));
        $this->assertFalse(QueryParams::isMixed(QueryParams::detect('WHERE a = ? AND b = ?')));
        $this->assertFalse(QueryParams::isMixed(QueryParams::detect('WHERE a = :x AND b = :y')));
    }

    public function testPlainStatementHasNoPlaceholders(): void
    {
        $this->assertSame([], QueryParams::detect('SELECT 1'));
    }

    public function testDollarQuotedTaggedBodyIsOpaque(): void
    {
        // candy-sql-007: a PG dollar-quoted body hides its `?`, its `:name`
        // and its embedded semicolons; the scan resumes after the close
        // tag, so the trailing ? is the only real binding.
        $this->assertSame(
            [null],
            QueryParams::detect('SELECT $body$ why?; still here :nope $body$ FROM t WHERE x = ?')
        );
    }

    public function testUntaggedDollarQuoteBodyIsOpaque(): void
    {
        $this->assertSame([], QueryParams::detect('$$ x; y $$; SELECT 1'));
        $this->assertSame([null], QueryParams::detect('$$ x; y $$; SELECT ?'));
    }

    public function testCloseTagMustMatchTheOpeningTag(): void
    {
        // The inner $other$ does not close $enc$ — the ? inside it stays data.
        $this->assertSame([null], QueryParams::detect('$enc$ $other$ ? $enc$ SELECT ?'));
    }

    public function testUnbalancedDollarQuoteConsumesTheRemainder(): void
    {
        // Defined behavior for an opener with no close tag: the rest of the
        // text is one opaque body — no crash, no phantom binding for the
        // `?` riding in the never-closed body.
        $this->assertSame([], QueryParams::detect('SELECT $$ never closed ? :nope'));
        $this->assertSame([], QueryParams::detect('CREATE FUNCTION $fn$ BEGIN SELECT ?; END $fn'));
    }

    public function testBareDollarIsNotADollarQuoteOpener(): void
    {
        // A lone `$`, a digit-led tag and a `$`-flanked non-tag run are
        // noise, not openers: the placeholder after each is still detected.
        $this->assertSame([null], QueryParams::detect('SELECT cost$ FROM t WHERE x = ?'));
        $this->assertSame([null], QueryParams::detect('SELECT $5 + 1 FROM t WHERE x = ?'));
        $this->assertSame([null], QueryParams::detect('SELECT a$b FROM t WHERE x = ?'));
    }

    public function testDollarSignInsideQuotedRegionsStaysOpaque(): void
    {
        // The quote and comment legs run first: a `$$` opener hidden inside
        // a string or a line comment never arms the dollar-quote skip.
        $this->assertSame([null], QueryParams::detect("SELECT '$$ ?' FROM t WHERE x = ?"));
        $this->assertSame([null], QueryParams::detect("-- $$ ?\nSELECT ?"));
    }
}
