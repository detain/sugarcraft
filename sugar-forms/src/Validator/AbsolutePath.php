<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use function is_dir;
use function is_file;
use function preg_match;
use function realpath;
use function str_starts_with;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts absolute filesystem paths that exist on disk.
 *
 * The check is "absolute, real, and one of file-or-directory": the input must
 * carry an absolute root — a POSIX '/' root, a Windows drive root (letter,
 * colon, separator; the bare 'C:file' spelling is drive-RELATIVE on Windows,
 * so the separator after the colon is load-bearing), or a UNC namespace
 * prefix '\\server\share' — must not collapse to a doubled-slash root prefix
 * that realpath would silently normalize away, and must resolve via realpath()
 * to an existing file or directory. Symlinks resolve to their target; a dangling
 * symlink therefore fails the existence leg, which is the fail-closed
 * direction for a config-writing form. The empty input is refused with its
 * own message rather than deferring to Required: an empty path is never an
 * absolute path, and silence here would let a blank field publish a bogus
 * settings value once Required is absent.
 */
final class AbsolutePath implements Validator
{
    public function validate(string $input): true|string
    {
        $value = trim($input);

        if ($value === '') {
            return Lang::t('validator.path_empty');
        }

        if (!self::isAbsolute($value)) {
            return Lang::t('validator.path_absolute');
        }

        if (str_starts_with($value, '//')) {
            return Lang::t('validator.path_no_host');
        }

        $real = realpath($value);
        if ($real === false) {
            return Lang::t('validator.path_exists');
        }

        if (!is_file($real) && !is_dir($real)) {
            return Lang::t('validator.path_readable');
        }

        return true;
    }

    /**
     * Absolute-root test shared by every refusal leg. POSIX roots start with
     * '/'; Windows drive roots need the separator AFTER the colon ('C:\' or
     * 'C:/'), because 'C:notes.txt' is drive-relative there; UNC roots are the
     * two-backslash namespace prefix. The UNC spelling keeps the POSIX
     * double-slash refusal intact: '//host/share' still fails on its next leg
     * exactly as before, while '\\server\share' is absolute by construction.
     */
    private static function isAbsolute(string $value): bool
    {
        if (str_starts_with($value, '/')) {
            return true;
        }

        if (preg_match('#^[A-Za-z]:[\\\\/]#', $value) === 1) {
            return true;
        }

        return str_starts_with($value, '\\\\');
    }
}
