<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use InvalidArgumentException;

use function ini_get;
use function ini_set;
use function preg_last_error;
use function preg_match;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts inputs matching a glob-shaped pattern, enforced as an anchored regex.
 *
 * The pattern is a shell-style glob (*, ?, [] braces) translated once at
 * construction into a #…#-delimited, fully anchored regex — inputs must match
 * the WHOLE string, consistent with how glob() matches filenames. The '#'
 * delimiter is escaped as a literal wherever the translation emits one (inside
 * and outside [] classes), so a glob like notes#1* matches its own character
 * instead of truncating the regex mid-body. The basename is compared, so a
 * path input like notes/2024/todo.md matches *.md while notes/.gitignore does
 * not match *.txt through a directory wildcard: a glob describes file names,
 * not traversal. The translation refuses unbalanced or nested [] classes at
 * the door (fail fast on a misconfigured pattern rather than silently
 * accepting nothing), compile-probes the result so a glob that translates to
 * regex PCRE rejects (a [z-a] range) throws here rather than warning at match
 * time, and an empty pattern — which would match anything, defeating the
 * validator — is refused too. The empty input passes the shape leg, deferring
 * emptiness to Required.
 *
 * SECURITY (ReDoS): a many-'*' pattern against a long pasted value is a
 * catastrophic backtracker this translation can produce ('*' legs multiply,
 * they do not merge), so the match runs under the same bounded PCRE budget as
 * Validator\Pattern and TextInput::maskedValue — a scoped ini_set pair with a
 * finally-restore. Budget exhaustion makes preg_match() return false and the
 * guard fails closed: the input is INVALID, never silently accepted.
 */
final class Glob implements Validator
{
    public readonly string $regex;

    /**
     * @param string $pattern Shell-style glob, e.g. *.md or page[0-9]?.html
     *
     * @throws InvalidArgumentException if the pattern is empty, has unbalanced
     *                                  or nested [] classes, or translates to
     *                                  a regex PCRE refuses to compile
     */
    public function __construct(
        public readonly string $pattern,
    ) {
        if (trim($pattern) === '') {
            throw new InvalidArgumentException('Glob pattern must not be empty.');
        }
        $this->regex = self::translate($pattern);
        // Compile probe: the door checks [] balance, but a class like [z-a]
        // passes that leg and still fails PCRE. Without this the invalid
        // regex only surfaces as a preg_match() warning at validation time
        // (fatal under failOnWarning) and every input reads as a mismatch.
        if (@preg_match($this->regex, '') === false) {
            throw new InvalidArgumentException(Lang::t('validator.bad_regex', ['pattern' => $this->regex]));
        }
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

        // Same scoped PCRE budget Validator\Pattern and
        // TextInput::maskedValue apply: a many-'*' glob against a long pasted
        // value backtracks catastrophically, and the ambient ini is not the
        // validator's to trust. ini_set is scoped and restored in the finally
        // block; exhaustion makes preg_match() return false and the guard
        // below fails closed.
        $origBacktrack = ini_get('pcre.backtrack_limit');
        $origRecursion = ini_get('pcre.recursion_limit');
        ini_set('pcre.backtrack_limit', (string) Pattern::DEFAULT_BACKTRACK_LIMIT);
        ini_set('pcre.recursion_limit', (string) Pattern::DEFAULT_RECURSION_LIMIT);
        try {
            $matched = preg_match($this->regex, $name);
            $error   = preg_last_error();
        } finally {
            if ($origBacktrack !== false) {
                ini_set('pcre.backtrack_limit', $origBacktrack);
            }
            if ($origRecursion !== false) {
                ini_set('pcre.recursion_limit', $origRecursion);
            }
        }

        // A budget exhaustion (PREG_BACKTRACK_LIMIT_ERROR / recursion) makes
        // preg_match() return false and sets preg_last_error(); treat any
        // error or non-match as INVALID so the guard fails closed.
        if ($matched !== 1 || $error !== PREG_NO_ERROR) {
            return Lang::t('validator.glob', ['pattern' => $this->pattern]);
        }

        return true;
    }

    /**
     * Translates a shell glob into an anchored regex with # delimiters (the
     * house delimiter choice: pattern-authored '/' never needs escaping).
     * '#' itself is the one character that WOULD break out of the body, so
     * the escape legs cover it in both modes — outside a class alongside the
     * other regex metacharacters, inside a class where a bare '#' still ends
     * the pattern for PHP's parser.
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
                // backslash so it stays one literal and '#' so it cannot end
                // the body, while '^' passes through untouched so [^a] keeps
                // the negation semantics glob classes already mean.
                $regex .= match ($char) {
                    '\\' => '\\\\',
                    '#' => '\\#',
                    default => $char,
                };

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
                case '#':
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
