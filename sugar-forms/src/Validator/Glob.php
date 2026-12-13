<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use InvalidArgumentException;

use function preg_match;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts inputs matching a glob-shaped pattern, enforced as an anchored regex.
 *
 * The pattern is a shell-style glob (*, ?, [] braces) translated once at
 * construction into a #…#-delimited, fully anchored regex — inputs must match
 * the WHOLE string, consistent with how glob() matches filenames. The basename
 * is compared, so a path input like notes/2024/todo.md matches *.md while
 * notes/.gitignore does not match *.txt through a directory wildcard: a glob
 * describes file names, not traversal. The translation refuses unbalanced or
 * nested [] classes at the door (fail fast on a misconfigured pattern rather
 * than silently accepting nothing), and an empty pattern — which would match
 * anything, defeating the validator — is refused too. The empty input passes
 * the shape leg, deferring emptiness to Required.
 */
final class Glob implements Validator
{
    public readonly string $regex;

    /**
     * @param string $pattern Shell-style glob, e.g. *.md or page[0-9]?.html
     *
     * @throws InvalidArgumentException if the pattern is empty, or has unbalanced or nested [] classes
     */
    public function __construct(
        public readonly string $pattern,
    ) {
        if (trim($pattern) === '') {
            throw new InvalidArgumentException('Glob pattern must not be empty.');
        }
        $this->regex = self::translate($pattern);
    }

    public function validate(string $input): true|string
    {
        // Empty input is the Required leg's job, same convention as MaxLength.
        if (trim($input) === '') {
            return true;
        }

        // Basename leg: a path input is judged by its file name, matching how
        // glob() describes directory entries. Pathinfo returns the segment
        // after the last '/'; inputs without slashes are already basenames.
        $name = \pathinfo(trim($input), PATHINFO_BASENAME);
        if ($name === '') {
            return Lang::t('validator.glob', ['pattern' => $this->pattern]);
        }

        if (preg_match($this->regex, $name) !== 1) {
            return Lang::t('validator.glob', ['pattern' => $this->pattern]);
        }

        return true;
    }

    /**
     * Translates a shell glob into an anchored regex with # delimiters (the
     * house delimiter choice: pattern-authored '/' never needs escaping).
     *
     * @throws InvalidArgumentException on unbalanced or nested [] classes
     */
    private static function translate(string $pattern): string
    {
        $regex = '';
        $bracketOpen = false;
        $length = \strlen($pattern);

        for ($i = 0; $i < $length; ++$i) {
            $char = $pattern[$i];

            if ($char === '[') {
                if ($bracketOpen) {
                    throw new InvalidArgumentException('Nested [] classes are forbidden in a glob pattern: ' . $pattern);
                }
                $bracketOpen = true;
                $regex .= '[';

                continue;
            }

            if ($char === ']') {
                if (!$bracketOpen) {
                    throw new InvalidArgumentException('Unbalanced [] in a glob pattern: ' . $pattern);
                }
                $bracketOpen = false;
                $regex .= ']';

                continue;
            }

            if ($bracketOpen) {
                // Inside a class only ] (handled) and literal chars are
                // meaningful; '*' and '?' are literals there, but a stray
                // regex metacharacter would corrupt the translation — escape
                // backslash and ^ so patterns like [^a] keep PCRE semantics
                // they already have, without inventing new ones.
                $regex .= $char === '\\' ? '\\\\' : $char;

                continue;
            }

            switch ($char) {
                case '*':
                    $regex .= '.*';
                    break;
                case '?':
                    $regex .= '.';
                    break;
                case '.':
                case '+':
                case '(':
                case ')':
                case '{':
                case '}':
                case '^':
                case '$':
                case '|':
                case '\\':
                    $regex .= '\\' . $char;
                    break;
                default:
                    $regex .= $char;
            }
        }

        if ($bracketOpen) {
            throw new InvalidArgumentException('Unbalanced [] in a glob pattern: ' . $pattern);
        }

        return '#^' . $regex . '$#u';
    }
}
