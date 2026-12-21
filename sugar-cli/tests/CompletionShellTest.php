<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Completion;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\Shell;
use SugarCraft\Cli\Tests\Support\CompletionShellHarness;

/**
 * Executes the generated completion scripts: a shell-parser syntax gate over
 * {sample spec, hostile spec} x {bash, zsh, fish} and a behavioural COMPREPLY
 * walk of the bash function (findings sugar-cli-003, sugar-cli-007).
 *
 * WHY THIS FILE EXISTS: CompletionTest pins the scripts byte for byte, and
 * text pins cannot tell a working walk from a broken one — a wrong state id
 * (Completion.php:107-109 region), a neutered `pending` reset (:146-150) or
 * a mis-assembled `args` gate (:110-111) re-baselines silently on any golden
 * re-mint. The walks below run the golden's own function against the three
 * promises the generator's docblock makes (Completion.php:15-25): a
 * subcommand descends only before the first positional, a value option
 * consumes the next word, and `--` ends option parsing. The hostile-spec
 * parse legs close the other half of the hole: quoting safety was proven by
 * substring containment alone, which stays green through a slip that keeps
 * every asserted fragment intact but unbalances a quote elsewhere.
 *
 * Platform gates (disclosed): the bash legs are HARD — bash is present on
 * the Linux CI pool this lib is rostered to. The `zsh -n` and `fish -n`
 * legs gate on the binary's presence and markTestSkipped with a reason
 * naming the missing binary; each shell carries a sample and a hostile
 * leg, so a host without zsh and fish reports exactly four skips (this
 * lib's baseline is zero skips elsewhere).
 */
final class CompletionShellTest extends TestCase
{
    /** The completion function the bash golden defines for the SampleSpec root name. */
    private const BASH_FN = '_candy_code';

    private static function golden(string $shell): string
    {
        $path = __DIR__ . '/fixtures/completion-' . $shell . '.golden';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /**
     * The spec CompletionTest::testHostileNamesStayQuotedLiterals builds —
     * embedded `$()`, `'` and a newline payload. Duplicated here on purpose:
     * that test stays the byte-untouched cheap literal-shape line, and a
     * test file must not reach into another test file for a helper (the
     * cross-file test types break once workers load one file at a time).
     */
    private static function hostileSpec(): CommandSpec
    {
        return CommandSpec::new("my.app'x")
            ->withOption(Option::value('fmt')->withChoices(['$(touch pwned)', "it's"])->withDescription("say 'hi'\nthere"))
            ->withSubcommand(CommandSpec::new("s'u\$(x)")->withDescription('d'));
    }

    // --------------------------------------------------------------- (a) syntax gate

    /**
     * {sample spec, hostile spec} x {bash, zsh, fish}. The sample legs parse
     * the pinned goldens themselves; the hostile legs regenerate the script
     * through the same Completion::script() path CompletionTest checks as
     * text. A clean parse by the shell's own -n is the mechanical proof the
     * quoting dialect holds — containment alone no longer carries that claim.
     *
     * @return iterable<string, array{Shell, string}>
     */
    public static function syntaxGateCases(): iterable
    {
        foreach (Shell::cases() as $shell) {
            yield 'sample/' . $shell->value => [$shell, self::golden($shell->value)];
            yield 'hostile/' . $shell->value => [$shell, Completion::script(self::hostileSpec(), $shell)];
        }
    }

    #[DataProvider('syntaxGateCases')]
    public function testScriptParses(Shell $shell, string $script): void
    {
        // Hard gate, no skip arm: bash is on the Linux CI pool this lib runs on.
        if ($shell !== Shell::Bash && !CompletionShellHarness::hasBinary($shell->value)) {
            self::markTestSkipped($shell->value . ' is not on PATH on this host; the ' . $shell->value . ' -n syntax gate cannot run');
        }

        $result = CompletionShellHarness::syntaxCheck($shell->value, $script);

        self::assertSame(0, $result['exit'], $shell->value . ' -n rejected the script: ' . $result['stderr']);
        self::assertSame('', $result['stderr']);
    }

    // ------------------------------------------------------- (b) behavioural walks

    /**
     * @param list<string> $words
     * @param list<string> $expected
     */
    private function assertWalk(string $label, array $words, int $cword, array $expected): void
    {
        $result = CompletionShellHarness::bashWalk(self::golden('bash'), self::BASH_FN, $words, $cword);

        self::assertSame(0, $result['exit'], $label . ': _candy_code exited ' . $result['exit'] . "\nstderr: " . $result['stderr']);
        self::assertSame('', $result['stderr'], $label . ': the walk must be silent on stderr');
        self::assertSame($expected, $result['reply'], $label . ': unexpected COMPREPLY');
    }

    public function testRootWordOffersSubcommands(): void
    {
        $this->assertWalk('candy-code <TAB>', ['candy-code', ''], 1, ['run', 'config', 'doctor']);
    }

    public function testDashPrefixOffersLongOptions(): void
    {
        $this->assertWalk(
            'candy-code --<TAB>',
            ['candy-code', '--'],
            1,
            ['--verbose', '--json', '--tag', '--model', '--effort'],
        );
    }

    public function testDescentIntoSubcommandOffersItsChildren(): void
    {
        $this->assertWalk('candy-code config <TAB>', ['candy-code', 'config', ''], 2, ['get']);
    }

    /** Promise 1 (Completion.php:15-17): a subcommand descends only before the first positional. */
    public function testDescentStopsAfterTheFirstPositional(): void
    {
        $this->assertWalk('candy-code foo <TAB>', ['candy-code', 'foo', ''], 2, []);
        // 'run' is a subcommand name, but the positional before it froze the state at the root,
        // and the root's own offers are gated off by args != 0 — nothing completes.
        $this->assertWalk('candy-code foo run <TAB>', ['candy-code', 'foo', 'run', ''], 3, []);
    }

    public function testLeafSubcommandOffersNothing(): void
    {
        // run has no subcommands of its own: after descent, the command-word arm has no case for state 1.
        $this->assertWalk('candy-code run <TAB>', ['candy-code', 'run', ''], 2, []);
    }

    /** Promise 2 (Completion.php:17): a value option consumes the word under the cursor. */
    public function testValueOptionPendingConsumesTheCursor(): void
    {
        $this->assertWalk('candy-code run --max-turns <TAB>', ['candy-code', 'run', '--max-turns', ''], 3, []);
    }

    /** The `pending` reset at Completion.php:146-150: after the value word, offers resume. */
    public function testPendingResetsAfterTheValueWord(): void
    {
        $this->assertWalk('candy-code --tag low <TAB>', ['candy-code', '--tag', 'low', ''], 3, ['run', 'config', 'doctor']);
    }

    public function testChoicesOfferedAfterValueOptionWithChoices(): void
    {
        $this->assertWalk('candy-code --effort <TAB>', ['candy-code', '--effort', ''], 2, ['low', 'high']);
    }

    /** Documented limit (Completion.php:38-39): bash splits --name=value at "=", the value is completed. */
    public function testInlineEqualsValueSplitsAndCompletesChoices(): void
    {
        $this->assertWalk('candy-code --effort=l<TAB>', ['candy-code', '--effort', '=', 'l'], 3, ['low']);
    }

    /** Promise 3 (Completion.php:17-18): `--` ends option parsing. */
    public function testDoubleDashEndsOptionParsing(): void
    {
        $this->assertWalk('candy-code -- --<TAB>', ['candy-code', '--', '--'], 2, []);
        // and it ends it for good: a later subcommand word neither descends nor offers.
        $this->assertWalk('candy-code -- run <TAB>', ['candy-code', '--', 'run', ''], 3, []);
    }
}
