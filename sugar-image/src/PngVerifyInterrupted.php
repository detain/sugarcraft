<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * The refusal of a streamed PNG verify whose image-data attach was torn
 * down because a signal arrived while it was still running.
 *
 * It is its own type because an interrupt is not damage. A consumer that
 * sweeps every refusal of {@see PngVerifier} into one "the file is corrupt"
 * verdict would answer a user's Ctrl+C with a damaged-PNG notice and go on
 * serving the old prompt — the silent continuation this leg exists to end.
 * Catch it apart from the generic {@see \InvalidArgumentException} defect
 * and let it abort the operation it interrupted.
 *
 * The message is always the one built from
 * {@see PngScanlineStream::VERIFY_MESSAGE}: a stream that is aborted
 * mid-attach refuses under that message even if it later reaches
 * {@see PngScanlineStream::finish()} whole, so the interrupt's reason is
 * preserved across the teardown instead of being laundered into a generic
 * stream-error.
 *
 * Mirrors no upstream: SugarCraft's streaming-verify interrupt refusal.
 */
final class PngVerifyInterrupted extends \InvalidArgumentException
{
}
