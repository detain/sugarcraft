<?php

declare(strict_types=1);

namespace SugarCraft\Focus\Support;

/**
 * The library's one sanitizer for caller-supplied text entering an exception
 * message: a caller-supplied id made safe to embed — every C0 control byte
 * (`\x00..\x1f` — ESC, BEL, newlines…), DEL (`\x7f`) and raw C1 byte
 * (`\x80..\x9f` — a bare CSI `\x9b` followed by `H` is a complete
 * cursor-motion sequence) becomes a printable octal escape, text that is
 * still not valid UTF-8 is echoed fully octal-escaped, and absurd lengths are
 * clipped onto a character or escape boundary — so a hostile id cannot forge
 * terminal output through an error the host prints verbatim, and the message
 * itself stays renderable.
 *
 * One implementation tree-wide (sugar-focus-008): {@see \SugarCraft\Focus\FocusRing}
 * and {@see \SugarCraft\Focus\FocusKeymap} both name offending caller text in
 * their errors, and both must pass it through here — a second copy would be a
 * second sanitizer to audit and drift.
 *
 * @internal In-library seam; not public API.
 */
final class IdDescriptor
{
    /**
     * A caller-supplied id made safe to embed in an exception message:
     * escaped as described on the class, quoted by the caller at the
     * interpolation site.
     */
    public static function describe(string $id): string
    {
        // addcslashes walks bytes, so this also catches the second byte of a
        // UTF-8-encoded C1 (\xc2\x80..\xc2\x9f): the pair splits and the lone
        // lead byte that remains is inert — the forgery is neutralised either way.
        $id = addcslashes($id, "\x00..\x1f\x7f\x80..\x9f");

        if (preg_match('//u', $id) !== 1) {
            // High bytes outside the escape list (a lone continuation byte
            // like \xa9 smuggles through it) can survive raw and leave the
            // whole message invalid UTF-8 — no clip position fixes that. Echo
            // every remaining high byte as an octal escape so the rendered
            // error is well-formed text whatever the caller passed.
            $id = addcslashes($id, "\x80..\xff");
        }

        if (strlen($id) <= 80) {
            return $id;
        }

        // Clipping at a fixed byte can strand half of a multi-byte character
        // the escape left raw OR cut an \ddd octal escape short — either puts
        // broken output into a terminal-rendered error. Walk back off
        // continuation bytes and refuse tails of \, \d or \dd; a full 3-digit
        // escape ends on a boundary the tail test accepts untouched.
        $clip = 79;
        while ($clip > 0) {
            if ((ord($id[$clip]) & 0xC0) === 0x80) {
                --$clip;
                continue;
            }

            if (preg_match('/\\\\[0-7]{0,2}$/', substr($id, 0, $clip))) {
                --$clip;
                continue;
            }

            break;
        }

        return substr($id, 0, $clip) . '...';
    }
}
