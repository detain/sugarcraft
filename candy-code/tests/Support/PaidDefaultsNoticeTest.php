<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\PaidDefaultsNotice;

/** The disclosure of paid default settings: said once per install, and again when one of them changes. */
final class PaidDefaultsNoticeTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/paid_defaults_' . getmypid() . '_' . bin2hex(random_bytes(4));
        $this->useHomeSandbox($this->dir);
        LaunchNotices::reset();
    }

    protected function tearDown(): void
    {
        LaunchNotices::reset();
        $this->restoreHomeSandbox();
        @unlink($this->stamp());
        @rmdir($this->dir . '/.candy-code/cache');
        @rmdir($this->dir . '/.candy-code');
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function testTheRowsAreShownOnceAndStayListed(): void
    {
        $rows = [Lang::t('appLaunch.notice.auto_review_default'), Lang::t('appLaunch.notice.paid_side_defaults')];

        self::assertSame($rows, PaidDefaultsNotice::raise(true));
        self::assertSame($rows, PaidDefaultsNotice::rowsToShow());

        LaunchNotices::reset();
        self::assertSame([], PaidDefaultsNotice::raise(true), 'the second launch has nothing left to say');
        self::assertSame([], PaidDefaultsNotice::rowsToShow());
        self::assertSame($rows, LaunchNotices::noteRows(), '/notices still lists them');
        self::assertSame([], LaunchNotices::rows(), 'and they never count as warnings');
    }

    public function testAHeadlessLaunchDoesNotUseUpTheShowing(): void
    {
        self::assertNotSame([], PaidDefaultsNotice::raise(true));

        self::assertFileDoesNotExist($this->stamp());
        self::assertNotSame([], PaidDefaultsNotice::raise(true));
    }

    public function testAChangedSettingShowsThemAgain(): void
    {
        PaidDefaultsNotice::raise(true);
        PaidDefaultsNotice::rowsToShow();

        putenv('CANDY_CODE_DISABLE_AWAY_RECAP=1');
        try {
            LaunchNotices::reset();
            self::assertNotSame([], PaidDefaultsNotice::raise(true));
            self::assertNotSame([], PaidDefaultsNotice::rowsToShow());
        } finally {
            putenv('CANDY_CODE_DISABLE_AWAY_RECAP');
        }

        self::assertNotSame([], PaidDefaultsNotice::raise(true), 'switched back on is a change too');
    }

    private function stamp(): string
    {
        return $this->dir . '/.candy-code/cache/' . PaidDefaultsNotice::STAMP_FILE;
    }
}
