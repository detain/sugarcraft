<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

/**
 * One command's words read against the options it is allowed to take:
 * {@see ReadOnlyCommands} asks it what a listing tool was told to do, and
 * {@see ReadTargets} which of the words are files.
 *
 * AN ALLOW-LIST: a word that starts with `-` and is not an option of the
 * specification makes the whole reading null, and so does an abbreviated long
 * option (`--out` for `--output`). A list of forbidden options has to know
 * every option of every version of a tool; this one only has to know the ones
 * a model types, and a missing one costs a question.
 *
 * Options and operands may be mixed, as GNU and Rust tools allow. `--` ends the
 * options.
 */
final class CommandOptions
{
    /**
     * @param list<string>                   $operands the words that are no option and no option's value
     * @param list<array{0: string, 1: ?string}> $options  every option in order, without its dashes, with its value
     */
    private function __construct(
        public readonly array $operands,
        public readonly array $options,
    ) {
    }

    /**
     * Read $args by $spec, or null when an option is not in it.
     *
     * The keys of $spec, all optional. Short options are the letters of a
     * string, long ones the names in a space-separated string:
     *
     * - `flags`: short options without a value, which may be clustered;
     * - `valued`: short options whose value is the rest of the word or the
     *   next word;
     * - `optional`: short options whose value can only be the rest of the word;
     * - `next`: short options whose value is the next word whatever follows
     *   the letter, so only digits may follow it (`tree -L2`);
     * - `digits`: a digit is a flag too (`-5`, `-n5`);
     * - `long`, `longValued`, `longOptional`: the same for long options.
     *
     * @param list<string>               $args
     * @param array<string, string|bool> $spec
     */
    public static function read(array $args, array $spec): ?self
    {
        $flags = (string) ($spec['flags'] ?? '') . (($spec['digits'] ?? false) === true ? '0123456789' : '');
        $valued = (string) ($spec['valued'] ?? '');
        $optional = (string) ($spec['optional'] ?? '');
        $nextOnly = (string) ($spec['next'] ?? '');
        $long = explode(' ', (string) ($spec['long'] ?? ''));
        $longValued = explode(' ', (string) ($spec['longValued'] ?? ''));
        $longOptional = explode(' ', (string) ($spec['longOptional'] ?? ''));

        $operands = [];
        $options = [];
        $count = \count($args);
        for ($i = 0; $i < $count; ++$i) {
            $arg = $args[$i];
            if ($arg === '--') {
                array_push($operands, ...array_slice($args, $i + 1));
                break;
            }
            if ($arg === '-' || !str_starts_with($arg, '-')) {
                $operands[] = $arg;
                continue;
            }
            if (str_starts_with($arg, '--')) {
                [$name, $value] = explode('=', substr($arg, 2), 2) + [1 => null];
                if ($name === '') {
                    return null;
                }
                if ($value === null && in_array($name, $longValued, true)) {
                    if (++$i >= $count) {
                        return null;
                    }
                    $value = $args[$i];
                } elseif (!in_array($name, $longOptional, true)
                    && !in_array($name, $value === null ? $long : $longValued, true)) {
                    return null;
                }
                $options[] = [$name, $value];
                continue;
            }
            $length = \strlen($arg);
            for ($j = 1; $j < $length; ++$j) {
                $letter = $arg[$j];
                $rest = substr($arg, $j + 1);
                if (str_contains($flags, $letter)) {
                    $options[] = [$letter, null];
                    continue;
                }
                if (str_contains($optional, $letter)) {
                    $options[] = [$letter, $rest === '' ? null : $rest];
                    break;
                }
                $takesNext = str_contains($nextOnly, $letter);
                if (!str_contains($valued, $letter) && !$takesNext) {
                    return null;
                }
                if ($rest !== '' && $takesNext && !ctype_digit($rest)) {
                    return null;
                }
                if ($rest === '') {
                    if (++$i >= $count) {
                        return null;
                    }
                    $rest = $args[$i];
                }
                $options[] = [$letter, $rest];
                break;
            }
        }

        return new self($operands, $options);
    }

    /** Whether any of the options $names was given. */
    public function has(string ...$names): bool
    {
        return array_intersect(array_column($this->options, 0), $names) !== [];
    }

    /**
     * The values given to the options $names, in order.
     *
     * @return list<string>
     */
    public function values(string ...$names): array
    {
        $values = [];
        foreach ($this->options as [$name, $value]) {
            if ($value !== null && in_array($name, $names, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }
}
