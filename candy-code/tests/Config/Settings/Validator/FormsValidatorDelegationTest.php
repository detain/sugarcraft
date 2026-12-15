<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config\Settings\Validator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Config\Settings\Validator\AbsolutePathValidator;
use SugarCraft\Code\Config\Settings\Validator\ExecutableValidator;
use SugarCraft\Code\Config\Settings\Validator\GlobListValidator;
use SugarCraft\Code\Config\Settings\Validator\KeyBindingsValidator;

/**
 * CC4-VALID: four settings seats delegate their string-shape probes onto the
 * sugar-forms validator layer (Pattern for regex grammars, Required for entry
 * emptiness) instead of hand-rolling their own matches. ExecutableValidator
 * delegates only its path-shape leg — its is_file()/is_executable() legs stay
 * in-seat because the forms string-only contract cannot carry the filesystem.
 *
 * The pins are deliberately two-sided. The structural half reads the four
 * source files and forbids the old hand-rolled shapes from reappearing, so a
 * future edit cannot quietly detach a seat from forms and re-open an
 * unbudgeted preg_match on hostile input. The behavioral half re-pins the
 * exact refusal bytes the hand-rolled legs produced, which is the proof that
 * the delegation RELOCATED the coverage instead of vanishing it — including
 * the two edges where the contracts differ: forms Pattern short-circuits the
 * empty string to true, while these seats have always refused it, so the
 * empty guards in front of each delegate are load-bearing and mutation-tested.
 *
 * The seven non-delegating siblings (Enum, Range, SpendCap, ThemeName,
 * SandboxScope, Url, ThresholdOrder) stay honest to this file's
 * title by absence: their checks are vocabulary, typing, filesystem, registry
 * and cross-field probes that the forms string-only contract cannot carry —
 * their behavior is pinned in SettingsSchemaTest, SettingsWriterTest and the
 * sibling files in this directory.
 */
final class FormsValidatorDelegationTest extends TestCase
{
    private const ABSOLUTE_PATH_REFUSAL = 'must be an absolute (or ~/-rooted) path';

    private const COMMAND_NAME_REFUSAL = "'command:' is not a bindable command name (letters, digits, '-' and '_', with one optional bundle or MCP colon)";

    private const CHORD_REFUSAL = "the override for 'command:repaint' must be a chord of the form Ctrl+<key> (or Alt+<key>, Shift+<key>, Ctrl+<named key>, F10…)";

    public function testTheAbsolutePathShapeProbeDelegatesToTheFormsPattern(): void
    {
        $source = self::seatSource('AbsolutePathValidator');

        self::assertStringContainsString('new Pattern(self::SHAPE_PATTERN)', $source);
        self::assertStringNotContainsString('str_starts_with', $source);
    }

    public function testTheGlobListEntryProbeDelegatesToTheFormsRequired(): void
    {
        $source = self::seatSource('GlobListValidator');

        self::assertStringContainsString('new Required()', $source);
        self::assertStringNotContainsString('trim($entry) ===', $source);
    }

    public function testTheCommandAndFunctionKeyProbesDelegateToFormsPatterns(): void
    {
        $source = self::seatSource('KeyBindingsValidator');

        self::assertStringContainsString('new Pattern(self::COMMAND_NAME_PATTERN)', $source);
        self::assertStringContainsString('new Pattern(self::FUNCTION_KEY_PATTERN)', $source);
        self::assertStringNotContainsString('preg_match(', $source);
    }

    public function testTheExecutablePathShapeProbeDelegatesToTheFormsPattern(): void
    {
        $source = self::seatSource('ExecutableValidator');

        self::assertStringContainsString('new Pattern(self::SHAPE_PATTERN)', $source);
        self::assertStringNotContainsString('str_starts_with', $source);
    }

    public function testTheExecutableShapeRefusalsStayByteIdenticalThroughTheDelegate(): void
    {
        $refusals = ['', 'x', 'rel/ative', 7, true];
        foreach ($refusals as $entry) {
            // The empty-string discriminator: forms Pattern would PASS '',
            // this seat has always refused it — the guard in front of the
            // delegate is load-bearing.
            self::assertSame(
                'must be an absolute path',
                ExecutableValidator::new()->validate($entry),
            );
        }

        $binary = \tempnam(\sys_get_temp_dir(), 'cc4v2f');
        self::assertIsString($binary);
        if (\DIRECTORY_SEPARATOR === '\\') {
            // Windows grants is_executable() by extension, never by mode bits,
            // and (measured, PHP 8.4) not to an empty file.
            \rename($binary, $binary . '.exe');
            $binary .= '.exe';
            \file_put_contents($binary, 'MZ');
        }
        \chmod($binary, 0755);
        try {
            self::assertNull(ExecutableValidator::new()->validate($binary));
            self::assertSame(
                'must name an existing executable file',
                ExecutableValidator::new()->validate('/cc4v2f-definitely-not-here'),
            );
        } finally {
            @\unlink($binary);
        }
    }

    public function testTheCommandNameConstantSurvivesForTheReflectionPin(): void
    {
        // KeyBindingCommandBindingTest reads this constant through reflection to
        // prove the mirror of CommandSpec::NAME_PATTERN; delegation may retire
        // the direct match, never the declaration.
        self::assertStringContainsString(
            'const COMMAND_NAME_PATTERN',
            self::seatSource('KeyBindingsValidator'),
        );
    }

    /** @return iterable<string, array{0: class-string, 1: string}> */
    public static function delegatingSeats(): iterable
    {
        yield 'absolute path' => [AbsolutePathValidator::class, 'Pattern'];
        yield 'glob list' => [GlobListValidator::class, 'Required'];
        yield 'key bindings' => [KeyBindingsValidator::class, 'Pattern'];
        yield 'executable' => [ExecutableValidator::class, 'Pattern'];
    }

    #[DataProvider('delegatingSeats')]
    public function testEachDelegatingSeatImportsTheFormsValidatorNamespace(string $class, string $primitive): void
    {
        self::assertStringContainsString(
            'use SugarCraft\Forms\Validator\\' . $primitive . ';',
            self::seatSource(self::shortName($class)),
        );
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function refusedPathEntries(): iterable
    {
        yield 'empty string' => [''];
        yield 'bare word' => ['x'];
        yield 'relative with a slash' => ['rel/ative'];
        yield 'tilde without a slash' => ['~'];
        yield 'int' => [7];
        yield 'bool' => [true];
        yield 'list holding a relative entry' => [['/x', 'bad']];
    }

    #[DataProvider('refusedPathEntries')]
    public function testPathsThatWereAlwaysRefusedStillRefuseByteIdentically(mixed $value): void
    {
        self::assertSame(self::ABSOLUTE_PATH_REFUSAL, AbsolutePathValidator::new()->validate($value));
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function acceptedPathEntries(): iterable
    {
        yield 'rooted' => ['/x'];
        yield 'home rooted' => ['~/x'];
        yield 'both in a list' => [['/x', '~/y']];
        yield 'empty list' => [[]];
    }

    #[DataProvider('acceptedPathEntries')]
    public function testPathsThatWereAlwaysAcceptedStillPassThroughThePattern(mixed $value): void
    {
        self::assertNull(AbsolutePathValidator::new()->validate($value));
    }

    public function testTheEmptyGlobEntryRefusalKeepsItsIndexAndBytes(): void
    {
        self::assertSame(
            'entry 1 must be a non-empty string',
            GlobListValidator::new()->validate(['ok', '   ']),
        );
        self::assertNull(GlobListValidator::new()->validate(['ok', ' a ', 'b']));
        self::assertSame('must be a list', GlobListValidator::new()->validate('not-a-list'));
    }

    public function testACommandIdWithAnEmptyNameIsStillRefused(): void
    {
        // The discriminator for the empty-name guard: bare preg_match refused
        // '', and forms Pattern would PASS it — the guard in front of the
        // delegate is what keeps `command:` with no name a refusal.
        self::assertSame(
            self::COMMAND_NAME_REFUSAL,
            KeyBindingsValidator::new()->validate(['command:' => 'Ctrl+Z']),
        );
    }

    public function testAFunctionKeyOverrideOnACommandIdIsAccepted(): void
    {
        // The discriminator for the function-key delegate: `F12` carries no
        // `+`, so only the f-key pattern leg can make it assignable.
        self::assertNull(
            KeyBindingsValidator::new()->validate(['command:repaint' => 'F12']),
        );
        self::assertNull(
            KeyBindingsValidator::new()->validate(['command:repaint' => 'Ctrl+L']),
        );
    }

    public function testABarePrintableOverrideOnACommandIdIsStillRefused(): void
    {
        self::assertSame(
            self::CHORD_REFUSAL,
            KeyBindingsValidator::new()->validate(['command:repaint' => 'b']),
        );
    }

    public function testAnUnboundCommandBindingStaysInert(): void
    {
        self::assertNull(
            KeyBindingsValidator::new()->validate(['command:repaint' => null]),
        );
    }

    private static function seatSource(string $shortClass): string
    {
        $path = \dirname(__DIR__, 4) . '/src/Config/Settings/Validator/' . $shortClass . '.php';

        self::assertFileExists($path);

        return (string) \file_get_contents($path);
    }

    /** @param class-string $class */
    private static function shortName(string $class): string
    {
        $pos = \strrpos($class, '\\');

        return $pos === false ? $class : \substr($class, $pos + 1);
    }
}
