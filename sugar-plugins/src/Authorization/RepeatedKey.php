<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * Finds a key that an object in a JSON document has twice.
 *
 * PHP's decoder keeps the last of two equal keys and says nothing. In a
 * configuration that drops the limit written first, and in an answer that was put
 * together from strings it lets a display name add an `account` of its own.
 *
 * One pass over the bytes, for documents that json_decode() has accepted already.
 *
 * @internal
 */
final class RepeatedKey
{
    /**
     * @param string $json       valid JSON
     * @param list<string> $within only report below this object, or on the way to it
     *
     * @return null|string the path of the first repeated key, without a value
     */
    public static function find(#[\SensitiveParameter] string $json, array $within = []): ?string
    {
        /** @var list<array{keys: null|array<array-key, true>, at: int|string}> $open one entry per open object or list */
        $open = [];
        $isKey = false;
        $length = \strlen($json);
        for ($at = \strcspn($json, '"{}[],'); $at < $length; $at += \strcspn($json, '"{}[],', $at)) {
            $top = \count($open) - 1;
            switch ($json[$at++]) {
                case '{':
                    $open[] = ['keys' => [], 'at' => ''];
                    $isKey = true;
                    break;
                case '[':
                    $open[] = ['keys' => null, 'at' => 0];
                    $isKey = false;
                    break;
                case '}':
                case ']':
                    \array_pop($open);
                    $isKey = false;
                    break;
                case ',':
                    $isKey = $open[$top]['keys'] !== null;
                    if (!$isKey) {
                        $open[$top]['at']++;
                    }
                    break;
                default:
                    $end = self::endOfString($json, $at);
                    if ($isKey) {
                        $key = \substr($json, $at, $end - $at);
                        if (\str_contains($key, '\\')) {
                            // "\u0061" is the key "a".
                            $key = (string) \json_decode("\"{$key}\"");
                        }
                        $open[$top]['at'] = $key;
                        if (isset($open[$top]['keys'][$key]) && self::concerns($open, $within)) {
                            return self::path($open);
                        }
                        $open[$top]['keys'][$key] = true;
                        $isKey = false;
                    }
                    $at = $end + 1;
            }
        }

        return null;
    }

    /** The position of the closing quote of the string that starts at $at. */
    private static function endOfString(string $json, int $at): int
    {
        while (true) {
            $at += \strcspn($json, '"\\', $at);
            if (($json[$at] ?? '"') === '"') {
                return $at;
            }
            $at += 2;
        }
    }

    /**
     * @param list<array{keys: null|array<array-key, true>, at: int|string}> $open
     * @param list<string> $within
     */
    private static function concerns(array $open, array $within): bool
    {
        foreach ($within as $depth => $name) {
            if (!isset($open[$depth])) {
                break;
            }
            if ($open[$depth]['at'] !== $name) {
                return false;
            }
        }

        return true;
    }

    /** @param list<array{keys: null|array<array-key, true>, at: int|string}> $open */
    private static function path(array $open): string
    {
        $path = '';
        foreach ($open as $level) {
            $path = \is_int($level['at']) ? "{$path}[{$level['at']}]" : StrictReader::join($path, $level['at']);
        }

        return $path;
    }
}
