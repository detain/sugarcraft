<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Support;

/**
 * The names in a settings section that the plugin does not read.
 *
 * A misspelled or misplaced key costs its setting without a word, which matters most where the
 * setting would have narrowed something. A plugin names such keys in its log at start.
 */
final class UnknownSettings
{
    /**
     * @param array<mixed>        $settings the section as the operator wrote it
     * @param array<string,mixed> $known    key → true, or the same again for what is inside it. `*` stands for
     *                                      any key, such as an account name
     *
     * @return list<string> dotted names, each once. Never a value, and `*` for a key the operator
     *                      chose freely
     */
    public static function names(array $settings, array $known): array
    {
        return \array_keys(self::collect($settings, $known, ''));
    }

    /**
     * @param array<mixed>        $settings
     * @param array<string,mixed> $known
     *
     * @return array<string,true>
     */
    private static function collect(array $settings, array $known, string $prefix): array
    {
        $names = [];
        foreach ($settings as $key => $value) {
            $key = (string) $key;
            $free = isset($known['*']);
            $inside = $free ? $known['*'] : ($known[$key] ?? null);
            $name = $prefix . ($free ? '*' : ErrorLine::flatten($key));
            if ($inside === null) {
                $names[$name] = true;
            } elseif (\is_array($inside) && \is_array($value)) {
                $names += self::collect($value, $inside, $name . '.');
            }
        }

        return $names;
    }
}
