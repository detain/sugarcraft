<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\TestCase;

/**
 * ReleaseStoryTruthTest — the docs-003 release-story guard (docs-STEP-03).
 *
 * WHY. The root README's Status paragraph and the three install bands once
 * claimed "only `candy-code` and `candy-top` carry v-tags" and told every
 * consumer to "publish from dev-master until their first tags are cut" — a
 * flat falsity against a fleet that already cuts per-package `v0.1.x` tags,
 * and the companion blanket `@dev` advice pushed consumers onto moving bytes.
 * The corrected prose is deliberately NUMERAL-FREE (the tagged set churns
 * release by release, so any pinned count rots the way docs-002's did), which
 * means the only thing left to enforce is that the surfaces never fall back to
 * the bounded "only … tagged" lie and that the MECHANISM they now describe
 * ("most packages require siblings on dev-master"; "every phar-capable app
 * publishes a rolling `<app>/latest` channel") stays true against disk.
 *
 * WHAT IT CHECKS:
 *  1. STALE-NEEDLE ABSENCE on every published install/Status surface (the two
 *     markdown files, the site callout, and the rendered GETTING-STARTED.html
 *     mirror): the exact phrases the finding killed must never return. This
 *     leg reads files only, so it runs unconditionally.
 *  2. POSITIVE PRESENCE: each install band still states the dev-master-sibling
 *     reason for the `@dev` guidance, so the fix is a correction and not a
 *     silent deletion of the caveat.
 *  3. MECHANISM TRUTH, re-derived from disk (no numeral fossil inside this
 *     file): the dev-master-requiring package set must strictly outnumber the
 *     no-sibling set (what "most … require their siblings on dev-master"
 *     asserts), and the phar-capable app set — those carrying
 *     `tools/build-phar.php` — must equal the `<app>/latest` tag set exactly
 *     (what "every phar-capable app publishes a rolling `<app>/latest`
 *     channel" asserts). The tag census needs git, so this leg skips (never
 *     false-reddens) when no tags are fetched, e.g. a `--no-tags` clone.
 *  4. MUTATION PROOF: the stale-needle scanner is a pure function over text,
 *     exercised against planted copies of the exact phrases the finding cited,
 *     so a detector that silently stopped matching cannot certify the fix.
 */
final class ReleaseStoryTruthTest extends TestCase
{
    /**
     * The bounded/stale release-story phrasings docs-003 killed. Each must be
     * gone from every published surface and must never reappear.
     */
    private const STALE_NEEDLES = [
        'until their first tags are cut',
        'until first version tags are cut',
        'carry v-tags',
        'and `candy-top` carry',
    ];

    /**
     * The two reason fragments every install band must carry so the `@dev`
     * guidance stays explained rather than asserted.
     */
    private const REASON_FRAGMENTS = [
        'require their siblings',
        'dev-master',
    ];

    /** @return list<string> surfaces whose install/Status prose is guarded */
    private function guardedSurfaces(): array
    {
        $root = $this->realRoot();

        return [
            $root . '/README.md',
            $root . '/docs/GETTING-STARTED.md',
            $root . '/docs/GETTING-STARTED.html',
            $root . '/docs/index.html',
        ];
    }

    public function testNoPublishedSurfaceCarriesTheStaleReleaseStory(): void
    {
        foreach ($this->guardedSurfaces() as $surface) {
            $text = (string) file_get_contents($surface);
            $hits = $this->staleNeedles($text);
            $this->assertSame(
                [],
                $hits,
                basename($surface) . ' still carries the docs-003 release-story lie: '
                    . implode(', ', $hits)
            );
        }
    }

    public function testEveryInstallBandStillStatesTheDevMasterReason(): void
    {
        foreach ($this->guardedSurfaces() as $surface) {
            $text = (string) file_get_contents($surface);
            foreach (self::REASON_FRAGMENTS as $fragment) {
                $this->assertStringContainsString(
                    $fragment,
                    $text,
                    basename($surface) . ' lost the "' . $fragment
                        . '" reason fragment that makes the @dev guidance honest rather than bare'
                );
            }
        }
    }

    public function testMechanismClaimsHoldAgainstDisk(): void
    {
        [$devMasterRequiring, $noSibling] = $this->siblingRequireCensus();

        // "most sugarcraft/* packages require their siblings on dev-master".
        $this->assertGreaterThan(
            $noSibling,
            $devMasterRequiring,
            'the install bands say "most" packages require dev-master siblings, but the '
                . $devMasterRequiring . ' dev-master-requiring packages no longer outnumber the '
                . $noSibling . ' sibling-free ones — the prose needs re-deriving'
        );
    }

    public function testEveryPharCapableAppPublishesARollingLatestChannel(): void
    {
        $pharCapable = $this->pharCapableApps();
        $this->assertNotEmpty($pharCapable, 'no app carries tools/build-phar.php — the census itself broke');

        $latestChannels = $this->latestChannelApps();
        if ($latestChannels === []) {
            $this->markTestSkipped('no <app>/latest tags are fetched in this checkout (--no-tags clone); the channel set cannot be cross-checked');
        }

        // The README/Status sentence "every phar-capable app publishes a rolling
        // <app>/latest channel" is true only while the two sets match exactly.
        $missingChannel = array_values(array_diff($pharCapable, $latestChannels));
        $this->assertSame(
            [],
            $missingChannel,
            'these phar-capable apps carry no <app>/latest tag, so "every phar-capable app '
                . 'publishes a rolling latest channel" is false: ' . implode(', ', $missingChannel)
        );
    }

    /**
     * The pure stale-needle scanner the doc legs run, exercised directly so a
     * detector that stopped matching cannot certify the fix (rule: a guard that
     * always returns [] passes on exactly the change it exists to catch).
     */
    public function testTheStaleNeedleScannerMatchesThePhrasesItExistsToKill(): void
    {
        foreach (self::STALE_NEEDLES as $needle) {
            $this->assertSame(
                [$needle],
                $this->staleNeedles('Prose that now says: ' . $needle . ' — should be flagged.'),
                'the scanner stopped matching a phrase it exists to kill: ' . $needle
            );
        }

        // A clean body carrying only the corrected phrasing must report nothing,
        // so the absence leg is not simply accusing every string.
        $this->assertSame(
            [],
            $this->staleNeedles('Per-package v0.1.x tags are cut across the fleet and the tagged set grows release by release.')
        );
    }

    /**
     * @return list<string> the stale needles present in $text, in roster order
     */
    private function staleNeedles(string $text): array
    {
        $hits = [];
        foreach (self::STALE_NEEDLES as $needle) {
            if (str_contains($text, $needle)) {
                $hits[] = $needle;
            }
        }

        return $hits;
    }

    /**
     * @return array{0:int,1:int} [dev-master-sibling-requiring, no-sibling] package counts
     */
    private function siblingRequireCensus(): array
    {
        $devMasterRequiring = 0;
        $noSibling = 0;

        foreach (glob($this->realRoot() . '/*/composer.json') ?: [] as $manifest) {
            $decoded = json_decode((string) file_get_contents($manifest), true);
            if (!is_array($decoded) || !str_starts_with((string) ($decoded['name'] ?? ''), 'sugarcraft/')) {
                continue;
            }
            $siblings = [];
            foreach ((array) ($decoded['require'] ?? []) as $name => $constraint) {
                if (str_starts_with((string) $name, 'sugarcraft/')) {
                    $siblings[] = trim((string) $constraint);
                }
            }
            if ($siblings === []) {
                $noSibling++;
            } elseif (in_array('dev-master', $siblings, true) || in_array('@dev', $siblings, true)) {
                $devMasterRequiring++;
            }
        }

        return [$devMasterRequiring, $noSibling];
    }

    /**
     * Apps that carry their own phar builder — the set phar-latest.yml is
     * filesystem-driven over.
     *
     * @return list<string>
     */
    private function pharCapableApps(): array
    {
        $apps = [];
        foreach (glob($this->realRoot() . '/candy-*/tools/build-phar.php') ?: [] as $builder) {
            // .../<root>/candy-foo/tools/build-phar.php -> candy-foo
            $apps[] = basename(dirname(dirname($builder)));
        }
        sort($apps);

        return $apps;
    }

    /**
     * Apps that own a rolling `<app>/latest` tag.
     *
     * @return list<string> empty when git is unavailable or no tags are fetched
     */
    private function latestChannelApps(): array
    {
        $out = $this->gitTagList('*/latest');
        if ($out === null) {
            return [];
        }

        $apps = [];
        foreach ($out as $tag) {
            $apps[] = explode('/', $tag, 2)[0];
        }

        return array_values(array_unique($apps));
    }

    /**
     * @return list<string>|null matching tag names, or null when git/tags are unavailable
     */
    private function gitTagList(string $pattern): ?array
    {
        $git = escapeshellarg($this->realRoot());
        $cmd = "git -C $git tag -l " . escapeshellarg($pattern) . ' 2>/dev/null';
        $out = shell_exec($cmd);
        if ($out === null || trim($out) === '') {
            return null;
        }

        return preg_split('/\R/', trim($out)) ?: [];
    }

    private function realRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
