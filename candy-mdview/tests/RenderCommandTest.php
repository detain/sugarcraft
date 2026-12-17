<?php

declare(strict_types=1);

namespace SugarCraft\MdView\Tests;

use SugarCraft\MdView\Config;
use SugarCraft\MdView\MdViewModel;
use SugarCraft\MdView\ReloadTickMsg;
use SugarCraft\MdView\RenderCommand;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;
use SugarCraft\ColorProfile\Probe\Capability;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Width;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class RenderCommandTest extends TestCase
{
    /**
     * Every environment variable the color/theme chain consults. The auto
     * theme is decided from globals, so the suite pins them class-wide:
     * a developer box exporting NO_COLOR must not flip these answers.
     */
    private const COLOR_ENV_KEYS = ['NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR', 'TERM', 'COLORTERM'];

    /** preference layers the suite must never inherit from the developer */
    private const CONFIG_ENV_KEYS = ['MDVIEW_THEME', 'MDVIEW_WIDTH', 'MDVIEW_PAGER'];

    /** original $_SERVER entries for the config layers, restored in tearDown */
    private array $savedServerConfig = [];

    /** @var array<string,string|false> values as found before setUp cleared them */
    private array $savedColorEnv = [];

    /** locale as found before setUp pinned it to 'en' */
    private string $savedLocale = 'en';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::COLOR_ENV_KEYS as $key) {
            $this->savedColorEnv[$key] = getenv($key);
            putenv($key); // unset
        }
        // KM6: the locale is now adopted from the environment at boot, so
        // error-message pins must pin the locale too — English here, whatever
        // the developer has exported elsewhere.
        $this->savedLocale = T::locale();
        T::setLocale('en');
        // Config-door hermeticity: no layer of the preference chain may
        // reach the developer's real environment during the suite. The
        // empty seam disables file lookup; the setting vars are cleared.
        foreach (self::CONFIG_ENV_KEYS as $key) {
            $this->savedColorEnv[$key] = getenv($key);
            $this->savedServerConfig[$key] = $_SERVER[$key] ?? null;
            putenv($key);
            unset($_SERVER[$key]);
        }
        $this->savedColorEnv['MDVIEW_CONFIG'] = getenv('MDVIEW_CONFIG');
        $this->savedServerConfig['MDVIEW_CONFIG'] = $_SERVER['MDVIEW_CONFIG'] ?? null;
        putenv('MDVIEW_CONFIG=');
        $_SERVER['MDVIEW_CONFIG'] = '';
    }

    /**
     * @param non-empty-string $method
     *
     * @return mixed the static method's return value
     */
    private function invokeStatic(string $method, array $args = []): mixed
    {
        $ref = new ReflectionMethod(RenderCommand::class, $method);
        $ref->setAccessible(true);
        return $ref->invoke(null, ...$args);
    }

    public function testPagerDocumentNameFromArgvIsSanitizedBeforeTheStatusHeader(): void
    {
        $forged = "re\x1b]8;;http://evil\x07port.md\n\x1b[31mnext";

        /** @var MdViewModel $model */
        $model = $this->invokeStatic('buildPagerModel', ['body', 80, 24, $forged]);

        $name = $model->documentName;
        $this->assertIsString($name);
        $this->assertStringNotContainsString("\x1b", $name, 'raw ESC bytes must never reach the pager status header');
        $this->assertStringNotContainsString("\x07", $name, 'BEL must not survive the document-name sink');
        $this->assertStringNotContainsString("\n", $name, 'a newline in a file name cannot split the header row');
        $this->assertStringContainsString('[31m', $name, 'printable survivors stay visible instead of vanishing');
        $this->assertStringStartsWith('re', $name);
        $this->assertStringNotContainsString("\x1b]8;;", $model->view(), 'forged OSC-8 envelope must not ride the view');
    }

    public function testEnvironmentWidthRefusalLocalizesTheExpectedClause(): void
    {
        // STEP-04: the MDVIEW_WIDTH arm of resolveWidth shares the same
        // translated expectation key, so the environment refusal reads
        // German under T::setLocale('de') instead of raw English.
        $definition = new InputDefinition([new InputOption('width', null, InputOption::VALUE_OPTIONAL, '', null)]);
        putenv('MDVIEW_WIDTH=abc');
        $_SERVER['MDVIEW_WIDTH'] = 'abc';
        T::setLocale('de');
        try {
            $this->invokeStatic('resolveWidth', [new ArrayInput([], $definition), Config::load('/nonexistent-mdview.json')]);
            $this->fail('expected a refusal for a non-numeric MDVIEW_WIDTH');
        } catch (\InvalidArgumentException $refusal) {
            $this->assertStringContainsString('eine Ganzzahl von 0 bis 9999', $refusal->getMessage());
            $this->assertStringNotContainsString('an integer 0-9999', $refusal->getMessage());
        } finally {
            putenv('MDVIEW_WIDTH');
            unset($_SERVER['MDVIEW_WIDTH']);
            T::setLocale('en');
        }
    }

    public function testPickThemeAnsi(): void
    {
        $theme = RenderCommand::pickTheme('ansi');
        $this->assertInstanceOf(Theme::class, $theme);
    }

    public function testPickThemePlain(): void
    {
        $theme = RenderCommand::pickTheme('plain');
        $this->assertSame('plain', $theme->paragraph->render('plain'));
    }

    public function testPickThemeCaseInsensitive(): void
    {
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('ANSI'));
    }

    public function testPickThemeRejectsUnknown(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RenderCommand::pickTheme('mystery');
    }

    public function testFileLaneReadsFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "# Hello");
        try {
            $this->assertSame("# Hello", $this->invokeStatic('readDocument', [$tmp]));
        } finally {
            unlink($tmp);
        }
    }

    public function testFileLaneRefusesMissingFileByName(): void
    {
        // The retired loadInput() answered null here and named nothing; the
        // canonical door refuses and names the path.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/candy-mdview-test\.md/');
        $this->invokeStatic('readDocument', ['/no/such/path/candy-mdview-test.md']);
    }

    public function testFileLaneRefusesBinaryPayloadTheRetiredHelperPassedThrough(): void
    {
        // Regression (SEC-05): loadInput() returned any bytes it read, NUL
        // included, with no binary refusal. The file lane must refuse them.
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "\x7fELF\x00\x00\x00binary");
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/not a text file/');
            $this->invokeStatic('readDocument', [$tmp]);
        } finally {
            unlink($tmp);
        }
    }

    public function testLoadInputIsRemovedFromTheClassSurface(): void
    {
        // The alias is gone: the canonical door is readDocument(), which
        // every real input path enforces through DocumentGate.
        $this->assertFalse(method_exists(RenderCommand::class, 'loadInput'));
    }

    public function testPickThemeDarkLightDraculaTokyoNightPink(): void
    {
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('dark'));
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('light'));
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('dracula'));
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('tokyo-night'));
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('tokyonight'));
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('pink'));
        // Underscores accepted as separators.
        $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme('tokyo_night'));
    }

    public function testThemeGlossaryInReadmeResolvesForEveryDocumentedName(): void    {
        // The flags bullet advertises the set as a brace list; every name it
        // prints must actually resolve (finding 028's single-source rule).
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $this->assertSame(1, preg_match('/--theme \{([a-z|-]+)\}/', $readme, $m));
        $documented = explode('|', $m[1]);
        $this->assertContains('notty', $documented);
        foreach ($documented as $name) {
            $this->assertInstanceOf(Theme::class, RenderCommand::pickTheme($name), "documented theme '{$name}' must resolve");
        }
        // The alias sentence promises exactly three resolutions.
        $this->assertSame(RenderCommand::pickTheme('plain'), RenderCommand::pickTheme('no'));
        $this->assertEquals(RenderCommand::pickTheme('notty'), RenderCommand::pickTheme('auto-no'));
        $this->assertEquals(RenderCommand::pickTheme('tokyo-night'), RenderCommand::pickTheme('tokyonight'));
    }

    public function testLibraryApiExampleConstructsAsDocumented(): void
    {
        // The README's Pager-as-a-library snippet must stay constructible
        // exactly as printed (signature drift turns this red).
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        foreach ([
            'MdViewModel::fromContent($rendered, 80, 24)->withDocument',
            'mouseMode:       MouseMode::CellMotion',
            'openTty:         true',
        ] as $line) {
            $this->assertStringContainsString($line, $readme, 'README snippet line drifted: ' . $line);
        }

        $rendered = (new Renderer())->withWordWrap(80)->render("# hi\n");
        $model    = MdViewModel::fromContent($rendered, 80, 24)->withDocument('notes.md');
        $program  = new Program($model, new ProgramOptions(
            useAltScreen:    true,
            hideCursor:      true,
            catchInterrupts: true,
            mouseMode:       MouseMode::CellMotion,
            openTty:         true,
        ));
        $this->assertInstanceOf(Program::class, $program);
    }

    public function testPickThemeNotty(): void
    {
        // Notty is a no-style fallback (matches plain visually).
        $theme = RenderCommand::pickTheme('notty');
        $this->assertSame('plain', $theme->paragraph->render('plain'));
    }

    public function testPickThemeEmptyNameRefuses(): void
    {
        // 040: an empty --theme= used to land in the ansi arm and stamp SGR
        // into a pipe — the ladder silently defeated. An explicit empty name
        // is a usage fault like every other unknown name.
        $this->expectException(\InvalidArgumentException::class);
        RenderCommand::pickTheme('');
    }

    public function testEmptyThemeFlagRefusesAsUsageError(): void
    {
        [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['theme' => '']));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('unknown theme:', $msg);
        // 087 half of the same door: the refusal now points a style-JSON
        // migrant at the right flag.
        $this->assertStringContainsString('--theme-config', $msg);
    }

    /**
     * Write a preferences fixture and pin MDVIEW_CONFIG (both reader
     * layers) at it for the duration of the observation.
     */
    private function withConfigFile(string $json, \Closure $observe): void
    {
        $path = $this->workspaceFile('pref-' . md5($json) . '.json');
        $this->assertNotFalse(file_put_contents($path, $json));
        $savedEnv    = [getenv('MDVIEW_CONFIG'), $_SERVER['MDVIEW_CONFIG'] ?? null];
        putenv('MDVIEW_CONFIG=' . $path);
        $_SERVER['MDVIEW_CONFIG'] = $path;
        try {
            $observe($path);
        } finally {
            if ($savedEnv[0] === false) {
                putenv('MDVIEW_CONFIG');
            } else {
                putenv('MDVIEW_CONFIG=' . $savedEnv[0]);
            }
            if ($savedEnv[1] === null) {
                unset($_SERVER['MDVIEW_CONFIG']);
            } else {
                $_SERVER['MDVIEW_CONFIG'] = $savedEnv[1];
            }
        }
    }

    /** @param array<string,string|null> $vars */
    private function withSettingEnv(array $vars, \Closure $observe): void
    {
        $restore = [];
        foreach ($vars as $key => $value) {
            $restore[$key] = [getenv($key), $_SERVER[$key] ?? null];
            if ($value === null) {
                putenv($key);
                unset($_SERVER[$key]);
            } else {
                putenv($key . '=' . $value);
                $_SERVER[$key] = $value;
            }
        }
        try {
            $observe();
        } finally {
            foreach ($restore as $key => [$envValue, $serverValue]) {
                if ($envValue === false) {
                    putenv($key);
                } else {
                    putenv($key . '=' . $envValue);
                }
                if ($serverValue === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $serverValue;
                }
            }
        }
    }

    private function workspaceFile(string $name): string
    {
        $dir = sys_get_temp_dir() . '/mdview-prefs-' . getmypid();
        if (!is_dir($dir)) {
            $this->assertTrue(mkdir($dir, 0o777, true));
        }
        return $dir . '/' . $name;
    }

    public function testThemePrecedenceIsFlagThenEnvThenFileThenImplicit(): void
    {
        $definition = (new RenderCommand())->getDefinition();
        // getClosure (not invoke): the note is an out-param and reference
        // propagation through ReflectionMethod::invoke is not guaranteed.
        $resolve    = (new \ReflectionMethod(RenderCommand::class, 'resolveTheme'))->getClosure();

        $this->withConfigFile('{"theme":"pink","style":"dark"}', function (string $path) use ($resolve, $definition): void {
            $config = Config::load($path);

            // 1. The flag outranks every persisted layer.
            $this->withSettingEnv(['MDVIEW_THEME' => 'tokyo-night'], function () use ($resolve, $definition, $config): void {
                $note = '';
                $theme = $resolve(new ArrayInput(['--theme' => 'dracula'], $definition), false, $note, $config);
                $this->assertSame(RenderCommand::pickTheme('dracula'), $theme);
                $this->assertSame('', $note, 'a single flag carries no override ambiguity');
            });

            // 2. The environment outranks the file.
            $this->withSettingEnv(['MDVIEW_THEME' => 'tokyo-night'], function () use ($resolve, $definition, $config): void {
                $note = '';
                $theme = $resolve(new ArrayInput([], $definition), false, $note, $config);
                $this->assertSame(RenderCommand::pickTheme('tokyo-night'), $theme);
            });

            // 3. The file: style wins inside it, and says so — the same
            //    loud rule the flag layer practises.
            $this->withSettingEnv(['MDVIEW_THEME' => null], function () use ($resolve, $definition, $config): void {
                $note = '';
                $theme = $resolve(new ArrayInput([], $definition), false, $note, $config);
                $this->assertSame(RenderCommand::pickTheme('dark'), $theme);
                $this->assertStringContainsString('dark', $note);
                $this->assertStringContainsString('pink', $note);
            });

            // 4. Nothing anywhere: the implicit ladder answers.
            $this->withSettingEnv(['MDVIEW_THEME' => null], function () use ($resolve, $definition): void {
                $note = '';
                $theme = $resolve(new ArrayInput([], $definition), false, $note, Config::empty());
                $this->assertSame(RenderCommand::pickTheme('plain'), $theme, 'onTerminal=false lands on plain');
            });

            // `auto` is honoured from the environment layer too.
            $this->withSettingEnv(['MDVIEW_THEME' => 'auto'], function () use ($resolve, $definition): void {
                $note = '';
                $theme = $resolve(new ArrayInput([], $definition), false, $note, Config::empty());
                $this->assertSame(RenderCommand::pickTheme('plain'), $theme);
            });
        });
    }

    public function testPagerPrecedenceIsFlagThenEnvThenFileThenDefault(): void
    {
        $definition = (new RenderCommand())->getDefinition();
        $resolve    = new \ReflectionMethod(RenderCommand::class, 'resolvePagerFlag');

        $on  = Config::load($this->writePagerConfig('{"pager":true}'));
        $off = Config::load($this->writePagerConfig('{"pager":false}'));

        // Flag asserts and outranks a dissenting environment.
        $this->withSettingEnv(['MDVIEW_PAGER' => '0'], function () use ($resolve, $definition): void {
            $this->assertTrue($resolve->invoke(null, new ArrayInput(['--pager' => true], $definition), Config::empty()));
        });
        // Env outranks the file in both directions.
        $this->withSettingEnv(['MDVIEW_PAGER' => 'no'], function () use ($resolve, $definition, $on): void {
            $this->assertFalse($resolve->invoke(null, new ArrayInput([], $definition), $on));
        });
        $this->withSettingEnv(['MDVIEW_PAGER' => '1'], function () use ($resolve, $definition, $off): void {
            $this->assertTrue($resolve->invoke(null, new ArrayInput([], $definition), $off));
        });
        // File, then default.
        $this->withSettingEnv(['MDVIEW_PAGER' => null], function () use ($resolve, $definition, $on, $off): void {
            $this->assertTrue($resolve->invoke(null, new ArrayInput([], $definition), $on));
            $this->assertFalse($resolve->invoke(null, new ArrayInput([], $definition), $off));
            $this->assertFalse($resolve->invoke(null, new ArrayInput([], $definition), Config::empty()));
        });
        // A non-verdict value refuses by name instead of guessing.
        $this->withSettingEnv(['MDVIEW_PAGER' => 'banana'], function () use ($resolve, $definition): void {
            $this->expectException(\InvalidArgumentException::class);
            $resolve->invoke(null, new ArrayInput([], $definition), Config::empty());
        });
    }

    private function writePagerConfig(string $json): string
    {
        $path = $this->workspaceFile('pager-' . md5($json) . '.json');
        $this->assertNotFalse(file_put_contents($path, $json));
        return $path;
    }

    public function testFileConfiguredPagerTrueStillRefusesWithoutASurface(): void
    {
        // The resolution $pager gates the surface check — a file that
        // switches the pager on for every run must answer with the same
        // named refusal the -p flag gets, before any painting.
        $this->withConfigFile('{"pager":true}', function (string $path): void {
            RenderCommand::setPagerDevTtyCallback(static fn (): bool => false);
            [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['pager' => false]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('pager needs a terminal', $msg);
            $this->assertFileExists($path);
        });
    }

    public function testBrokenPreferencesFileRefusesOnTheUsageLaneNamingItsPath(): void
    {
        $this->withConfigFile('{"them":"dark"}', function (string $path): void {
            [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap());
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString($path, $msg, 'the named-refusal law: the bad file is the message');
            $this->assertStringContainsString('them', $msg);
        });
    }

    public function testTheFileAndKeymapWiringIsStructuralNotIncidental(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/RenderCommand.php');
        $this->assertStringContainsString('$config     = Config::load();', $src);
        $this->assertStringContainsString('$model = $model->withKeymap($config->keymap);', $src);
        // The pager decision is made ONCE and rides $pager from resolution
        // to the surface gate to the output split — one readable grep: the
        // raw flag may be consulted only inside its own resolver.
        $this->assertSame(1, substr_count($src, "getOption('pager')"));
    }

    public function testUnknownThemeRefusalNamesTheThemeConfigDoor(): void
    {
        // `--style style.json` is the glamour migrant's most likely typo for
        // the JSON door; the refusal must name where the file actually goes.
        try {
            RenderCommand::pickTheme('style.json');
            $this->fail('a .json name must not resolve to a built-in theme');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('style.json', $e->getMessage());
            $this->assertStringContainsString('--theme-config', $e->getMessage());
        }
    }

    public function testAutoThemeFollowsTheLadderBothWays(): void
    {
        // 084: `auto` is the implicit ladder spelled out — same bytes as the
        // omission on both tiers, and NOT the same bytes as a named tier.
        $doc = "# Hello\n\n- one\n- **two**\n";
        [$rc, $auto] = $this->runPrint($doc, $this->optionMap(['theme' => 'auto']));
        $this->assertSame(Command::SUCCESS, $rc);
        [, $plain] = $this->runPrint($doc, $this->optionMap(['theme' => 'plain']));
        [, $ansi] = $this->runPrint($doc, $this->optionMap(['theme' => 'ansi']));
        $this->assertSame($plain, $auto, 'auto on an undecorated stream is plain (the ladder answer)');
        $this->assertNotSame($ansi, $auto, 'auto must not collapse to a single named tier');

        RenderCommand::setTerminalCheckCallback(fn () => true);
        RenderCommand::setColorProbeCallback(fn () => true);
        [, $autoTty] = $this->runPrint($doc, $this->optionMap(['theme' => 'auto']));
        [, $ansiTty] = $this->runPrint($doc, $this->optionMap(['theme' => 'ansi']));
        $this->assertSame($ansiTty, $autoTty, 'auto on a color-capable terminal is ansi');
    }

    public function testStyleThemeConflictIsAnnounced(): void
    {
        // 081: --style keeps winning, but no longer silently.
        [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['style' => 'dark', 'theme' => 'light']));
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertStringContainsString('note: --style "dark" overrides --theme "light"', $msg);
    }

    public function testSameThemeSpelledDifferentlyIsNotAConflict(): void
    {
        // 041 matching rules apply to the conflict test too: DRACULA and
        // dracula are one theme, and no note is noise.
        [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['style' => 'DRACULA', 'theme' => 'dracula']));
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertSame('', $msg);
    }

    public function testSingleThemeFlagIsSilent(): void
    {
        [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['style' => 'dark']));
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertSame('', $msg);
    }

    public function testUnresolvableStyleStillRefusesWithoutNote(): void
    {
        // A theme that never resolves must not leave an override note behind
        // as a half-sentence about a run that failed.
        [$rc, $msg] = $this->runUsageRun("# Hi\n", $this->optionMap(['style' => 'ZORG', 'theme' => 'light']));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('unknown theme: ZORG', $msg);
        $this->assertStringNotContainsString('overrides', $msg);
    }

    // --- execute() tests ---

    private function invokeExecute(RenderCommand $command, InputInterface $input, OutputInterface $output): int
    {
        $method = new ReflectionMethod($command, 'execute');
        $method->setAccessible(true);
        return $method->invoke($command, $input, $output);
    }

    /**
     * Build a print-mode execute() run over $content and capture the single
     * raw-write payload the command emits.
     *
     * @return array{0:int,1:string} exit code + written bytes
     */
    private function runPrint(string $content, array $optionMap = [], array $argumentMap = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn(string $name): mixed => $argumentMap[$name] ?? ($name === 'file' ? $tmp : null)
            );
            $input->method('getOption')->willReturnMap($optionMap);

            $output = $this->createMock(OutputInterface::class);
            $payload = null;
            $newline = null;
            $type = null;
            $output->method('write')->willReturnCallback(
                static function ($messages, bool $nl, int $t) use (&$payload, &$newline, &$type): void {
                    $payload  = (string) $messages;
                    $newline  = $nl;
                    $type     = $t;
                }
            );

            $result = $this->invokeExecute(new RenderCommand(), $input, $output);
            $this->assertNotNull($payload, 'print mode must emit exactly one write()');
            return [$result, $payload];
        } finally {
            unlink($tmp);
        }
    }

    /** @return array{0:int,1:string,2:bool,3:int} rc + payload + newline flag + verbosity type */
    private function runPrintCapturingArgs(string $content, array $optionMap = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn(string $name): mixed => $name === 'file' ? $tmp : null
            );
            $input->method('getOption')->willReturnMap($optionMap);

            $output = $this->createMock(OutputInterface::class);
            $captured = [];
            $output->method('write')->willReturnCallback(
                static function ($messages, bool $nl, int $t) use (&$captured): void {
                    $captured = [(string) $messages, $nl, $t];
                }
            );

            $result = $this->invokeExecute(new RenderCommand(), $input, $output);
            $this->assertCount(3, $captured);
            return [$result, ...$captured];
        } finally {
            unlink($tmp);
        }
    }

    /**
     * Print-mode run capturing EVERY raw write() in order — with
     * --show-front-matter the front matter and the document are two
     * separate writes, so the one-write helpers no longer fit.
     *
     * @param array<string,mixed> $optionMap
     *
     * @return array{0:int,1:list<string>} exit code + ordered write payloads
     */
    private function runPrintWrites(string $content, array $optionMap = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, $content);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn (string $name): mixed => $name === 'file' ? $tmp : null
            );
            $input->method('getOption')->willReturnMap($this->optionMap($optionMap));

            $output = $this->createMock(OutputInterface::class);
            $writes = [];
            $output->method('write')->willReturnCallback(
                static function ($messages) use (&$writes): void {
                    $writes[] = (string) $messages;
                }
            );

            return [$this->invokeExecute(new RenderCommand(), $input, $output), $writes];
        } finally {
            unlink($tmp);
        }
    }

    /**
     * Drive the real binary with $stdin piped in (finding 007's exact
     * acceptance repro). Children are always reaped; streams drained to
     * EOF before judging (pipe-EOF law).
     *
     * @param list<string> $args CLI flags for the binary
     *
     * @return array{0:int,1:string,2:string} rc + stdout + stderr
     */
    private function runBinWithStdin(string $stdin, array $args): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', dirname(__DIR__) . '/bin/candy-mdview', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($proc);
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    public function testExecuteWithNoInputOnTerminalIsUsageError(): void
    {
        // KM5: a tty-stdin run used to print the one-word "no input" to
        // STDOUT with FAILURE — an error in the data channel and a code that
        // meant four different faults at once. It is a named usage fault now:
        // STDERR-routed through writeError, INVALID (2). The seam keeps the
        // throw before any real STDIN read, so the test never blocks.
        RenderCommand::setStdinTtyCallback(fn () => true);

        $input = $this->createMock(InputInterface::class);
        $input->method('getArgument')->with('file')->willReturn(null);
        $input->method('getOption')->willReturnMap([
            ['theme-config', ''],
            ['style', null],
            ['theme', 'ansi'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);

        $captured = '';
        $output   = $this->createMock(OutputInterface::class);
        $output->method('writeln')->willReturnCallback(
            static function ($messages) use (&$captured): void {
                $captured .= (string) $messages;
            }
        );

        $command = new RenderCommand();
        $result  = $this->invokeExecute($command, $input, $output);
        $this->assertSame(Command::INVALID, $result);
        $this->assertStringContainsString('no input:', $captured);
        $this->assertStringContainsString('file argument', $captured);
        // Finding 002: the refusal must name the WHOLE replacement
        // workflow — file argument, stdin pipe, and --help — since the
        // flagship no-arg invocation is a disclosure, not a feature.
        $this->assertStringContainsString('standard input', $captured);
        $this->assertStringContainsString('--help', $captured);
    }

    public function testReadmeDisclosesTheBrowserGap(): void
    {
        // The product's biggest divergence from glow is now admitted at
        // line 1 of the intro: the out-of-scope enumeration names the
        // directory browser next to search/config UI/presentation — and,
        // since finding 083, glow 3.0's five extra knobs as well.
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $this->assertMatchesRegularExpression(
            "/glow's directory browser, search, config UI, presentation modes, and glow 3.0's/",
            $readme,
        );
    }

    public function testExecuteWithValidInputNoPagerReturnsSuccess(): void
    {
        // Piped shape (terminal check false): the implicit chain picks the
        // byte-plain theme and the payload still carries the document text.
        RenderCommand::setTerminalCheckCallback(fn () => false);
        [$result, $payload] = $this->runPrint("# Hello\n\nWorld", [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Hello', $payload);
        $this->assertStringNotContainsString("\x1b[", $payload);
    }

    public function testExecuteWithStyleOptionUsesStyleAsTheme(): void
    {
        [$result, $payload] = $this->runPrint("plain text", [
            ['theme-config', ''],
            ['style', 'plain'],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('plain text', $payload);
    }

    public function testExecuteWithThemeConfigOverridesTheme(): void
    {
        // The original fixture used {"paragraph":{"fg":…,"bg":…}} — DEAD
        // keys the flat schema never consumes (canonical spelling is
        // `foreground`) — so SUCCESS + 'test' passed under any theme and the
        // name lied. This version has discriminating power: the same input
        // under a live-key red/bold paragraph config must render differing
        // bytes versus the implicit plain pipe theme, with real SGR on the
        // configured side and none on the control.
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-config-');
        $this->assertNotFalse($configTmp);
        file_put_contents($configTmp, '{"paragraph":{"foreground":"#ff0000","bold":true}}');
        try {
            [$result, $payload] = $this->runPrint("test paragraph", $this->optionMap([
                'theme-config' => $configTmp,
            ]));
            $this->assertSame(Command::SUCCESS, $result);
            $this->assertStringContainsString('test paragraph', $payload);

            [$controlResult, $controlPayload] = $this->runPrint("test paragraph", $this->optionMap());
            $this->assertSame(Command::SUCCESS, $controlResult);

            $this->assertNotSame($controlPayload, $payload, 'the config must change rendered bytes');
            $this->assertStringContainsString("\x1b[", $payload, 'styled theme output carries SGR');
            $this->assertStringNotContainsString("\x1b[", $controlPayload, 'implicit pipe theme is plain');
        } finally {
            unlink($configTmp);
        }
    }

    public function testThemeConfigDirectoryRefusesByNamedDoor(): void
    {
        // Finding 015: --theme-config /tmp used to answer with a raw PHP
        // warning (path interpolated, sanitizer bypassed) or 'invalid
        // JSON'; the door now speaks before it reads.
        [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => '/tmp']));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('theme config not readable: /tmp', $msg);
    }

    public function testThemeConfigFifoRefusesWithoutReadingIt(): void
    {
        // The hang leg of 015: an unwritten FIFO blocked the read forever
        // (FUZZ-proved rc=124). is_file() refuses it up front — this test
        // passing AT ALL is the instant-refusal proof.
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('POSIX FIFOs unavailable on this host');
        }

        $fifo = sys_get_temp_dir() . '/mdview-s12-' . uniqid('', true) . '.fifo';
        $this->assertTrue(posix_mkfifo($fifo, 0600));
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $fifo]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('theme config not readable', $msg);
        } finally {
            unlink($fifo);
        }
    }

    public function testThemeConfigJsonListRefusesAsNonObject(): void
    {
        // '[1,2,3]' decodes to a list: the flat reader would ignore integer
        // keys and answer an all-plain theme at rc 0.
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-list-');
        $this->assertNotFalse($configTmp);
        file_put_contents($configTmp, '[1,2,3]');
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $configTmp]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('must decode to an object', $msg);
        } finally {
            unlink($configTmp);
        }
    }

    public function testThemeConfigTypoContainerRefusesInsteadOfDefaultingSilently(): void
    {
        // Finding 020: a whole config under a misspelled container fed
        // neither schema and rendered the stock theme at exit 0 — the
        // explicit door now refuses rather than discarding the request.
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-typo-');
        $this->assertNotFalse($configTmp);
        file_put_contents($configTmp, '{"documnet":{"block_prefix":"x","color":"228"}}');
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $configTmp]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('neither the flat nor the glamour schema', $msg);
            $this->assertStringContainsString('mdview-typo', $msg, 'the refusal names the path');
        } finally {
            unlink($configTmp);
        }
    }

    public function testThemeConfigSingleKnownFlatSlotStillLoads(): void
    {
        // Guard against over-eager refusal: one recognised flat key is a
        // legitimate config, not a typo.
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-flat-');
        $this->assertNotFalse($configTmp);
        file_put_contents($configTmp, '{"bold":{"bold":true}}');
        try {
            [$rc, $payload] = $this->runPrint("# doc\n", $this->optionMap(['theme-config' => $configTmp]));
            $this->assertSame(Command::SUCCESS, $rc);
            $this->assertStringContainsString('doc', $payload);
        } finally {
            unlink($configTmp);
        }
    }

    /**
     * Flat-schema fixture with EXACTLY $levels open brace/bracket levels
     * under the depth convention of MAX_THEME_CONFIG_DEPTH: the root object
     * plus a `paragraph` slot nesting $levels-2 deeper objects.
     */
    private function nestedThemeConfig(int $levels): string
    {
        return '{"paragraph":' . str_repeat('{"a":', $levels - 2) . '{"b":1}' . str_repeat('}', $levels - 2) . '}';
    }

    private function writeTempConfig(string $prefix, string $json): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        $this->assertNotFalse($path);
        file_put_contents($path, $json);

        return $path;
    }

    public function testThemeConfigDepthGuardLoadsThisCheckoutNotAPackagistCopy(): void
    {
        // Monorepo trap: a symlinked sibling or a stale Packagist copy of
        // candy-mdview would make every depth-guard pin below green against
        // bytes this lane never wrote. Prove the loaded class IS this file.
        $loaded = (new \ReflectionClass(RenderCommand::class))->getFileName();
        $this->assertNotFalse($loaded);
        $this->assertSame(
            realpath(__DIR__ . '/../src/RenderCommand.php'),
            realpath($loaded),
            'the suite must exercise this checkout, not a vendor copy'
        );
    }

    public function testThemeConfigDepthExceededRefusesBeforeDecode(): void
    {
        // Finding 006: the byte ceiling bounds payload size, not structure.
        // A 200-level, 1.2 KB document used to sail through to the decoder
        // (FUZZ-4 measured its deep shape at rc=0). The pre-decode depth
        // scan refuses it with the same "unrecognized" answer the post-
        // decode schema door gives — at the parent this fixture renders at
        // rc=0, so the pin reddens there.
        $path = $this->writeTempConfig('mdview-deep-', $this->nestedThemeConfig(200));
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $path]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('neither the flat nor the glamour schema', $msg);
            $this->assertStringContainsString('mdview-deep-', $msg, 'the refusal names the path');
        } finally {
            unlink($path);
        }
    }

    public function testThemeConfigDepthRefusalPrecedesTheDecodeRefusal(): void
    {
        // The pre-decode proof: a TRUNCATED 200-level document is invalid
        // JSON, so at the parent the decode door answers 'invalid JSON in
        // theme file'. The depth guard runs first and answers 'unrecognized'
        // instead — the message swap is what proves json_decode never saw
        // the document.
        $path = $this->writeTempConfig('mdview-trunc-', '{"paragraph":' . str_repeat('{"a":', 199));
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $path]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('neither the flat nor the glamour schema', $msg);
            $this->assertStringNotContainsString('invalid JSON', $msg, 'the refusal must come from the depth door, not the decoder');
        } finally {
            unlink($path);
        }
    }

    public function testThemeConfigDepthBoundaryPinsBothSidesOfTheCap(): void
    {
        // MAX_THEME_CONFIG_DEPTH = 32 means "32 levels of open brace/bracket
        // are accepted, 33 are not". 32 levels load (rc 0); 33 refuse on
        // DEPTH — the 33-level document is otherwise a valid flat shape
        // (recognised top-level slot), so at the parent, which has no depth
        // door, it renders rc=0 and this pin reddens.
        $at   = $this->writeTempConfig('mdview-at32-', $this->nestedThemeConfig(32));
        $over = $this->writeTempConfig('mdview-over33-', $this->nestedThemeConfig(33));
        try {
            [$atRc, $atPayload] = $this->runPrint("# doc\n", $this->optionMap(['theme-config' => $at]));
            $this->assertSame(Command::SUCCESS, $atRc, 'exactly-at-cap nesting must load');
            $this->assertStringContainsString('doc', $atPayload);

            [$overRc, $overMsg] = $this->runUsageRun("# doc\n", $this->optionMap(['theme-config' => $over]));
            $this->assertSame(Command::INVALID, $overRc, 'one level over the cap must refuse');
            $this->assertStringContainsString('neither the flat nor the glamour schema', $overMsg);
        } finally {
            unlink($at);
            unlink($over);
        }
    }

    public function testThemeConfigBracesInsideStringsDoNotTripTheDepthGuard(): void
    {
        // The scan is string-state-aware: `{` and `[` inside a JSON string
        // VALUE are content, not structure. A shallow (depth 2) theme whose
        // comment color is a 4 KB brace bomb must load — a naive
        // substr_count('{') scan refuses it, which is the regression this
        // pin exists to catch.
        $path = $this->writeTempConfig('mdview-str-', json_encode([
            'paragraph' => ['foreground' => '#ff0000', 'bold' => true],
            'comment'   => ['foreground' => str_repeat('{[}{[{{[', 500)],
        ], JSON_THROW_ON_ERROR));
        try {
            [$rc, $payload] = $this->runPrint("# doc\n", $this->optionMap(['theme-config' => $path]));
            $this->assertSame(Command::SUCCESS, $rc, 'braces inside string values are not nesting');
            $this->assertStringContainsString('doc', $payload);
        } finally {
            unlink($path);
        }
    }

    public function testShippedThemeConfigsStillLoadUnderTheDepthGuard(): void
    {
        // Every shipped theme JSON measures depth 2 under the open-token
        // convention — three orders of magnitude under the cap. If the
        // guard's convention drifted from the docblock's, this reddens.
        foreach (['github', 'monokai', 'solarized'] as $name) {
            $path = __DIR__ . '/../themes/' . $name . '.json';
            $this->assertFileExists($path);
            [$rc, $payload] = $this->runPrint("# doc\n", $this->optionMap(['theme-config' => $path]));
            $this->assertSame(Command::SUCCESS, $rc, "shipped theme {$name} must still load");
            $this->assertStringContainsString('doc', $payload);
        }
    }

    public function testGlamourConfigWithInjectedDecorationExitsTwoAndPaintsNothing(): void
    {
        // Finding 005 across the CLI door: the evil style file used to
        // reach the renderer and ride EVERY frame with its escape payloads
        // at rc 0. The parse-door refusal turns it into a named usage
        // fault, and the success channel stays byte-empty.
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-evil-');
        $this->assertNotFalse($configTmp);
        file_put_contents($configTmp, json_encode([
            'document'  => ['block_prefix' => "\x1b]0;pwned\x07"],
            'paragraph' => ['block_suffix' => "\x1b[31m"],
        ], JSON_THROW_ON_ERROR));
        try {
            [$rc, $msg] = $this->runUsageRun("# doc\n", $this->optionMap([
                'theme-config' => $configTmp,
            ]));
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('document.block_prefix', $msg, 'the refusal names the slot');
            $this->assertStringContainsString('newlines, tabs and spaces', $msg);
        } finally {
            unlink($configTmp);
        }
    }

    public function testBinaryControlRatioBoundaryIsPinned(): void
    {
        // Finding 023: every shipped binary pin routes through NUL, so the
        // documented BINARY_CONTROL_RATIO = 0.05 branch was never exercised.
        // Two NUL-free cases pin it at today's exact semantics: 50 control
        // bytes in 1000 is AT the ratio (not above) and passes; 51 is over
        // and refuses with the localized message.
        $atRatio = str_repeat('a', 950) . str_repeat("\x01", 50);
        [$passRc] = $this->runPrint($atRatio, $this->optionMap());
        $this->assertSame(Command::SUCCESS, $passRc, 'exactly-at-ratio text must render');

        $overRatio = str_repeat('a', 949) . str_repeat("\x01", 51);
        [$failRc, $msg] = $this->runUsageRun($overRatio, $this->optionMap());
        $this->assertSame(Command::INVALID, $failRc, 'one byte over the ratio must refuse');
        $this->assertStringContainsString('not a text file', $msg);
    }

    public function testFileLaneEnforcesTheInputSizeCap(): void
    {
        // Finding 024: the 64 MiB cap's enforcement lane had zero coverage —
        // only its message formatting was pinned via Lang interpolation, so
        // dropping the pre-read filesize() guard kept the suite green.
        // A sparse ftruncate is metadata-only (instant), yet filesize()
        // answers the over-cap length the guard reads.
        $path = sys_get_temp_dir() . '/mdview-overcap-' . uniqid() . '.md';
        $handle = fopen($path, 'wb');
        $this->assertNotFalse($handle);
        $this->assertTrue(ftruncate($handle, 67_108_865));
        fclose($handle);
        try {
            [$rc, $msg] = $this->runUsageRun(null, $this->optionMap(), ['file' => $path]);
            $this->assertSame(Command::INVALID, $rc, 'a file past MAX_INPUT_BYTES must refuse on the file lane');
            $this->assertStringContainsString('67108864', $msg);
            $this->assertStringContainsString('exceeds', $msg);
        } finally {
            unlink($path);
        }
    }

    public function testStdinLaneCapsTheReadInsteadOfSlurping(): void
    {
        // Finding 004's gate leg: 65 MiB on stdin used to be an unbounded
        // slurp (rc 255 fatal under memory_limit, kernel OOM without one)
        // while the file lane refused the same bytes cleanly. The shared
        // DocumentGate bounds the stream read at MAX+1 and refuses.
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, str_repeat('x', 67_108_865));
        fseek($stream, 0);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/exceeds.*67108864/');
            $this->invokeStatic('readDocument', ['', $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testNulByteAfterTheProbeWindowStillRefuses(): void
    {
        // Finding 016's gate leg: the head-only 8 KiB probe let 9000
        // printable bytes hide a NUL tail and render rc 0 (the renderer's
        // stripControls defanged it downstream, but the CONTRACT promised
        // refusal). The NUL scan now covers the whole capped string; the
        // control-ratio probe stays head-windowed by design.
        $payload = str_repeat('a', 9000) . "\x00" . str_repeat('a', 16);
        [$rc, $msg] = $this->runUsageRun($payload, $this->optionMap());
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('not a text file', $msg);
    }

    public function testPagerRefusesWithNothingWrittenToTheDocumentChannel(): void
    {
        // Finding 006: `-p` with a captured stdout and no controlling
        // terminal used to write 2,320 bytes of alt-screen/mouse escape
        // soup into the redirect target and then hang forever with zero
        // input (rc=124, observed twice, zero stderr). The refusal is a
        // named usage fault now: exit 2, localized message on stderr, and
        // the document channel stays byte-empty.
        RenderCommand::setTerminalCheckCallback(fn () => false);
        RenderCommand::setPagerDevTtyCallback(fn () => false);

        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "# doc\n");
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->willReturnCallback(
                static fn (string $name): mixed => $name === 'file' ? $tmp : null
            );
            $input->method('getOption')->willReturnMap($this->optionMap(['pager' => true]));

            $payload = null;
            $output  = $this->createMock(OutputInterface::class);
            $output->method('write')->willReturnCallback(
                static function ($m) use (&$payload): void {
                    $payload = (string) $m;
                }
            );
            $captured = '';
            $output->method('writeln')->willReturnCallback(
                static function ($m) use (&$captured): void {
                    $captured .= (string) $m;
                }
            );

            $rc = $this->invokeExecute(new RenderCommand(), $input, $output);
            $this->assertSame(Command::INVALID, $rc);
            $this->assertStringContainsString('pager needs a terminal', $captured);
            $this->assertStringContainsString('drop -p', $captured);
            $this->assertNull($payload, 'the refusal must not paint anything into the document channel');
        } finally {
            unlink($tmp);
        }
    }

    public function testPagerSurfaceGuardPassesEachDocumentedLeg(): void
    {
        // Leg (a): STDOUT is a tty — the plain interactive run. The
        // /dev/tty seam stays false and must never decide this case.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        RenderCommand::setPagerDevTtyCallback(fn () => false);
        $this->invokeStatic('requirePagerSurface');
        $this->assertTrue(true, 'tty stdout reached the guard end without throwing');

        // Leg (b): STDOUT is not a tty but /dev/tty is reachable — the
        // documented `cmd | candy-mdview -p` lane shape.
        RenderCommand::setTerminalCheckCallback(fn () => false);
        RenderCommand::setPagerDevTtyCallback(fn () => true);
        $this->invokeStatic('requirePagerSurface');
        $this->assertTrue(true, 'reachable /dev/tty reached the guard end without throwing');

        // Neither: named, localized refusal.
        RenderCommand::setPagerDevTtyCallback(fn () => false);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('pager needs a terminal');
        $this->invokeStatic('requirePagerSurface');
    }

    public function testExecuteWithWidthOptionEnablesWordWrap(): void
    {
        RenderCommand::setTerminalCheckCallback(fn () => false);
        [$result, $payload] = $this->runPrint(str_repeat("word ", 50), [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 40],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        // A 250-column paragraph must come back as several wrapped rows.
        $this->assertGreaterThanOrEqual(3, substr_count($payload, "\n"));
        foreach (explode("\n", $payload) as $row) {
            $this->assertLessThanOrEqual(40, strlen(rtrim($row)), 'no wrapped row exceeds the width budget');
        }
    }

    public function testExecuteWithNoHyperlinksDisablesHyperlinks(): void
    {
        // Explicit dark theme on a terminal: the OSC 8 envelope is that
        // theme's default, and --no-hyperlinks must strip it while keeping
        // the link text and the visible (url) tail.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        [$result, $payload] = $this->runPrint("[link](https://example.com)", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'dark'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', true],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringNotContainsString("\x1b]8;;", $payload);
        $this->assertStringContainsString('(https://example.com)', $payload);
    }

    public function testHyperlinkEnvelopesAreTerminalOnly(): void
    {
        // The pipe face of the OSC 8 etiquette fix: WITHOUT any flag, a
        // non-terminal stream still gets no clickable envelopes (the gate
        // is capability, not just the opt-out).
        RenderCommand::setTerminalCheckCallback(fn () => false);
        [$result, $payload] = $this->runPrint("[link](https://example.com)", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'dark'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringNotContainsString("\x1b]8;;", $payload);
        $this->assertStringContainsString('(https://example.com)', $payload);
    }

    public function testHyperlinkEnvelopesAppearOnTerminals(): void
    {
        // The negative control: same document, terminal capability TRUE and
        // no opt-out, and the envelope MUST be emitted. Without this pair
        // the pipe suppression above could be satisfied by never hyperlinking.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        [$result, $payload] = $this->runPrint("[link](https://example.com)", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'dark'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b]8;;https://example.com", $payload);
    }

    public function testExecuteWithDarkTheme(): void
    {
        RenderCommand::setTerminalCheckCallback(fn () => true);
        [$result, $payload] = $this->runPrint("# Dark Theme Test", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'dark'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Dark Theme Test', $payload);
        $this->assertStringContainsString("\x1b[", $payload, 'a color theme must decorate');
    }

    public function testExecuteWithTokyoNightTheme(): void
    {
        RenderCommand::setTerminalCheckCallback(fn () => true);
        [$result, $payload] = $this->runPrint("# Tokyo Night Theme Test", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'tokyo-night'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('Tokyo Night Theme Test', $payload);
    }

    protected function tearDown(): void
    {
        RenderCommand::setColorProbeCallback(null);
        RenderCommand::setTerminalCheckCallback(null);
        RenderCommand::setStdinTtyCallback(null);
        RenderCommand::setPagerDevTtyCallback(null);
        T::setLocale($this->savedLocale);
        foreach ($this->savedColorEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        foreach ($this->savedServerConfig as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
        parent::tearDown();
    }

    public function testTerminalSupportsColorWhenProbeSaysColorCapable(): void
    {
        RenderCommand::setColorProbeCallback(fn () => true);
        $method = new \ReflectionMethod(RenderCommand::class, 'terminalSupportsColor');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke(null));
    }

    public function testTerminalSupportsColorWhenProbeSaysNoColor(): void
    {
        RenderCommand::setColorProbeCallback(fn () => false);
        $method = new \ReflectionMethod(RenderCommand::class, 'terminalSupportsColor');
        $method->setAccessible(true);
        $this->assertFalse($method->invoke(null));
    }

    public function testTerminalSupportsColorGracefulDegradationOnProbeFailure(): void
    {
        RenderCommand::setColorProbeCallback(fn () => throw new \RuntimeException('probe failed'));
        $method = new \ReflectionMethod(RenderCommand::class, 'terminalSupportsColor');
        $method->setAccessible(true);
        $this->assertTrue($method->invoke(null));
    }

    public function testTerminalSupportsColorReturnsFalseWhenNoColorEnvSet(): void
    {
        $original = getenv('NO_COLOR');
        try {
            putenv('NO_COLOR=1');
            $method = new \ReflectionMethod(RenderCommand::class, 'terminalSupportsColor');
            $method->setAccessible(true);
            $this->assertFalse($method->invoke(null));
        } finally {
            if ($original === false) {
                putenv('NO_COLOR');
            } else {
                putenv("NO_COLOR=$original");
            }
        }
    }

    public function testTerminalSupportsColorReturnsFalseWhenClicolorZero(): void
    {
        $original = getenv('CLICOLOR');
        try {
            putenv('CLICOLOR=0');
            $method = new \ReflectionMethod(RenderCommand::class, 'terminalSupportsColor');
            $method->setAccessible(true);
            $this->assertFalse($method->invoke(null));
        } finally {
            if ($original === false) {
                putenv('CLICOLOR');
            } else {
                putenv("CLICOLOR=$original");
            }
        }
    }

    public function testExecuteAutoSelectsAsciiEmphasisOnColorlessTerminal(): void
    {
        // KM10 keystone: color-off must not mean structure-off. A terminal
        // whose probe says "no color" gets Theme::ascii() — bold/italic/
        // underline survive. The shipped chain downgraded this path to
        // notty(), which sugar-markdown defines as plain(), so ALL emphasis
        // died. Red pre-fix: zero SGR bytes in the payload.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        RenderCommand::setColorProbeCallback(fn () => false);
        [$result, $payload] = $this->runPrint("# Hello\n\nWorld **bold** and *em*.", [
            ['theme-config', ''],
            ['style', null],
            ['theme', null], // omitted option — implicit chain decides
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b[1m", $payload, 'bold must survive color-off');
        $this->assertStringContainsString("\x1b[3m", $payload, 'italic must survive color-off');
        $this->assertDoesNotMatchRegularExpression(
            '/\x1b\[(?:3[0-9]|4[0-9]|9[0-9]|38;|48;)[0-9;]*m/',
            $payload,
            'the colorless tier must emit no color SGR'
        );
    }

    public function testExecuteRespectsExplicitThemeEvenWhenNoColor(): void
    {
        // Explicit choices are honored verbatim (they include notty/plain by
        // name, so "color off" cannot downgrade a named theme).
        RenderCommand::setTerminalCheckCallback(fn () => true);
        RenderCommand::setColorProbeCallback(fn () => false);
        [$result, $payload] = $this->runPrint("# Hello\n\nWorld", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'dracula'], // explicit theme choice
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertMatchesRegularExpression('/\x1b\[(?:38;2;|38;5;|48;)/', $payload, 'dracula must paint');
    }

    // --- color-chain keystones (KC1 / KC2 / KM8) ---------------------------

    public function testKeystoneUnsetNoColorStillColors(): void
    {
        // THE KC1 keystone. With NO_COLOR absent from the environment (setUp
        // guarantees that), the shipped `getenv('NO_COLOR') !== ''` compared
        // FALSE !== '' — true — and forced every implicit run monochrome.
        // Unset must now be "no opinion": the probe answers, TERM says color.
        putenv('TERM=xterm-256color');
        $this->assertTrue($this->invokeStatic('terminalSupportsColor'));

        RenderCommand::setTerminalCheckCallback(fn () => true);
        [$result, $payload] = $this->runPrint("# Hello\n\nWorld", [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b[38;2;", $payload, 'default on a color terminal must be the ansi theme');
    }

    public function testDumbTerminalIsColorlessBeforeTheProbe(): void
    {
        // 092: TERM=dumb is answered by the cheap env facts now (it used to
        // pay an infocmp fork for the same verdict).
        putenv('TERM=dumb');
        $this->assertFalse($this->invokeStatic('terminalSupportsColor'));
    }

    public function testAwaitedColorReportIsAProbeReportForAColorTerminal(): void
    {
        // Drives the real await (no seam). A regression that hands back the
        // PromiseInterface instead of the settled ProbeReport would make
        // ->has() throw, and terminalSupportsColor()'s catch would then
        // answer color-on for every implicit run, so pin the type directly.
        putenv('TERM=vt100');
        $report = $this->invokeStatic('awaitTerminalReport');
        $this->assertInstanceOf(ProbeReport::class, $report);
        $this->assertFalse($report->has(Capability::NoColor));
    }

    public function testAwaitedColorReportCarriesNoColorVerdictThroughTheAwait(): void
    {
        // The env verdict short-circuits TERM=dumb before the await in
        // production, so this calls the await directly to prove the report it
        // returns carries the NoColor verdict the caller reads.
        putenv('TERM=dumb');
        $report = $this->invokeStatic('awaitTerminalReport');
        $this->assertInstanceOf(ProbeReport::class, $report);
        $this->assertTrue($report->has(Capability::NoColor));
    }

    public function testEmptyNoColorIsRestoredAsEmptyAfterTheAwaitedProbe(): void
    {
        // An EMPTY NO_COLOR takes no position, so the implicit chain must
        // still color through the awaited report. The hide around that await
        // has to put the empty value back afterwards: a restore that unsets
        // the variable is visible to every later reader of the environment.
        putenv('NO_COLOR=');
        putenv('TERM=vt100');
        $this->assertTrue($this->invokeStatic('terminalSupportsColor'));
        $this->assertSame('', getenv('NO_COLOR'));
    }

    public function testProbeIsConsultedAfterEnvVerdictOrder(): void
    {
        // Structural anti-regression: the environment verdict must be read
        // BEFORE the awaited color report (awaitTerminalReport(), which wraps
        // AsyncProbe::report()) inside terminalSupportsColor(), and the probe
        // must remain reachable (a verdict of null falls through).
        // 092 adds a middle leg: the cheap color-capability env facts answer
        // between the verdict and the fork (CALIBER rule-10 order).
        $src = implode('', array_slice(
            file((string) (new ReflectionMethod(RenderCommand::class, 'terminalSupportsColor'))->getFileName()),
            (new ReflectionMethod(RenderCommand::class, 'terminalSupportsColor'))->getStartLine() - 1,
            (new ReflectionMethod(RenderCommand::class, 'terminalSupportsColor'))->getEndLine()
                - (new ReflectionMethod(RenderCommand::class, 'terminalSupportsColor'))->getStartLine() + 1
        ));
        $verdict    = strpos($src, 'colorDecisionFromEnvironment()');
        $capability = strpos($src, 'colorCapableFromEnvironment()');
        $probe      = strpos($src, 'awaitTerminalReport()');
        $this->assertNotFalse($verdict);
        $this->assertNotFalse($capability);
        $this->assertNotFalse($probe);
        $this->assertLessThan($capability, $verdict, 'env verdict must short-circuit before the capability facts');
        $this->assertLessThan($probe, $capability, 'cheap capability facts must short-circuit before the probe fork');
        // And the whole `!== ''` inversion shape must never reappear.
        $this->assertStringNotContainsString("getenv('NO_COLOR') !== ''", $src);
    }

    public function testColorCapableEnvFactsMatrix(): void
    {
        // 092 unit face: TERM/COLORTERM answers, with dumb outranking the
        // truecolor fast-path and no-answer falling through to the probe.
        putenv('TERM=dumb');
        putenv('COLORTERM=truecolor');
        $this->assertFalse($this->invokeStatic('colorCapableFromEnvironment'), 'dumb stays colorless even beside COLORTERM');

        putenv('TERM=xterm');
        $this->assertTrue($this->invokeStatic('colorCapableFromEnvironment'), 'COLORTERM=truecolor answers before any fork');

        putenv('COLORTERM=24Bit');
        $this->assertTrue($this->invokeStatic('colorCapableFromEnvironment'), '24bit is the same answer, case-insensitively');

        putenv('COLORTERM=');
        putenv('TERM=Xterm-256COLOR');
        $this->assertTrue($this->invokeStatic('colorCapableFromEnvironment'), 'the *-color TERM family is color capable');

        putenv('COLORTERM=banana');
        putenv('TERM=xterm');
        $this->assertNull($this->invokeStatic('colorCapableFromEnvironment'), 'a junk COLORTERM takes no position');

        putenv('COLORTERM');
        putenv('TERM');
        $this->assertNull($this->invokeStatic('colorCapableFromEnvironment'), 'no env answer falls through to the probe');
    }

    public function testNoColorSpecHonorsZeroAndIgnoresEmpty(): void
    {
        // no-color.org: ANY non-empty value disables, including "0".
        putenv('NO_COLOR=0');
        $this->assertFalse($this->invokeStatic('colorDecisionFromEnvironment'));
        // Empty means "not set" for the verdict; the probe decides.
        putenv('NO_COLOR=');
        putenv('TERM=xterm-256color');
        $this->assertNull($this->invokeStatic('colorDecisionFromEnvironment'));
        $this->assertTrue($this->invokeStatic('terminalSupportsColor'));
    }

    public function testClicolorForceWinsOverNoColor(): void
    {
        // House ladder step: a force variable outranks NO_COLOR, and force
        // decorates even when the stream is not a terminal.
        putenv('NO_COLOR=1');
        putenv('CLICOLOR_FORCE=1');
        $this->assertTrue($this->invokeStatic('colorDecisionFromEnvironment'));

        RenderCommand::setTerminalCheckCallback(fn () => false);
        [$result, $payload] = $this->runPrint("# Hello", [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b[", $payload, 'CLICOLOR_FORCE decorates pipes');
    }

    public function testNoAnsiFlagStripsDecorationOnATty(): void
    {
        // --no-ansi is a decoration veto independent of tty-ness.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        $input = $this->createMock(InputInterface::class);
        $input->method('hasOption')->willReturnMap([['no-ansi', true], ['ansi', true]]);
        $input->method('getOption')->willReturnMap([['no-ansi', true], ['ansi', false]]);
        $output = $this->createMock(OutputInterface::class);
        $output->method('isDecorated')->willReturn(true);
        $this->assertFalse($this->invokeStatic('decoratedOutput', [$input, $output]));
    }

    public function testAnsiFlagDecoratesAPipe(): void
    {
        RenderCommand::setTerminalCheckCallback(fn () => false);
        $input = $this->createMock(InputInterface::class);
        $input->method('hasOption')->willReturnMap([['no-ansi', true], ['ansi', true]]);
        $input->method('getOption')->willReturnMap([['no-ansi', false], ['ansi', true]]);
        $output = $this->createMock(OutputInterface::class);
        $this->assertTrue($this->invokeStatic('decoratedOutput', [$input, $output]));
    }

    public function testExplicitAnsiThemeIsAChoiceNotTheDefault(): void
    {
        // KM8: 'ansi' used to double as the option default AND the no-choice
        // sentinel, so `--theme ansi` fell into the downgrade branch and the
        // theme the flag names could never be selected on a colorless probe.
        RenderCommand::setTerminalCheckCallback(fn () => true);
        RenderCommand::setColorProbeCallback(fn () => false);
        [$result, $payload] = $this->runPrint("# Hello", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'ansi'], // EXPLICIT ansi
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b[38;2;", $payload, 'explicit --theme ansi must paint even when the probe refuses color');
    }

    public function testAsciiThemeIsSelectableByName(): void
    {
        // KM10 reachable-acessibility face: the ascii arm exists in pickTheme.
        [$result, $payload] = $this->runPrint("# Hello\n\nWorld **bold**.", [
            ['theme-config', ''],
            ['style', null],
            ['theme', 'ascii'],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString("\x1b[1m", $payload);
        $this->assertDoesNotMatchRegularExpression('/\x1b\[(?:3[0-9]|4[0-9]|9[0-9]|38;|48;)[0-9;]*m/', $payload);
    }

    public function testPrintPathWritesRawUntouchedDocumentBytes(): void
    {
        // KC2: the print path previously handed the rendered document to the
        // Symfony formatter via writeln(), which ATE <info>…</info> tags,
        // restyled document text, and — the security face — INTERPRETED
        // hostile inline-HTML <href=…> tags into live OSC 8 links, bypassing
        // sugar-markdown's refused-scheme gate. OUTPUT_RAW makes the write a
        // byte conduit. Every claim here is red under the old writeln path
        // (formatter consumed/restyled the tags) and green under OUTPUT_RAW.
        RenderCommand::setTerminalCheckCallback(fn () => false);
        $doc = "Before <info>keepme</info> after\n\n"
            . "Closing </error> alone.\n\n"
            . "X <fg=red;options=bold>Y</fg> Z\n\n"
            . "<href=javascript:alert(1)>click</href> end";
        [$result, $payload, $newline, $type] = $this->runPrintCapturingArgs($doc, [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame(OutputInterface::OUTPUT_RAW, $type, 'document bytes must bypass the formatter entirely');
        $this->assertStringContainsString('<info>keepme</info>', $payload);
        $this->assertStringContainsString('</error> alone.', $payload);
        $this->assertStringContainsString('<fg=red;options=bold>Y</fg>', $payload);
        $this->assertStringContainsString('<href=javascript:alert(1)>click</href>', $payload);
        // The formatter's interpretation (green SGR / live OSC-8) must be absent.
        $this->assertStringNotContainsString("\x1b[32m", $payload);
        $this->assertStringNotContainsString("\x1b]8;;javascript:", $payload);
        // Newline etiquette: append only when the render lacks a trailing one.
        $this->assertSame(str_ends_with($payload, "\n") === false, $newline);
    }

    public function testPrintPathAppendsNoNewlineAfterNewlineTerminatedRender(): void
    {
        // The other half of the str_ends_with arm: find content whose plain
        // render already ends in \n and prove no extra newline is requested.
        // A hard line-break list item ends the document with a newline even
        // after padding trim; if the render shape ever changes, the test
        // still pins the invariant (flag == !ends-with-newline) truthfully.
        RenderCommand::setTerminalCheckCallback(fn () => false);
        $doc = "- one\n- two\n";
        [$result, $payload, $newline, $type] = $this->runPrintCapturingArgs($doc, [
            ['theme-config', ''],
            ['style', null],
            ['theme', null],
            ['width', 0],
            ['pager', false],
            ['no-hyperlinks', false],
        ]);
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertSame(OutputInterface::OUTPUT_RAW, $type);
        $this->assertSame(str_ends_with($payload, "\n") === false, $newline);
    }

    public function testStdinLaneRefusesEmptyInputByName(): void
    {
        // Use a pipe that we control — php://temp is seekable and not a TTY.
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        // Stream is seekable but empty: the retired loadInput() answered null.
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->invokeStatic('readDocument', ['', $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testStdinLaneReadsPipedDocument(): void
    {
        // Use a pipe that we control — php://temp is seekable and not a TTY.
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, "# Hello from stdin");
        fseek($stream, 0); // Rewind so the gate reads from the start.
        $result = $this->invokeStatic('readDocument', ['', $stream]);
        fclose($stream);
        $this->assertSame("# Hello from stdin", $result);
    }

    public function testStdinLaneReadsSmallDocumentWithinTheCap(): void
    {
        // Carried over from the retired bounded-read pin: a small stream
        // still reads after the cap is enforced.
        $small = fopen('php://temp', 'r+');
        $this->assertNotFalse($small);
        fwrite($small, "# ok\n");
        fseek($small, 0);
        try {
            $this->assertSame("# ok\n", $this->invokeStatic('readDocument', ['', $small]));
        } finally {
            fclose($small);
        }
    }

    public function testStdinLaneRefusesBinaryPayloadTheRetiredHelperPassedThrough(): void
    {
        // Regression (SEC-05): loadInput() read piped bytes with no binary
        // refusal. The stdin lane must refuse a NUL-bearing payload.
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, "# head\x00tail");
        fseek($stream, 0);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/not a text file/');
            $this->invokeStatic('readDocument', ['', $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testExecuteUnreadableThemeConfigIsUsageError(): void
    {
        // KM5/KM21: this used to throw a raw InvalidArgumentException out of
        // execute() and print a multi-line Symfony exception block naming
        // RenderCommand.php and the line number. It is a refusal now: one
        // error line, INVALID exit code, no usage dump.
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "# Hello");
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->with('file')->willReturn($tmp);
            $input->method('getOption')->willReturnMap([
                ['theme-config', '/no/such/theme.json'],
                ['style', null],
                ['theme', 'ansi'],
                ['width', 0],
                ['pager', false],
                ['no-hyperlinks', false],
            ]);

            $captured = '';
            $output   = $this->createMock(OutputInterface::class);
            $output->method('writeln')->willReturnCallback(
                static function ($messages) use (&$captured): void {
                    $captured .= (string) $messages;
                }
            );

            $command = new RenderCommand();
            $result  = $this->invokeExecute($command, $input, $output);
            $this->assertSame(Command::INVALID, $result);
            $this->assertStringContainsString('theme config not readable', $captured);
            $this->assertStringContainsString('/no/such/theme.json', $captured);
        } finally {
            unlink($tmp);
        }
    }

    public function testExecuteRejectsOversizedThemeConfig(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
        $this->assertNotFalse($tmp);
        file_put_contents($tmp, "# Hello");
        $configTmp = tempnam(sys_get_temp_dir(), 'mdview-config-');
        $this->assertNotFalse($configTmp);
        // Valid JSON that WOULD decode fine, but exceeds the 1 MB byte cap.
        // Without the cap the decoder happily accepts it (the extra 'pad' key
        // is ignored); with the cap it is rejected before ever being decoded.
        // Reverting the cap makes this input load successfully -> no error
        // line and rc SUCCESS -> this test fails, which is exactly what pins
        // the guard in place.
        $huge = '{"paragraph":{"fg":"white","bg":"black"},"pad":"' . str_repeat('a', 1_000_001) . '"}';
        file_put_contents($configTmp, $huge);
        try {
            $input = $this->createMock(InputInterface::class);
            $input->method('getArgument')->with('file')->willReturn($tmp);
            $input->method('getOption')->willReturnMap([
                ['theme-config', $configTmp],
                ['style', null],
                ['theme', 'ansi'],
                ['width', 0],
                ['pager', false],
                ['no-hyperlinks', false],
            ]);

            $captured = '';
            $output   = $this->createMock(OutputInterface::class);
            $output->method('writeln')->willReturnCallback(
                static function ($messages) use (&$captured): void {
                    $captured .= (string) $messages;
                }
            );

            $command = new RenderCommand();
            $result  = $this->invokeExecute($command, $input, $output);
            $this->assertSame(Command::INVALID, $result);
            $this->assertStringContainsString('exceeds 1000000 bytes', $captured);
        } finally {
            unlink($tmp);
            unlink($configTmp);
        }
    }

    public function testBuildPagerModelWiresContentAndSize(): void
    {
        $rendered = "line1\nline2\nline3";
        $cols = 80;
        $rows = 5;

        $method = new \ReflectionMethod(RenderCommand::class, 'buildPagerModel');
        $method->setAccessible(true);

        $model = $method->invoke(null, $rendered, $cols, $rows);

        $this->assertInstanceOf(MdViewModel::class, $model);
        // View should contain the rendered content.
        $this->assertStringContainsString('line1', $model->view());
        // The model should not be exited initially.
        $this->assertFalse($model->isExited());
    }

    public function testBuildPagerModelCarriesTheReflowClosureIntoTheModel(): void
    {
        $model = $this->invokeStatic('buildPagerModel', ["l1\nl2", 80, 10, '', static fn (int $c): string => "R{$c}"]);

        [$grown] = $model->update(new \SugarCraft\Core\Msg\WindowSizeMsg(33, 10));

        $this->assertSame(['R33'], $grown->viewport->lines, 'the resize leg must run the render-at-cols closure');
    }

    public function testBuildPagerModelDocumentModeAddsTheHeader(): void
    {
        $method = new \ReflectionMethod(RenderCommand::class, 'buildPagerModel');
        $method->setAccessible(true);

        $model = $method->invoke(null, "line1\nline2", 40, 6, 'doc.md');

        $header = \explode("\n", $model->view())[0];
        $this->assertStringContainsString('doc.md', $header);
        $this->assertStringContainsString('%', $header);
        $this->assertSame(5, $model->viewport->height, 'the header row is reserved inside the model');
    }

    public function testPagerArmsTheTtyKeyboardAndMouseWheel(): void
    {
        // KM3: piped stdin used to leave the pager a dead keyboard; openTty
        // re-opens /dev/tty. The wheel needs CellMotion — the Viewport has
        // handled MouseWheelMsg all along, Program simply never delivered it.
        $method = new \ReflectionMethod(RenderCommand::class, 'execute');
        $slice  = \implode("\n", \array_slice(
            \file($method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1,
        ));

        $this->assertMatchesRegularExpression('/openTty:\s*true/', $slice);
        $this->assertMatchesRegularExpression('/mouseMode:\s*MouseMode::CellMotion/', $slice);
    }

    public function testPagerFileWatchIsWiredIntoTheExecuteBranch(): void
    {
        // CLI half of the auto-reload wiring: execute() must hoist the file argument
        // and arm the pump ONLY for a file pager — stdin has nothing to
        // watch. Source-scan pin (house idiom): the wiring is a Program
        // branch that cannot be unit-invoked without blocking on run().
        $method = new ReflectionMethod(RenderCommand::class, 'execute');
        $lines  = array_slice(
            file((string) $method->getFileName()),
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        );
        $body = implode('', $lines);

        $this->assertMatchesRegularExpression(
            '/\$fileArg\s*=\s*\(string\)\s*\(\$input->getArgument\([\'"]file[\'"]\)/',
            $body,
            'execute() must hoist the file argument once for both branches'
        );
        $this->assertMatchesRegularExpression(
            '/\$isLocal\s*=\s*\$fileArg\s*!==\s*[\'"]{2}\s*&&\s*HttpFetch::isRemote\(\$fileArg\)\s*===\s*false;/',
            $body,
            'the watch door is opened for local files only — a URL argument is never remote-armed'
        );
        $this->assertMatchesRegularExpression(
            '/if \(\$isLocal\) \{\s*\$model = self::armPagerWatch\(\$model, \$fileArg, \$renderer,\s*\$input->getOption\(\'adaptive-watch\'\) === true\);/',
            $body,
            'the pager branch must arm the watch behind the local-file gate, flag threaded'
        );
        $this->assertMatchesRegularExpression(
            '/self::buildPagerModel\([^)]*\$isLocal \? basename\(\$fileArg\) : [\'"]{2}[^)]*\);/',
            $body,
            'the status header names a document only in local-file mode'
        );
        $this->assertSame(1, substr_count($body, 'self::armPagerWatch('), 'exactly one arming call site');
    }

    public function testArmPagerWatchReloadsThroughTheLiveRenderer(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mdview-arm-') . '.md';
        file_put_contents($path, "# Alpha Title\n\nfirst body\n");

        try {
            $renderer = new Renderer(Theme::dark(), 60);
            $method   = new ReflectionMethod(RenderCommand::class, 'armPagerWatch');
            $method->setAccessible(true);
            $model = $method->invoke(null, MdViewModel::fromContent('stale', 60, 10), $path, $renderer);

            $this->assertTrue($model->isWatching());

            file_put_contents($path, "# Bravo Title\n\nsecond body\n");
            clearstatcache();

            [$detect, $cmd] = $model->update(new ReloadTickMsg());
            $this->assertNotNull($cmd, 'arming the watch keeps the re-arm chain alive');
            $this->assertTrue($detect->pendingReload, 'the sweep tick detects; the next tick applies');

            [$reloaded, ] = $detect->update(new ReloadTickMsg());
            $this->assertSame(1, $reloaded->reloadCount);
            // Re-rendered through the live Renderer, not copied verbatim:
            // headings reach the view styled but text intact.
            $view = $reloaded->view();
            $this->assertStringContainsString('Bravo Title', $view);
            $this->assertStringNotContainsString('Alpha Title', $view);
        } finally {
            @unlink($path);
        }
    }

    // --- usage-error contract (KM5 / KM11 / KM12 / KM21) -------------------

    /**
     * Default option rows for execute() probes, with per-name overrides.
     *
     * @param array<string,mixed> $overrides
     *
     * @return list<array{0:string,1:mixed}> rows for willReturnMap
     */
    private function optionMap(array $overrides = []): array
    {
        $base = [
            'theme-config'  => '',
            'style'         => null,
            'theme'         => null,
            'width'         => 0,
            'pager'         => false,
            'no-hyperlinks' => false,
            'show-front-matter' => false,
        ];
        $merged = array_merge($base, $overrides);
        return array_map(
            static fn(string $name, mixed $value): array => [$name, $value],
            array_keys($merged),
            $merged
        );
    }

    /**
     * Run execute() in print mode and capture every writeln() line the
     * command emits (writeError falls back to the given output for plain
     * OutputInterface mocks, so error lines are visible here).
     *
     * @param list<array{0:string,1:mixed}> $optionRows
     * @param array<string,mixed>           $argumentMap
     *
     * @return array{0:int,1:string} exit code + concatenated writeln payload
     */
    private function runUsageRun(?string $content, array $optionRows, array $argumentMap = []): array
    {
        $tmp = null;
        if ($content !== null) {
            $tmp = tempnam(sys_get_temp_dir(), 'mdview-');
            $this->assertNotFalse($tmp);
            file_put_contents($tmp, $content);
        }
        try {
            $input = $this->createMock(InputInterface::class);
            $capturedFile = $tmp;
            $input->method('getArgument')->willReturnCallback(
                static fn(string $name): mixed => $argumentMap[$name] ?? ($name === 'file' ? $capturedFile : null)
            );
            $input->method('getOption')->willReturnMap($optionRows);

            $captured = '';
            $output   = $this->createMock(OutputInterface::class);
            $output->method('writeln')->willReturnCallback(
                static function ($messages) use (&$captured): void {
                    $captured .= (string) $messages;
                }
            );
            $output->method('write')->willReturnCallback(
                static function ($messages): void {
                    // Success payload — not captured; usage probes assert rc.
                }
            );

            return [$this->invokeExecute(new RenderCommand(), $input, $output), $captured];
        } finally {
            if ($tmp !== null) {
                unlink($tmp);
            }
        }
    }

    public function testMissingFileNamesThePath(): void
    {
        // glow names the path ("open <path>: no such file"); mdview must too.
        [$rc, $msg] = $this->runUsageRun(null, $this->optionMap(), ['file' => '/no/such/dir/candy-mdview-x.md']);
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('candy-mdview-x.md', $msg);
        $this->assertStringContainsString('no such file', $msg);
    }

    public function testDirectoryArgumentFailsLoudly(): void
    {
        // KM4 keystone (finding 037 shape): `candy-mdview docs/` used to
        // "succeed" — directory reads returned string(0), passed the
        // is_string gate, and rendered an empty document with exit code 0.
        // The exit-code lie is now a named refusal; a directory WITH a
        // resolvable document renders instead (see the S23 legs below).
        $dir = sys_get_temp_dir() . '/mdview-empty-' . uniqid('', true);
        $this->assertTrue(mkdir($dir, 0777, true));
        [$rc, $msg] = $this->runUsageRun(null, $this->optionMap(), ['file' => $dir]);
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString($dir, $msg);
        $this->assertStringContainsString('no Markdown document', $msg);
        $this->assertStringContainsString('looked for README.md', $msg);
        rmdir($dir);
    }

    public function testDirectoryArgumentRendersItsReadmeWithAnnounce(): void
    {
        // glow's second invocation form lands: README.md wins, the render
        // rides the ordinary file door, STDERR names the chosen file.
        $dir = $this->makeDir(['README.md' => "# Readme Chosen\n\nbody text\n", 'other.md' => 'ignored']);
        [$rc, $payload, $errors] = $this->runCaptureWrite($dir);
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertStringContainsString('Readme Chosen', $this->plainText($payload));
        $this->assertStringContainsString('rendering README.md from directory argument', $errors);
        $this->assertStringContainsString($dir, $errors);
        $this->assertStringNotContainsString('other.md', $errors);
        $this->rrmdir($dir);
    }

    public function testDirectorySearchOrderMarkdownThenIndexThenSingleMd(): void
    {
        $dir = $this->makeDir(['README.markdown' => "# Second Form\n"]);
        [$rc, , $errors] = $this->runCaptureWrite($dir);
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertStringContainsString('rendering README.markdown', $errors);
        $this->rrmdir($dir);

        $dir = $this->makeDir(['index.md' => "# Third Form\n"]);
        [$rc, , $errors] = $this->runCaptureWrite($dir);
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertStringContainsString('rendering index.md', $errors);
        $this->rrmdir($dir);

        // A lone non-standard name is unambiguous and gets chosen; README.md
        // still outranks it.
        $dir = $this->makeDir(['notes.md' => "# Sole Doc\n"]);
        [$rc, $payload, $errors] = $this->runCaptureWrite($dir);
        $this->assertSame(Command::SUCCESS, $rc);
        $this->assertStringContainsString('rendering notes.md', $errors);
        $this->assertStringContainsString('Sole Doc', $this->plainText($payload));
        $this->rrmdir($dir);

        $dir = $this->makeDir(['index.md' => "# Rank\n", 'notes.md' => "no\n"]);
        [, , $errors] = $this->runCaptureWrite($dir);
        $this->assertStringContainsString('rendering index.md', $errors);
        $this->rrmdir($dir);
    }

    public function testAmbiguousDirectoryRefusesNamingCandidates(): void
    {
        $dir = $this->makeDir(['alpha.md' => "a\n", 'beta.md' => "b\n", 'todo.txt' => 'x']);
        [$rc, , $errors] = $this->runCaptureWrite($dir);
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('no single document', $errors);
        $this->assertStringContainsString('alpha.md, beta.md', $errors);
        $this->assertStringContainsString($dir, $errors);
        $this->assertStringNotContainsString('todo.txt', $errors);
        $this->rrmdir($dir);
    }

    /** @param array<string,string> $files */
    private function makeDir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/mdview-dir-' . uniqid('', true);
        $this->assertTrue(mkdir($dir, 0777, true));
        foreach ($files as $name => $bytes) {
            file_put_contents($dir . '/' . $name, $bytes);
        }

        return $dir;
    }

    private function rrmdir(string $dir): void
    {
        foreach ((array) glob($dir . '/*') as $f) {
            unlink((string) $f);
        }
        rmdir($dir);
    }

    /**
     * Run execute() with a raw file argument and capture BOTH channels
     * (write payload + writeln lines). Plain theme: deterministic bytes.
     *
     * @return array{0:int,1:string,2:string}
     */
    private function runCaptureWrite(string $fileArg): array
    {
        $input = $this->createMock(InputInterface::class);
        $input->method('getArgument')->willReturnCallback(
            static fn (string $name): mixed => $name === 'file' ? $fileArg : null
        );
        $input->method('getOption')->willReturnMap($this->optionMap(['theme' => 'plain']));

        $payload = '';
        $errors  = '';
        $output  = $this->createMock(OutputInterface::class);
        $output->method('write')->willReturnCallback(
            static function ($messages) use (&$payload): void {
                $payload .= (string) $messages;
            }
        );
        $output->method('writeln')->willReturnCallback(
            static function ($messages) use (&$errors): void {
                $errors .= (string) $messages;
            }
        );

        $method = new ReflectionMethod(RenderCommand::class, 'execute');
        $method->setAccessible(true);

        return [$method->invoke(new RenderCommand(), $input, $output), $payload, $errors];
    }

    private function plainText(string $ansi): string
    {
        return (string) preg_replace('/\e\[[0-9;]*m/', '', $ansi);
    }

    public function testBinaryFileIsRefused(): void
    {
        // KM11: a mistyped PNG/PDF/ELF path used to spray raw control bytes
        // at the terminal with SUCCESS. NUL bytes are conclusive refusal.
        [$rc, $msg] = $this->runUsageRun(str_repeat("\x7fELF\x00\x01\x02", 4), $this->optionMap());
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('not a text file', $msg);
    }

    public function testUnicodeDocumentStillRenders(): void
    {
        // The refusal must not become a gate against real text: multi-byte
        // UTF-8 (and its emoji) carry no C0 bytes and sail through.
        [$result, $payload] = $this->runPrint("# 日本語 ünïcode 😀 ok\n", $this->optionMap());
        $this->assertSame(Command::SUCCESS, $result);
        $this->assertStringContainsString('日本語', $payload);
        $this->assertStringContainsString('😀', $payload);
    }

    public function testInvalidWidthValuesAreUsageErrors(): void
    {
        // KM12 rider: `--width abc` / negatives used to silently become 0
        // (no-wrap, then hard truncation). Fail fast, name the value.
        foreach (['-5', 'abc', '99999999', '1.5', '1 2'] as $bad) {
            [$rc, $msg] = $this->runUsageRun('# Hello', $this->optionMap(['width' => $bad]));
            $this->assertSame(Command::INVALID, $rc, "width {$bad} must be a usage error");
            $this->assertStringContainsString('--width', $msg);
            $this->assertStringContainsString($bad, $msg);
        }
    }

    public function testOmittedWidthWrapsAtTerminalColumnsMinusTwoInStdoutMode(): void
    {
        // glow parity (finding 013): an omitted --width used to mean NO WRAP,
        // so a piped long paragraph ran off at 299 columns. Auto now means
        // min(terminal cols − 2, 80); with no tty the canonical Tty size
        // answers from COLUMNS/LINES, which this test pins to 30.
        $longLine = str_repeat('word ', 60) . 'end';
        putenv('COLUMNS=30');
        putenv('LINES=10');
        try {
            [$result, $payload] = $this->runPrint($longLine . "\n", $this->optionMap(['width' => null]));
        } finally {
            putenv('COLUMNS');
            putenv('LINES');
        }

        $this->assertSame(Command::SUCCESS, $result);
        $rows = explode("\n", $payload);
        $this->assertGreaterThan(2, count($rows), 'the auto width must actually wrap the paragraph');
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual(28, Width::of($row), 'auto wrap is COLUMNS(30) − 2: ' . var_export($row, true));
        }
    }

    public function testExplicitZeroAndOmittedWidthAreDistinctDoorsOnTheRealCli(): void
    {
        // Finding 090 in one subprocess pair: with no flag the document
        // wraps at the terminal-derived column, and `--width 0` still means
        // exactly one thing — no wrap. The Symfony default change (0→null)
        // is only observable through the real option parser, hence bin.
        $longLine = str_repeat('word ', 60) . 'end';
        putenv('COLUMNS=30');
        putenv('LINES=10');
        try {
            [$rcAuto, $auto]      = $this->runBinWithStdin($longLine . "\n", []);
            [$rcZero, $zeroPiped] = $this->runBinWithStdin($longLine . "\n", ['--width', '0']);
        } finally {
            putenv('COLUMNS');
            putenv('LINES');
        }

        $this->assertSame(0, $rcAuto);
        $this->assertSame(0, $rcZero);
        $autoRows = array_filter(explode("\n", $auto), static fn(string $r): bool => trim($r) !== '');
        $this->assertNotEmpty($autoRows);
        foreach ($autoRows as $row) {
            $this->assertLessThanOrEqual(28, Width::of($row), 'default width must follow COLUMNS − 2: ' . var_export($row, true));
        }
        $this->assertStringContainsString($longLine, $zeroPiped, '--width 0 must never gain a silent 80-column wrap');
    }

    public function testReflowIsArmedOnlyForAnUnpinnedWidth(): void
    {
        // The resize-reflow closure must key off the THREE-state width, not
        // the effective one: an explicit --width pins the document and a
        // resize may never silently re-wrap it.
        $body = (string) file_get_contents(dirname(__DIR__) . '/src/RenderCommand.php');
        $this->assertMatchesRegularExpression(
            '/\$reflowAt = \$width === null/',
            $body,
            'the reflow arm must test the raw (nullable) width, not the resolved column count'
        );
    }

    public function testUnknownThemeIsUsageErrorNotException(): void
    {
        // KM5: theme faults used to leave execute() as raw exceptions and
        // print the Symfony usage dump. One line, INVALID, names the theme.
        [$rc, $msg] = $this->runUsageRun('# Hello', $this->optionMap(['theme' => 'ZORG']));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('unknown theme: ZORG', $msg);
    }

    public function testThemeFaultIsReportedBeforeMissingInput(): void
    {
        // KM5 ordering (copywriter-M3): the shipped execute() validated the
        // input first, so `--theme=ZORG missingfile.md` only ever said
        // "no input" — the bogus flag was never seen. Flags now resolve
        // before the document read.
        [$rc, $msg] = $this->runUsageRun(null, $this->optionMap(['theme' => 'ZORG']), ['file' => '/no/such/qq.md']);
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('theme', $msg);
        $this->assertStringNotContainsString('no such file', $msg);
    }

    public function testEmptyStdinIsNamedDistinctly(): void
    {
        // Empty stdin and a tty stdin used to be one word. The injected
        // stream keeps this hermetic: no read of the runner's real STDIN.
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('standard input is empty');
            $this->invokeStatic('readDocument', ['', $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testBinaryStdinIsRefused(): void
    {
        $stream = fopen('php://temp', 'r+');
        $this->assertNotFalse($stream);
        fwrite($stream, "\x00\x01\x02binary");
        fseek($stream, 0);
        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('not a text file');
            $this->invokeStatic('readDocument', ['', $stream]);
        } finally {
            fclose($stream);
        }
    }

    public function testForgedEscapeBytesInArgvNeverReachTheErrorLine(): void
    {
        // KM21 (argv channel of the terminal-injection family): a crafted
        // `--theme=$'A\e[31mB'` used to land RAW in the error box, letting a
        // filename/theme emit live SGR at the user. Sanitize::cellValue
        // flattens every control byte to '·' (U+00B7) at the writeError choke.
        [$rc, $msg] = $this->runUsageRun('# Hello', $this->optionMap(['theme' => "A\x1b[31mB"]));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringNotContainsString("\x1b", $msg, 'no escape byte may reach the error line');
        $this->assertStringContainsString('unknown theme: A' . "\u{00B7}" . '[31mB', $msg);
    }

    public function testForgedOscBytesInArgvNeverReachTheErrorLine(): void
    {
        // OSC-8 face of the same channel: the injection must not be able to
        // mint a clickable hyperlink from inside the error box either.
        [$rc, $msg] = $this->runUsageRun('# Hello', $this->optionMap(['theme' => "\x1b]8;;http://evil\x07x"]));
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringNotContainsString("\x1b", $msg);
        $this->assertStringNotContainsString("\x07", $msg);
    }

    public function testFormatterTagsInPathsCannotRestyleTheErrorLine(): void
    {
        // OutputFormatter::escape neutralises `<…>` from user paths: a
        // missing file literally named <info>... cannot open a green block.
        [$rc, $msg] = $this->runUsageRun(null, $this->optionMap(), ['file' => '/tmp/mdview-<info>zz']);
        $this->assertSame(Command::INVALID, $rc);
        $this->assertStringContainsString('\\<info\\>', $msg, 'tags arrive backslash-escaped to the formatter');
        $this->assertStringContainsString('zz', $msg);
    }

    public function testStdinDefinitionIsGuardedBeforeUse(): void
    {
        // Structural pin (senior-m2, Law-1 ordering), re-pointed from the
        // retired loadInput() to its canonical successor: the stdin lane of
        // readDocument() must check defined('STDIN') before it reads STDIN.
        $ref  = new ReflectionMethod(RenderCommand::class, 'readDocument');
        $src  = implode('', array_slice(
            file((string) $ref->getFileName()),
            $ref->getStartLine() - 1,
            $ref->getEndLine() - $ref->getStartLine() + 1
        ));
        $guard = strpos($src, "defined('STDIN')");
        $use   = strpos($src, '$pipedStream ?? STDIN');
        $this->assertNotFalse($guard);
        $this->assertNotFalse($use);
        $this->assertLessThan($use, $guard, 'STDIN must be checked defined() before it is read');
    }

    /**
     * Finding 007: the fence is metadata, not prose — rendered as Markdown
     * the closing `---` turns `title: My Doc` into a setext heading. The
     * block never reaches the renderer on the file door.
     */
    public function testFrontMatterNeverReachesTheRenderedDocument(): void
    {
        [$rc, $writes] = $this->runPrintWrites(
            "---\ntitle: My Doc\ntags: [a, b]\n---\n\n# Head\nbody\n",
            ['theme' => 'plain', 'width' => 40]
        );

        self::assertSame(0, $rc);
        self::assertCount(1, $writes, 'without the flag the document is the only write');
        self::assertStringNotContainsString('title: My Doc', $writes[0]);
        self::assertStringNotContainsString('tags:', $writes[0]);
        self::assertStringContainsString('Head', $writes[0]);
        self::assertStringContainsString('body', $writes[0]);
    }

    public function testShowFrontMatterPrintsTheRawBlockAsFirstWrite(): void
    {
        [$rc, $writes] = $this->runPrintWrites(
            "---\ntitle: My Doc\ntags: [a, b]\n---\n\n# Head\nbody\n",
            ['theme' => 'plain', 'width' => 40, 'show-front-matter' => true]
        );

        self::assertSame(0, $rc);
        self::assertCount(2, $writes);
        self::assertSame("---\ntitle: My Doc\ntags: [a, b]\n---\n", $writes[0]);
        self::assertStringNotContainsString('title: My Doc', $writes[1]);
        self::assertStringContainsString('Head', $writes[1]);
    }

    public function testShowFrontMatterWithNoBlockWritesOnlyTheDocument(): void
    {
        [$rc, $writes] = $this->runPrintWrites(
            "# Head\nbody\n",
            ['theme' => 'plain', 'width' => 40, 'show-front-matter' => true]
        );

        self::assertSame(0, $rc);
        self::assertCount(1, $writes, 'the flag must not fabricate a block that is not there');
    }

    public function testSetextUnderlineDocumentSurvivesTheFrontMatterDoor(): void
    {
        // `---\ntext\n---` is thematic break + setext heading: every byte
        // must still reach the renderer.
        [$rc, $writes] = $this->runPrintWrites("---\ntext\n---", ['theme' => 'plain', 'width' => 40]);

        self::assertSame(0, $rc);
        self::assertCount(1, $writes);
        self::assertStringContainsString('text', $writes[0]);
        self::assertStringContainsString('────', $writes[0], 'the fence survives as a rendered rule, not deleted metadata');
    }

    public function testCliStdinReproPrintsOnlyHeadAndBody(): void
    {
        // P2's exact acceptance repro: piped front matter over the real
        // binary exits 0 and prints only Head+body.
        [$rc, $out, $err] = $this->runBinWithStdin(
            "---\ntitle: My Doc\ntags: [a, b]\n---\n\n# Head\nbody\n",
            ['--width', '40']
        );

        self::assertSame(0, $rc, 'stderr was: ' . $err);
        self::assertStringNotContainsString('title: My Doc', $out);
        self::assertStringContainsString('Head', $out);
        self::assertStringContainsString('body', $out);
    }

    public function testCliStdinShowFrontMatterFlagPrintsRawBlock(): void
    {
        [$rc, $out] = $this->runBinWithStdin(
            "---\ntitle: My Doc\ntags: [a, b]\n---\n\n# Head\nbody\n",
            ['--width', '40', '--show-front-matter']
        );

        self::assertSame(0, $rc);
        self::assertStringStartsWith("---\ntitle: My Doc\ntags: [a, b]\n---\n", $out);
        self::assertStringContainsString('Head', $out);
    }

    public function testAdaptiveWatchFlagIsDefinedAndArmsThePollingWatcherSurface(): void
    {
        $definition = (new RenderCommand())->getDefinition();
        $this->assertTrue($definition->hasOption('adaptive-watch'));
        $option = $definition->getOption('adaptive-watch');
        $this->assertFalse($option->isValueRequired(), 'a mode flip, not a value knob');
        $this->assertFalse($option->getDefault());

        $arm = (new \ReflectionMethod(RenderCommand::class, 'armPagerWatch'))->getClosure();
        $this->assertNotNull($arm);
        $renderer = new Renderer();
        $path = (string) tempnam(sys_get_temp_dir(), 'mdview-p9d-arm-');
        try {
            $fixed = $arm(MdViewModel::fromContent('x', 40, 5), $path, $renderer, false);
            $this->assertTrue($fixed->isWatching());
            $this->assertFalse($fixed->isAdaptiveWatch(), 'the flag-off call keeps the fixed 0.5 s pump (BC)');

            $adaptive = $arm(MdViewModel::fromContent('x', 40, 5), $path, $renderer, true);
            $this->assertTrue($adaptive->isAdaptiveWatch());
            $this->assertSame(1.0, $adaptive->watchDelaySeconds(), 'the CLI arm rides the primitive defaults (1 s floor)');
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function testAdaptiveWatchFlagIsConsultedOnceWhereTheWatchArms(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/RenderCommand.php');
        $this->assertSame(1, substr_count($src, "getOption('adaptive-watch')"));
        $this->assertStringContainsString('self::armPagerWatch($model, $fileArg, $renderer, ', $src, 'the execute() call threads the flag');
    }
}
