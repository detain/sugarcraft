<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Palette;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Commands\McpPromptCommands;
use SugarCraft\Code\Palette\PaletteAction;
use SugarCraft\Code\Palette\PaletteCatalog;
use SugarCraft\Code\Palette\PaletteEntry;
use SugarCraft\Code\Palette\PaletteEntryKind;

/**
 * Regression pins for the C-EXT-5 core: the palette row list becomes the
 * slash-command superset while the action segment stays byte-identical.
 */
final class PaletteCatalogTest extends TestCase
{
    public function testActionRowsKeepOrderAndLabelsOfTheRegistry(): void
    {
        $rows = PaletteCatalog::rows([]);
        $actions = PaletteAction::all();

        self::assertNotSame([], $actions, 'the registry must declare palette actions');
        self::assertCount(count($actions), $rows);
        foreach ($actions as $index => $action) {
            $row = $rows[$index];
            self::assertSame(PaletteEntryKind::Action, $row->kind);
            self::assertSame($action->label(), $row->label);
            self::assertSame($action->category(), $row->category);
            self::assertSame($action->shortcut(), $row->shortcut);
            self::assertNull($row->badge, 'action rows never carry a provenance badge');
            self::assertNull($row->commandName, 'action rows are not command rows');
        }

        // Purity: the same input yields the same list, twice in a row.
        self::assertEquals($rows, PaletteCatalog::rows([]));
    }

    /**
     * The key table holds some 200 translated rows, so building it for each
     * command made every key press in the palette cost commands times rows.
     * The table's source is changed behind its back here: rows that still show
     * the old chord were made without one more build, however many they are.
     */
    public function testTheRowsAreMadeWithoutBuildingTheKeyTablePerCommand(): void
    {
        $chords = static fn(): array => array_map(static fn(PaletteEntry $row): ?string => $row->shortcut, PaletteCatalog::rows(CommandRegistry::slashCommands()));
        KeyBindingRegistry::useOverrides(['chat.session-picker' => 'Ctrl+Y']);
        $overrides = new \ReflectionProperty(KeyBindingRegistry::class, 'overrides');
        try {
            $first = $chords();
            self::assertContains('Ctrl+Y', $first, 'the first call reads the live table');

            $overrides->setValue(null, ['chat.session-picker' => 'Ctrl+Z']);
            self::assertSame($first, $chords(), 'the second builds nothing');

            KeyBindingRegistry::useOverrides(['chat.session-picker' => null]);
            self::assertNotContains('Ctrl+Y', $chords(), 'and a new key map is read at once');
        } finally {
            KeyBindingRegistry::useOverrides([]);
        }
    }

    public function testSurvivorBuiltInGetsPrefillRow(): void
    {
        $specs = CommandRegistry::slashCommands();
        $commit = null;
        foreach ($specs as $spec) {
            if ($spec->name === 'commit') {
                $commit = $spec;
            }
        }
        self::assertInstanceOf(CommandSpec::class, $commit, 'commit is a slash-only survivor');
        self::assertNull($commit->paletteAction, 'commit has no palette action to ride');

        $entry = self::prefillByName(PaletteCatalog::rows($specs), 'commit');
        self::assertInstanceOf(PaletteEntry::class, $entry);
        self::assertSame(PaletteEntryKind::Prefill, $entry->kind);
        self::assertStringStartsWith('/commit', $entry->label);
        self::assertNull($entry->badge, 'a built-in survivor carries no tier badge');
        self::assertSame($commit->category, $entry->category);
        self::assertSame($commit->shortcut, $entry->shortcut);
    }

    /**
     * CC-UXD-04 (reviews-1103): every row whose bare form MEANS something is an
     * ACTION row — Enter runs the real verb through the generic tail, exactly as
     * typing the spelling does. The fifteen rows this finding names (the dial
     * readers, the reports, the lists, the turn openers) each carry their spec's
     * `paletteAction:` now; their labels come from the registry row (CC-UXD-04
     * asks for no new lang keys — `derivedMenuLabel` shapes them).
     */
    public function testBareMeaningfulRowsAreActionRows(): void
    {
        $promoted = ['effort', 'fast', 'status', 'doctor', 'output-style', 'copy', 'usage',
            'insights', 'review', 'security-review', 'pr', 'shells', 'schedules', 'recap'];
        $rows = PaletteCatalog::rows(CommandRegistry::slashCommands());

        foreach ($promoted as $name) {
            $spec = null;
            foreach (CommandRegistry::slashCommands() as $candidate) {
                if ($candidate->name === $name) {
                    $spec = $candidate;
                }
            }
            self::assertNotNull($spec, '/' . $name . ' is slash-visible');
            self::assertNotNull(
                $spec->paletteAction,
                'CC-UXD-04: /' . $name . ' answers bare — its palette row must name the '
                . 'PaletteAction that dispatches it, not prefill a draft that runs nothing',
            );

            $found = null;
            foreach ($rows as $entry) {
                if ($entry->kind === PaletteEntryKind::Action && $entry->label === $spec->label()) {
                    $found = $entry;
                }
            }
            self::assertNotNull(
                $found,
                'the palette lists /' . $name . ' as an action row labelled ' . $spec->label(),
            );
            self::assertSame(
                $spec->category,
                $found->category,
                'the action row groups under the spec category',
            );
        }
    }

    /**
     * CC-UXD-04's other half: prefill rows survive ONLY where the bare spelling
     * needs an argument to mean anything — there the '/name <hint>' label IS
     * exactly what Enter drafts, so display and effect agree. Anything else
     * staying a prefill re-introduces the dead row the finding names.
     */
    public function testPrefillRowsAreExactlyTheArgumentBearers(): void
    {
        $expected = ['bg', 'btw', 'commit', 'fork', 'generate', 'loop', 'pane', 'play', 'sendto', 'websearch'];
        $names = [];
        foreach (PaletteCatalog::rows(CommandRegistry::slashCommands()) as $entry) {
            if ($entry->kind === PaletteEntryKind::Prefill) {
                $names[] = $entry->commandName;
            }
        }
        sort($names);

        self::assertSame(
            $expected,
            $names,
            'CC-UXD-04: the prefill surface is exactly the rows whose bare form only '
            . 'answers with usage (a row that runs nothing while looking like one '
            . 'that runs something is the defect this pin refuses)',
        );
    }

    public function testSpecCarryingPaletteActionIsNotPrefilled(): void
    {
        $withAction = null;
        foreach (CommandRegistry::slashCommands() as $spec) {
            if ($spec->paletteAction !== null) {
                $withAction = $spec;
            }
        }
        self::assertInstanceOf(CommandSpec::class, $withAction, 'some slash-visible spec carries a palette action');

        $rows = PaletteCatalog::rows(CommandRegistry::slashCommands());
        self::assertNull(self::prefillByName($rows, $withAction->name), 'its command form must not be prefilled');

        $matches = array_values(array_filter(
            $rows,
            static fn(PaletteEntry $row): bool => $row->label === $withAction->label(),
        ));
        self::assertCount(1, $matches, 'the command appears exactly once, as its action row');
        self::assertSame(PaletteEntryKind::Action, $matches[0]->kind);
    }

    public function testFileCommandCarriesItsTierBadge(): void
    {
        $spec = CommandSpec::new(
            name: 'cext5a-file-cmd',
            description: 'Deploys the stack.',
            category: 'Custom',
            argumentHint: '<env>',
            template: 'body text',
            tier: 'user',
        );

        $entry = self::prefillByName(PaletteCatalog::rows([$spec]), 'cext5a-file-cmd');
        self::assertInstanceOf(PaletteEntry::class, $entry);
        self::assertSame(PaletteEntryKind::Prefill, $entry->kind);
        self::assertSame('/cext5a-file-cmd <env>', $entry->label);
        self::assertSame($spec->tierBadge(), $entry->badge, 'the badge is the spec tier badge verbatim');
        self::assertSame('cext5a-file-cmd', $entry->commandName);
        self::assertNull($entry->shortcut);
    }

    public function testMcpPromptCarriesMcpBadge(): void
    {
        $spec = CommandSpec::new(
            name: 'mcp__srv__prompt',
            description: 'Server authored prompt.',
            category: 'MCP',
            template: 'prompt body',
            tier: McpPromptCommands::TIER,
        );

        $entry = self::prefillByName(PaletteCatalog::rows([$spec]), 'mcp__srv__prompt');
        self::assertInstanceOf(PaletteEntry::class, $entry);
        self::assertSame($spec->tierBadge(), $entry->badge);
        self::assertNotNull($entry->badge);
        self::assertStringContainsString('mcp', $entry->badge);
    }

    public function testLabelOmitsSpaceWhenNoHint(): void
    {
        $noHint = CommandSpec::new(
            name: 'cext5a-bare',
            description: 'Nothing to hint.',
            category: 'Custom',
        );
        $emptyHint = CommandSpec::new(
            name: 'cext5a-bare',
            description: 'Nothing to hint.',
            category: 'Custom',
            argumentHint: '',
        );

        foreach ([$noHint, $emptyHint] as $spec) {
            $entry = self::prefillByName(PaletteCatalog::rows([$spec]), 'cext5a-bare');
            self::assertInstanceOf(PaletteEntry::class, $entry);
            self::assertSame('/cext5a-bare', $entry->label);
        }
    }

    public function testHiddenAndDuplicateRows(): void
    {
        $hidden = CommandSpec::new(
            name: 'cext5a-hidden',
            description: 'Not slash visible.',
            category: 'Custom',
            slashVisible: false,
        );
        $rows = PaletteCatalog::rows([$hidden]);
        self::assertNull(self::prefillByName($rows, 'cext5a-hidden'), 'hidden specs never reach the palette');

        $first = CommandSpec::new(
            name: 'cext5a-dupe',
            description: 'First wins.',
            category: 'Custom',
            tier: 'user',
        );
        $second = CommandSpec::new(
            name: 'cext5a-dupe',
            description: 'Second loses.',
            category: 'Custom',
            tier: 'project',
        );
        $rows = PaletteCatalog::rows([$first, $second]);
        $matches = array_values(array_filter(
            $rows,
            static fn(PaletteEntry $row): bool => $row->label === '/cext5a-dupe',
        ));
        self::assertCount(1, $matches, 'a repeated label dedupes to one row');
        self::assertSame($first->tierBadge(), $matches[0]->badge, 'first-seen label wins');
    }

    public function testPrefillNeverCollidesWithActionLabels(): void
    {
        $rows = PaletteCatalog::rows(CommandRegistry::slashCommands());

        $labels = [];
        foreach ($rows as $row) {
            $labels[] = $row->label;
            if ($row->kind === PaletteEntryKind::Action) {
                self::assertStringStartsNotWith('/', $row->label, 'action labels are bare words');
            } else {
                self::assertStringStartsWith('/', $row->label, 'prefill labels carry the slash prefix');
            }
        }
        self::assertCount(count($labels), array_unique($labels), 'the row list carries no duplicate labels');
        self::assertGreaterThan(count(PaletteAction::all()), count($rows), 'the superset is strictly larger than the action list');
    }

    private static function prefillByName(array $rows, string $name): ?PaletteEntry
    {
        foreach ($rows as $row) {
            if ($row->kind === PaletteEntryKind::Prefill && $row->commandName === $name) {
                return $row;
            }
        }

        return null;
    }
}
