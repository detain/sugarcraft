<?php

declare(strict_types=1);

namespace SugarCraft\Image\Concerns;

use SugarCraft\Image\CellGeometry;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Lang;

/**
 * Shared validation and height-computation for renderers.
 *
 * Mirrors charmbracelet/mosaic render — all eight renderers duplicate the same
 * 4-line validation + height-computation block. Extracting it here ensures
 * consistent error messages and reduces maintenance burden.
 *
 * Consumers: {@see \SugarCraft\Image\Renderer\KittyRenderer},
 * {@see \SugarCraft\Image\Renderer\SixelRenderer},
 * {@see \SugarCraft\Image\Renderer\Iterm2Renderer},
 * {@see \SugarCraft\Image\Renderer\ChafaRenderer},
 * {@see \SugarCraft\Image\Renderer\HalfBlockRenderer},
 * {@see \SugarCraft\Image\Renderer\QuarterBlockRenderer},
 * {@see \SugarCraft\Image\Renderer\SymbolMapRenderer} and
 * {@see \SugarCraft\Image\Renderer\AsciiRenderer}.
 */
trait RenderValidationTrait
{
    /**
     * Validate dimensions and compute the effective render height.
     *
     * Updates $height (by reference) to the computed effective height and
     * returns the same value. Callers should use the returned value as the
     * effective height is stored in $height for consistency.
     *
     * @param ImageSource $image  Source image for aspect-ratio computation
     * @param int         $width  Target width in terminal cells (must be > 0)
     * @param int|null    &$height On input: desired height (null = auto). On output: computed effective height
     * @return int The effective height to use for rendering
     */
    protected function prepareRender(ImageSource $image, int $width, ?int &$height): int
    {
        return $this->prepareRenderFor($image->width, $image->height, $width, $height);
    }

    /**
     * The same validation and height law as {@see prepareRender()}, keyed on
     * the source's pixel grid instead of an {@see ImageSource}. Raw-RGBA
     * entry points ({@see \SugarCraft\Image\Renderer\Renderer::renderRgb()})
     * have no ImageSource to hand, and their auto height must still come
     * out of the same cell-geometry rule.
     */
    protected function prepareRenderFor(int $sourceWidth, int $sourceHeight, int $width, ?int &$height): int
    {
        if ($sourceWidth <= 0 || $sourceHeight <= 0) {
            throw new \InvalidArgumentException("source dimensions {$sourceWidth}x{$sourceHeight} must be positive");
        }

        if ($width <= 0) {
            throw new \InvalidArgumentException(
                Lang::t('renderer.invalid_width', ['width' => $width])
            );
        }

        if ($height !== null && $height <= 0) {
            throw new \InvalidArgumentException(
                Lang::t('renderer.invalid_height', ['height' => $height])
            );
        }

        // Cells are not square, so an auto height is the source aspect read
        // through the cell box rather than through a square grid — see
        // {@see CellGeometry}. Dividing by the aspect alone displayed every
        // auto-sized frame at half its true aspect.
        $effectiveHeight = $height ?? CellGeometry::heightCells($width, $sourceWidth / $sourceHeight);
        if ($effectiveHeight <= 0) {
            $effectiveHeight = 1;
        }

        $height = $effectiveHeight;

        return $effectiveHeight;
    }
}
