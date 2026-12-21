<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Escape-sequence well-formedness oracle for rendered chart bytes.
 *
 * WHY: sugar-charts-004 — ANSI-blind clipping split a truecolor SGR run
 * mid-sequence (`ESC[38` followed by `ESC[0m`, then an orphaned `2;...m`
 * tail), so the terminal saw a truncated CSI and the orphan painted
 * garbage cells. A cut that keeps sequences whole is the contract every
 * Plot renderer now routes through (Width::truncateAnsi/dropAnsi); this
 * helper is the gate that proves it.
 *
 * The walk is deliberately stricter than a terminal's recovery behavior:
 * every ESC must open a complete CSI (parameter bytes 0x30-0x3F,
 * intermediates 0x20-0x2F, exactly one final byte 0x40-0x7E) or a
 * BEL/ST-terminated OSC, so a split `38`/`48` prefix and a half-written
 * reset both fail here even though a real emulator would swallow them.
 */
final class WellFormedSgr
{
    /**
     * Assert that $bytes parses as well-formed escape sequences.
     *
     * @param string $label Widget name, carried in every failure message
     * @param string $bytes Raw render() output
     */
    public static function assert(string $label, string $bytes): void
    {
        $len = strlen($bytes);
        $i = 0;
        $opens = 0;
        $closed = 0;

        while ($i < $len) {
            if ($bytes[$i] !== "\x1b") {
                $i++;
                continue;
            }

            $next = $bytes[$i + 1] ?? '';

            if ($next === '[') {
                $opens++;
                $j = $i + 2;
                while ($j < $len) {
                    $c = ord($bytes[$j]);
                    if ($c >= 0x40 && $c <= 0x7E) {
                        $closed++;
                        $i = $j + 1;
                        continue 2;
                    }
                    if ($c < 0x20 || $c > 0x3F) {
                        break;
                    }
                    $j++;
                }
                Assert::fail(sprintf(
                    '%s: malformed CSI at byte %d: %s',
                    $label,
                    $i,
                    self::window($bytes, $i),
                ));
            }

            if ($next === ']') {
                $opens++;
                $j = $i + 2;
                while ($j < $len) {
                    if ($bytes[$j] === "\x07") {
                        $closed++;
                        $i = $j + 1;
                        continue 2;
                    }
                    if ($bytes[$j] === "\x1b" && ($bytes[$j + 1] ?? '') === '\\') {
                        $closed++;
                        $i = $j + 2;
                        continue 2;
                    }
                    $j++;
                }
                Assert::fail(sprintf(
                    '%s: unterminated OSC at byte %d: %s',
                    $label,
                    $i,
                    self::window($bytes, $i),
                ));
            }

            Assert::fail(sprintf(
                '%s: dangling ESC at byte %d: %s',
                $label,
                $i,
                self::window($bytes, $i),
            ));
        }

        // Reaching the end means every sequence closed whole; the counter
        // pin makes "every ESC that opened a sequence also closed it" an
        // explicit assertion instead of an implicit control-flow fact.
        Assert::assertSame($opens, $closed, $label . ': every opened escape sequence closed whole');
    }

    private static function window(string $bytes, int $at): string
    {
        return (string) json_encode(substr($bytes, $at, 24));
    }
}
