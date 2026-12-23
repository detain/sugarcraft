<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\TempDir;

/** In children, whose output is read from its end: swoole complains there about a relative TMPDIR before any code runs. */
final class TempDirTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        if (HostProc::windows()) {
            self::markTestSkipped('Windows does not read TMPDIR');
        }
        $this->base = (string) realpath(sys_get_temp_dir()) . '/tdt' . bin2hex(random_bytes(3));
        mkdir($this->base . '/tmp', 0o700, true);
        mkdir($this->base . '/home', 0o700);
        mkdir($this->base . '/elsewhere', 0o700);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            \SugarCraft\Code\Tests\Server\Support\ProtocolFixture::removeTree($this->base);
        }
    }

    public function testARelativeOneIsTheSameDirectoryFromEverywhere(): void
    {
        $code = 'require ' . var_export((string) (new \ReflectionClass(TempDir::class))->getFileName(), true) . ';'
            . TempDir::class . '::settle(); chdir("elsewhere"); echo " ", ' . TempDir::class . '::path(), " ", getenv("TMPDIR"), " ";';

        foreach (['tmp', './tmp', 'elsewhere/../tmp'] as $relative) {
            self::assertStringEndsWith(" {$this->base}/tmp {$this->base}/tmp ", $this->answerOf(['-r', $code], $relative));
        }
        self::assertStringEndsWith(" {$this->base}/gone {$this->base}/gone ", $this->answerOf(['-r', $code], 'gone'));
        self::assertStringEndsWith(' /no/such /no/such ', $this->answerOf(['-r', $code], '/no/such'), 'an absolute one stays as it is');
    }

    public function testBackgroundSessionsAreKeptInTheSameOneFromEverywhere(): void
    {
        $code = 'require ' . var_export((string) BackgroundSupervisor::autoloadPath(), true) . ';'
            . TempDir::class . '::settle(); chdir("elsewhere"); $class = ' . BackgroundSupervisor::class . '::class;'
            . 'echo " ", (new ReflectionProperty($class, "tempRoot"))->getValue(new $class()), " ";';

        self::assertStringEndsWith(" {$this->base}/tmp ", $this->answerOf(['-r', $code], 'tmp'));
    }

    public function testCandyCodeStartsWithAnAbsoluteOne(): void
    {
        $answer = $this->answerOf([\dirname(__DIR__, 2) . '/bin/candy-code', '-p', 'where'], 'tmp');

        self::assertStringContainsString('it is ' . $this->base . '/tmp.', $answer);
    }

    /** @param list<string> $arguments */
    private function answerOf(array $arguments, string $tmpdir): string
    {
        $process = proc_open(
            [\PHP_BINARY, ...$arguments],
            [0 => ['file', HostProc::devNull(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->base,
            [
                'PATH' => (string) getenv('PATH'),
                'HOME' => $this->base . '/home',
                'TMPDIR' => $tmpdir,
                'CANDY_CODE_MCP_DISABLE' => '1',
                'CANDY_CODE_BACKEND_CMD' => 'cat >/dev/null; echo "it is $TMPDIR."',
            ],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output === '' ? $errors : $output;
    }
}
