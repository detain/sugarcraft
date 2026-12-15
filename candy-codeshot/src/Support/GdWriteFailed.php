<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Support;

/**
 * imagepng() refused to emit bytes.
 *
 * The write-side sibling of {@see GdImageCreateFailed} (candy-codeshot-030):
 * the English message is kept verbatim for library callers, while the CLI
 * turns this type into a localized refusal rather than the raw engine line.
 */
final class GdWriteFailed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('imagepng() failed to produce output.');
    }
}
