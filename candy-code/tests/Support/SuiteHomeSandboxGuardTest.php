<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;

final class SuiteHomeSandboxGuardTest extends TestCase
{
    public function testATestThatClearsHomeIsNamedAndHomeComesBack(): void
    {
        $home = \getenv('HOME');
        $server = $_SERVER['HOME'] ?? null;
        $report = \sys_get_temp_dir() . '/guard-report-' . \bin2hex(\random_bytes(6));
        $outer = \getenv('CANDY_CODE_SUITE_GUARD_REPORT');
        $offenders = new \ReflectionProperty(SuiteHomeSandboxGuard::class, 'offenders');
        $before = SuiteHomeSandboxGuard::offenders();

        try {
            \putenv('CANDY_CODE_SUITE_GUARD_REPORT=' . $report);
            SuiteHomeSandboxGuard::expect([$home, $server], 'probe::clean');
            \putenv('HOME');
            unset($_SERVER['HOME']);
            SuiteHomeSandboxGuard::expect([$home, $server], 'probe::leak');

            $recorded = SuiteHomeSandboxGuard::offenders();
            self::assertArrayNotHasKey('probe::clean', $recorded);
            self::assertStringContainsString('left HOME as NULL', $recorded['probe::leak'] ?? '');
            self::assertSame($home, \getenv('HOME'));
            self::assertSame($server, $_SERVER['HOME'] ?? null);
            self::assertStringContainsString('probe::leak', (string) \file_get_contents($report));
        } finally {
            // The probe is not a finding of the real run.
            $offenders->setValue(null, $before);
            $outer === false ? \putenv('CANDY_CODE_SUITE_GUARD_REPORT') : \putenv('CANDY_CODE_SUITE_GUARD_REPORT=' . $outer);
            @\unlink($report);
        }
    }

    public function testFilesUnderNamesFilesAndLinksAndFollowsNoLink(): void
    {
        $dir = \sys_get_temp_dir() . '/guard-files-' . \bin2hex(\random_bytes(6));
        \mkdir($dir . '/a/b', 0o700, true);
        \file_put_contents($dir . '/a/b/file', 'x');
        \symlink($dir, $dir . '/loop');

        try {
            self::assertSame([$dir . '/a/b/file', $dir . '/loop'], SuiteHomeSandboxGuard::filesUnder($dir));
            self::assertSame([], SuiteHomeSandboxGuard::filesUnder($dir . '/none'));
        } finally {
            \unlink($dir . '/loop');
            \unlink($dir . '/a/b/file');
            \rmdir($dir . '/a/b');
            \rmdir($dir . '/a');
            \rmdir($dir);
        }
    }
}
