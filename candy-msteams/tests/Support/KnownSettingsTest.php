<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\KnownSettings;
use PHPUnit\Framework\TestCase;

/** The list of known keys against what the bundle documents: neither may miss one of the other's. */
final class KnownSettingsTest extends TestCase
{
    public function testTheExampleConfigNamesNothingUnknown(): void
    {
        $example = \json_decode((string) \file_get_contents(\dirname(__DIR__, 2) . '/config.example.json'), true, 32, \JSON_THROW_ON_ERROR);

        self::assertSame([], KnownSettings::unknownIn($example));
    }

    public function testEveryDocumentedSettingIsKnown(): void
    {
        $documented = self::documented();
        self::assertContains('threadContext.enabled', $documented);
        foreach ($documented as $name) {
            $tree = 'value';
            foreach (\array_reverse(\explode('.', $name)) as $key) {
                $tree = [$key => $tree];
            }
            self::assertSame([], KnownSettings::unknownIn($tree), $name);
        }
    }

    /** What help and README say may be set per account is written flat there, not as in the tree. */
    public function testATreeInsideAnAccountIsNamed(): void
    {
        self::assertSame(
            ['accounts.*.access', 'accounts.*.approvals.approvers', 'accounts.*.approvalRoster'],
            KnownSettings::unknownIn(['accounts' => ['work' => [
                'access' => ['dmPolicy' => 'disabled'],
                'approvals' => ['approvers' => ['u1'], 'ttlMinutes' => 5],
                'approvalRoster' => ['u1'],
                'dmPolicy' => 'disabled',
            ]]]),
        );
    }

    /** @return list<string> the dotted names in the first column of the README's settings table */
    private static function documented(): array
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        $table = (string) \strstr($readme, "\n## Settings reference");
        \preg_match_all('/^\| (`[^|]+) \|/m', (string) \strstr($table, '### Environment overrides', true), $rows);
        $names = [];
        foreach ($rows[1] as $cell) {
            $section = '';
            foreach (\explode(' / ', \str_replace('`', '', $cell)) as $name) {
                // "`ambient.maxMessages` / `maxChars`": the later names share the first one's section.
                if (\str_contains($name, '.')) {
                    $section = \substr($name, 0, (int) \strrpos($name, '.') + 1);
                } else {
                    $name = $section . $name;
                }
                $names[] = $name;
            }
        }
        self::assertGreaterThan(30, \count($names), 'the table was not found');

        return $names;
    }
}
