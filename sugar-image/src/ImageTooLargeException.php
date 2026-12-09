<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * Thrown by {@see PngPixels::verify()} when a PNG's headers declare more than
 * the check's budget: a pixel count over the pixel ceiling, image data that
 * would inflate past {@see PngPixels::MAX_RAW_BYTES}, or an APNG with too
 * many frames or too many pixels across them.
 *
 * It is thrown only after the whole walk found no defect: every chunk CRC,
 * the chunk order and the closing IEND were checked, and the image data was
 * inflated to the end while the pixel count is within the pixel ceiling, or
 * as far as the budget allows past it. So the bytes are not known to be
 * damaged, only over a ceiling, and a caller can tell this apart from a
 * corrupt stream: a refusal for damage says the file is broken, while this
 * says only that it is larger than the ceilings. A valid 5000×5000
 * screenshot lands here, a truncated or corrupt one in the damage path.
 *
 * Extends \InvalidArgumentException, like {@see UnsupportedFormatException},
 * so callers that catch the whole "bad input" family keep catching it.
 *
 * Mirrors no upstream: SugarCraft exception.
 */
final class ImageTooLargeException extends \InvalidArgumentException
{
}
