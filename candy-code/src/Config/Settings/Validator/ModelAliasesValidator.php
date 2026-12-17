<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config\Settings\Validator;

use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Config\Settings\SettingValidator;

/**
 * `modelAliases`: an object of model name => model id (or `inherit`), one
 * hop deep. The rules live on {@see ModelAliases::problem()} so the writer
 * and the reader cannot disagree about what a usable row is.
 */
final class ModelAliasesValidator implements SettingValidator
{
    private function __construct()
    {
    }

    public static function new(): self
    {
        return new self();
    }

    public function validate(mixed $value, array $all = []): ?string
    {
        return ModelAliases::problem($value);
    }
}
