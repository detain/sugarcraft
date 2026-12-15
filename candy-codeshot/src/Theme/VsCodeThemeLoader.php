<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot\Theme;

use SugarCraft\CodeShot\Theme;

/**
 * Loads a VS Code JSON theme file and maps its token colors to a
 * {@see Theme} that can be used by {@see \SugarCraft\CodeShot\SvgRenderer}.
 *
 * VS Code themes use a flat JSON structure with a "colors" object for
 * UI elements and a "tokenColors" array for syntax highlighting. Scope
 * names follow the TextMate scope convention (e.g., "comment",
 * "keyword", "string", "variable", "constant").
 *
 * @see https://code.visualstudio.com/api/references/theme-color
 * @see https://code.visualstudio.com/api/language-extensions/syntax-highlight-guide
 */
final class VsCodeThemeLoader
{
    use NormalizesHexColor;
    use SanitizesFontFamily;

    /**
     * Maps TextMate scope roots to Theme syntax-token slots ().
     *
     * The tokenColors array cascades last-wins (see buildPropertyMap),
     * which is VS Code's own documented precedence, so a theme repeating
     * or broadening a scope overrides itself as the editor would. Nothing
     * maps to the window/chrome colors any more: a `keyword` scope
     * tinting the traffic lights was the bug this split closes.
     */
    private const SCOPE_MAP = [
        'comment'          => 'comment',
        'keyword'          => 'keyword',
        'string'           => 'string',
        'number'           => 'number',
        'constant'         => 'number',
        'type'             => 'type',
        'class'            => 'type',
        'function'         => 'type',
        'attribute'        => 'type',
        'tag'              => 'keyword',
        'error'            => 'keyword',
        // 'variable', 'operator', 'entity', 'punctuation' are not in SCOPE_MAP
        // so they fall through to the foreground fallback. This preserves
        // editor.foreground as the base text color.
    ];

    /**
     * Load a Theme from a VS Code JSON theme file at `$path`.
     *
     * Only a regular, readable file is opened: `file_exists` alone admits
     * FIFOs and sockets, whose untimed read would block forever ().
     * The read carries a 10 s stream timeout — an honest backstop only for
     * stream-wrapper paths (a hung NFS regular file cannot be interrupted by
     * it, which is exactly why the is_file door above is the real defense) —
     * and is capped at 1 MB; a larger file is truncated, and the truncated
     * JSON then fails to parse (JsonException) rather than silently loading
     * half a theme.
     *
     * @throws \InvalidArgumentException if the path is not a regular readable file, cannot be read, or the decoded contents are not a JSON object.
     * @throws \JsonException if the (possibly truncated) contents are not valid JSON.
     */
    public static function load(string $path): Theme
    {
        if (!file_exists($path)) {
            throw new \InvalidArgumentException("VS Code theme file not found: {$path}");
        }

        if (!is_file($path)) {
            throw new \InvalidArgumentException("VS Code theme path is not a regular file: {$path}");
        }

        if (!is_readable($path)) {
            throw new \InvalidArgumentException("VS Code theme file is not readable: {$path}");
        }

        $json = file_get_contents(
            $path,
            false,
            stream_context_create(['options' => ['timeout' => 10]]),
            0,
            1_000_000,
        );
        if ($json === false) {
            throw new \InvalidArgumentException("Failed to read VS Code theme file: {$path}");
        }

        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        // A top-level scalar or null decodes fine but is not a theme: it
        // rides the published InvalidArgumentException contract here, before
        // the typed fromArray could turn it into an off-contract TypeError
        // for library-direct callers.
        if (!is_array($data)) {
            throw new \InvalidArgumentException('theme file must contain a JSON object');
        }

        /** @var array<string, mixed> $data */
        return self::fromArray($data);
    }

    /**
     * Build a Theme from an already-decoded VS Code theme array.
     *
     * @param array<string, mixed> $data
     */
    /**
     * Does this decoded document carry the VS Code theme SHAPE — a
     * tokenColors array, or colors keys in the dotted `editor.*` family this
     * loader actually reads? Routing keys on shape, not the bare existence
     * of a `colors` block: the flat-palette format also carries `colors`,
     * spelled with undotted token names.
     *
     * @param array<string, mixed> $data
     */
    public static function isVsCodeShape(array $data): bool
    {
        if (isset($data['tokenColors'])) {
            return true;
        }

        $colors = $data['colors'] ?? null;
        if (!is_array($colors)) {
            return false;
        }

        foreach (array_keys($colors) as $key) {
            if (is_string($key) && str_contains($key, '.')) {
                return true;
            }
        }

        return false;
    }

    public static function fromArray(array $data): Theme
    {
        // a VS Code theme is third-party JSON and scalar
        // shapes were live TypeErrors past the documented @throws —
        // {"colors":42} crashed resolveColor's array parameter. Mirror the
        // Flat-palette loader's total-function behavior: a section that is not
        // an array carries no colors, and the documented fallbacks answer.
        $colors = is_array($data['colors'] ?? null) ? $data['colors'] : [];
        $tokenColors = is_array($data['tokenColors'] ?? null) ? $data['tokenColors'] : [];

        $background = self::resolveColor($colors, [
            'editor.background',
        ], '#0d1117');

        $foreground = self::resolveColor($colors, [
            'editor.foreground',
        ], '#c9d1d9');

        $border = self::resolveColor($colors, [
            'editorLineNumber.foreground',
            'editorLineNumber.activeForeground',
            'focusBorder',
        ], '#30363d');

        // Token scopes now feed only the syntax slots; chrome comes from UI
        // keys alone (). The gutter still backs off to the theme's
        // comment color when the theme carries no editorLineNumber key —
        // reading chrome and code in one hue is the older house default, and
        // a UI key always wins over that fallback.
        $propertyMap = self::buildPropertyMap($tokenColors);

        $lineNumber = self::resolveColor($colors, [
            'editorLineNumber.foreground',
        ], $propertyMap['comment'] ?? '#6e7681');

        $fontFamily = $propertyMap['fontFamily'] ?? self::HOUSE_FONT_FAMILY;

        return new Theme(
            background:     $background,
            foreground:    $foreground,
            border:         $border,
            shadow:         'rgba(0, 0, 0, 0.5)',
            lineNumber:     $lineNumber,
            windowRed:      '#ff5f56',
            windowYellow:   '#ffbd2e',
            windowGreen:    '#27c93f',
            fontFamily:     self::sanitizeFontFamily($fontFamily),
            fontSize:       14.0,
            lineHeight:     1.4,
            keyword:        $propertyMap['keyword'] ?? null,
            string:         $propertyMap['string'] ?? null,
            number:         $propertyMap['number'] ?? null,
            comment:        $propertyMap['comment'] ?? null,
            type:           $propertyMap['type'] ?? null,
        );
    }

    /**
     * Extract a color value from the colors map, trying multiple keys.
     * Values that are not 6-digit hex after normalization are treated as
     * absent — the next key (or the fallback) answers instead.
     *
     * @param array<string, string> $colors
     * @param list<string> $keys
     */
    private static function resolveColor(array $colors, array $keys, string $fallback): string
    {
        foreach ($keys as $key) {
            if (isset($colors[$key]) && is_string($colors[$key])) {
                $normalized = self::normalizeHex($colors[$key]);
                if (self::isValidHexColor($normalized)) {
                    return $normalized;
                }
            }
        }
        return $fallback;
    }

    /**
     * Walk tokenColors entries and build a flat property map from
     * TextMate scope roots to syntax-token color values.
     *
     * Later entries win: VS Code applies tokenColors top-to-bottom, so a
     * theme that repeats or broadens a scope overrides its earlier value.
     * (The pre-first-wins flip inverted that cascade; the traffic
     * lights tinting from `keyword` was the same mis-mapping's other face.)
     *
     * Foreground is NOT mapped from tokenColors — editor.foreground in
     * the colors array is the authoritative base text color.
     *
     * @param list<array<string, mixed>> $tokenColors
     * @return array<string, string>
     */
    private static function buildPropertyMap(array $tokenColors): array
    {
        $map = [];
        foreach ($tokenColors as $entry) {
            // tokenColors entries are third-party too — a scalar
            // element would fatal on $entry['scope'].
            if (!is_array($entry)) {
                continue;
            }

            $scope = $entry['scope'] ?? null;
            $settings = $entry['settings'] ?? [];

            if ($scope === null || !is_array($settings) || $settings === []) {
                continue;
            }

            $scopes = is_array($scope) ? $scope : [$scope];
            $foreground = $settings['foreground'] ?? null;

            if ($foreground !== null && is_string($foreground)) {
                $hex = self::normalizeHex($foreground);
                if (self::isValidHexColor($hex)) {
                    foreach ($scopes as $s) {
                        if (!is_string($s)) {
                            // A scalar inside a scope array (e.g. scope:[42]) carries no name.
                            continue;
                        }
                        $root = self::scopeRoot($s);
                        if (isset(self::SCOPE_MAP[$root])) {
                            $map[self::SCOPE_MAP[$root]] = $hex;
                        }
                        // Note: we intentionally do NOT fall through to set 'foreground'
                        // from tokenColors — editor.foreground is the base text color.
                    }
                }
                // An unparseable foreground discards THAT key only. The old
                // code `continue`d out of the whole entry, skipping the
                // fontFamily arm below — one bad color silently evicted an
                // unrelated property riding the same settings block. Each
                // key is now judged on its own merit.
            }

            // Only a real string survives: (string)-casting an array or
            // object produced "Array" (with a notice), which the whitelist
            // accepted cleanly and silently emitted a junk font family.
            if (isset($settings['fontFamily']) && is_string($settings['fontFamily'])) {
                $map['fontFamily'] = $settings['fontFamily'];
            }
        }

        return $map;
    }

    /**
     * Return the first dot-separated component of a TextMate scope.
     *
     * Example: "punctuation.definition.tag" → "punctuation"
     */
    private static function scopeRoot(string $scope): string
    {
        $dot = strpos($scope, '.');
        return $dot !== false ? substr($scope, 0, $dot) : $scope;
    }
}
