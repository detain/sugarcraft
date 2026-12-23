<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** Runs the real programs in a broken installation. */
final class FatalReportTest extends TestCase
{
    /** @return iterable<string, array{string, int, string, string}> */
    public static function deaths(): iterable
    {
        foreach (['authorizer-check' => 2, 'authorizer-sql' => 1] as $program => $status) {
            yield "{$program}: a file is missing" => [$program, $status, "require __DIR__ . '/hunter2.php';", 'Error'];
            yield "{$program}: a class is missing" => [$program, $status, '', 'Error'];
            yield "{$program}: uncaught" => [$program, $status, "throw new RuntimeException('hunter2');", 'RuntimeException'];
            yield "{$program}: out of memory" => [$program, $status, "ini_set('memory_limit', '8M'); str_repeat('hunter2', 9999999);", 'E_ERROR'];
        }
    }

    #[DataProvider('deaths')]
    public function testAProgramThatDiesSaysWhereButNotWhy(string $program, int $status, string $autoload, string $kind): void
    {
        $dir = Scratch::dir('broken');
        try {
            $root = \dirname(__DIR__, 3);
            \mkdir($dir . '/bin');
            \mkdir($dir . '/vendor');
            \mkdir($dir . '/src/Authorization/Cli', 0755, true);
            \copy("{$root}/bin/{$program}", "{$dir}/bin/{$program}");
            @\copy("{$root}/src/Authorization/Cli/FatalReport.php", $dir . '/src/Authorization/Cli/FatalReport.php');
            Scratch::put($dir . '/vendor/autoload.php', "<?php\n{$autoload}\n");

            $process = \proc_open([\PHP_BINARY, "{$dir}/bin/{$program}", '--help'], [
                ['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', $dir . '/stderr', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            $out = (string) \stream_get_contents($pipes[1]);
            $exit = \proc_close($process);
            $err = (string) \file_get_contents($dir . '/stderr');

            self::assertSame([$status, ''], [$exit, $out]);
            self::assertMatchesRegularExpression("~^{$program}: internal error \\({$kind}, /.+:\\d+\\)\n\$~D", $err);
            self::assertStringNotContainsString('hunter2', $err);
        } finally {
            Scratch::remove($dir);
        }
    }

    public function testNoAutoloaderIsNotARefusal(): void
    {
        $dir = Scratch::dir('broken');
        try {
            \mkdir($dir . '/a/b/bin', 0755, true);
            \mkdir($dir . '/a/b/src/Authorization/Cli', 0755, true);
            $root = \dirname(__DIR__, 3);
            \copy("{$root}/bin/authorizer-check", $dir . '/a/b/bin/authorizer-check');
            @\copy("{$root}/src/Authorization/Cli/FatalReport.php", $dir . '/a/b/src/Authorization/Cli/FatalReport.php');
            $process = \proc_open([\PHP_BINARY, $dir . '/a/b/bin/authorizer-check'], [2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            self::assertStringContainsString('autoload.php', (string) \stream_get_contents($pipes[2]));
            self::assertSame(2, \proc_close($process), '1 would mean that the person is refused');
        } finally {
            Scratch::remove($dir);
        }
    }
}
