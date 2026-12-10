<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Validator;

use SugarCraft\Code\Config\Settings\SettingValidator;
use SugarCraft\Forms\Validator\Required;

/**
 * A JSON list of non-empty strings — names or `fnmatch()` globs.
 *
 * A JSON OBJECT IS REFUSED even though it decodes to a PHP array: the list
 * readers (`disabledTools`, `instructions`, …) iterate values, so
 * `{"a": "Bash"}` would silently act like `["Bash"]` with a key nobody reads.
 *
 * The per-entry emptiness check runs on the sugar-forms {@see Required}
 * validator (CC4-VALID); the trim stays here because this seat has always
 * judged an entry by its trimmed shape.
 */
final class GlobListValidator implements SettingValidator
{
    private readonly Required $entry;

    private function __construct()
    {
        $this->entry = new Required();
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

        if (!\is_array($value) || !array_is_list($value)) {
            return 'must be a list';
        }

        foreach ($value as $index => $entry) {
            if (!\is_string($entry) || $this->entry->validate(trim($entry)) !== true) {
                return "entry {$index} must be a non-empty string";
            }
        }

        return null;
    }
}
