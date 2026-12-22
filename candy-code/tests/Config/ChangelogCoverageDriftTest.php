<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * CHANGELOG.md declares itself the going-forward source of truth for what
 * changed (its header), and the review found that promise drift: coverage
 * stopped at 2026-11-12 while `src/`, `bin/` and `lang/` kept moving a month
 * further (candy-code-080). These guards make the drift fail loudly instead
 * of accumulating:
 *
 * 1. the newest dated `## ` section must stay within
 *    {@see self::STALENESS_WINDOW_DAYS} days of the newest commit touching
 *    `src/`, `bin/` or `lang/` — a month of undocumented phase work is
 *    exactly what the register rejected;
 * 2. every backticked commit id the file cites must resolve to a real commit
 *    object — an entry that points at nothing is a fabricated doc;
 * 3. the `candy-code/latest` row of the Tag anchors table must name a commit
 *    the tag has pointed at or passed, with that commit's author date, no
 *    further behind the tag on disk than the same window.
 *
 * Git access is depth-tolerant. The coverage leg falls back to the checked-out
 * HEAD's date when path-filtered history is unavailable (a shallow CI
 * checkout sees only HEAD, whose date is always at least as recent as any
 * commit the filtered walk could name, so the bound stays conservative). The
 * object legs skip on a shallow repository, where old commits and old tagged
 * objects are legitimately absent rather than wrong.
 */
final class ChangelogCoverageDriftTest extends TestCase
{
    /** How long the newest dated section may trail the newest functional commit. */
    private const STALENESS_WINDOW_DAYS = 21;

    private const DAY_SECONDS = 86400;

    public function testNewestSectionTracksTheNewestFunctionalCommit(): void
    {
        $sectionDate = $this->newestSectionDate();
        $commitDate = $this->newestFunctionalCommitDate();

        $sectionTs = strtotime($sectionDate . ' 00:00:00 UTC');
        $commitTs = strtotime($commitDate . ' 00:00:00 UTC');
        self::assertIsInt($sectionTs);
        self::assertIsInt($commitTs);

        $days = (int) floor(($commitTs - $sectionTs) / self::DAY_SECONDS);

        self::assertLessThanOrEqual(
            self::STALENESS_WINDOW_DAYS,
            $days,
            "CHANGELOG.md's newest dated section ($sectionDate) is $days days behind the newest "
            . "commit touching src/, bin/ or lang/ ($commitDate). The file's header declares it the "
            . 'going-forward source of truth: add the section the window is asking for, or narrow '
            . 'the claim in the header — do not let the gap grow.',
        );
    }

    public function testEveryCitedCommitResolves(): void
    {
        $this->skipIfShallow('a shallow checkout legitimately lacks the old objects the file cites');

        $cited = $this->citedCommitIds();
        self::assertNotEmpty($cited, 'CHANGELOG.md cites no commit ids at all — the extractor '
            . 'and the file have drifted apart and this guard proves nothing');

        $root = $this->repoRoot();
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            'git -C ' . escapeshellarg($root) . " cat-file --batch-check='%(objectname) %(objecttype)'",
            $descriptors,
            $pipes,
        );
        self::assertIsResource($process);
        self::assertIsResource($pipes[0]);
        fwrite($pipes[0], implode("\n", $cited) . "\n");
        fclose($pipes[0]);
        $answer = rtrim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $stderr = rtrim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertSame(0, $exit, 'git cat-file failed: ' . $stderr);

        $out = explode("\n", $answer);

        self::assertCount(\count($cited), $out, 'git cat-file answered a different number of '
            . 'objects than were asked for');
        foreach ($cited as $i => $sha) {
            self::assertMatchesRegularExpression(
                '/^[0-9a-f]{40} commit$/',
                $out[$i],
                "CHANGELOG.md cites `$sha` but it does not resolve to a commit "
                . '(' . $out[$i] . ') — a changelog entry that points at nothing is a fabricated doc',
            );
        }
    }

    public function testLatestTagRowMatchesDisk(): void
    {
        $this->skipIfShallow('a shallow checkout may not carry the tagged commit at all');

        $changelog = $this->changelog();
        self::assertSame(
            1,
            preg_match(
                '/^\| `candy-code\/latest` \|.*?(\d{4}-\d{2}-\d{2}), `([0-9a-f]{7,40})`/m',
                $changelog,
                $m,
            ),
            'the candy-code/latest row of the Tag anchors table no longer carries a '
            . '"last moved <date>, <sha>" pair — the guard cannot anchor it',
        );

        [$rowDate, $rowSha] = [$m[1], $m[2]];

        $full = $this->git('rev-parse', '--verify', 'refs/tags/candy-code/latest');
        self::assertNotSame('', $full, 'refs/tags/candy-code/latest does not exist on disk');
        // CI moves the tag after each green push, so no commit can name where
        // the tag will be once that commit is out. The row may trail the tag,
        // but only along its own history and within the window.
        $row = $this->git('rev-parse', '--verify', $rowSha . '^{commit}');
        self::assertSame(
            $row,
            $this->git('merge-base', $row, $full),
            "the Tag anchors row cites $rowSha for candy-code/latest, but the tag points at $full, which does not contain it",
        );

        $rowCommitDate = $this->git('log', '-1', '--format=%ad', '--date=short', $row);
        self::assertSame(
            $rowDate,
            $rowCommitDate,
            "the Tag anchors row says candy-code/latest was moved on $rowDate, but the author date of "
            . "the commit it cites is $rowCommitDate — the table contradicts disk",
        );

        $tagDate = $this->git('log', '-1', '--format=%ad', '--date=short', $full);
        self::assertLessThanOrEqual(
            self::STALENESS_WINDOW_DAYS,
            (int) floor((strtotime($tagDate . ' UTC') - strtotime($rowDate . ' UTC')) / self::DAY_SECONDS),
            "the Tag anchors row names a candy-code/latest of $rowDate, but the tag moved on to $full ($tagDate): update the row",
        );
    }

    /**
     * The date of the newest `## ` section header in the file.
     */
    private function newestSectionDate(): string
    {
        $count = preg_match_all('/^## .*?(\d{4}-\d{2}-\d{2})\s*$/m', $this->changelog(), $found);
        self::assertIsInt($count);

        $dates = $found[1];
        self::assertNotEmpty($dates, 'CHANGELOG.md carries no dated ## section to measure');
        sort($dates);

        return end($dates);
    }

    /**
     * Author date of the newest commit touching the package's functional
     * surfaces; falls back to HEAD's date when path-filtered history is not
     * available (a shallow checkout), which is conservative — see class doc.
     *
     * The pathspecs are package-relative because `git()` runs with `-C` at the
     * package directory — correct in the monorepo and in a split-repo clone
     * alike, where the package IS the root.
     */
    private function newestFunctionalCommitDate(): string
    {
        $date = $this->git(
            'log',
            '-1',
            '--format=%ad',
            '--date=short',
            '--',
            'src',
            'bin',
            'lang',
        );
        if ($date !== '') {
            return $date;
        }

        $date = $this->git('log', '-1', '--format=%ad', '--date=short');

        self::assertNotSame('', $date, 'not one commit date is readable from this checkout');

        return $date;
    }

    /**
     * Every backticked 7-40 character hex token in the file.
     *
     * @return list<string>
     */
    private function citedCommitIds(): array
    {
        preg_match_all('/`([0-9a-f]{7,40})`/', $this->changelog(), $found);

        return array_values(array_unique($found[1]));
    }

    private function changelog(): string
    {
        $path = self::packageDir() . '/CHANGELOG.md';
        $body = file_get_contents($path);
        self::assertIsString($body, "CHANGELOG.md is unreadable at $path");

        return $body;
    }

    private static function packageDir(): string
    {
        $dir = realpath(__DIR__ . '/../..');
        self::assertIsString($dir);

        return $dir;
    }

    private function repoRoot(): string
    {
        $root = $this->git('rev-parse', '--show-toplevel');
        self::assertNotSame('', $root, 'this checkout is not a git repository');

        return $root;
    }

    private function skipIfShallow(string $reason): void
    {
        if ($this->git('rev-parse', '--is-shallow-repository') === 'true') {
            self::markTestSkipped('shallow checkout: ' . $reason);
        }
    }

    /**
     * @param list<string> $args
     */
    private function git(string ...$args): string
    {
        $command = 'git -C ' . escapeshellarg(self::packageDir());
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        $out = [];
        $code = 0;
        exec($command . ' 2>/dev/null', $out, $code);

        return $code === 0 ? trim(implode("\n", $out)) : '';
    }
}
