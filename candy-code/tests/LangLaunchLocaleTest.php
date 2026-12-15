<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Core\I18n\T;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tests\Support\FlushesLocaleMemoisedCataloguesTrait;

/**
 * The launch locale (audit 15b-14): `bin/candy-code` selects it from
 * LC_ALL / LC_MESSAGES / LANG before anything prints, so a shipped
 * `lang/<locale>.php` is what the user reads, and English answers for every
 * key it lacks.
 */
final class LangLaunchLocaleTest extends TestCase
{
    private const VARIABLES = ['LC_ALL', 'LC_MESSAGES', 'LANG'];

    /** @var array<string, array{0: mixed, 1: string|false}> */
    private array $saved = [];

    private string $localeBefore = 'en';

    private ?string $catalogue = null;

    use FlushesLocaleMemoisedCataloguesTrait;

    protected function setUp(): void
    {
        $this->localeBefore = T::locale();
        foreach (self::VARIABLES as $variable) {
            $this->saved[$variable] = [$_SERVER[$variable] ?? null, \getenv($variable)];
            unset($_SERVER[$variable]);
            \putenv($variable);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $variable => [$server, $env]) {
            if ($server === null) {
                unset($_SERVER[$variable]);
            } else {
                $_SERVER[$variable] = $server;
            }
            \putenv($env === false ? $variable : $variable . '=' . $env);
        }
        if ($this->catalogue !== null) {
            T::overrideNamespace('code', \dirname(__DIR__) . '/lang');
            self::flushLocaleMemoisedCatalogues();
            @\unlink($this->catalogue . '/en.php');
            @\unlink($this->catalogue . '/de.php');
            \rmdir($this->catalogue);
        }
        T::setLocale($this->localeBefore);
    }

    /**
     * @param array<string, string> $environment
     */
    #[DataProvider('environments')]
    public function testTheDecidingVariableSelectsTheLocale(array $environment, string $expected): void
    {
        foreach ($environment as $variable => $value) {
            $_SERVER[$variable] = $value;
        }

        self::assertSame($expected, Lang::useLaunchLocale());
        self::assertSame($expected, T::locale());
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: string}>
     */
    public static function environments(): iterable
    {
        yield 'nothing set' => [[], 'en'];
        yield 'LANG alone, encoding dropped' => [['LANG' => 'de_DE.UTF-8'], 'de-de'];
        yield 'LC_MESSAGES over LANG' => [['LC_MESSAGES' => 'fr_FR', 'LANG' => 'de_DE.UTF-8'], 'fr-fr'];
        yield 'LC_ALL over both' => [['LC_ALL' => 'pt_BR.UTF-8@x', 'LC_MESSAGES' => 'fr_FR', 'LANG' => 'de_DE'], 'pt-br'];
        yield 'an empty variable is unset' => [['LC_ALL' => '', 'LANG' => 'es_ES'], 'es-es'];
        yield 'LC_ALL=C decides, it is not skipped' => [['LC_ALL' => 'C', 'LANG' => 'de_DE'], 'en'];
        yield 'C.UTF-8' => [['LANG' => 'C.UTF-8'], 'en'];
        yield 'POSIX' => [['LANG' => 'POSIX'], 'en'];
        yield 'not a language tag' => [['LANG' => '/tmp/x'], 'en'];
    }

    public function testTheProcessEnvironmentIsReadWhenServerLacksIt(): void
    {
        \putenv('LANG=it_IT.UTF-8');

        self::assertSame('it-it', Lang::useLaunchLocale());
    }

    /**
     * End to end through the catalogue: the selected locale's file answers
     * the keys it carries, its base language is tried next, and English
     * answers the rest.
     */
    public function testTheSelectedCatalogueIsWhatLangTranslatesFrom(): void
    {
        $dir = \sys_get_temp_dir() . '/crush-lang-' . \bin2hex(\random_bytes(6));
        \mkdir($dir);
        $this->catalogue = $dir;
        \file_put_contents($dir . '/en.php', '<?php return require ' . \var_export(\dirname(__DIR__) . '/lang/en.php', true) . ';');
        \file_put_contents($dir . '/de.php', '<?php return ' . \var_export(['cli.serve.none' => '(keine)'], true) . ';');
        Lang::t('cli.serve.none');
        T::overrideNamespace('code', $dir);
        self::flushLocaleMemoisedCatalogues();

        $_SERVER['LANG'] = 'de_AT.UTF-8';
        self::assertSame('de-at', Lang::useLaunchLocale());

        self::assertSame('(keine)', Lang::t('cli.serve.none'), 'de-at falls back to de');
        self::assertSame('Run this command?', Lang::t('tui.permission.run_command'), 'a key de lacks answers in English');
        self::assertSame('Run this command?', Lang::inLocale('en', static fn (): string => Lang::t('tui.permission.run_command')));
        self::assertSame('(none)', Lang::inLocale('en', static fn (): string => Lang::t('cli.serve.none')), 'generated text pins English');
        self::assertSame('de-at', T::locale(), 'inLocale restores the launch locale');
    }

    /**
     * The binary selects the locale before it parses argv or writes a byte:
     * the parser's own refusals are translated text.
     */
    public function testTheBinarySelectsTheLocaleBeforeAnythingElseRuns(): void
    {
        $bin = (string) \file_get_contents(\dirname(__DIR__) . '/bin/candy-code');
        $afterGuard = \substr($bin, (int) \strpos($bin, "\nuse SugarCraft\\"));

        $select = \strpos($afterGuard, 'Lang::useLaunchLocale();');
        self::assertNotFalse($select, 'bin/candy-code never selects a locale');
        foreach (['ArgvParser::parse(', 'fwrite(', 'Bootstrap::', 'Help::'] as $later) {
            $at = \strpos($afterGuard, $later);
            self::assertNotFalse($at, "{$later} moved out of bin/candy-code");
            self::assertLessThan($at, $select, "the locale is selected after {$later}");
        }
    }

    /**
     * And it runs: a locale with no catalogue of its own prints the English
     * help, byte for byte.
     *
     * The child gets a PRIVATE 0700 home, not `/tmp` itself (ISS-125):
     * `HomeDirectory::owned()` rightly refuses a world-writable home, and the
     * route that then answers — the passwd fallback — points the child at the
     * developer's real `~/.candy-code`, which the launch writes a policy
     * snapshot into. A sandboxed HOME makes the refusal moot: the owned check
     * passes on a directory only this UID just created.
     */
    public function testALocaleWithNoCatalogueStillPrintsTheEnglishHelp(): void
    {
        $bin = \dirname(__DIR__) . '/bin/candy-code';
        $childHome = \sys_get_temp_dir() . '/lang_launch_home_' . \uniqid('', true);
        self::assertNotFalse(\mkdir($childHome, 0700, true));
        try {
            $env = ['LC_ALL' => 'xx_YY.UTF-8', 'PATH' => (string) \getenv('PATH'), 'HOME' => $childHome];
            $process = \proc_open([\PHP_BINARY, $bin, '--help'], [0 => ['file', HostProc::devNull(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            self::assertIsResource($process);
            $stdout = (string) \stream_get_contents($pipes[1]);
            \stream_get_contents($pipes[2]);
            \fclose($pipes[1]);
            \fclose($pipes[2]);

            self::assertSame(0, \proc_close($process));
            self::assertSame(Lang::inLocale('en', static fn (): string => Lang::t('cli.help.screen', ['stdin-cap' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL])), $stdout);
        } finally {
            $this->sweepChildHome($childHome);
        }
    }

    /**
     * S-X08 (candy-code-context-011): the deferral rows take the COUNT and a
     * whole sentence per plural class, so German inflects its own noun and
     * verb instead of receiving an English-shaped plural suffix.
     */
    public function testTheDeferralRowsInflectInGermanWithoutSplicedMorphemes(): void
    {
        $render = static fn (string $key, int $count): string => Lang::inLocale(
            'de',
            static fn (): string => Lang::t($key, ['count' => $count, 'list' => 'X (y)']),
        );

        self::assertSame('1 Anweisungsdatei wurde aus dem System-Prompt ausgeschlossen — X (y)', $render('cli.deferral.instruction_one', 1));
        self::assertSame('3 Anweisungsdateien wurden aus dem System-Prompt ausgeschlossen — X (y)', $render('cli.deferral.instruction_other', 3));
        self::assertStringContainsString('1 aktivierter Skill liegt', $render('cli.deferral.skill_one', 1));
        self::assertStringContainsString('2 aktivierte Skills liegen', $render('cli.deferral.skill_other', 2));
        self::assertStringNotContainsString('Skill s ', $render('cli.deferral.skill_other', 2));
    }

    /**
     * S-H09 (candy-code-host-013): the bundle refusal said a row "is refused
     * shell forms"; no locale may carry that broken passive, and the unlock
     * path ("trustedBundleCommands") survives every rewording.
     */
    public function testTheBundleRefusalKeepsItsGrammarAndItsWideningPath(): void
    {
        foreach (\glob(\dirname(__DIR__) . '/lang/*.php') ?: [] as $file) {
            $text = (string) (require $file)['host.command_shell.bundle_refused'];
            self::assertStringNotContainsString('is refused shell forms', $text, $file);
            self::assertStringContainsString('trustedBundleCommands', $text, $file);
        }
        self::assertStringContainsString(
            'A bundle command is not allowed shell forms unless',
            Lang::inLocale('en', static fn (): string => Lang::t('host.command_shell.bundle_refused', ['command' => 'x', 'name' => 'y'])),
        );
    }

    /**
     * S-X08 (leftover): the preset/override notice rows take the COUNT and a
     * whole sentence per plural class instead of an English `s` spliced onto a
     * translated noun.
     */
    public function testThePresetAndOverrideRowsInflectWithoutSplicedMorphemes(): void
    {
        $render = static fn (string $key, int $count): string => Lang::inLocale(
            'de',
            static fn (): string => Lang::t($key, ['count' => $count, 'list' => 'X']),
        );

        self::assertSame('1 eingebauter Befehl durch eine Befehlsdatei bei diesem Start ersetzt: X', $render('cli.noticerow.command_overrides_one', 1));
        self::assertSame('3 eingebaute Befehle durch eine Befehlsdatei bei diesem Start ersetzt: X', $render('cli.noticerow.command_overrides_other', 3));
        self::assertSame('2 fremde Agent-Dateien übersprungen: X', $render('cli.noticerow.foreign_preset_skip_other', 2));
        self::assertStringNotContainsString('Dateis', $render('cli.noticerow.agent_preset_skip_other', 2));
        self::assertStringNotContainsString('%', $render('cli.noticerow.agent_preset_shadow_other', 2));
    }

    /** Remove the launch's sandboxed home however deep the child wrote. */
    private function sweepChildHome(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($walker as $node) {
            $node->isDir() ? @\rmdir($node->getPathname()) : @\unlink($node->getPathname());
        }
        @\rmdir($dir);
    }
}
