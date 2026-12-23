<?php

declare(strict_types=1);

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Site-body guard — the public docs page for this template must keep
 * saying what the README says (lib-reviews-1102 C1/M7/M13/M12 cluster).
 *
 * docs/_data/candy-starter.body.html is hand-maintained input to
 * tools/gen-docs.php; nothing else pins its prose, so the highest-
 * consequence claims for a template — HOW you install it, WHAT the Model
 * contract requires, WHERE the copyable examples live, and what the entry
 * point costs — are asserted here. In a standalone split-repo clone the
 * monorepo docs tree is absent and each test skips loudly rather than
 * failing for the wrong reason. Alongside the body legs sits the README
 * census arm (candy-starter-002/010): the 'Every shipped file' tree must
 * enumerate exactly the tracked set — the drift guard the old tree
 * annotation advertised in words but never ran.
 */
final class SiteBodyTruthTest extends TestCase
{
    private function body(): ?string
    {
        $path = dirname(__DIR__, 2) . '/docs/_data/candy-starter.body.html';

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function testTheInstallBlockTeachesCreateProjectNotRequire(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('monorepo docs tree not present in this clone');
        }

        $this->assertStringContainsString(
            'composer create-project sugarcraft/candy-starter',
            $body,
            'the site install block must teach the only working install verb for a type:project package',
        );
        $this->assertStringNotContainsString(
            'composer require sugarcraft/candy-starter',
            $body,
            'Composer does not refuse a project-type require — the site must still teach create-project: a require drops the skeleton into vendor/ and merges its App\\ autoload map',
        );
        $this->assertStringContainsString(
            'stopSignal()',
            $body,
            'the entry-point card must include the stopSignal() exit tail — the bin is not just three lines any more (M2)',
        );
    }

    public function testTheContractClaimNamesAllFourModelMethods(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('monorepo docs tree not present in this clone');
        }

        $this->assertStringContainsString(
            'init / update / view / subscriptions',
            $body,
            'the pure-Model anatomy card must enumerate the real required set, not a three-method subset',
        );
        $this->assertStringContainsString(
            'subscriptions()',
            $body,
            'the API table must carry the subscriptions() row — omitting it is what made the page contradict the README',
        );
    }

    public function testTheBodyNeverPointsAtPhantomExamplesOrOverclaimsGifs(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('monorepo docs tree not present in this clone');
        }

        // The body cites the shipped examples with the repo-relative
        // spelling 'examples/<name>.php'. A blanket '/examples' absence-ban
        // predated the examples/ tree landing (candy-starter-STEP-01) and was
        // false to what the page now lawfully carries; the real rule is the
        // inversion (candy-starter-STEP-03): every citation must resolve to a
        // file on disk — no link may point at a phantom example — and every
        // shipped example must be cited. A future '/examples/…' docs edit is
        // a legitimate spelling and must never redden this guard.
        preg_match_all('#examples/([A-Za-z0-9._-]+\.php)#', $body, $found);
        $cited = array_values(array_unique($found[1]));
        $this->assertNotEmpty(
            $cited,
            'the body names no examples/ files — the copyable-examples claim has nothing behind it',
        );

        foreach ($cited as $name) {
            $this->assertFileExists(
                dirname(__DIR__) . '/examples/' . $name,
                'the body points at a phantom example: ' . $name,
            );
        }

        $dir = dirname(__DIR__) . '/examples';
        $shipped = array_values(array_filter(
            scandir($dir) ?: [],
            static fn (string $file): bool => str_ends_with($file, '.php'),
        ));
        foreach ($shipped as $name) {
            $this->assertContains(
                $name,
                $cited,
                'examples/' . $name . ' ships but the body never cites it — readers cannot find it',
            );
        }

        $this->assertStringNotContainsString(
            'GIFs of every example',
            $body,
            'exactly one .vhs tape ships; the demo section must not claim more',
        );
    }

    public function testTheProgramRowIsAttributedToSugarCoreNotTheStarter(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('monorepo docs tree not present in this clone');
        }

        $this->assertMatchesRegularExpression(
            '/Program <em>\(sugar-core\)<\/em>.{0,120}not shipped by the template/',
            $body,
            'run() belongs to the sugar-core dependency; the API table must say so',
        );
    }

    /**
     * Fork-checklist parity arm (candy-starter-013): item 2 must name both
     * replacement sites on both prose surfaces. bin/start constructs the
     * demo Model inside `new Program(...)` — swapping only the import does
     * not rebind the entry point. The site body always said this while the
     * README undercounted one site (the drift the finding recorded); this
     * arm pins the copies against each other AND against the code, so the
     * undercount can never silently return.
     */
    public function testTheForkChecklistEntrySwapNamesBothSitesOnBothSurfaces(): void
    {
        $body = $this->body();
        if ($body === null) {
            $this->markTestSkipped('monorepo docs tree not present in this clone');
        }

        $readme = (string) file_get_contents(dirname(__DIR__) . '/README.md');
        $this->assertMatchesRegularExpression(
            '/^2\. `bin\/start`[^\n]*use App\\\\Counter;[^\n]*new Counter\(\)[^\n]*$/m',
            $readme,
            'README forking item 2 must name both swap sites: the use App\\Counter import AND the new Counter() construction',
        );
        $this->assertMatchesRegularExpression(
            '/swap the <code>use App\\\\Counter;<\/code> import, and the <code>new Counter\(\)<\/code> in the <code>new Program\(\.\.\.\)<\/code> call/',
            $body,
            'the site body must keep naming both replacement sites',
        );
        // Ground truth: the entry point really carries both sites — the
        // pin guards the prose against the code, not against a fixed string.
        $bin = (string) file_get_contents(dirname(__DIR__) . '/bin/start');
        $this->assertStringContainsString('use App\Counter;', $bin);
        $this->assertStringContainsString('new Program(new Counter())', $bin);
    }

    /**
     * README census arm (candy-starter-002/010): the tree under
     * 'Every shipped file, and what it demonstrates:' must name exactly
     * the tracked set. Directory nodes may aggregate by naming their
     * children in the comment (lang/, examples/); every other file
     * appears as its own leaf. Skips loudly outside a git checkout — a
     * create-project artifact has no tracked set to diff against.
     */
    public function testTheReadmeTreeEnumeratesEveryTrackedFile(): void
    {
        $declared = $this->readmeTreeFiles((string) file_get_contents(dirname(__DIR__) . '/README.md'));
        $this->assertNotEmpty($declared, 'the README census fence parsed to nothing — the block shape changed');

        $tracked = $this->trackedFiles();
        if ($tracked === null) {
            $this->markTestSkipped('not a git checkout — the README census arm needs the tracked-file set');
        }

        $missing = array_values(array_diff($tracked, $declared));
        $phantom = array_values(array_diff($declared, $tracked));
        $this->assertSame([], $missing, 'the README tree omits tracked files: ' . implode(', ', $missing));
        $this->assertSame([], $phantom, 'the README tree names files that are not tracked: ' . implode(', ', $phantom));
    }

    /**
     * Parse the census fence into package-relative paths.
     *
     * @return list<string>
     */
    private function readmeTreeFiles(string $readme): array
    {
        $at = strpos($readme, 'Every shipped file, and what it demonstrates:');
        $this->assertNotFalse($at, 'the README census claim disappeared — the tree guard needs its anchor');

        $open = strpos($readme, '```', $at);
        $this->assertNotFalse($open, 'no fence follows the census claim');
        $close = strpos($readme, '```', $open + 3);
        $this->assertNotFalse($close, 'the census fence is never closed');

        $declared = [];
        $stack = [];
        $seenRoot = false;

        foreach (preg_split('/\r\n|\r|\n/', substr($readme, $open + 3, $close - $open - 3)) as $raw) {
            // Fold the box-drawing glyphs to ASCII so indentation is plain byte math.
            $line = strtr($raw, ['│' => '|', '├' => '+', '└' => '\\', '─' => '-']);
            if (!preg_match('/^((?:(?:\|   |    ))*)([+\\\\]-{2} )?(.*)$/', $line, $m)) {
                continue;
            }
            $rest = trim($m[3]);
            if ($rest === '') {
                continue;
            }
            $depth = intdiv(strlen($m[1]), 4) + ($m[2] !== '' ? 1 : 0);

            $hash = strpos($rest, ' #');
            $name = rtrim($hash === false ? $rest : substr($rest, 0, $hash));
            $comment = $hash === false ? '' : substr($rest, $hash + 2);

            if ($depth === 0) {
                $this->assertSame('my-app/', $name, 'the census fence must open at the my-app/ root node');
                $this->assertFalse($seenRoot, 'the census fence carries a second root node');
                $seenRoot = true;
                $stack = [];
                continue;
            }

            if (str_ends_with($name, '/')) {
                array_splice($stack, 0, $depth);
                $stack[] = $name;
                // Aggregation: a directory node may name its child files in its comment.
                if (preg_match_all('/\b([a-z0-9][a-z0-9.-]*\.php)\b/', $comment, $found)) {
                    foreach (array_unique($found[1]) as $child) {
                        $declared[] = implode('', $stack) . $child;
                    }
                }
                continue;
            }

            $declared[] = implode('', array_slice($stack, 0, $depth)) . $name;
        }

        return $declared;
    }

    /**
     * @return list<string>|null tracked package files relative to the package dir, or null when git cannot answer
     */
    private function trackedFiles(): ?array
    {
        $out = [];
        $status = 0;
        exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' ls-files 2>/dev/null', $out, $status);
        if ($status !== 0) {
            return null;
        }

        return array_map(static fn (string $line): string => trim($line, "/\r\n"), $out);
    }
}
