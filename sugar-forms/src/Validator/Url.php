<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use function filter_var;
use function implode;
use function in_array;
use function parse_url;
use function preg_match;
use function str_starts_with;
use function strtolower;
use function trim;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

use SugarCraft\Forms\Lang;

/**
 * Accepts http/https URLs, or project-relative paths.
 *
 * Remote forms must pass filter_var's URL shape check AND carry a dotted
 * host: extensionless hosts such as http://localhost/ are refused outright —
 * this validator's contract is fully-qualified remote addresses (bracketed
 * IPv6 literals fail the dotted-host leg too). Relative forms are the empty
 * input, a path starting at the project root (/…, //…), or a path relative
 * to the current directory (./…, ../…). A trimmed copy is compared, so
 * surrounding whitespace never changes a verdict; query strings and ports
 * are accepted where filter_var allows them.
 */
final class Url implements Validator
{
    /** @var list<string> */
    public const ALLOWED_SCHEMES = ['http', 'https'];

    public function validate(string $input): true|string
    {
        $value = trim($input);

        // Empty input is the Required leg's job, same convention as MaxLength.
        // The empty string is also a legal "current location" relative form.
        if ($value === '') {
            return true;
        }

        if (self::isRelativeForm($value)) {
            return true;
        }

        if (filter_var($value, FILTER_VALIDATE_URL) === false) {
            return Lang::t('validator.url_scheme', ['schemes' => implode(', ', self::ALLOWED_SCHEMES)]);
        }

        // parse_url returns null (not false) for hosts like 'http://a b/'; the
        // strict !== '' guard treats null as 'no usable host' via ?? '' — an
        // unparseable URL fails here, which is the fail-closed direction.
        $host = (string) (parse_url($value, PHP_URL_HOST) ?? '');
        if ($host === '' || !str_contains($host, '.')) {
            return Lang::t('validator.url_scheme', ['schemes' => implode(', ', self::ALLOWED_SCHEMES)]);
        }

        // parse_url does NOT lowercase the scheme (verified PHP 8.3) — fold
        // before the case-sensitive allowed-list comparison.
        $scheme = strtolower((string) (parse_url($value, PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            return Lang::t('validator.url_scheme', ['schemes' => implode(', ', self::ALLOWED_SCHEMES)]);
        }

        return true;
    }

    /** Project-relative spellings: root-anchored (including protocol-root) or dot-relative. */
    private static function isRelativeForm(string $value): bool
    {
        if (str_starts_with($value, '/')) {
            return true;
        }

        // Literal './' and '../' prefixes — dots escaped; an unescaped '^./'
        // would wave through any bare 'x/y' path.
        return preg_match('#^\./|^\.{2}/#', $value) === 1;
    }
}
