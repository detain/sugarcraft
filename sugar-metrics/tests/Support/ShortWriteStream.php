<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests\Support;

/**
 * Test seam for a genuinely truncated write (sugar-metrics-009): the next
 * stream_write() is capped to arm() bytes, the retry that follows gets one
 * 0-progress answer — the way a full pipe answers a non-blocking write(2) —
 * and every call after that lands normally. Without this seam the old
 * "partial write" tests wrote to php://memory and never exercised a short
 * fwrite at all.
 *
 * The HttpExposition serve() pins (sugar-metrics-015) need two shapes the
 * single-shot fault cannot express: a stall that answers zero TWICE in a
 * row (the two-strike guard's real trigger) and a capacity that returns
 * for a bounded number of writes (so a loop that forgets to advance its
 * offset meets a refusal instead of appending forever). Both knobs default
 * to the historic shape, so the JsonStream arms stay byte-unchanged.
 */
final class ShortWriteStream
{
    /** @var resource|null */
    public $context;

    public static string $buf = '';
    public static int $faultBytes = 0;
    public static int $blockOnce = 0;
    public static int $blocksArmed = 1;
    public static int $resumeWrites = PHP_INT_MAX;
    private static int $resumed = 0;
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered === false) {
            stream_wrapper_register('metrics-shortwrite', self::class);
            self::$registered = true;
        }
    }

    /**
     * Reset the captured bytes and arm a fault: next N bytes accepted, then
     * $blocks hard blocks (zero returns), then at most $resumeWrites normal
     * writes — every later call answers zero again, the capacity never
     * returning. The defaults keep the historic one-block-then-open shape.
     */
    public static function arm(int $bytes, int $blocks = 1, int $resumeWrites = PHP_INT_MAX): void
    {
        self::$buf = '';
        self::$faultBytes = $bytes;
        self::$blockOnce = 0;
        self::$blocksArmed = $blocks;
        self::$resumeWrites = $resumeWrites;
        self::$resumed = 0;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        if (self::$faultBytes > 0) {
            $allowed = min(strlen($data), self::$faultBytes);
            self::$faultBytes -= $allowed;
            self::$buf .= substr($data, 0, $allowed);
            if (self::$faultBytes === 0) {
                self::$blockOnce = self::$blocksArmed;
            }
            return $allowed;
        }
        if (self::$blockOnce > 0) {
            self::$blockOnce--;
            return 0;
        }
        if (self::$resumed >= self::$resumeWrites) {
            return 0;
        }
        self::$resumed++;
        self::$buf .= $data;
        return strlen($data);
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        return '';
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_close(): void
    {
    }
}
