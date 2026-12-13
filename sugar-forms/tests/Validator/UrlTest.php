<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Validator;

use PHPUnit\Framework\TestCase;
use SugarCraft\Forms\Validator\Url;

final class UrlTest extends TestCase
{
    private Url $v;

    protected function setUp(): void
    {
        $this->v = new Url();
    }

    public function testQualifiedHttpUrlsPass(): void
    {
        $this->assertSame(true, $this->v->validate('http://example.com'));
        $this->assertSame(true, $this->v->validate('https://example.com/path'));
        $this->assertSame(true, $this->v->validate('https://example.com/path?query=1#frag'));
        $this->assertSame(true, $this->v->validate('https://user:pw@example.com:8443/x'));
    }

    public function testSchemeIsCaseInsensitive(): void
    {
        $this->assertSame(true, $this->v->validate('HTTP://EXAMPLE.COM/'));
    }

    public function testRelativeFormsPass(): void
    {
        $this->assertSame(true, $this->v->validate('/files/a.txt'));
        $this->assertSame(true, $this->v->validate('./a.txt'));
        $this->assertSame(true, $this->v->validate('../a.txt'));
        $this->assertSame(true, $this->v->validate('//localhost/x'));
    }

    public function testEmptyPassesThroughToRequiredLeg(): void
    {
        $this->assertSame(true, $this->v->validate(''));
    }

    public function testDottedRequirementRefusesExtensionlessHosts(): void
    {
        // The fail-closed leg: filter_var ACCEPTS these, so a neutered
        // dot-leg flips both assertions red.
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('http://localhost/'));
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('http://intranet'));
    }

    public function testBracketedIpv6RefusedByDottedContract(): void
    {
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('http://[::1]/'));
    }

    public function testNonHttpSchemesRefused(): void
    {
        // ftp://example.com passes filter_var AND the dotted-host leg — only
        // the scheme leg refuses it; neuter the scheme leg and this reds.
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('ftp://example.com/'));
        // mailto: rides parse_url's null-host leg (fail-closed shape).
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('mailto:someone@somewhere.com'));
    }

    public function testSchemelessHostAndGarbageFail(): void
    {
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('example.com'));
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('not a url at all'));
    }

    public function testBackslashRelativeIsNotAccepted(): void
    {
        // Backslashes never make a relative form: only '/' roots are relative.
        $this->assertSame('Must be a valid URL (http, https only)', $this->v->validate('\\evil\\path'));
    }

    public function testSurroundingWhitespaceDoesNotChangeTheVerdict(): void
    {
        $this->assertSame(true, $this->v->validate('  https://example.com  '));
    }

    public function testAllowedSchemesConstantSpellsTheMessage(): void
    {
        $this->assertSame(['http', 'https'], Url::ALLOWED_SCHEMES);
    }
}
