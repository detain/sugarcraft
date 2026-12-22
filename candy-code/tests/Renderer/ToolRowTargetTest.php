<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Tui\DisplayPath;
use SugarCraft\Code\Tui\ToolRowTarget;
use SugarCraft\Core\Util\Width;

/**
 * #4: a tool row says what ran. With no model `description` the row shows the
 * literal target (`$ ls -la` for a shell); a Bash row carries its exit code and
 * wall time; the model's own description still wins when it sent one.
 */
final class ToolRowTargetTest extends TestCase
{
    public function testTheTargetIsTheCommandForBashAndThePathOrPatternForFileTools(): void
    {
        self::assertSame('$ ls -la', ToolRowTarget::of('Bash', ['command' => 'ls -la']));
        self::assertSame('src/a.php', ToolRowTarget::of('Read', ['file_path' => 'src/a.php']));
        self::assertSame('src/a.php', ToolRowTarget::of('Edit', ['file_path' => 'src/a.php']));
        self::assertSame('TODO', ToolRowTarget::of('Grep', ['pattern' => 'TODO']));
        self::assertSame('*.php', ToolRowTarget::of('Glob', ['pattern' => '*.php']));
    }

    public function testAPathIsShownRelativeToTheProjectAndHomeAsATilde(): void
    {
        $paths = DisplayPath::new('/home/joe/proj', '/home/joe');
        $of = static fn (string $path): ?string => ToolRowTarget::of('Read', ['file_path' => $path], $paths);

        self::assertSame('src/a.php', $of('/home/joe/proj/src/a.php'));
        self::assertSame('src/a.php', $of('src/a.php'));
        self::assertSame('~/notes.md', $of('/home/joe/notes.md'));
        self::assertSame('~/project-two/a.php', $of('/home/joe/project-two/a.php'), 'a sibling that shares the prefix is not inside');
        self::assertSame('/etc/hosts', $of('/etc/hosts'));
        self::assertSame('.', ToolRowTarget::of('Ls', ['path' => '/home/joe/proj'], $paths));
        self::assertSame('~', ToolRowTarget::of('Ls', ['path' => '/home/joe/'], $paths));
        self::assertSame('/a/b', ToolRowTarget::of('Read', ['file_path' => '/a/b'], DisplayPath::new('/', '')), 'the file system root shortens nothing');
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function narrowPaths(): iterable
    {
        yield 'fits' => ['src/Tui/ToolsPane.php', 21, 'src/Tui/ToolsPane.php'];
        yield 'the directory gives way' => ['src/Tui/Components/ToolsPane.php', 22, 'src/Tui…/ToolsPane.php'];
        yield 'only the name is left' => ['src/Tui/Components/ToolsPane.php', 15, '…/ToolsPane.php'];
        yield 'the name is cut in its middle' => ['src/Tui/Components/ToolsPane.php', 9, '…Too….php'];
        yield 'a dropped directory leaves its mark' => ['src/Tui/ToolsPane.php', 14, '…ToolsPane.php'];
        yield 'even when the name alone fits' => ['src/Tui/ToolsPane.php', 13, '…Tools…ne.php'];
        yield 'outside, no directory left' => ['/etc/other/composer.json', 16, '/…/composer.json'];
        yield 'outside, the name alone would fit' => ['/etc/other/composer.json', 13, '/…compo….json'];
        yield 'home, the name alone would fit' => ['~/.candy-code/settings.json', 14, '~/…setti….json'];
        yield 'home itself' => ['~/settings.json', 13, '~/setti….json'];
        yield 'above the project' => ['../x/composer.json', 17, '../…composer.json'];
        yield 'one cell' => ['/etc/hosts', 1, '/'];
        yield 'a bare name' => ['ToolsPane.php', 9, 'Tool….php'];
        yield 'wide characters' => ['src/日本語/挨拶.php', 12, 'sr…/挨拶.php'];
        yield 'a directory' => ['src/Tui/Components/', 14, 's…/Components/'];
        yield 'no room' => ['src/a.php', 0, ''];
    }

    #[DataProvider('narrowPaths')]
    public function testANarrowRowCutsThePathBeforeTheFileName(string $path, int $cells, string $expected): void
    {
        self::assertSame($expected, DisplayPath::fit($path, $cells));
        self::assertLessThanOrEqual($cells, Width::of($expected));
    }

    /** A bare name is how a file in the project's root is shown, so only that file may be shown as one. */
    public function testNoWidthShowsAFileElsewhereAsTheProjectsOwn(): void
    {
        for ($cells = 1; $cells <= 30; $cells++) {
            $own = [DisplayPath::fit('composer.json', $cells), DisplayPath::fit('sub/composer.json', $cells)];
            foreach (['/etc/other/composer.json', '~/.config/composer.json', '~/composer.json', '../x/composer.json'] as $elsewhere) {
                $shown = DisplayPath::fit($elsewhere, $cells);
                self::assertNotContains($shown, $own, "{$elsewhere} at {$cells}");
                self::assertLessThanOrEqual($cells, Width::of($shown));
            }
        }
    }

    public function testATranscriptRowKeepsTheFileNameAtFiftyColumns(): void
    {
        $deep = '/srv/' . str_repeat('directory/', 12) . 'hello.php';
        $read = new ToolResult('Read', 'contents', id: 'c_read', arguments: ['file_path' => $deep]);
        $running = Message::toolRunning(new \SugarCraft\Code\ToolCall('Read', ['file_path' => $deep], 'c_run'));

        foreach ([Message::assistant('')->withToolResults([$read]), $running] as $message) {
            $plain = $this->plain(Renderer::render(new Chat(history: [$message], rows: 40, cols: 50)));

            self::assertStringContainsString('…/hello.php', $plain);
        }
    }

    public function testATranscriptRowNamesAProjectFileRelativeToTheSessionRoot(): void
    {
        $root = '/srv/' . str_repeat('directory/', 3) . 'proj';
        $read = new ToolResult('Read', 'contents', id: 'c_read', arguments: ['file_path' => $root . '/src/hello.php']);
        $chat = new Chat(history: [Message::assistant('')->withToolResults([$read])], rows: 40, cols: 100, projectRoot: $root);

        self::assertStringContainsString('— src/hello.php', $this->plain(Renderer::render($chat)));

        // The same message under another root is another row: the kept block
        // must not answer for it.
        $other = new Chat(history: $chat->history, rows: 40, cols: 100, projectRoot: $root . '/src');
        self::assertStringContainsString('— hello.php', $this->plain(Renderer::render($other)));
    }

    public function testAToolItDoesNotKnowOrAnEmptyArgumentHasNoTarget(): void
    {
        self::assertNull(ToolRowTarget::of('Todo', ['todos' => []]));
        self::assertNull(ToolRowTarget::of('Bash', ['command' => '   ']));
        self::assertNull(ToolRowTarget::of('Bash', []));
    }

    public function testABashRowWithNoDescriptionShowsTheLiteralCommand(): void
    {
        $plain = $this->plain($this->frame(self::bash(arguments: ['command' => 'ls -la'], exitCode: 0)));

        self::assertStringContainsString('$ ls -la', $plain);
        self::assertStringNotContainsString('bash(command:', $plain, 'the mechanical dump is only the fallback');
    }

    public function testAModelDescriptionStillWinsOverTheLiteralCommand(): void
    {
        $result = self::bash(
            arguments: ['command' => 'ls -la', 'description' => 'List files here'],
            exitCode: 0,
        )->withDescription('List files here');

        $plain = $this->plain($this->frame(Message::assistant('')->withToolResults([$result])));

        self::assertStringContainsString('List files here', $plain);
        self::assertStringNotContainsString('$ ls -la', $plain);
    }

    public function testABashRowShowsItsExitCodeAndDuration(): void
    {
        $plain = $this->plain($this->frame(self::bash(arguments: ['command' => 'false'], exitCode: 3, durationMs: 1234)));

        self::assertStringContainsString(Lang::t('tui.tool.exit_code', ['code' => 3]), $plain);
        self::assertStringContainsString('1.2s', $plain);
    }

    public function testASubSecondDurationIsShownInMilliseconds(): void
    {
        $plain = $this->plain($this->frame(self::bash(arguments: ['command' => 'true'], exitCode: 0, durationMs: 42)));

        self::assertStringContainsString('42ms', $plain);
    }

    public function testANonShellRowCarriesNoExitSegment(): void
    {
        $read = new ToolResult('Read', 'contents', id: 'c_read', arguments: ['file_path' => 'a.txt'], durationMs: 5);
        $plain = $this->plain($this->frame(Message::assistant('')->withToolResults([$read])));

        self::assertStringNotContainsString(Lang::t('tui.tool.exit_code', ['code' => 0]), $plain);
        self::assertStringNotContainsString('5ms', $plain);
    }

    public function testTheExitCodeCrossesTheEngineAdapterBothWays(): void
    {
        $original = self::bash(arguments: ['command' => 'exit 7'], exitCode: 7);

        self::assertSame(7, $original->toEngineResult()->exitCode());
        self::assertSame(7, ToolResult::fromEngineResult($original->toEngineResult(), 'Bash')->exitCode);
    }

    private static function bash(array $arguments, ?int $exitCode, ?int $durationMs = null): ToolResult
    {
        return new ToolResult(
            'Bash',
            'output',
            id: 'c_bash',
            durationMs: $durationMs,
            arguments: $arguments,
            exitCode: $exitCode,
        );
    }

    private function frame(Message|ToolResult $message): string
    {
        $history = $message instanceof ToolResult
            ? [Message::assistant('')->withToolResults([$message])]
            : [$message];

        return Renderer::render(new Chat(history: $history, rows: 40, cols: 100));
    }

    private function plain(string $frame): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*[A-Za-z]/', '', $frame);
    }
}
