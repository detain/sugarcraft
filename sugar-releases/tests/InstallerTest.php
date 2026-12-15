<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\Installer;
use SugarCraft\Releases\SelfUpdate;

/**
 * The filesystem bargain, pinned where it now lives: preserve, carry the
 * captured mode, exchange, and consume the anchor on rollback. Every message
 * is captured through the translator seam (a KEY:params answer), so these
 * pins name the keys and parameters the engine printed before the split —
 * the words themselves belong to the lang pins.
 */
final class InstallerTest extends TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/sugar-releases-installer-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
        \mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->clearDirectory($this->root);
        @\rmdir($this->root);
    }

    public function testThePosixSwapPreservesCarriesModeAndExchanges(): void
    {
        $phar = $this->stage('tool.phar', 'OLD BYTES', 0644);
        $temp = $this->stage('tool.phar.tmp-fake', 'NEW BYTES', 0600);
        $sink = \fopen('php://memory', 'r+b');
        $this->assertNotFalse($sink);
        $log = [];

        $code = Installer::forPhar($phar)
            ->withWindows(false)
            ->withErrorStream($sink)
            ->withTranslator($this->collector($log))
            ->swap($temp, '1.0.0', '2.0.0', 0755);

        \rewind($sink);
        $written = (string) \stream_get_contents($sink);
        \fclose($sink);

        self::assertSame(SelfUpdate::EXIT_OK, $code);
        self::assertSame('NEW BYTES', \file_get_contents($phar));
        self::assertSame('OLD BYTES', \file_get_contents($phar . '.old'));
        self::assertSame(0755, \fileperms($phar) & 0777, 'rename published the temp mode the swap set');
        self::assertSame(0755, \fileperms($phar . '.old') & 0777, 'copy took the umask; chmod carried the live mode');
        self::assertFileDoesNotExist($temp);
        self::assertSame('selfupdate.installed', $log[0][0]);
        self::assertSame(['path' => $phar, 'from' => '1.0.0', 'to' => '2.0.0', 'old' => $phar . '.old'], $log[0][1]);
        self::assertSame("selfupdate.installed\n", $written, 'the collector renders keys; params are pinned in $log');
    }

    public function testAPreserveThatCannotCopyRefusesAndSweepsTheTemp(): void
    {
        $missing = $this->root . '/no-such-tool.phar';
        $temp = $this->stage('ghost.tmp', 'BYTES', 0600);
        $log = [];

        $code = Installer::forPhar($missing)
            ->withWindows(false)
            ->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($log))
            ->swap($temp, '1.0.0', '2.0.0', null);

        self::assertSame(SelfUpdate::EXIT_FAILURE, $code);
        self::assertSame('selfupdate.preserve_failed', $log[0][0]);
        self::assertFileDoesNotExist($temp, 'the refusal sweeps the verified temp it cannot install');
    }

    public function testRollbackConsumesTheAnchorAndReAssertsTheMode(): void
    {
        $phar = $this->stage('tool.phar', 'CURRENT', 0755);
        $old = $phar . '.old';
        $this->writeRaw($old, 'PREVIOUS');
        \chmod($old, 0600);
        $log = [];

        $code = Installer::forPhar($phar)
            ->withWindows(false)
            ->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($log))
            ->rollback(0755);

        self::assertSame(SelfUpdate::EXIT_OK, $code);
        self::assertSame('PREVIOUS', \file_get_contents($phar));
        self::assertFileDoesNotExist($old, 'one-shot: the rename takes the anchor');
        self::assertSame(0755, \fileperms($phar) & 0777, 'a legacy 0600 anchor cannot restore a looser-less mode');
        self::assertSame('selfupdate.rollback_restored', $log[0][0]);
    }

    public function testRollbackWithoutAnAnchorRefusesLoudly(): void
    {
        $phar = $this->stage('tool.phar', 'CURRENT', 0755);
        $log = [];

        $code = Installer::forPhar($phar)
            ->withWindows(false)
            ->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($log))
            ->rollback();

        self::assertSame(SelfUpdate::EXIT_FAILURE, $code);
        self::assertSame('selfupdate.rollback_missing', $log[0][0]);
        self::assertSame(['old' => $phar . '.old'], $log[0][1]);
    }

    public function testTheWindowsDanceStagesWithoutTouchingTheImage(): void
    {
        $phar = $this->stage('tool.phar', 'OLD BYTES', 0755);
        $temp = $this->stage('tool.phar.tmp-fake', 'NEW BYTES', 0600);
        $log = [];

        $code = Installer::forPhar($phar)
            ->withWindows(true)
            ->withErrorStream($this->memorySinkTo(null))
            ->withSwapLauncher(static fn (int $pid, string $new, string $phar): bool => true)
            ->withTranslator($this->collector($log))
            ->swap($temp, '1.0.0', '2.0.0', 0755);

        self::assertSame(SelfUpdate::EXIT_OK, $code);
        self::assertSame('OLD BYTES', \file_get_contents($phar), 'the running image survives this process');
        self::assertSame('NEW BYTES', \file_get_contents($phar . '.new'), 'the payload waits at the stage');
        self::assertSame('selfupdate.staged_windows', $log[0][0]);
        self::assertSame(['new' => $phar . '.new', 'old' => $phar . '.old', 'path' => $phar], $log[0][1]);
    }

    public function testAnUnspawnableHelperRefusesButKeepsTheStagedPayload(): void
    {
        $phar = $this->stage('tool.phar', 'OLD BYTES', 0755);
        $temp = $this->stage('tool.phar.tmp-fake', 'NEW BYTES', 0600);
        $log = [];

        $code = Installer::forPhar($phar)
            ->withWindows(true)
            ->withErrorStream($this->memorySinkTo(null))
            ->withSwapLauncher(static fn (): bool => false)
            ->withTranslator($this->collector($log))
            ->swap($temp, '1.0.0', '2.0.0', 0755);

        self::assertSame(SelfUpdate::EXIT_FAILURE, $code);
        self::assertFileExists($phar . '.new', 'the stage is the payload; the refusal must not destroy it');
        self::assertSame('selfupdate.swap_spawn_failed', $log[0][0]);
    }

    public function testOnlyWindowsRunsTheLeftoverAnnouncement(): void
    {
        $phar = $this->stage('tool.phar', 'BYTES', 0755);
        $this->writeRaw($phar . '.new', 'ABANDONED STAGE');
        $log = [];

        Installer::forPhar($phar)->withWindows(false)->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($log))->announceWindowsLeftover();
        self::assertSame([], $log, 'POSIX never stages; a .new there is not our leftovers');

        Installer::forPhar($phar)->withWindows(true)->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($log))->announceWindowsLeftover();
        self::assertSame('selfupdate.swap_leftover', $log[0][0]);
        self::assertSame(['new' => $phar . '.new'], $log[0][1]);
    }

    public function testTheAnchorQuestionsAnswerThePathContract(): void
    {
        $phar = $this->stage('tool.phar', 'BYTES', 0755);
        $installer = Installer::forPhar($phar);

        self::assertSame($phar . '.old', $installer->anchorPath());
        self::assertFalse($installer->anchorExists());
        $this->writeRaw($phar . '.old', 'X');
        self::assertTrue($installer->anchorExists(), 'existence is read live, not snapshotted');
    }

    public function testReportBytesCarryingEscapesAreSweptAtTheChoke(): void
    {
        $phar = $this->stage('tool.phar', 'BYTES', 0755);
        $this->writeRaw($phar . '.new', 'STAGE');
        $sink = \fopen('php://memory', 'r+b');
        $this->assertNotFalse($sink);

        Installer::forPhar($phar, 'tool')
            ->withWindows(true)
            ->withErrorStream($sink)
            ->withTranslator(static fn (string $key, array $params): string => "x\x1b]0;evil\x07y " . $key)
            ->announceWindowsLeftover();

        \rewind($sink);
        $written = (string) \stream_get_contents($sink);
        \fclose($sink);

        self::assertStringNotContainsString(\chr(27), $written, 'a forged OSC sequence must not survive the write');
        self::assertStringNotContainsString('evil', $written, 'an OSC payload rides the swept escape and dies with it');
        self::assertStringContainsString('swap_leftover', $written, 'clean text after the terminator survives byte-identical');
    }

    public function testTheAppParamRidesTheWordingOnlyWhenNamed(): void
    {
        $phar = $this->stage('tool.phar', 'CURRENT', 0755);
        $plainLog = [];

        Installer::forPhar($phar)
            ->withWindows(false)
            ->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($plainLog))
            ->rollback();

        self::assertSame('selfupdate.rollback_missing', $plainLog[0][0]);
        self::assertArrayNotHasKey('app', $plainLog[0][1], 'an unnamed installer invents no app');

        $namedLog = [];
        Installer::forPhar($this->root . '/ghost.phar', 'candy-x')
            ->withWindows(false)
            ->withErrorStream($this->memorySinkTo(null))
            ->withTranslator($this->collector($namedLog))
            ->swap($this->root . '/ghost.tmp', '1.0.0', '2.0.0', null);

        self::assertSame('selfupdate.preserve_failed', $namedLog[0][0]);
        self::assertSame('candy-x', $namedLog[0][1]['app'], 'the named host fills the param the catalog expects');
    }

    /** @param list<array{0:string,1:array<string,string>}> $log */
    private function collector(array &$log): \Closure
    {
        $log = [];

        return static function (string $key, array $params) use (&$log): string {
            $log[] = [$key, $params];

            return $key;
        };
    }

    private function stage(string $name, string $bytes, int $mode): string
    {
        $path = $this->root . '/' . $name;
        $this->writeRaw($path, $bytes);
        \chmod($path, $mode);

        return $path;
    }

    private function writeRaw(string $path, string $bytes): void
    {
        \file_put_contents($path, $bytes);
    }

    /** @return resource */
    private function memorySinkTo(mixed $unused)
    {
        $sink = \fopen('php://memory', 'r+b');
        $this->assertNotFalse($sink);

        return $sink;
    }

    private function clearDirectory(string $dir): void
    {
        foreach ((array) \scandir($dir) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @\unlink($dir . '/' . $entry);
            }
        }
    }
}
