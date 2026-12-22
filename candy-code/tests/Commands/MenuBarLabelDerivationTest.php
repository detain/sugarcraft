<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Commands;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Tests\Support\FlushesLocaleMemoisedCataloguesTrait;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;

/**
 * The text a command shows in the Ctrl+P palette and the F10 menus.
 *
 * Every built-in row names its own label, translated in every locale. It used
 * to be cut out of the row's description, and about half the palette read as
 * sentence stubs: "Read or set", "Show where", "Copy the last". The
 * derivation stays only as the fallback for rows somebody else builds.
 */
final class MenuBarLabelDerivationTest extends TestCase
{
    use FlushesLocaleMemoisedCataloguesTrait;

    private const LANG_DIR = __DIR__ . '/../../lang';

    private string $locale;

    protected function setUp(): void
    {
        $this->locale = T::locale();
        T::setLocale('en');
        self::flushLocaleMemoisedCatalogues();
    }

    protected function tearDown(): void
    {
        T::setLocale($this->locale);
        self::flushLocaleMemoisedCatalogues();
    }

    /** @return iterable<string, array{string}> */
    public static function localeProvider(): iterable
    {
        foreach (glob(self::LANG_DIR . '/*.php') ?: [] as $file) {
            yield basename($file, '.php') => [basename($file, '.php')];
        }
    }

    public function testEveryBuiltInRowNamesItsOwnLabel(): void
    {
        $unnamed = [];
        foreach (CommandRegistry::all() as $spec) {
            if ($spec->paletteLabel === null || trim($spec->paletteLabel) === '') {
                $unnamed[] = $spec->name;
            }
        }

        self::assertSame([], $unnamed, 'give the spec a translated paletteLabel; a label cut out of the description reads like a stub');
    }

    #[DataProvider('localeProvider')]
    public function testEveryLabelFitsTheMenuBudgetAndIsUniqueInEveryLocale(string $locale): void
    {
        T::setLocale($locale);
        self::flushLocaleMemoisedCatalogues();

        $wide = [];
        $shared = [];
        $seen = [];
        foreach (CommandRegistry::all() as $spec) {
            $label = $spec->label();
            if (Width::of($label) > CommandRegistry::MAX_MENU_LABEL_CELLS) {
                $wide[] = sprintf('/%s: %s (%d cells)', $spec->name, $label, Width::of($label));
            }
            // The palette finds a row by its label and takes the first one
            // that answers, so two rows sharing a label run the wrong command.
            if (isset($seen[$label])) {
                $shared[] = sprintf('/%s and /%s: %s', $seen[$label], $spec->name, $label);
            }
            $seen[$label] = $spec->name;
        }

        self::assertSame([], $wide, 'too wide for the menu column');
        self::assertSame([], $shared, 'two rows share one label');
    }

    public function testTheLabelsThatUsedToBeStubsSayWhatTheRowDoes(): void
    {
        $labels = [];
        foreach (CommandRegistry::all() as $spec) {
            $labels[$spec->name] = $spec->label();
        }

        self::assertSame('Reasoning effort', $labels['effort']);
        self::assertSame('Copy last reply', $labels['copy']);
        self::assertSame('Undo last turn', $labels['undo']);
        self::assertSame('Rewind to checkpoint', $labels['rewind']);
    }

    public function testARowWithItsOwnPaletteLabelIsNeverRewritten(): void
    {
        $spec = CommandSpec::new('theme', 'Switch between the built-in themes', 'View', paletteLabel: 'Switch theme');

        self::assertSame('Switch theme', $spec->label(), 'an authored label wins outright');
    }

    public function testAFileBasedRowKeepsTheNameFallback(): void
    {
        // A file command's description is the first line of the user's own
        // text; a menu row made out of it would rewrite the user's prose.
        $spec = CommandSpec::new('review', 'read the diff and complain', 'Custom', template: 'do the thing');

        self::assertTrue($spec->isFileBased());
        self::assertSame('review', $spec->label());
    }

    public function testTheFallbackTakesTheFirstClauseWhenItFits(): void
    {
        self::assertSame('Say hello', $this->row('Say hello. Then say goodbye, at length, with a great many words')->label());
        self::assertSame('Clear the transcript', $this->row('clear the transcript')->label());
        self::assertSame('Show the keys', $this->row('Show the keys (or press ?)')->label(), 'a trailing hint is not part of the name');
    }

    public function testACutFallbackEndsInAnEllipsisAtAWord(): void
    {
        self::assertSame('Import a saved PNG\'s…', $this->row("Import a saved PNG's parameters back into the form")->label());
        self::assertSame('Add, list, search…', $this->row('Add, list, search, edit, import or clear entries')->label());

        $oneWord = $this->row(str_repeat('x', 60))->label();
        self::assertStringEndsWith('x…', $oneWord);
        self::assertSame(CommandRegistry::MAX_MENU_LABEL_CELLS, Width::of($oneWord));
    }

    private function row(string $description): CommandSpec
    {
        return CommandSpec::new('row', $description, 'Session');
    }
}
