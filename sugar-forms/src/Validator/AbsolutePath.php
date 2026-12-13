<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use function is_dir;
use function is_file;
use function realpath;
use function str_starts_with;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts absolute filesystem paths that exist on disk.
 *
 * The check is "absolute, real, and one of file-or-directory": the input must
 * start with '/' (POSIX absolute form — the terminal apps this fleet targets
 * run POSIX paths), must not collapse to a doubled-slash root prefix that
 * realpath would silently normalize away, and must resolve via realpath() to
 * an existing file or directory. Symlinks resolve to their target; a dangling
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

        if (!str_starts_with($value, '/')) {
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
}
