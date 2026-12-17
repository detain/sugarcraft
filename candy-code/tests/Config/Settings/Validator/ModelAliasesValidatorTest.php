<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config\Settings\Validator;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Config\Settings\SettingValidator;
use SugarCraft\Code\Config\Settings\Validator\ModelAliasesValidator;

/** The `modelAliases` save check: a one-hop name map is accepted, anything the router would misread is refused. */
final class ModelAliasesValidatorTest extends TestCase
{
    public function testItIsASettingValidator(): void
    {
        self::assertInstanceOf(SettingValidator::class, ModelAliasesValidator::new());
    }

    public function testAOneHopMapAndInheritAreAccepted(): void
    {
        self::assertNull(ModelAliasesValidator::new()->validate(null));
        self::assertNull(ModelAliasesValidator::new()->validate(['sonnet' => 'big/model', 'haiku' => 'inherit']));
    }

    public function testAChainADuplicateAndABlankTargetAreRefused(): void
    {
        $validator = ModelAliasesValidator::new();

        self::assertNotNull($validator->validate(['sonnet' => 'opus', 'opus' => 'big/model']));
        self::assertNotNull($validator->validate(['Sonnet' => 'a/b', 'sonnet' => 'c/d']));
        self::assertNotNull($validator->validate(['sonnet' => '  ']));
        self::assertNotNull($validator->validate(['big/model']));
    }
}
