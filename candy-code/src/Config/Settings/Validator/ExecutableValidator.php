<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Validator;

use SugarCraft\Code\Config\Settings\SettingValidator;
use SugarCraft\Forms\Validator\Pattern;

/**
 * An absolute path to an existing, executable regular file — the same shape
 * {@see \SugarCraft\Code\MCP\ClaudeCodeMcpServer::fromGrant()} insists on for
 * `claudeMcpBinary`, checked before the write instead of at the next launch.
 *
 * The path-shape probe runs on the sugar-forms {@see Pattern} validator
 * (CC4-VALID), so this grammar check shares the forms ReDoS-budgeted preg
 * pipeline instead of opening its own unbounded match. The filesystem legs
 * stay in-seat: the forms string-only contract cannot carry is_file() or
 * is_executable().
 */
final class ExecutableValidator implements SettingValidator
{
    /** Anchor-only grammar: rooted at the filesystem, nothing before the slash. */
    public const SHAPE_PATTERN = '/^\//';

    /** Windows adds the drive-absolute root (`C:\…` or `C:/…`), the only absolute spelling of an .exe there. */
    public const WINDOWS_SHAPE_PATTERN = '/^(?:\/|[A-Za-z]:[\\\\\/])/';

    private readonly Pattern $shape;

    private function __construct()
    {
        $this->shape = \DIRECTORY_SEPARATOR === '\\'
            ? new Pattern(self::WINDOWS_SHAPE_PATTERN)
            : new Pattern(self::SHAPE_PATTERN);
    }

    public static function new(): self
    {
        return new self();
    }

    public function validate(mixed $value, array $all = []): ?string
    {
        if ($value === null) {
            return null;
        }

        // The empty-string guard stays: the forms Pattern contract short-circuits
        // '' to true, and this seat has refused '' since it landed ('' is not absolute).
        if (!\is_string($value) || $value === '' || $this->shape->validate($value) !== true) {
            return 'must be an absolute path';
        }

        if (!is_file($value) || !is_executable($value)) {
            return 'must name an existing executable file';
        }

        return null;
    }
}
