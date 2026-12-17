<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Message;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\LoopHealth;

/**
 * The status bar's background-jobs segment (#16): "N bg" appears while jobs
 * run, is absent at zero, and is dropped rather than cut when the row is too
 * narrow to hold it. The slow-UI warning rides the same fit rule, and shows
 * only while the loop's last figures are above {@see LoopHealth::WARN_SECONDS}.
 */
final class StatusBarBgJobsTest extends TestCase
{
    protected function tearDown(): void
    {
        Renderer::setBackgroundJobCount(0);
        LoopHealth::attach(null);
        parent::tearDown();
    }

    private function chat(int $cols): Chat
    {
        return (new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            backend: new EchoBackend(),
        ))->withSize($cols, 30);
    }

    private function bar(Chat $chat): string
    {
        $bar = (new \ReflectionMethod(Renderer::class, 'renderStatusBar'))
            ->invoke(null, $chat, Renderer::publishedFrame());

        return (string) (new \ReflectionMethod(Renderer::class, 'stripZoneMarkers'))->invoke(null, $bar);
    }

    public function testZeroJobsDrawsNoSegment(): void
    {
        Renderer::setBackgroundJobCount(0);

        $this->assertStringNotContainsString(' bg', $this->bar($this->chat(100)));
    }

    public function testTwoJobsDrawsTheSegmentWhenItFits(): void
    {
        Renderer::setBackgroundJobCount(2);

        $this->assertStringContainsString('2 bg', $this->bar($this->chat(100)));
    }

    public function testTheSegmentIsDroppedAtANarrowWidthAndTheBarStillFits(): void
    {
        Renderer::setBackgroundJobCount(2);

        $bar = $this->bar($this->chat(20));

        $this->assertStringNotContainsString('bg', $bar);
        $this->assertLessThanOrEqual(20, Width::of($bar));
    }

    public function testASlowFrameShowsTheWarningAndAFastOneClearsIt(): void
    {
        $figures = ['frame' => 0.3, 'lag' => 0.0];
        LoopHealth::attach(static function () use (&$figures): array {
            return $figures;
        });
        $chat = $this->chat(100);

        $this->assertStringContainsString(Lang::t('tui.status.slow_ui', ['ms' => 300]), $this->bar($chat));

        $figures = ['frame' => 0.02, 'lag' => 0.6];
        $this->assertStringContainsString(Lang::t('tui.status.slow_ui', ['ms' => 600]), $this->bar($chat), 'a late loop warns like a slow frame');

        $figures = ['frame' => 0.02, 'lag' => 0.01];
        $this->assertStringNotContainsString(Lang::t('tui.status.slow_ui', ['ms' => 20]), $this->bar($chat));
        $this->assertStringNotContainsString('⚠', $this->bar($chat), 'below the line the warning is gone');
    }

    public function testExactlyAtTheLineIsNotSlowAndNoProbeMeansNoWarning(): void
    {
        LoopHealth::attach(static fn (): array => ['frame' => LoopHealth::WARN_SECONDS, 'lag' => LoopHealth::WARN_SECONDS]);
        $this->assertStringNotContainsString('⚠', $this->bar($this->chat(100)));

        LoopHealth::attach(null);
        $this->assertNull(LoopHealth::sample());
        $this->assertStringNotContainsString('⚠', $this->bar($this->chat(100)));
    }

    public function testTheWarningIsDroppedAtANarrowWidthAndTheBarStillFits(): void
    {
        LoopHealth::attach(static fn (): array => ['frame' => 3.0, 'lag' => 0.0]);

        $bar = $this->bar($this->chat(20));

        $this->assertStringNotContainsString('⚠', $bar);
        $this->assertLessThanOrEqual(20, Width::of($bar));
    }
}
