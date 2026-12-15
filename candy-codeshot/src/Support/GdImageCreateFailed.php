<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Support;

/**
 * GD refused to allocate the output canvas.
 *
 * The same genre as {@see OutputTooLarge} (candy-codeshot-030): the message
 * stays a human-readable English diagnostic for library consumers, while
 * the CLI lane catches this type to answer in the user's own language
 * instead of laundering the raw engine line through the generic
 * render-failure frame.
 */
final class GdImageCreateFailed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Failed to create GD image resource.');
    }
}
