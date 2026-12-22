<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Palette;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\CommandChords;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Palette\PaletteEntry;
use SugarCraft\Code\Palette\PaletteEntryKind;
use SugarCraft\Code\Palette\PaletteHit;
use SugarCraft\Code\Palette\PaletteSearch;
use SugarCraft\Code\Palette\PaletteState;
use SugarCraft\Code\Renderer;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * Ctrl+P finds a command by any word somebody knows for it: its label, its
 * `/name`, an alias, or a word of its description. It used to look at labels
 * only, so `effort` and `budget` answered "No matches".
 */
final class PaletteSearchTest extends TestCase
{
    protected function tearDown(): void
    {
        KeyBindingRegistry::useOverrides([]);
    }

    /** @return iterable<string, array{string, string}> what is typed, and the label of the row it names */
    public static function spellings(): iterable
    {
        foreach (BuiltInCommands::all() as $command) {
            if ($command->handler === null || !$command->spec->slashVisible) {
                continue;
            }
            foreach ($command->spellings() as $spelling) {
                yield $spelling => [$spelling, $command->spec->name];
            }
        }
    }

    #[DataProvider('spellings')]
    public function testACommandsNameAndAliasesReturnItsRowFirst(string $typed, string $name): void
    {
        foreach ([$typed, '/' . $typed, strtoupper($typed)] as $query) {
            $hits = self::palette($query)->paletteHits();

            self::assertNotSame([], $hits, $query);
            self::assertSame($name, $hits[0]->entry->slashName, $query);
        }
    }

    public function testTheMatchedAliasIsTheNameShownAndHighlighted(): void
    {
        $hit = self::palette('conf')->paletteHits()[0];

        self::assertSame('View settings', $hit->entry->label);
        self::assertSame('/config', $hit->name?->haystack);
        self::assertSame([1, 2, 3, 4], $hit->name->indices(), 'the typed letters, behind the slash');
        self::assertSame([], $hit->label->indices(), 'nothing of it stands in the label');
    }

    public function testANameHitAlsoMarksTheWordInTheLabel(): void
    {
        $hit = self::palette('undo')->paletteHits()[0];

        self::assertSame([0, 1, 2, 3], $hit->label->indices());
        self::assertSame([1, 2, 3, 4], $hit->name?->indices());
    }

    public function testNamesRankAboveLabelsAndLabelsAboveDescriptions(): void
    {
        $rows = [
            self::row('Alpha', 'one', 'the deploy word is in this sentence'),
            self::row('Deploy now', 'two', ''),
            self::row('Beta', 'predeploy', ''),
            self::row('Gamma', 'deployment', ''),
            self::row('Delta', 'deploy', ''),
        ];

        self::assertSame(
            ['Delta', 'Gamma', 'Deploy now', 'Beta', 'Alpha'],
            self::labels(PaletteSearch::hits('deploy', $rows)),
            'exact name, start of a name, label, inside a name, description',
        );
    }

    public function testADescriptionMatchesByWholeTypedWordsOnly(): void
    {
        $rows = [self::row('Alpha', 'one', 'Set a spending limit for the session')];

        self::assertSame(['Alpha'], self::labels(PaletteSearch::hits('session limit', $rows)));
        self::assertSame([], PaletteSearch::hits('sspdg', $rows), 'letters scattered over a sentence are no match');
        self::assertSame([], PaletteSearch::hits('fo', $rows), 'two letters are in nearly every sentence');
    }

    public function testAWordOfTheDescriptionFindsTheCommand(): void
    {
        self::assertContains('Spend and budget', self::palette('budget')->paletteMatches());
        self::assertContains('Copy last reply', self::palette('clipboard')->paletteMatches());
        self::assertContains('Switch session', self::palette('resume')->paletteMatches());
    }

    public function testArgumentSyntaxDoesNotMatchScatteredLetters(): void
    {
        foreach (self::palette('undo')->paletteMatches() as $label) {
            self::assertStringStartsNotWith('/websearch', $label);
        }
        self::assertSame('/websearch', substr(self::palette('safesearch')->paletteMatches()[0], 0, 10));
    }

    public function testASlashAloneListsTheTypeableCommands(): void
    {
        $hits = self::palette('/')->paletteHits();

        self::assertNotSame([], $hits);
        foreach ($hits as $hit) {
            self::assertNotNull($hit->entry->slashName, $hit->entry->label);
        }
    }

    public function testARowPaintsItsNameAndItsKeyOnTheRight(): void
    {
        $line = self::line(self::palette('switch session'), 'Switch session');

        self::assertMatchesRegularExpression('~Switch session +/sessions  Ctrl\+R~', $line);
    }

    public function testTheKeyIsTheOneTheKeyTableBindsNow(): void
    {
        KeyBindingRegistry::useOverrides(['chat.session-picker' => 'Ctrl+T']);
        self::assertStringContainsString('/sessions  Ctrl+T', self::line(self::palette('switch session'), 'Switch session'));

        KeyBindingRegistry::useOverrides(['chat.session-picker' => null]);
        self::assertStringNotContainsString('Ctrl+', self::line(self::palette('switch session'), 'Switch session'));
    }

    public function testEveryNamedKeyBelongsToALiveBindingAndACommand(): void
    {
        $names = array_map(static fn($command): string => $command->name(), BuiltInCommands::all());
        foreach (CommandChords::twins() as $name => $id) {
            self::assertContains($name, $names);
            self::assertTrue(KeyBindingRegistry::byId($id)?->isLive(), $id);
        }
    }

    /** @return iterable<string, array{int, int}> */
    public static function sizes(): iterable
    {
        yield '40x12' => [40, 12];
        yield '60x20' => [60, 20];
        yield '80x24' => [80, 24];
        yield '160x50' => [160, 50];
    }

    #[DataProvider('sizes')]
    public function testEveryRowStaysOneLineInsideTheBox(int $cols, int $rows): void
    {
        foreach (['', '/', 'config', 'safesearch'] as $query) {
            $frame = explode("\n", rtrim(Ansi::strip(Renderer::render(self::palette($query)->withSize($cols, $rows))), "\n"));

            self::assertLessThanOrEqual($rows, \count($frame), "'{$query}'");
            foreach ($frame as $line) {
                self::assertLessThanOrEqual($cols, Width::of($line), "'{$query}': {$line}");
            }
            self::assertStringContainsString('▸ ', implode("\n", $frame), "'{$query}' shows its selected row");
        }
    }

    public function testANarrowBoxKeepsTheNameThatMatchedAndCutsTheRest(): void
    {
        $line = self::line(self::palette('detach')->withSize(34, 20), '▸');
        self::assertStringContainsString('Detach foreground runs', $line, 'the label comes first when nothing matched beside it');

        $rows = [self::row(str_repeat('Long label ', 6), 'zebra', '')];
        $painted = \SugarCraft\Code\Tui\PaletteRows::window(PaletteSearch::hits('zeb', $rows), 0, false, 5)
            ->paint(0, 30, \SugarCraft\Code\Theme::byName('dark'));
        $plain = Ansi::strip($painted['lines'][0]);
        self::assertStringEndsWith('  /zebra', $plain, 'the match explains why the row is there');
        self::assertStringContainsString('…', $plain);
        self::assertSame(30, Width::of($plain));
    }

    public function testAListThatDoesNotFitCountsWhatItHides(): void
    {
        $chat = self::palette('')->withSize(100, 24);
        $total = \count($chat->paletteHits());
        $frame = Ansi::strip(Renderer::render($chat));

        self::assertMatchesRegularExpression('/\(↓ (\d+) more\)/u', $frame);
        preg_match('/\(↓ (\d+) more\)/u', $frame, $more);
        $shown = preg_match_all('~│  (?:▸|●| ) (?! )\S~u', $frame);
        self::assertGreaterThan(0, $shown);
        self::assertLessThan($total, (int) $more[1]);

        $last = self::palette('', $total - 1)->withSize(100, 24);
        self::assertMatchesRegularExpression('/\(↑ \d+ more\)/u', Ansi::strip(Renderer::render($last)));
    }

    public function testTheBoxNamesItsKeysAndDropsThemOnAShortScreen(): void
    {
        self::assertStringContainsString('^U clear', Ansi::strip(Renderer::render(self::palette('')->withSize(100, 24))));
        self::assertStringNotContainsString('^U clear', Ansi::strip(Renderer::render(self::palette('')->withSize(100, 12))));
    }

    public function testCtrlUClearsTheQueryInsteadOfTypingALetter(): void
    {
        [$cleared] = self::palette('effort')->update(new KeyMsg(KeyType::Char, 'u', ctrl: true));

        self::assertSame('', $cleared->palette()?->query);
        self::assertSame(0, $cleared->palette()->queryCursor);
    }

    public function testRowsThatDifferOnlyInDescriptionAreNotAnsweredFromTheMemo(): void
    {
        self::assertSame([], PaletteSearch::hits('needle', [self::row('Alpha', 'one', 'nothing here')]));
        self::assertSame(['Alpha'], self::labels(PaletteSearch::hits('needle', [self::row('Alpha', 'one', 'a needle')])));
    }

    private static function palette(string $query, int $selected = 0): Chat
    {
        return new Chat(palette: new PaletteState('root', $query, $selected, mb_strlen($query)));
    }

    /** The painted line holding $needle, its box padding trimmed. */
    private static function line(Chat $chat, string $needle): string
    {
        foreach (explode("\n", Ansi::strip(Renderer::render($chat))) as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        self::fail("no line shows {$needle}");
    }

    private static function row(string $label, string $name, string $description): PaletteEntry
    {
        return new PaletteEntry(
            PaletteEntryKind::Action,
            $label,
            'Test',
            slashName: $name,
            names: [$name],
            description: $description,
        );
    }

    /**
     * @param list<PaletteHit> $hits
     * @return list<string>
     */
    private static function labels(array $hits): array
    {
        return array_map(static fn(PaletteHit $hit): string => $hit->entry->label, $hits);
    }
}
