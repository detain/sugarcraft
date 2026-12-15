<?php

declare(strict_types=1);

/**
 * Child harness for the palette-poison pins: runs in a FRESH process so the
 * namespaced imagecolorallocate() shadow is declared before PngRenderer's
 * unqualified call site ever resolves. In-process the executor caches the
 * resolution after the first genuine call (PHPUnit runs the real allocation
 * tests earlier in the same process), so the shadow would silently miss.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/png_palette_poison.php';

$GLOBALS['candy_codeshot_poison'] = $argv[1] ?? 'off';

$renderer = new \SugarCraft\CodeShot\PngRenderer();
$img = imagecreatetruecolor(4, 4);

$allocate = \Closure::bind(
    /** @param \GdImage $img */
    function (string $hex) use ($img): int {
        return $this->allocateColor($img, $hex);
    },
    $renderer,
    \SugarCraft\CodeShot\PngRenderer::class,
);
$entries = \Closure::bind(
    /** @param \GdImage $img */
    function () use ($img): array {
        return $this->colorCache[$img] ?? [];
    },
    $renderer,
    \SugarCraft\CodeShot\PngRenderer::class,
);

$result = [];
try {
    $color = $allocate('#123456');
    $result['allocate'] = is_int($color) ? 'int' : gettype($color);
} catch (\RuntimeException $e) {
    $result['allocate'] = 'throw:' . $e->getMessage();
}
$result['cached'] = array_key_exists('#123456', $entries());

echo json_encode($result);
