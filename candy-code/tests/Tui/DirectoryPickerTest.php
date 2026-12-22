<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPickerAction;

/**
 * The `/new` folder picker: browsing (up/down, into, parent, hidden, typed
 * and pasted paths), the same-root vs other-root decision, and a frame that
 * never paints a line wider than the terminal.
 */
final class DirectoryPickerTest extends TestCase
{
    private string $dir = '';

    private string $root = '';

    protected function setUp(): void
    {
        $this->dir = (string) \realpath(\sys_get_temp_dir()) . '/crush-dirpicker-' . \bin2hex(\random_bytes(6));
        $this->root = $this->dir . '/project';
        foreach (['alpha/inner', 'beta/.git', '.hidden', 'locked', \str_repeat('very-long-directory-name-', 6)] as $sub) {
            \mkdir($this->root . '/' . $sub, 0o700, true);
        }
        \file_put_contents($this->root . '/file.txt', 'never listed');
    }

    protected function tearDown(): void
    {
        \chmod($this->root . '/locked', 0o700);
        ProtocolFixture::removeTree($this->dir);
    }

    /** @param list<KeyMsg|string> $keys a string is one Char rune */
    private static function press(DirectoryPicker $picker, array $keys): array
    {
        $action = null;
        foreach ($keys as $key) {
            [$picker, $action] = $picker->update(\is_string($key) ? new KeyMsg(KeyType::Char, $key) : $key);
        }

        return [$picker, $action];
    }

    /** @return list<string> */
    private static function names(DirectoryPicker $picker): array
    {
        return \array_map(static fn ($e): string => $e->name, $picker->listing()->entries);
    }

    public function testItOpensOnTheRootWithStartHereHighlighted(): void
    {
        $picker = DirectoryPicker::open($this->root);

        self::assertSame(HostFs::slashed($this->root), HostFs::slashed($picker->path()));
        self::assertSame(0, $picker->selectedIndex());
        self::assertSame(['alpha', 'beta', 'locked', \str_repeat('very-long-directory-name-', 6)], self::names($picker), 'directories only, no dot-dirs');
        self::assertStringStartsWith('▶ ', $picker->rowLabels()[0]);
        self::assertStringContainsString('[project]', $picker->rowLabels()[2], 'beta holds .git');
    }

    public function testUpDownIntoAndBackToTheParent(): void
    {
        $picker = DirectoryPicker::open($this->root);
        [$picker] = self::press($picker, [new KeyMsg(KeyType::Up)]);
        self::assertSame(0, $picker->selectedIndex(), 'clamped at the top');
        [$picker] = self::press($picker, [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Enter)]);
        self::assertSame(HostFs::slashed($this->root . '/alpha'), HostFs::slashed($picker->path()), 'Enter on a directory opens it');
        [$picker] = self::press($picker, ['j', new KeyMsg(KeyType::Right)]);
        self::assertSame(HostFs::slashed($this->root . '/alpha/inner'), HostFs::slashed($picker->path()), 'j and → work too');
        [$picker] = self::press($picker, [new KeyMsg(KeyType::Backspace)]);
        self::assertSame(HostFs::slashed($this->root . '/alpha'), HostFs::slashed($picker->path()));
        self::assertSame(1, $picker->selectedIndex(), 'the directory left is highlighted');
        [$picker] = self::press($picker, [new KeyMsg(KeyType::Left), 'h']);
        self::assertSame(HostFs::slashed($this->dir), HostFs::slashed($picker->path()), 'no browse root in the TUI: up past the project');
        [$picker] = self::press($picker, [new KeyMsg(KeyType::End)]);
        self::assertSame(\count($picker->listing()->entries), $picker->selectedIndex());
    }

    public function testHiddenToggle(): void
    {
        [$shown] = self::press(DirectoryPicker::open($this->root), ['.']);
        self::assertTrue($shown->showsHidden());
        self::assertContains('.hidden', self::names($shown));
        [$hidden] = self::press($shown, ['.']);
        self::assertNotContains('.hidden', self::names($hidden));
    }

    public function testTypingAFilterNarrowsAndEnterOpensTheMatch(): void
    {
        [$filtering] = self::press(DirectoryPicker::open($this->root), ['f', 'E', 'T']);
        self::assertSame('ET', $filtering->filter());
        self::assertSame(['beta'], self::names($filtering));
        self::assertSame(1, $filtering->selectedIndex(), 'the first match, not "start here"');
        [$width, $height] = DirectoryPicker::overlayGeometry(100, 24, Renderer::SHELL_CHROME_COLS);
        self::assertStringContainsString('Filter: ET', $filtering->render($width, $height, Theme::byName('dark')));

        [$opened, $action] = self::press($filtering, [new KeyMsg(KeyType::Enter)]);
        self::assertNull($action);
        self::assertSame(HostFs::slashed($this->root . '/beta'), HostFs::slashed($opened->path()));
        self::assertNull($opened->filter(), 'the filter was for the directory left');

        [$none, $action] = self::press($filtering, ['x', 's', '.', new KeyMsg(KeyType::Enter)]);
        self::assertNull($action, 'with nothing found Enter starts no session');
        self::assertSame('ETxs.', $none->filter(), 'letters are text while filtering');
        self::assertStringContainsString('No matches', $none->render($width, $height, Theme::byName('dark')));

        [$all, $action] = self::press($none, [new KeyMsg(KeyType::Escape)]);
        self::assertNull($action, 'Esc leaves the filter, not the picker');
        self::assertNull($all->filter());
        self::assertContains('alpha', self::names($all));
        self::assertSame(['alpha'], self::names(self::press($all, ['f'])[0]->withPaste("alph\n")));
        self::assertContains('beta', self::names(self::press($filtering, [new KeyMsg(KeyType::Backspace), new KeyMsg(KeyType::Backspace)])[0]));
    }

    public function testATypedOrPastedPath(): void
    {
        [$typing] = self::press(DirectoryPicker::open($this->root), ['/']);
        self::assertSame('', $typing->typedPath());
        [$went] = self::press($typing, ['a', 'l', 'p', 'h', 'a', new KeyMsg(KeyType::Backspace), 'a', new KeyMsg(KeyType::Enter)]);
        self::assertSame(HostFs::slashed($this->root . '/alpha'), HostFs::slashed($went->path()), 'relative to the directory on screen');
        self::assertNull($went->typedPath());

        $pasted = DirectoryPicker::open($this->root)->withPaste($this->root . "/beta\n");
        [$went] = self::press($pasted, [new KeyMsg(KeyType::Enter)]);
        self::assertSame(HostFs::slashed($this->root . '/beta'), HostFs::slashed($went->path()), 'a paste starts the path box');

        [$bad] = self::press(DirectoryPicker::open($this->root), ['/', 'n', 'o', new KeyMsg(KeyType::Enter)]);
        self::assertSame(HostFs::slashed($this->root), HostFs::slashed($bad->path()));
        self::assertStringContainsString('no directory at', (string) $bad->notice());

        [$stopped] = self::press(DirectoryPicker::open($this->root), ['/', 'x', new KeyMsg(KeyType::Escape)]);
        self::assertNull($stopped->typedPath(), 'Esc stops typing');
        self::assertSame(HostFs::slashed($this->root), HostFs::slashed($stopped->path()));
    }

    public function testAnUnreadableDirectoryIsNotEntered(): void
    {
        HostFs::requireModeBits();
        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            self::markTestSkipped('root reads every directory');
        }
        \chmod($this->root . '/locked', 0o000);
        $picker = DirectoryPicker::open($this->root);
        $at = \array_search('locked', self::names($picker), true);
        self::assertIsInt($at);

        [$picker] = self::press($picker, \array_fill(0, $at + 1, new KeyMsg(KeyType::Down)));
        [$refused] = self::press($picker, [new KeyMsg(KeyType::Enter)]);
        self::assertSame(HostFs::slashed($this->root), HostFs::slashed($refused->path()));
        self::assertStringContainsString('permission denied', (string) $refused->notice());
    }

    public function testTheCurrentRootStartsHereAndAnotherAsksFirst(): void
    {
        [, $here] = self::press(DirectoryPicker::open($this->root), [new KeyMsg(KeyType::Enter)]);
        self::assertSame(DirectoryPickerAction::HERE, $here?->kind);
        self::assertSame(HostFs::slashed($this->root), HostFs::slashed($here?->path));

        [$inAlpha] = self::press(DirectoryPicker::open($this->root), [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Enter)]);
        [$asking, $none] = self::press($inAlpha, ['s']);
        self::assertNull($none);
        self::assertSame(HostFs::slashed($this->root . '/alpha'), HostFs::slashed($asking->confirming()));
        [$back] = self::press($asking, [new KeyMsg(KeyType::Escape)]);
        self::assertNull($back->confirming(), 'Esc in the question stays in the picker');
        [, $relaunch] = self::press($asking, ['y']);
        self::assertSame(DirectoryPickerAction::RELAUNCH, $relaunch?->kind);
        self::assertSame(HostFs::slashed($this->root . '/alpha'), HostFs::slashed($relaunch?->path));

        [, $cancel] = self::press(DirectoryPicker::open($this->root), [new KeyMsg(KeyType::Escape)]);
        self::assertSame(DirectoryPickerAction::CANCEL, $cancel?->kind);

        [$typed, $direct] = DirectoryPicker::open($this->root)->chooseTyped('.');
        self::assertSame(DirectoryPickerAction::HERE, $direct?->kind, '`/new .` is this root');
        [$typedOther] = DirectoryPicker::open($this->root)->chooseTyped('beta');
        self::assertSame(HostFs::slashed($this->root . '/beta'), HostFs::slashed($typedOther->confirming()));
        self::assertNull($typed->confirming());
    }

    /** @return array<string, array{int}> */
    public static function widths(): array
    {
        return ['40 cols' => [40], '80 cols' => [80], '120 cols' => [120]];
    }

    public function testOneBorderFramesTheWholePicker(): void
    {
        $picker = DirectoryPicker::open($this->root);
        $states = [
            'browsing' => [$picker, \basename($this->root)],
            'typing' => [self::press($picker, ['/', 'x'])[0], 'Path: '],
            'asking' => [self::press($picker, [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Enter), 's'])[0], '(y/n)'],
        ];
        foreach ($states as $label => [$state, $expected]) {
            $lines = \explode("\n", (string) \preg_replace('/\e\[[0-9;]*m/', '', $state->render(70, 20, Theme::byName('dark'))));

            self::assertStringStartsWith('╭ New session', $lines[0], "{$label}: the title is in the border");
            self::assertStringStartsWith('╰', $lines[\count($lines) - 1], $label);
            foreach (\array_slice($lines, 1, -1) as $line) {
                self::assertMatchesRegularExpression('/^│.*│$/u', $line, "{$label}: nothing stands outside the border");
            }
            self::assertStringContainsString($expected, \implode("\n", $lines), $label);
            self::assertLessThanOrEqual(20, \count($lines), $label);
        }
    }

    /** @dataProvider widths */
    public function testNoPaintedLineIsWiderThanTheTerminal(int $cols): void
    {
        $picker = DirectoryPicker::open($this->root);
        foreach ([$picker, self::press($picker, ['/', ...\mb_str_split(\str_repeat('x', 200))])[0], self::press($picker, ['f', ...\mb_str_split(\str_repeat('x', 200))])[0], self::press($picker, [new KeyMsg(KeyType::Down), new KeyMsg(KeyType::Enter), 's'])[0]] as $state) {
            [$width, $height] = DirectoryPicker::overlayGeometry($cols, 24, Renderer::SHELL_CHROME_COLS);
            foreach (\explode("\n", $state->render($width, $height, Theme::byName('dark'))) as $line) {
                self::assertLessThanOrEqual($cols - Renderer::SHELL_CHROME_COLS + 2, Width::string((string) \preg_replace('/\e\[[0-9;]*m/', '', $line)), $line);
            }
        }

        $chat = (new Chat(history: [], inputBuf: '/new', backend: new EchoBackend(), projectRoot: $this->root))->withSize($cols, 24);
        [$open] = $chat->update(new KeyMsg(KeyType::Enter));
        self::assertNotNull($open->dirPicker());
        $frame = Renderer::render($open);
        self::assertStringContainsString('Start session here', (string) \preg_replace('/\e\[[0-9;]*m/', '', $frame));
        foreach (\explode("\n", $frame) as $line) {
            self::assertLessThanOrEqual($cols, Width::string((string) \preg_replace('/\e\[[0-9;]*m/', '', $line)), 'frame line wider than the terminal');
        }
    }

    /**
     * m18 fold (cc-fix-1111): fit()'s cut is the canonical Width cluster
     * slice, so a grapheme straddling the budget is dropped WHOLE. The
     * replaced per-codepoint loop kept a lone regional indicator — half a
     * flag — dangling before the ellipsis, and re-measured a row wider than
     * its budget in that shape.
     */
    public function testFitDropsAWideClusterStraddlingTheBudgetWhole(): void
    {
        $fit = new \ReflectionMethod(DirectoryPicker::class, 'fit');
        $fit->setAccessible(true);

        $row = (string) $fit->invoke(null, "\u{1F1FA}\u{1F1F8} US", 2);

        self::assertSame('… ', $row, 'the flag pair is one cluster: dropped whole, ellipsis then pad fill exactly 2 cells');
        self::assertSame(2, Width::string($row), 'a fitted row never exceeds its cell budget');
    }

    /**
     * m18 fold: fitLeft()'s tail is Width::dropAnsi and starts on a clean
     * cluster boundary. The replaced codepoint walk from the right could
     * lead the tail with an orphaned U+FE0F once its emoji base fell out of
     * the budget.
     */
    public function testFitLeftKeepsATailStartingOnACleanClusterBoundary(): void
    {
        $fitLeft = new \ReflectionMethod(DirectoryPicker::class, 'fitLeft');
        $fitLeft->setAccessible(true);

        $tail = (string) $fitLeft->invoke(null, "a\u{2764}\u{FE0F}b\u{2764}c", 4);

        self::assertSame("…b\u{2764}c", $tail, 'the heart+VS16 cluster is dropped whole: no orphan selector right after the ellipsis');
        self::assertLessThanOrEqual(4, Width::string($tail));
    }

    /** S-U03: a hostile directory name is flattened by the house sanitizer, not just C0-stripped. */
    public function testHostileDirectoryNamesAreSanitizedInRows(): void
    {
        \mkdir($this->root . "/ev\u{85}il\u{9b}31m\u{e000}x", 0o700, true);
        // NTFS refuses a control character (0x01-0x1F) in a name, so the tab
        // leg runs where the filesystem can hold one; the C1 and PUA leg above
        // runs everywhere.
        $tab = \DIRECTORY_SEPARATOR !== '\\';
        if ($tab) {
            \mkdir($this->root . "/tab\there", 0o700, true);
        }
        $picker = DirectoryPicker::open($this->root);

        $rows = \implode("\n", $picker->rowLabels());
        self::assertStringContainsString('  evil31mx/', $rows);
        if ($tab) {
            self::assertStringContainsString('  tab here/', $rows);
        }
        self::assertDoesNotMatchRegularExpression('/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]|\xee\x80\x80/', $rows);
        $frame = (string) \preg_replace('/\x1b\[[0-9;]*m/', '', $picker->render(80, 20, Theme::byName('dark')));
        self::assertDoesNotMatchRegularExpression('/[\x00-\x09\x0b-\x1f\x7f]|\xc2[\x80-\x9f]|\xee\x80\x80/', $frame);
    }
}
