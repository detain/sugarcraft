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
use SugarCraft\Code\Providers\ProviderCredentials;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;

/**
 * The second-level pickers: which row is in use, and which providers can be
 * switched to without setting something up first.
 */
final class PaletteChoicesTest extends TestCase
{
    use HomeSandboxTrait;
    use RemovesTempDirHoldingLockSidecarsTrait;

    /** @var array<string, string|false> */
    private array $env = [];

    private string $sandbox;

    protected function setUp(): void
    {
        foreach (['OPENAI_BASE_URL', 'AWS_ACCESS_KEY_ID', 'AWS_PROFILE', 'GCP_PROJECT_ID', 'GOOGLE_APPLICATION_CREDENTIALS', 'OPENAI_API_KEY', 'AZURE_OPENAI_API_KEY'] as $name) {
            $this->env[$name] = getenv($name);
            putenv($name);
        }
        $this->sandbox = sys_get_temp_dir() . '/cc-choices-' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->sandbox);
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        self::removeTempTree($this->sandbox);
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
        ], [
            'anthropic' => ['type' => 'anthropic', 'apiKey' => 'k'],
            'gemini' => ['type' => 'gemini', 'apiKey' => 'k'],
            'work' => ['type' => 'sglang', 'baseUrl' => 'http://work:1'],
        ], 'gemini');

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

    /** @return iterable<string, array{string, ?array<string, mixed>, string, bool}> */
    public static function setUps(): iterable
    {
        yield 'a key' => ['azure', ['type' => 'azure', 'apiKey' => 'k'], '', true];
        yield 'no key, though declared' => ['azure', ['type' => 'azure'], '', false];
        yield 'a key in a block without a type, which no launch reads' => ['openai', ['apiKey' => 'k'], '', false];
        yield 'such a block beside a key in the environment' => ['openai', ['apiKey' => 'k'], 'OPENAI_API_KEY=x', true];
        yield 'a block that empties the environment\'s key' => ['openai', ['type' => 'openai', 'apiKey' => ''], 'OPENAI_API_KEY=x', false];
        yield 'a program that exists' => ['codex', ['type' => 'codex', 'codexPath' => \PHP_BINARY], '', true];
        yield 'a program that does not' => ['codex', ['type' => 'codex', 'codexPath' => 'no-such-program-here'], '', false];
        yield 'a cloud without credentials' => ['bedrock', null, '', false];
        yield 'a cloud with them' => ['bedrock', null, 'AWS_PROFILE=x', true];
        yield 'a cloud the settings only name' => ['bedrock', ['type' => 'bedrock', 'region' => 'us-east-1'], '', false];
        yield 'a cloud project from the settings' => ['vertex', ['type' => 'vertex', 'projectId' => 'p'], '', true];
        yield 'a cloud without its project' => ['vertex', ['type' => 'vertex'], '', false];
        yield 'a server nobody named' => ['custom', null, '', false];
        yield 'a server from the environment' => ['custom', null, 'OPENAI_BASE_URL=http://x', true];
        yield 'a server from the settings' => ['custom', ['type' => 'custom', 'baseUrl' => 'http://x'], '', true];
        yield 'a server declared without its address' => ['sglang', ['type' => 'sglang', 'model' => 'm'], '', false];
        yield 'a named server entry' => ['dev', ['type' => 'sglang', 'baseUrl' => 'http://x'], '', true];
        yield 'a named entry of a key provider' => ['work', ['type' => 'openai'], 'OPENAI_API_KEY=x', true];
    }

    /**
     * The palette's "not set up" and the setup wizard's "found" are one answer.
     *
     * @param ?array<string, mixed> $block
     */
    #[DataProvider('setUps')]
    public function testThePaletteAndTheSetupWizardAgreeOnWhatIsSetUp(string $name, ?array $block, string $env, bool $ready): void
    {
        if ($env !== '') {
            putenv($env);
        }
        @mkdir($this->sandbox . '/.candy-code', 0700, true);
        file_put_contents($this->sandbox . '/.candy-code/config.json', json_encode(['providers' => $block === null ? [] : [$name => $block]]));

        $muted = null;
        foreach (self::enter(self::chat('/model'))->paletteHits() as $hit) {
            if ($hit->entry->label === $name) {
                $muted = $hit->entry->muted;
            }
        }

        self::assertSame(!$ready, $muted, 'the palette');
        self::assertSame($ready, ProviderCredentials::detected($name, $block === null ? [] : [$name => $block]) !== null, 'the wizard');
    }

    public function testAProviderOfTheProjectIsReadFromItsOwnConfig(): void
    {
        [$row] = PaletteChoices::providers(['dev' => ['type' => 'sglang', 'baseUrl' => 'http://x']], [], null);

        self::assertFalse($row->muted);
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
