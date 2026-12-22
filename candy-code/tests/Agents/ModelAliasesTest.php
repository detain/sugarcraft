<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Config\Settings\SettingsSchema;

/**
 * `modelAliases`: names match trimmed and case-insensitively, a target is
 * never looked up again, and the writer refuses what the reader would skip.
 */
final class ModelAliasesTest extends TestCase
{
    public function testANameMatchesTrimmedAndCaseInsensitively(): void
    {
        $aliases = ModelAliases::fromConfig(['modelAliases' => [' Sonnet ' => ' served/model ', 'haiku' => 'inherit']]);

        self::assertSame('served/model', $aliases->resolve('sonnet'));
        self::assertSame('served/model', $aliases->resolve('  SONNET'));
        self::assertSame('inherit', $aliases->resolve('Haiku'));
        self::assertNull($aliases->resolve('opus'));
        self::assertFalse($aliases->isEmpty());
    }

    public function testAnAbsentOrMalformedKeyIsAnEmptyMap(): void
    {
        self::assertTrue(ModelAliases::fromConfig([])->isEmpty());
        self::assertTrue(ModelAliases::fromConfig(['modelAliases' => 'sonnet=x'])->isEmpty());
        self::assertTrue(ModelAliases::none()->isEmpty());
    }

    /** The reader skips a bad row instead of failing the run over it; its siblings still load. */
    public function testTheReaderSkipsBadRowsAndChainsButKeepsTheRest(): void
    {
        $aliases = ModelAliases::fromConfig(['modelAliases' => [
            'inherit' => 'x',
            '' => 'x',
            'bad' => 'two words',
            'empty' => '',
            'number' => 3,
            'opus' => 'sonnet',
            'sonnet' => 'served/model',
            'good' => 'served/model',
        ]]);

        foreach (['inherit', 'bad', 'empty', 'number', 'opus'] as $skipped) {
            self::assertNull($aliases->resolve($skipped), $skipped);
        }
        self::assertSame('served/model', $aliases->resolve('sonnet'));
        self::assertSame('served/model', $aliases->resolve('good'));
    }

    /**
     * `fast: opus` would dial the tier name itself, one hop, which no provider
     * serves: the reader skips the row, so `fast` is an unmapped name again.
     */
    public function testATierNameTargetIsSkippedByTheReader(): void
    {
        $aliases = ModelAliases::fromConfig(['modelAliases' => ['fast' => 'opus', 'sonnet' => 'HAIKU', 'good' => 'served/model']]);

        self::assertNull($aliases->resolve('fast'));
        self::assertNull($aliases->resolve('sonnet'));
        self::assertNull($aliases->dialed('sonnet'), 'the tier key falls back as an unmapped tier');
        self::assertSame('served/model', $aliases->dialed('good'));
    }

    public function testCurrentReadsTheConfigItIsHanded(): void
    {
        self::assertSame('served/model', ModelAliases::current(['modelAliases' => ['sonnet' => 'served/model']])->resolve('sonnet'));
        self::assertNull(ModelAliases::current(['modelAliases' => []])->resolve('sonnet'));
    }

    #[DataProvider('refusals')]
    public function testTheWriterRefusesWhatTheReaderWouldSkip(mixed $value, string $needle): void
    {
        $problem = ModelAliases::problem($value);

        self::assertNotNull($problem);
        self::assertStringContainsString($needle, $problem);
        self::assertNotNull(SettingsSchema::byKey(ModelAliases::SETTINGS_KEY)?->validate($value), 'the setting refuses it too');
    }

    /** @return array<string, array{mixed, string}> */
    public static function refusals(): array
    {
        return [
            'a list' => [['served/model'], 'must be an object'],
            'a string' => ['served/model', 'must be an object'],
            'an inherit name' => [['Inherit' => 'x'], 'cannot be a name'],
            'a blank name' => [[' ' => 'x'], 'cannot be a name'],
            'a non-string target' => [['sonnet' => 5], 'must map to a model id'],
            'a spaced target' => [['sonnet' => 'two words'], 'not a model id'],
            'a chain' => [['fast' => 'cheap', 'cheap' => 'x'], 'one hop'],
            'a tier name as the target' => [['fast' => 'Opus'], 'tier name no provider serves'],
            'a case-folded duplicate' => [['sonnet' => 'x', 'SONNET' => 'y'], 'listed twice'],
        ];
    }

    public function testAValidMapAndNullPass(): void
    {
        self::assertNull(ModelAliases::problem(null));
        self::assertNull(ModelAliases::problem([]));
        self::assertNull(ModelAliases::problem(['sonnet' => 'served/model', 'haiku' => 'inherit', 'Qwen' => 'qwen']));
    }

    public function testTheSpokenNameBecomesWhatGetsDialed(): void
    {
        $aliases = ModelAliases::current(['modelAliases' => ['cheap' => 'served/real', 'haiku' => 'inherit']]);

        self::assertSame('served/real', $aliases->dialed('cheap'), 'a mapped name dials its target');
        self::assertSame('served/real', $aliases->dialed(' CHEAP '), 'the name matches like resolve does');
        self::assertNull($aliases->dialed('haiku'), 'inherit is not a choice: the caller falls through');
        self::assertSame('served/other', $aliases->dialed('served/other'), 'an unmapped id stays loud');
        self::assertSame('anything', ModelAliases::none()->dialed('anything'), 'no map changes nothing');
    }

    /**
     * An unmapped Claude Code tier name is served by no provider, so every
     * door that dials a spoken name takes the session-model fallback for it,
     * as the Task, stage and command doors already do, and says so once.
     */
    public function testAnUnmappedTierNameFallsBackAtTheDialWithANotice(): void
    {
        $aliases = ModelAliases::current(['modelAliases' => ['sonnet' => 'served/real', 'haiku' => 'inherit']]);

        self::assertNull($aliases->dialed('opus'), 'an unmapped tier name is no choice');
        self::assertNull($aliases->dialed(' Opus '), 'tier names match like resolve does');
        self::assertNull(ModelAliases::none()->dialed('sonnet'), 'with no map at all, too');
        self::assertTrue($aliases->unmappedTier('OPUS'));
        self::assertFalse($aliases->unmappedTier('sonnet'), 'a mapped tier name dials its target');
        self::assertFalse($aliases->unmappedTier('haiku'), 'an inherit-mapped tier name falls back in silence');
        self::assertFalse($aliases->unmappedTier('qwen'), 'not a tier name');

        $notice = $aliases->tierNotice('opus', '--model');
        self::assertIsString($notice);
        self::assertStringContainsString('--model', $notice);
        self::assertStringContainsString('"opus"', $notice);
        self::assertStringContainsString('modelAliases', $notice);
        self::assertNull($aliases->tierNotice('sonnet', '--model'));
        self::assertNull($aliases->tierNotice('haiku', '--model'));
        self::assertNull($aliases->tierNotice('served/other', '--model'));
    }

    /**
     * The `inherit` target is one value for every reader, whatever its letter
     * case in the file: the ladder compares it strictly, and an `Inherit` that
     * survived as written was pinned as a literal model id.
     */
    public function testAnInheritTargetIsNormalisedInAnyLetterCase(): void
    {
        foreach (['Inherit', 'INHERIT', ' inherit '] as $spelling) {
            $aliases = ModelAliases::fromConfig(['modelAliases' => ['haiku' => $spelling]]);

            self::assertSame(ModelAliases::INHERIT, $aliases->resolve('haiku'), $spelling);
            self::assertNull($aliases->dialed('haiku'), $spelling);
            self::assertNull(ModelAliases::problem(['haiku' => $spelling]), $spelling);
        }
    }

    public function testTheNamesOfAModelAreTheOnesThatMapToIt(): void
    {
        $aliases = ModelAliases::fromConfig(['modelAliases' => ['big' => 'served/other', 'opus' => 'served/other', 'small' => 'served/tiny']]);

        self::assertSame(['big', 'opus'], $aliases->namesOf('served/other'));
        self::assertSame([], $aliases->namesOf('unmapped'));
        self::assertSame([], $aliases->namesOf(''));
    }
}
