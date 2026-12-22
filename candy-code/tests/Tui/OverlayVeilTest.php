<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Trust\TrustTarget;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tui\DiffReview\DiffReview;
use SugarCraft\Code\Tui\FirstRunWizard\FirstRunWizard;
use SugarCraft\Code\Tui\HistorySearch;
use SugarCraft\Code\Tui\MediaForm\MediaForm;
use SugarCraft\Code\Tui\OverlayVeil;
use SugarCraft\Code\Tui\Renderer;
use SugarCraft\Code\Tui\TrustDialog;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Overlay\Position;
use SugarCraft\Style\Style;

/**
 * Every dialog over a transcript that fills the pane: nothing of the
 * transcript may be visible inside the dialog, and the dimming around it is
 * written in colors the terminal has.
 */
final class OverlayVeilTest extends TestCase
{
    use HomeSandboxTrait;

    /** The transcript's only character; no dialog paints it. */
    private const FILL = '#';

    private string $homeSandbox = '';

    private ?ColorProfile $profile = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->homeSandbox = $this->useHomeSandbox(sys_get_temp_dir() . '/overlay_veil_home_' . uniqid('', true));
        $this->profile = Style::defaultProfile();
        Renderer::resetSizeCache();
    }

    protected function tearDown(): void
    {
        Style::setDefaultProfile($this->profile);
        Renderer::resetSizeCache();
        $this->restoreHomeSandbox();
        @rmdir($this->homeSandbox);
        parent::tearDown();
    }

    private function app(int $cols, int $rows): App
    {
        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('TestProvider');
        $fill = str_repeat(str_repeat(self::FILL, 600) . "\n\n", 30);

        return App::new($provider, 'test-model')
            ->withChat((new Chat(history: [Message::user('q'), Message::assistant($fill)]))->withSize($cols, $rows));
    }

    private static function ctrl(App $app, string $key): App
    {
        $chat = $app->chat;
        \assert($chat !== null);
        [$next] = $chat->update(new KeyMsg(KeyType::Char, $key, ctrl: true));
        \assert($next instanceof Chat);

        return $app->withChat($next);
    }

    private static function open(App $app, string $dialog): App
    {
        return match ($dialog) {
            'history search' => self::ctrl($app, 'g'),
            'command palette' => self::ctrl($app, 'p'),
            'rewind picker' => $app->openMessagePicker(['short', "two\nlines"]),
            'wizard' => $app->withFirstRunWizard(FirstRunWizard::open(['openai', 'anthropic'], '')),
            'trust dialog' => $app->withTrustDialog(TrustDialog::new('/x', [TrustTarget::Hooks])),
            'media form' => $app->withMediaForm(MediaForm::open()),
        };
    }

    /** @return iterable<string, array{string, string, int, int}> */
    public static function framedDialogs(): iterable
    {
        $titles = [
            'history search' => 'History search',
            'command palette' => 'command palette',
            'rewind picker' => 'Rewind to a message',
            'wizard' => '──────────╮',
            'trust dialog' => 'Trust this project?',
            'media form' => 'Generate image',
        ];
        foreach ($titles as $dialog => $title) {
            foreach ([[80, 24], [120, 40]] as [$cols, $rows]) {
                yield "$dialog at {$cols}x{$rows}" => [$dialog, $title, $cols, $rows];
            }
        }
    }

    /** @return list<string> one entry per display cell; a wide character's second cell is '' */
    private static function cells(string $row): array
    {
        $cells = [];
        foreach (preg_split('/(?<!^)(?!$)(?=\X)/u', $row) ?: [] as $cluster) {
            array_push($cells, $cluster, ...array_fill(0, max(0, Width::string($cluster) - 1), ''));
        }

        return $cells;
    }

    #[DataProvider('framedDialogs')]
    public function testNoTranscriptTextIsVisibleInsideADialog(string $dialog, string $title, int $cols, int $rows): void
    {
        Renderer::setSize($cols, $rows);
        $frame = Ansi::strip(Renderer::render(self::open($this->app($cols, $rows), $dialog), $cols, $rows));
        self::assertGreaterThan(40, substr_count($frame, self::FILL), 'fixture: the transcript shows around the dialog');

        $lines = explode("\n", $frame);
        $top = null;
        foreach ($lines as $i => $line) {
            // The wizard has no title: its top border is the first plain one
            // that is not a pane's.
            if (str_contains($line, $title) && !str_contains($line, 'files') && !str_contains($line, 'chat')) {
                $top = $i;
                break;
            }
        }
        self::assertNotNull($top, "$dialog is on screen:\n$frame");

        $cells = self::cells($lines[$top]);
        $lefts = array_keys($cells, '╭', true);
        $rights = array_keys($cells, '╮', true);
        $left = end($lefts);
        $right = end($rights);
        self::assertIsInt($left);
        self::assertIsInt($right);

        for ($i = $top, $closed = false; $i < \count($lines) && !$closed; $i++) {
            $row = \array_slice(self::cells($lines[$i]), $left, $right - $left + 1);
            self::assertCount($right - $left + 1, $row);
            self::assertNotContains(self::FILL, $row, "$dialog, row $i:\n$frame");
            self::assertContains($row[0], ['╭', '│', '╰'], "$dialog has an unbroken left edge:\n$frame");
            self::assertContains(end($row), ['╮', '│', '╯'], "$dialog has an unbroken right edge:\n$frame");
            $closed = $row[0] === '╰';
        }
        self::assertTrue($closed, "$dialog closes its frame:\n$frame");
    }

    /** The review has no frame of its own; it covers the full width instead. */
    public function testNoTranscriptTextIsVisibleBesideTheDiffReview(): void
    {
        Renderer::setSize(100, 30);
        $app = $this->app(100, 30)->openDiffReview(DiffReview::open([[
            'status' => 'M', 'path' => 'file.txt', 'added' => 1, 'removed' => 1,
            'patch' => "@@ -1 +1 @@\n-gone\n+here",
        ]], 1, 2, false, 0));
        $lines = explode("\n", Ansi::strip(Renderer::render($app, 100, 30)));

        $inside = array_values(array_filter($lines, static fn (string $l): bool => preg_match('/file\.txt|gone|here|Esc/', $l) === 1));
        self::assertNotSame([], $inside);
        foreach ($inside as $line) {
            self::assertStringNotContainsString(self::FILL, $line);
        }
    }

    public function testALineBreakInAPromptIsShownAsASpace(): void
    {
        $search = HistorySearch::open(["first line\nsecond\tline"], '', 0);

        self::assertStringContainsString('first line second line', Ansi::strip($search->render(40, 12, \SugarCraft\Code\Theme::dark())));
    }

    /** Rows of unequal length are what let the screen behind show through beside the short ones. */
    public function testADialogWithRaggedRowsIsASolidBlock(): void
    {
        $veil = OverlayVeil::dialog();
        self::assertTrue($veil->opaqueForeground());

        $screen = implode("\n", array_fill(0, 5, str_repeat(self::FILL, 12)));
        self::assertSame(
            ['############', '##wide row##', '##ab      ##', '##日本    ##', '############'],
            explode("\n", Ansi::strip($veil->composite("wide row\nab\n日本", $screen, Position::CENTER, Position::CENTER))),
        );
    }

    /** @return iterable<string, array{?ColorProfile, string}> */
    public static function pens(): iterable
    {
        yield 'not negotiated' => [null, "\x1b[38;2;128;128;128m"];
        yield 'true color' => [ColorProfile::TrueColor, "\x1b[38;2;128;128;128m"];
        yield '256 colors' => [ColorProfile::Ansi256, "\x1b[38;5;244m"];
        yield '16 colors' => [ColorProfile::Ansi, "\x1b[90m"];
        yield 'NO_COLOR' => [ColorProfile::Ascii, ''];
        yield 'not a terminal' => [ColorProfile::NoTty, ''];
    }

    #[DataProvider('pens')]
    public function testTheDimmingFollowsTheNegotiatedProfile(?ColorProfile $profile, string $pen): void
    {
        Style::setDefaultProfile($profile);
        $dim = static fn (string $text): string => $pen === '' ? $text : "{$pen}{$text}\x1b[39m";

        self::assertSame(
            $dim('above') . "\n[box]\n" . $dim('below'),
            OverlayVeil::dialog()->composite('[box]', "above\nunder\nbelow", Position::CENTER, Position::CENTER),
        );
    }

    /** The same, through the real frame: no dialog writes a color the profile does not have. */
    #[DataProvider('framedDialogs')]
    public function testADialogFrameHoldsNoColorTheTerminalLacks(string $dialog, string $title, int $cols, int $rows): void
    {
        Renderer::setSize($cols, $rows);
        Style::setDefaultProfile(ColorProfile::Ansi);
        $frame = Renderer::render(self::open($this->app($cols, $rows), $dialog), $cols, $rows);
        self::assertStringNotContainsString("\x1b[38;2;128;128;128m", $frame);
        self::assertStringContainsString("\x1b[90m", $frame);

        Style::setDefaultProfile(ColorProfile::Ascii);
        $frame = Renderer::render(self::open($this->app($cols, $rows), $dialog), $cols, $rows);
        self::assertStringNotContainsString("\x1b[38;", $frame);
        self::assertStringNotContainsString("\x1b[39m", $frame);
        self::assertStringNotContainsString("\x1b[90m", $frame);
    }

    /** A dialog that builds its own Veil loses the solid block and the profile again. */
    public function testEveryDialogGoesThroughTheSharedVeil(): void
    {
        $own = [];
        $src = \dirname(__DIR__, 2) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'Veil::new()')) {
                $own[] = substr($file->getPathname(), \strlen($src) + 1);
            }
        }

        self::assertSame(['Tui/OverlayVeil.php'], $own);
    }
}
