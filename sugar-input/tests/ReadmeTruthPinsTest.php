<?php

declare(strict_types=1);

namespace SugarCraft\Input\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Doc-truth pins for the README sweep of sugar-input-STEP-22 (findings
 * 009, 014, 015, 016, 018, 045, 048, 049, 050, 051).
 *
 * Each swept row is one greppable claim re-derived from the document here,
 * so a future edit that quietly restores a stale sentence — "tput on PATH is
 * required", "the missing input layer", a snippet that lost its imports —
 * goes red at the gate instead of in a consumer's terminal. The house shape
 * is sugar-flexbox/tests/ReadmeTruthPinsTest.php: an anchor table keyed by
 * finding, a fiction list for the claims that were false, and a probe test
 * that deletes every anchor from an in-memory copy to prove the pins are
 * load-bearing rather than decorative.
 */
final class ReadmeTruthPinsTest extends TestCase
{
    /**
     * finding id => phrases the README must carry for that row to be true.
     *
     * @var array<string, list<string>>
     */
    private const ROW_ANCHORS = [
        // 009: the Windows story is the console-vs-pipe split, and the
        // blocking-flag takeover is qualified POSIX (the Windows legs never
        // switch it).
        'sugar-input-009' => [
            'Console stdin',
            'Piped stdin',
            'on the POSIX leg it takes over the stream',
        ],
        // 014: the probe ladder is ioctl-first; tput is the last resort, not
        // a PATH requirement.
        'sugar-input-014' => [
            'ioctl-first',
            'only as a last resort',
            'falls back to `tput cols`/`tput lines` only when the tty cannot answer',
        ],
        // 015: honest positioning — one of two stacks, sibling named, and
        // sugar-table counted at both consumer sites.
        'sugar-input-015' => [
            'byte-level input decoder',
            'is the sibling path every sugar-core `Program` runs',
            '`sugar-pty` and `sugar-table` build on it',
            '`sugar-table` and the input-facing apps consume',
        ],
        // 016: the "copy-paste true" snippets carry the package's own imports.
        'sugar-input-016' => [
            'use SugarCraft\Input\Driver\ReactInputDriver;',
            'use SugarCraft\Input\Event;',
            'use SugarCraft\Input\Driver\SignalResizeDriver;',
        ],
        // 018: flushDeferredEscape's third leg (held ESC P → Alt+P) is
        // documented in both the API tour and the deferred section.
        'sugar-input-018' => [
            'held ESC P as Alt+P',
            'flushes an **Alt+P**',
        ],
        // 045: the public API a consumer needs — options with*(), the mask
        // round-trip, and the reply family roster.
        'sugar-input-045' => [
            'withMouse()',
            'withTrailingEscapeDeferral()',
            'fromMask()',
            'TerminalReplyEvent::FAMILIES',
            'is(TerminalReplyEvent::FAMILY_CURSOR_POSITION)',
        ],
        // 048: ResizeEvent's constructor law sits in its event-table row.
        'sugar-input-048' => [
            'both must be >= 1, refused at the constructor',
        ],
        // 049: read()'s hard-poll-error throw is stated beside the
        // termination caveat.
        'sugar-input-049' => [
            '`stream_select` failure',
            'throws `RuntimeException`',
        ],
        // 050: the SS3 overview lists all eleven shipped keypad finals.
        'sugar-input-050' => [
            '`Oj`/`Ok`/`On`/`Oo`',
        ],
        // 051: the counter-poll recipe exists as its own section.
        'sugar-input-051' => [
            'When bytes are refused',
            'droppedUnknownCount()',
            'discardedPasteBytes()',
        ],
        // Follow-on routed by the STEP-14 seat amendment (2026-12-21) into the
        // README-owning sweep: the purpose-built EOF hatch must be documented
        // in the termination caveat and the driver roster, not only in source.
        'sugar-input-STEP-14-amendment' => [
            'eofDrainedPartial()',
        ],
    ];

    /**
     * Claims that were false to the shipped code when the sweep ran. They
     * stay fiction: the README must not carry any of them.
     *
     * @var list<string>
     */
    private const FICTIONS = [
        'is the missing input layer',
        'A `tput` binary on `PATH`',
        'probes current dimensions through `tput cols`',
        'direct `fread` on the non-blocking stream',
    ];

    public function testEverySweptRowCarriesItsAnchors(): void
    {
        $readme = self::readme();
        foreach (self::ROW_ANCHORS as $finding => $anchors) {
            $missing = self::missingAnchors($readme, $anchors);
            $this->assertSame(
                [],
                $missing,
                "{$finding}: the README lost its doc-truth anchors: " . implode(', ', $missing),
            );
        }
    }

    public function testTheSweptFictionsStayGone(): void
    {
        $readme = self::readme();
        foreach (self::FICTIONS as $ghost) {
            $this->assertStringNotContainsString($ghost, $readme, "README resurrected the false claim '{$ghost}'");
        }
    }

    public function testThePinsAreLoadBearingUnderPlantedDeletions(): void
    {
        $readme = self::readme();
        $anchors = array_merge(...array_values(self::ROW_ANCHORS));
        foreach ($anchors as $anchor) {
            $doctored = str_replace($anchor, '', $readme);
            $this->assertSame(
                [$anchor],
                self::missingAnchors($doctored, $anchors),
                "deleting '{$anchor}' must be detected — the pin is vacuous otherwise",
            );
        }
    }

    private static function readme(): string
    {
        $readme = file_get_contents(dirname(__DIR__) . '/README.md');
        self::assertIsString($readme);

        return $readme;
    }

    /**
     * @param  list<string> $anchors
     * @return list<string> the anchors absent from $text
     */
    private static function missingAnchors(string $text, array $anchors): array
    {
        return array_values(array_filter(
            $anchors,
            static fn (string $anchor): bool => !str_contains($text, $anchor),
        ));
    }
}
