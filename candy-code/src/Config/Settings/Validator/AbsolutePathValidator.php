<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Validator;

use SugarCraft\Code\Config\Settings\SettingValidator;
use SugarCraft\Forms\Validator\Pattern;

/**
 * An absolute or `~/`-rooted path — or, for a list key, a list of them.
 *
 * The trust lists are the reason: a relative entry such as `"."` would trust
 * every repository the CLI is ever run from, which is why
 * `Bootstrap::trustedProjectRoots()` refuses one at launch. Refusing it here
 * too keeps a UI from writing the entry the launch would then report.
 *
 * The shape probe runs on the sugar-forms {@see Pattern} validator (CC4-VALID),
 * so this grammar check shares the forms ReDoS-budgeted preg pipeline instead
 * of opening its own unbounded match.
 */
final class AbsolutePathValidator implements SettingValidator
{
    /** Anchor-only grammar: rooted at the filesystem or at the operator's home. */
    public const SHAPE_PATTERN = '/^(?:\/|~\/)/';

    /**
     * Windows adds the drive-absolute root (`C:\…` or `C:/…`): realpath() spells
     * every root that way there, grantProjectTrust() writes it, and a refusal
     * would leave no trust entry the operator could ever write.
     */
    public const WINDOWS_SHAPE_PATTERN = '/^(?:\/|~\/|[A-Za-z]:[\\\\\/])/';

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

        foreach (\is_array($value) ? $value : [$value] as $entry) {
            // The empty-string guard stays: the forms Pattern contract short-circuits
            // '' to true, and this seat has refused '' since it landed ('' is not absolute).
            if (!\is_string($entry) || $entry === '' || $this->shape->validate($entry) !== true) {
                return 'must be an absolute (or ~/-rooted) path';
            }
        }

        return null;
    }
}
