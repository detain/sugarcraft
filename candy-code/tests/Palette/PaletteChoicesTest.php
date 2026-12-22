<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Palette;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Palette\PaletteChoices;
use SugarCraft\Code\Palette\PaletteEntry;
use SugarCraft\Code\Palette\PaletteState;
use SugarCraft\Code\Renderer;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The second-level pickers: which row is in use, and which providers can be
 * switched to without setting something up first.
 */
final class PaletteChoicesTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        foreach (['OPENAI_BASE_URL', 'AWS_ACCESS_KEY_ID', 'AWS_PROFILE', 'GCP_PROJECT_ID', 'GOOGLE_APPLICATION_CREDENTIALS'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testProvidersThatCanAnswerComeFirstInTheirOwnOrder(): void
    {
        $rows = PaletteChoices::providers([
            'openai' => ['type' => 'openai', 'apiKey' => ''],
            'anthropic' => ['type' => 'anthropic', 'apiKey' => 'k'],
            'sglang' => ['type' => 'sglang', 'baseUrl' => 'http://localhost:30000'],
            'gemini' => ['type' => 'gemini', 'apiKey' => 'k'],
            'work' => ['type' => 'sglang', 'baseUrl' => 'http://work:1'],
        ], ['work'], 'gemini');

        self::assertSame(['anthropic', 'gemini', 'work', 'openai', 'sglang'], self::labels($rows));
        self::assertSame([false, false, false, true, true], array_map(static fn(PaletteEntry $row): bool => $row->muted, $rows));
        self::assertSame(['gemini'], self::labels(array_values(array_filter($rows, static fn(PaletteEntry $row): bool => $row->current))));
        self::assertSame(Lang::t('palette.choice.current'), $rows[1]->note);
        self::assertSame(Lang::t('palette.choice.not_set_up'), $rows[3]->note);
    }

    public function testTheProviderInUseIsNeverCalledNotSetUp(): void
    {
        [$row] = PaletteChoices::providers(['openai' => ['type' => 'openai', 'apiKey' => '']], [], 'openai');

        self::assertTrue($row->current);
        self::assertFalse($row->muted);
    }

    /** @return iterable<string, array{string, array<string, mixed>, list<string>, string, bool}> */
    public static function setUps(): iterable
    {
        yield 'a key' => ['azure', ['type' => 'azure', 'apiKey' => 'k'], [], '', true];
        yield 'no key, though declared' => ['azure', ['type' => 'azure', 'apiKey' => ''], ['azure'], '', false];
        yield 'a program that exists' => ['codex', ['type' => 'codex', 'codexPath' => \PHP_BINARY], [], '', true];
        yield 'a program that does not' => ['codex', ['type' => 'codex', 'codexPath' => 'no-such-program-here'], [], '', false];
        yield 'a cloud without credentials' => ['bedrock', ['type' => 'bedrock'], [], '', false];
        yield 'a cloud with them' => ['bedrock', ['type' => 'bedrock'], [], 'AWS_PROFILE=x', true];
        yield 'a cloud the settings declare' => ['vertex', ['type' => 'vertex'], ['vertex'], '', true];
        yield 'a server nobody named' => ['custom', ['type' => 'custom', 'baseUrl' => 'http://localhost:8080'], [], '', false];
        yield 'a server from the environment' => ['custom', ['type' => 'custom'], [], 'OPENAI_BASE_URL=http://x', true];
        yield 'a server from the settings' => ['custom', ['type' => 'custom'], ['custom'], '', true];
        yield 'a named server entry' => ['dev', ['type' => 'sglang'], [], '', true];
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $declared
     */
    #[DataProvider('setUps')]
    public function testWhatCountsAsSetUp(string $name, array $config, array $declared, string $env, bool $ready): void
    {
        if ($env !== '') {
            putenv($env);
        }

        [$row] = PaletteChoices::providers([$name => $config], $declared, null);

        self::assertSame(!$ready, $row->muted);
    }

    public function testBareModelOpensTheProviderListAndBareThemeTheThemeList(): void
    {
        $model = self::enter(self::chat('/model'));
        self::assertSame('providers', $model->palette()?->mode);
        self::assertSame('', $model->inputBuf);
        self::assertStringContainsString(Lang::t('palette.title.providers'), Ansi::strip(Renderer::render($model)));

        $theme = self::enter(self::chat('/theme', 'dracula'));
        self::assertSame('themes', $theme->palette()?->mode);
        self::assertCount(2, $theme->history, 'nothing is printed');
        self::assertSame('dracula', $theme->paletteMatches()[$theme->palette()->selectedIndex]);
        self::assertMatchesRegularExpression('/▸ dracula +current/u', Ansi::strip(Renderer::render($theme)));
    }

    /** Which providers are set up is a search of PATH: once per opening, not per key and frame. */
    public function testTheProviderListIsWorkedOutWhenItOpensAndNotAgain(): void
    {
        $open = self::enter(self::chat('/model'));
        $path = getenv('PATH');
        $bin = sys_get_temp_dir() . '/cc-choices-bin-' . bin2hex(random_bytes(6));
        mkdir($bin, 0700);
        file_put_contents($bin . '/claude', "#!/bin/sh\n");
        chmod($bin . '/claude', 0700);
        $rows = static fn(Chat $chat): array => array_column(array_map(static fn($hit): array => [$hit->entry->label, $hit->entry->muted], $chat->paletteHits()), 1, 0);
        $before = $rows($open);
        try {
            putenv('PATH=' . ($before['claude-code'] ? $bin : '/nonexistent'));
            [$typed] = $open->update(new KeyMsg(KeyType::Char, 'c'));
            [$cleared] = $typed->update(new KeyMsg(KeyType::Backspace));
            [$moved] = $cleared->update(new KeyMsg(KeyType::Down));

            self::assertSame($before, $rows($moved));
            self::assertNotSame($before['claude-code'], $rows(self::enter(self::chat('/model')))['claude-code'], 'opening it again looks again');
        } finally {
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            unlink($bin . '/claude');
            rmdir($bin);
        }
    }

    public function testThePaletteAndTheCommandOpenTheSameList(): void
    {
        $typed = self::enter(self::chat('/theme', 'dracula'));
        $picked = self::enter(new Chat(palette: new PaletteState('root', '/theme', 0, 6), themeName: 'dracula'));

        self::assertEquals($typed->palette(), $picked->palette());
    }

    public function testLeavingTheCurrentRowKeepsItMarked(): void
    {
        [$moved] = self::enter(self::chat('/theme', 'dracula'))->update(new KeyMsg(KeyType::Down));

        self::assertMatchesRegularExpression('/● dracula +current/u', Ansi::strip(Renderer::render($moved)));
    }

    private static function chat(string $draft, string $theme = 'dark'): Chat
    {
        return (new Chat(
            history: [\SugarCraft\Code\Message::user('a'), \SugarCraft\Code\Message::assistant('b')],
            inputBuf: $draft,
            backend: new EchoBackend(),
            themeName: $theme,
        ))->withSize(100, 40);
    }

    private static function enter(Chat $chat): Chat
    {
        [$next] = $chat->update(new KeyMsg(KeyType::Enter));

        return $next;
    }

    /**
     * @param list<PaletteEntry> $rows
     * @return list<string>
     */
    private static function labels(array $rows): array
    {
        return array_map(static fn(PaletteEntry $row): string => $row->label, $rows);
    }
}
