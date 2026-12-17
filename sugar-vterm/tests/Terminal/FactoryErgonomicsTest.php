<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Terminal;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Mode\Mode;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * vterm-03: the emulator façade factory mirrors the constructor's optional
 * params directly (no positional fillers for focus wiring or a pre-set DEC
 * mode) and the façade grows live cols()/rows() reads that skip the O(rows ×
 * cols) screen() rebuild.
 */
final class FactoryErgonomicsTest extends TestCase
{
    public function testFactoryThreadsFocusCallbackWithoutPositionalFillers(): void
    {
        $received = [];
        $t = Terminal::new(20, 5, onFocusEvent: function (object $msg) use (&$received): void {
            $received[] = $msg;
        });
        $t->feed("\x1b[?1004h\x1b[I");

        $this->assertCount(1, $received);
        $this->assertSame($t->focusEvents()[0], $received[0]);
    }

    public function testFactoryAcceptsAPresetMode(): void
    {
        $mode = (new Mode())->withAutoWrap(false);
        $t = Terminal::new(20, 5, mode: $mode);

        $this->assertFalse($t->mode()->autoWrap);
    }

    public function testColsRowsDefaultToTheFactoryGrid(): void
    {
        $t = Terminal::new();

        $this->assertSame([80, 24], [$t->cols(), $t->rows()]);
    }

    public function testColsRowsReadLiveAfterResize(): void
    {
        $t = Terminal::new(20, 5);
        $t->resize(7, 3);

        // Live dimensions, not the constructor echo: resize(7,3) is visible
        // through both accessors without any screen() rebuild.
        $this->assertSame([7, 3], [$t->cols(), $t->rows()]);
    }

    // ─── deprecated create() migration aid — sugar-vterm-009 ───────────────

    public function testDeprecatedCreateEmitsOneShotNoticeUnderDebugFlagOnly(): void
    {
        // The factory used to be a silent @deprecated. With the house debug
        // flag set, the FIRST call per process emits one E_USER_DEPRECATED
        // naming new() as the live alternative; later calls stay quiet (the
        // static latch), and the default run emits nothing at all — which is
        // why the package's failOnWarning can never catch it. PHPUnit 10.5
        // has no expectDeprecation() (added in 11.5), so this is the house
        // capture pattern (canonical sugar-colorprofile ProbeReportTest,
        // same shape as the sugar-overlay Veil deprecation pin).
        putenv('SUGAR_VTERM_DEBUG=1');
        $raised = self::captureCreateNotices(static function (): void {
            Terminal::create(10, 4);
            Terminal::create(20, 8);
        });
        $this->assertCount(1, $raised, 'once per process, not once per call');
        $this->assertStringContainsString('Terminal::new()', $raised[0], 'the notice names the live alternative');

        // Default (flag unset): never, even with the latch freshly cleared.
        putenv('SUGAR_VTERM_DEBUG');
        $silent = self::captureCreateNotices(static function (): void {
            Terminal::create(10, 4);
            Terminal::create(20, 8);
        });
        $this->assertSame([], $silent, 'the unflagged run raises nothing, so the suite stays Warnings: 0');
    }

    public function testDeprecatedCreateStillBehavesLikeNew(): void
    {
        // The migration aid must not change behavior: create() delegates to
        // new() and the grid it builds is the one the caller asked for.
        $t = Terminal::create(12, 3);

        $this->assertSame([12, 3], [$t->cols(), $t->rows()]);
    }

    protected function tearDown(): void
    {
        // Never leave the flag or the latch armed for the rest of the
        // process: other suites in this run call create() unguarded.
        putenv('SUGAR_VTERM_DEBUG');
        (new \ReflectionProperty(Terminal::class, 'createNoticeEmitted'))->setValue(null, false);
        parent::tearDown();
    }

    /**
     * Run $fn with the once-per-process notice latch cleared first and every
     * E_USER_DEPRECATED it raises captured, so the outcome does not depend
     * on test ordering.
     *
     * @return list<string>
     */
    private static function captureCreateNotices(callable $fn): array
    {
        $latch = new \ReflectionProperty(Terminal::class, 'createNoticeEmitted');
        $latch->setValue(null, false);

        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): bool {
            if ($severity === \E_USER_DEPRECATED) {
                $raised[] = $message;

                return true;
            }

            return false;
        });

        try {
            $fn();
        } finally {
            restore_error_handler();
            $latch->setValue(null, false);
        }

        return $raised;
    }
}
