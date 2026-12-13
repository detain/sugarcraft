<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Handler;

use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Hyperlink\Hyperlink;
use SugarCraft\Vterm\Theme;

/**
 * Routes OSC dispatch payloads to the right ScreenHandler slot.
 *
 * Recognised commands:
 *
 * - `0`, `1`, `2`  set window title (icon name folds into the same slot)
 * - `4`            palette set and query: `OSC 4 ; idx ; rgb:RRRR/GGGG/BBBB [; idx ; spec ...]`;
 *                  spec `?` answers the entry on the reply ring (stored
 *                  override, else the {@see Theme::rgb()} base slot);
 *                  `OSC 104 [; idx...]` resets the listed slots (or all)
 * - `10`/`11`/`12` default foreground/background/cursor color: a spec sets
 *                  the slot, `?` (or an empty payload) answers it on the
 *                  reply ring; `110`/`111`/`112` reset one slot to its
 *                  initial theme color
 * - `8`            hyperlink open / close: `OSC 8 ; params ; URI` (empty URI closes)
 * - `52`           clipboard write or read request
 *
 * Other OSC commands are ignored. Malformed payloads (missing fields,
 * unrecognised color spec) silently no-op rather than throw — matches
 * upstream xterm behavior on bad OSC data.
 *
 * SECURITY NOTE: Window titles (0/1/2), hyperlink URIs (8), and clipboard
 * payloads (52) come from untrusted program output and are stored verbatim.
 * Consumers MUST sanitize/escape these values before display or use to
 * prevent injection attacks. See individual method docblocks for details.
 */
final class OscHandler
{
    public function apply(string $data, ScreenHandler $h): void
    {
        $semi = strpos($data, ';');
        if ($semi === false) {
            $cmd = ctype_digit($data) ? (int) $data : -1;
            $rest = '';
        } else {
            $head = substr($data, 0, $semi);
            $cmd = ctype_digit($head) ? (int) $head : -1;
            $rest = substr($data, $semi + 1);
        }

        match ($cmd) {
            // Window title from untrusted program output — consumers MUST
            // escape appropriately (e.g. HTML-entity encode) before display.
            0, 1, 2 => $h->windowTitle = $rest,
            4 => $this->setPalette($rest, $h),
            10, 11, 12 => $this->defaultColor($cmd, $rest, $h),
            104 => $this->resetPalette($rest, $h),
            110, 111, 112 => $this->resetDefaultColor($cmd, $h),
            8 => $this->setHyperlink($rest, $h),
            52 => $this->clipboard($rest, $h),
            default => null,
        };
    }

    private function setPalette(string $rest, ScreenHandler $h): void
    {
        $parts = explode(';', $rest);
        $count = count($parts);
        for ($i = 0; $i + 1 < $count; $i += 2) {
            if (!ctype_digit($parts[$i])) {
                continue;
            }
            $idx = (int) $parts[$i];
            if ($idx < 0 || $idx > 255) {
                continue;
            }
            $spec = $parts[$i + 1];
            if ($spec === '?') {
                // OSC 4 query: answer from the stored override, else the
                // 256-color base table — the same colorspace the renderer
                // paints from, so the reply reports a truth.
                $stored = $h->palette[$idx] ?? null;
                [$r, $g, $b] = $stored !== null
                    ? self::components($stored)
                    : Theme::rgb($idx);
                $h->queueReply("\x1b]4;{$idx};" . self::rgbText($r, $g, $b) . "\x07");
                continue;
            }
            $color = $this->parseColor($spec);
            if ($color !== null) {
                $h->palette[$idx] = $color;
            }
        }
    }

    /**
     * OSC 10/11/12 — default foreground/background/cursor color.
     *
     * `Ps ; ?` (and bare `Ps ;`, which xterm answers the same way) queries
     * the live slot: the last stored value, or the initial color resolved
     * through {@see Theme::rgb()} — white for the foreground and cursor
     * slot, black for the background. A set stores the parsed color and
     * emits nothing; an unrecognised spec is silently ignored (xterm).
     * The renderer keeps painting the construction-time theme; this state
     * answers queries and lets hosts read what a program set — the same
     * frame as the OSC 4 palette overrides above.
     */
    private function defaultColor(int $cmd, string $rest, ScreenHandler $h): void
    {
        if ($rest === '' || $rest === '?') {
            $stored = match ($cmd) {
                10 => $h->defaultForeground,
                11 => $h->defaultBackground,
                default => $h->cursorColor,
            };
            [$r, $g, $b] = $stored !== null
                ? self::components($stored)
                : Theme::rgb($cmd === 11 ? 0 : 7);
            $h->queueReply("\x1b]{$cmd};" . self::rgbText($r, $g, $b) . "\x07");
            return;
        }
        $color = $this->parseColor($rest);
        if ($color === null) {
            return;
        }
        match ($cmd) {
            10 => $h->defaultForeground = $color,
            11 => $h->defaultBackground = $color,
            default => $h->cursorColor = $color,
        };
    }

    /**
     * OSC 104 — palette reset: a bare `104` clears every override,
     * `104 ; idx [; idx...]` clears the listed slots. No reply (xterm).
     */
    private function resetPalette(string $rest, ScreenHandler $h): void
    {
        if ($rest === '') {
            $h->palette = [];
            return;
        }
        foreach (explode(';', $rest) as $part) {
            if (ctype_digit($part)) {
                unset($h->palette[(int) $part]);
            }
        }
    }

    /** OSC 110/111/112 — reset one default color slot to its initial color. */
    private function resetDefaultColor(int $cmd, ScreenHandler $h): void
    {
        match ($cmd) {
            110 => $h->defaultForeground = null,
            111 => $h->defaultBackground = null,
            default => $h->cursorColor = null,
        };
    }

    /**
     * 8-bit RGB components of any Color kind: truecolor unpacks its packed
     * value, indexed colors resolve through the same 256-color base table
     * the renderer falls back to.
     *
     * @return array{0:int, 1:int, 2:int}
     */
    private static function components(Color $color): array
    {
        if ($color->kind === 3) {
            return [$color->red(), $color->green(), $color->blue()];
        }
        return Theme::rgb($color->value);
    }

    /**
     * xterm reply grammar: each 8-bit component widened to 16 bits by
     * MSB-replication (0xAB becomes 0xABAB), lowercase hex.
     */
    private static function rgbText(int $r, int $g, int $b): string
    {
        return sprintf('rgb:%02x%02x/%02x%02x/%02x%02x', $r, $r, $g, $g, $b, $b);
    }

    private function parseColor(string $spec): ?Color
    {
        // xterm rgb form: rgb:RRRR/GGGG/BBBB (each component 1-4 hex digits, MSB-aligned)
        if (preg_match('/^rgb:([0-9a-fA-F]+)\/([0-9a-fA-F]+)\/([0-9a-fA-F]+)$/', $spec, $m)) {
            return Color::truecolor(
                $this->scaleHexComponent($m[1]),
                $this->scaleHexComponent($m[2]),
                $this->scaleHexComponent($m[3]),
            );
        }
        // CSS-style: #RRGGBB
        if (preg_match('/^#([0-9a-fA-F]{2})([0-9a-fA-F]{2})([0-9a-fA-F]{2})$/', $spec, $m)) {
            return Color::truecolor((int) hexdec($m[1]), (int) hexdec($m[2]), (int) hexdec($m[3]));
        }
        return null;
    }

    /**
     * Scale an N-hex-digit value to 8 bits by taking the high byte.
     * 'ff' → 0xff; 'ffff' → 0xff; 'f' → 0xf0 (left-pad).
     */
    private function scaleHexComponent(string $hex): int
    {
        $width = strlen($hex);
        if ($width === 0) {
            return 0;
        }
        $val = (int) hexdec($hex);
        if ($width === 1) {
            return ($val << 4) & 0xFF;
        }
        if ($width === 2) {
            return $val & 0xFF;
        }
        // Right-shift to keep the most-significant byte.
        return ($val >> (4 * ($width - 2))) & 0xFF;
    }

    /**
     * OSC 8 hyperlink open / close: `OSC 8 ; params ; URI` (empty URI closes).
     *
     * NOTE: The URI is stored verbatim. It may contain arbitrary schemes
     * including `javascript:`, `file://`, or other potentially dangerous URIs.
     * Downstream renderers MUST sanitize/whitelist before use (e.g. strip
     * javascript: and other executable schemes) and MUST escape properly
     * before display to prevent injection.
     */
    private function setHyperlink(string $rest, ScreenHandler $h): void
    {
        $semi = strpos($rest, ';');
        if ($semi === false) {
            $h->currentHyperlink = null;
            return;
        }
        $params = substr($rest, 0, $semi);
        $uri = substr($rest, $semi + 1);
        if ($uri === '') {
            $h->currentHyperlink = null;
            return;
        }
        $id = '';
        if ($params !== '' && preg_match('/(?:^|:)id=([^:]*)/', $params, $m)) {
            $id = $m[1];
        }
        $h->currentHyperlink = new Hyperlink($id, $uri);
    }

    /**
     * OSC 52 clipboard write or read request.
     *
     * NOTE: The payload is stored verbatim as base64 from untrusted program
     * output. Consumers MUST validate the length and verify the base64
     * encoding before `base64_decode()` and MUST treat the decoded content
     * as untrusted (it may contain malicious data injected by the remote
     * program). The selection field is also untrusted input.
     *
     * A remote program can arm OSC 52 itself — there is no capability gate —
     * so the event log is a bounded ring (ScreenHandler::MAX_EVENTS,
     * drop-oldest) reached only through
     * {@see ScreenHandler::recordClipboardEvent()}.
     *
     * Read requests are RECORDED, never answered: this library has no
     * output channel of its own, so emitting the reply
     * (`OSC 52 ; p ; <base64> ST`) is the consumer's duty on the host it
     * mirrors — the query contract is implemented above the library.
     */
    private function clipboard(string $rest, ScreenHandler $h): void
    {
        $semi = strpos($rest, ';');
        if ($semi === false) {
            return;
        }
        $selection = substr($rest, 0, $semi);
        $payload = substr($rest, $semi + 1);
        if ($payload === '?') {
            $h->recordClipboardEvent(['kind' => 'read', 'selection' => $selection]);
            return;
        }
        $h->recordClipboardEvent([
            'kind' => 'write',
            'selection' => $selection,
            'payload' => $payload,
        ]);
    }

    /**
     * Neutralize control bytes in a stored OSC payload for display or onward
     * propagation — the escape hatch referenced by the SECURITY NOTE above.
     * The parser already swallows ESC, NUL, TAB and CR/LF while collecting
     * OSC strings, but DEL (0x7F) and C1 codepoints (U+0080-U+009F — whose
     * raw bytes include the 8-bit OSC introducer 0x9D) survive verbatim into
     * titles and payloads, and a title can also arrive via
     * {@see \SugarCraft\Vterm\Terminal\Terminal::withWindowTitle()} without
     * passing through any parser at all. This strips U+0000-U+001F and
     * U+007F-U+009F; everything else is kept, so the result is always no
     * longer than the input. In byte mode (payload failed UTF-8 validation)
     * bytes 0x80-0x9F are dropped whole — corrupt input is neutralized, not
     * rescued, and lone continuation bytes there are indistinguishable from
     * C1 controls.
     */
    public static function sanitizeControl(string $raw): string
    {
        if (preg_match('//u', $raw) === 1) {
            return preg_replace('/[\x00-\x1F\x7F-\x9F]/u', '', $raw) ?? '';
        }
        return preg_replace('/[\x00-\x1F\x7F-\x9F]/', '', $raw) ?? '';
    }
}
