<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Audit F-D1: `docs/PERMISSIONS.md`'s introduction against the matcher.
 *
 * The page's opening paragraph said "rule patterns match tool NAMES only" and
 * that `Bash(rm *)` "matches nothing" for two rounds after argument-scoped
 * matching shipped (`d3d90fece`, `c8fc573a5`) and `WebFetch(domain:…)` host
 * rules joined it (`a9c5edbdd`) — the body had been rewritten and the
 * first thing every reader sees still contradicted it. Each example pattern
 * the introduction now quotes is checked against {@see PermissionRule}, so a
 * matcher change that makes one of them false has to change the page too.
 */
final class PermissionsIntroDriftTest extends TestCase
{
    private const DOC = __DIR__ . '/../../docs/PERMISSIONS.md';

    public function testTheIntroductionNoLongerClaimsNameOnlyMatching(): void
    {
        $intro = self::intro();

        $this->assertDoesNotMatchRegularExpression('/names?\s+only/i', $intro, 'the retracted name-only claim is back in the introduction');
        $this->assertStringNotContainsString('matches nothing', $intro);
    }

    /**
     * ISS-121: the page's list of tool names a pattern may start with IS
     * {@see ToolCatalog::names()}, and nothing guards the equality. A built-in
     * that joins the catalog without joining the paragraph teaches a rule that
     * matches no tool — the exact silent no-op the page itself warns about two
     * sentences below its roster, where `Doctor` stood for `doctor`. Checked in
     * both directions: a missing name and a retired one still quoted as live.
     */
    public function testThePatternToolRosterIsTheWholeCatalog(): void
    {
        $paragraph = self::patternRosterParagraph();

        preg_match_all('/`([^`]+)`/', $paragraph, $hits);
        $cited = array_values(array_unique(array_filter(
            $hits[1],
            static fn (string $token): bool => preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $token) === 1,
        )));
        sort($cited);

        $names = ToolCatalog::names();
        sort($names);

        self::assertNotEmpty($names, 'the catalog answered with no tool at all');
        self::assertSame($names, $cited, 'docs/PERMISSIONS.md roster paragraph and ToolCatalog::names() have drifted');
    }

    /**
     * The roster paragraph, by its own opening sentence: the tool cites that
     * live outside it (the grammar sentences further down the page, the
     * `HOOKS.md` link) are deliberately not part of the set.
     */
    private static function patternRosterParagraph(): string
    {
        $doc = (string) file_get_contents(self::DOC);
        $start = strpos($doc, 'The tool names a pattern can start with');
        self::assertNotFalse($start, 'PERMISSIONS.md lost the sentence that introduces the pattern tool roster');
        $end = strpos($doc, "\n\n", (int) $start);
        self::assertNotFalse($end, 'the pattern tool roster paragraph has no end');

        return substr($doc, (int) $start, (int) $end - (int) $start);
    }

    /**
     * Every `Tool(argument)` example the introduction quotes is an
     * argument-scoped rule over a tool whose subject the matcher reads.
     */
    public function testEveryQuotedArgumentPatternIsOneTheMatcherReads(): void
    {
        preg_match_all('/`([A-Za-z_]+)\(([^`)]+)\)`/', self::intro(), $m, PREG_SET_ORDER);
        $tools = array_column($m, 1);

        $this->assertSame(['Bash', 'Read', 'WebFetch'], $tools, 'the introduction should show one shell, one path and one host pattern');

        foreach ($m as [$quoted, $tool]) {
            $rule = new PermissionRule(trim($quoted, '`'), PermissionAction::Deny);
            $this->assertNotNull($rule->argumentPattern(), "{$quoted} is not argument-scoped");
            $this->assertNotNull(PermissionRule::subjectArgumentName($tool), "{$quoted}: the matcher reads no subject for {$tool}");
        }
    }

    /**
     * The introduction's three claims as behaviour: `Bash(rm *)` matches a
     * command, `Read(.env)` matches a symlink to the file once the project
     * root is known, and `WebFetch(domain:github.com)` matches by host, not
     * by url text.
     */
    public function testTheIntroductionsExamplesMatchWhatItSaysTheyMatch(): void
    {
        $this->assertTrue((new PermissionRule('Bash(rm *)', PermissionAction::Deny))
            ->matches(new ToolCall('Bash', ['command' => 'rm -rf build'])));

        $dir = sys_get_temp_dir() . '/sc_perm_intro_' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        try {
            file_put_contents($dir . '/.env', 'x');
            HostFs::symlinkOrSkip('.env', $dir . '/settings');

            $envRule = new PermissionRule('Read(.env)', PermissionAction::Deny);
            $this->assertTrue($envRule->matches(new ToolCall('Read', ['file_path' => 'settings']), true, $dir));
            $this->assertFalse(
                $envRule->matches(new ToolCall('Read', ['file_path' => 'settings'])),
                'without the root only the spelling is judged — the intro says the root is what follows the link',
            );
        } finally {
            @unlink($dir . '/settings');
            @unlink($dir . '/.env');
            @rmdir($dir);
        }

        $host = new PermissionRule('WebFetch(domain:github.com)', PermissionAction::Allow);
        $this->assertTrue($host->matches(new ToolCall('WebFetch', ['url' => 'https://github.com/x'])));
        $this->assertFalse($host->matches(new ToolCall('WebFetch', ['url' => 'https://github.com@evil.example/'])));
    }

    /** The introduction's link lands on a heading that exists. */
    public function testTheIntroductionLinksToTheMatchingSection(): void
    {
        $this->assertSame(1, preg_match('/\]\(#([a-z0-9-]+)\)/', self::intro(), $m), 'the introduction no longer links to the matching section');

        preg_match_all('/^#{2,4} (.+)$/m', (string) file_get_contents(self::DOC), $headings);
        $slugs = array_map(
            // GitHub's anchor rule, reduced to what this page's headings use:
            // lower-case, drop punctuation, spaces to hyphens.
            static fn(string $h): string => str_replace(' ', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower(trim($h)))),
            $headings[1],
        );

        $this->assertContains($m[1], $slugs);
    }

    /** Everything between the H1 and the first horizontal rule. */
    private static function intro(): string
    {
        $doc = (string) file_get_contents(self::DOC);
        $end = strpos($doc, "\n---\n");
        self::assertNotFalse($end, 'PERMISSIONS.md lost the rule that ends its introduction');

        return substr($doc, 0, $end);
    }
}
