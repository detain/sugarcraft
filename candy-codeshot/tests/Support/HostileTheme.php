<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Tests\Support;

use SugarCraft\CodeShot\Theme;

/**
 * Builds a Theme whose slots carry junk WITHOUT running the constructor
 * door.
 *
 * Since the Theme constructor validates every slot, a junk-valued Theme is
 * unrepresentable through the public API — which is the point, and it is
 * also what would make the sink-level doors (the SVG escaper, the PNG
 * color validator) untestable. Reflection past the door keeps those depth
 * pins live: `newInstanceWithoutConstructor()` leaves every readonly
 * property uninitialized, and the first reflective write initializes it,
 * so the hostile value reaches the renderers exactly as a future
 * door-less regression would.
 */
final class HostileTheme
{
    /**
     * A Theme carrying Theme::dark()'s valid values, with the named slots
     * replaced by the raw override values.
     *
     * @param array<string, string|float|null> $overrides slot name => junk value
     */
    public static function bypass(array $overrides): Theme
    {
        $base = Theme::dark();
        $values = [
            'background'   => $base->background,
            'foreground'   => $base->foreground,
            'border'       => $base->border,
            'shadow'       => $base->shadow,
            'lineNumber'   => $base->lineNumber,
            'windowRed'    => $base->windowRed,
            'windowYellow' => $base->windowYellow,
            'windowGreen'  => $base->windowGreen,
            'fontFamily'   => $base->fontFamily,
            'fontSize'     => $base->fontSize,
            'lineHeight'   => $base->lineHeight,
            'highlight'    => $base->highlight,
            'keyword'      => $base->keyword,
            'string'       => $base->string,
            'number'       => $base->number,
            'comment'      => $base->comment,
            'type'         => $base->type,
        ];
        foreach ($overrides as $slot => $value) {
            if (!array_key_exists($slot, $values)) {
                throw new \InvalidArgumentException("unknown Theme slot: {$slot}");
            }
            $values[$slot] = $value;
        }

        $reflection = new \ReflectionClass(Theme::class);
        $theme = $reflection->newInstanceWithoutConstructor();
        foreach ($values as $slot => $value) {
            $reflection->getProperty($slot)->setValue($theme, $value);
        }

        return $theme;
    }
}
