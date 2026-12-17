<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\History;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Readline\History\FileHistory;

/**
 * S-11 (finding 041): the user-reachable FileHistory diagnostics are keyed.
 *
 * The thrown messages ride Lang::t('history.*') — the catalog↔call-site key
 * census below cross-checks every en.php key against every throw site at
 * runtime, so no key numeral is pinned here — while the 'sugar-readline: '
 * program tag stays a literal English grep-handle at every call site. The
 * five error_log() channels (destructor flush failure, tryOpen() decline,
 * read-lock degradation, the once-per-store Windows ACL decline, and the
 * run() paint-to-STDOUT notice in Readline.php) are the recorded
 * developer-facing English exemption: they tail logs, not the user's screen
 * (CALIBER_LEARNINGS 2026-11-15, roster re-derived from disk 2026-12-17).
 */
final class FileHistoryDiagnosticsI18nTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        T::setLocale('en');
        foreach ($this->dirs as $dir) {
            foreach (@\glob($dir . '/*') ?: [] as $f) {
                @\unlink((string) $f);
            }
            @\rmdir($dir);
        }
        $this->dirs = [];
    }

    private function freshDir(): string
    {
        $dir = \sys_get_temp_dir() . '/rl-i18n-' . bin2hex(random_bytes(4));
        if (!\mkdir($dir, 0700)) {
            $this->fail('cannot create temp dir');
        }
        $this->dirs[] = $dir;
        return $dir;
    }

    public function testEnglishRenderIsByteIdenticalToThePreKeyingMessage(): void
    {
        $dir = $this->freshDir();
        $path = $dir . '/history.txt';
        $history = new FileHistory($path, 0, $dir);
        $history->push('seed');

        // Poison the sidecar: the next write refuses through the symlink arm.
        @\unlink($path . '.lock');
        if (!\symlink($dir . '/victim', $path . '.lock')) {
            $this->fail('unable to plant the lock symlink for the refusal seam');
        }
        clearstatcache();

        try {
            $history->push('boom');
            $this->fail('expected the poisoned lock to refuse the write');
        } catch (\RuntimeException $e) {
            self::assertSame(
                'sugar-readline: refusing symlinked history lock ' . $path . '.lock',
                $e->getMessage(),
                'the keyed en value must render byte-identically to the pre-S-11 message'
            );
        }
    }

    public function testTheSameThrowRendersTranslatedUnderGerman(): void
    {
        $dir = $this->freshDir();
        $path = $dir . '/history.txt';
        $history = new FileHistory($path, 0, $dir);
        $history->push('seed');

        @\unlink($path . '.lock');
        if (!\symlink($dir . '/victim', $path . '.lock')) {
            $this->fail('unable to plant the lock symlink for the refusal seam');
        }
        clearstatcache();

        T::setLocale('de');
        try {
            $history->push('boom');
            $this->fail('expected the poisoned lock to refuse the write under de too');
        } catch (\RuntimeException $e) {
            // The grep-handle survives translation; the body does not.
            self::assertStringStartsWith('sugar-readline: ', $e->getMessage());
            self::assertStringContainsString('Symbolischer Link für history lock verweigert', $e->getMessage());
            self::assertStringNotContainsString('refusing symlinked', $e->getMessage());
        }
    }

    public function testNoUserReachableThrowSiteKeepsInlinedEnglishProse(): void
    {
        $src = (string) \file_get_contents(__DIR__ . '/../../src/History/FileHistory.php');

        $inlined = [
            "'sugar-readline: cannot create history file",
            "'sugar-readline: cannot set 0600 on history file",
            "'sugar-readline: refusing symlinked",
            "'sugar-readline: cannot open history file",
            "'sugar-readline: history path is not a regular file",
            "'sugar-readline: history path changed under us",
            "'sugar-readline: cannot acquire append lock on",
            "'sugar-readline: cannot create temp file for history rewrite in",
            "'sugar-readline: cannot open temp file for history rewrite",
            "'sugar-readline: cannot lock temp file for history rewrite",
            "'sugar-readline: cannot replace history file",
            "'sugar-readline: cannot open history write lock",
            "'sugar-readline: history lock changed under us",
            "'sugar-readline: cannot acquire history write lock",
            "'sugar-readline: cannot create temp file for history clear in",
        ];
        foreach ($inlined as $needle) {
            self::assertSame(0, \substr_count($src, $needle), "throw prose must be keyed, not inlined: {$needle}");
        }

        // Every one of the catalog keys is actually referenced, and every
        // throw-site reference resolves to a catalog key. The census is
        // derived from lang/en.php at runtime (sr-S40), so a key added
        // without a call site — or a call site without a key — reddens
        // this leg instead of a pinned numeral drifting behind the code.
        $en = (string) \file_get_contents(\dirname(__DIR__, 2) . '/lang/en.php');
        \preg_match_all("/'(history\.[a-z0-9_]+)'/", $en, $catalog);
        \preg_match_all("/Lang::t\('(history\.[a-z0-9_]+)'/", $src, $refs);
        $catalogKeys = \array_unique($catalog[1]);
        self::assertNotSame([], $catalogKeys, 'the en.php catalog must carry history.* keys');
        self::assertSame([], \array_values(\array_diff($catalogKeys, $refs[1])), 'every catalog key must be referenced at a throw site');
        self::assertSame([], \array_values(\array_diff($refs[1], $catalogKeys)), 'every throw-site key must exist in the en.php catalog');

        // The developer-facing error_log exemption roster, re-derived from
        // disk (sr-S40): every error_log( call site in src/ is English by
        // recorded exemption — they tail logs, not the user's screen. A
        // sixth site anywhere in src/ reddens this census until it is
        // rostered here AND in the matching sentences in
        // CALIBER_LEARNINGS.md and lang/en.php.
        $roster = [
            'History/FileHistory.php' => [
                'FileHistory::tryOpen declined',
                'history flush failed:',
                'Windows history ACL enforcement unavailable',
                'history read lock unavailable',
            ],
            'Readline.php' => [
                'run() paints to STDOUT when the output',
            ],
        ];
        $srcRoot = \dirname(__DIR__, 2) . '/src/';
        $found = [];
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $n = \substr_count((string) \file_get_contents($file->getPathname()), 'error_log(');
            if ($n > 0) {
                $found[\substr($file->getPathname(), \strlen($srcRoot))] = $n;
            }
        }
        \ksort($found);
        \ksort($roster);
        self::assertSame(\array_map('count', $roster), $found, 'the error_log() exemption roster drifted — re-derive from src/ and flip the CALIBER_LEARNINGS.md + lang/en.php sentences with it');
        foreach ($roster as $rel => $anchors) {
            $body = (string) \file_get_contents($srcRoot . $rel);
            foreach ($anchors as $anchor) {
                self::assertSame(1, \substr_count($body, $anchor), "exemption anchor must appear exactly once: {$anchor}");
            }
        }
    }
}
