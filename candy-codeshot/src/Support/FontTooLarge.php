<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Support;

use SugarCraft\Core\Util\Sanitize;

/**
 * A font file too large to base64-embed into the SVG.
 *
 * The actionable sibling of {@see OutputTooLarge}: the
 * engine refuses the embed before any memory is spent, and the CLI turns
 * the typed fields into a localized refusal instead of the raw English
 * engine line. The message itself interpolates the path through
 * {@see Sanitize::untrustedForDisplay()} at construction time, so the raw
 * engine line is safe to embed anywhere even when a caller forgets the CLI
 * display choke; the typed {@see string $path} property stays byte-exact
 * for those localized consumers.
 */
final class FontTooLarge extends \RuntimeException
{
    public readonly string $path;
    public readonly int $size;
    public readonly int $cap;

    public function __construct(string $path, int $size, int $cap)
    {
        $this->path = $path;
        $this->size = $size;
        $this->cap  = $cap;

        parent::__construct(sprintf(
            'Font file too large to embed: %d bytes exceed the %s limit (%s)',
            $this->size, $this->capLabel(), Sanitize::untrustedForDisplay($this->path),
        ));
    }

    /**
     * The ceiling as people read it: a whole number of MiB gets the unit
     * form the message has always shipped ("32 MiB"), anything else falls
     * back to the raw byte count rather than a rounded lie.
     */
    public function capLabel(): string
    {
        return $this->cap % 1_048_576 === 0
            ? intdiv($this->cap, 1_048_576) . ' MiB'
            : (string) $this->cap;
    }
}
