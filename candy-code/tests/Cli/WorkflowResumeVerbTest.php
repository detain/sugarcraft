<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Providers\ModelMetadata;
use SugarCraft\Code\Tests\Support\ChildOpcache;
use SugarCraft\Code\Tests\Support\HostProc;

/**
 * `candy-code workflow resume` through the real command: a run is broken off in
 * every way there is, by a process of its own, and gone on with by another, by
 * its ID and by its workflow's name. A server on this machine stands in for the
 * model; what it answers is ruled by files beside it, and it notes what it was
 * asked.
 */
final class WorkflowResumeVerbTest extends TestCase
{
    /** What a wait fails after; nothing is expected to take this long. */
    private const BOUND_SECONDS = 45.0;

    private string $home;
    private string $project;

    /** @var resource|null */
    private $server = null;

    /** @var array<string, resource> */
    private array $children = [];

    protected function setUp(): void
    {
        if (HostProc::windows() || !\function_exists('posix_kill')) {
            self::markTestSkipped('needs POSIX signals');
        }
        $this->home = sys_get_temp_dir() . '/wf-resume-verb-' . bin2hex(random_bytes(6));
        $this->project = $this->home . '/project';
        mkdir($this->home . '/.candy-code/workflows', 0o700, true);
        mkdir($this->project, 0o700);
        $this->serve();
    }

    protected function tearDown(): void
    {
        if (!isset($this->home)) {
            return;
        }
        touch($this->home . '/go-on');
        foreach ([...$this->children, ...($this->server === null ? [] : [$this->server])] as $process) {
            if (\is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
        }
        self::removeWorkflowResumeTree($this->home);
    }

    /** @return iterable<string, array{string, string, ?int, int, string, bool}> the middle stage, what mends it, the signal that ends the run, its exit code, how it is left, by name */
    public static function brokenRuns(): iterable
    {
        $command = 'type: command, command: [test, -f, mended]';
        $agent = 'agent: coder, prompt: check it';
        foreach (['by ID' => false, 'by name' => true] as $how => $byName) {
            yield "a command failed, {$how}" => [$command, 'project/mended', null, 1, 'failed', $byName];
            yield "an agent failed, {$how}" => [$agent, 'mended', null, 1, 'failed', $byName];
            yield "the stage ran out of time, {$how}" => ["{$agent}, timeout: 2", 'go-on', null, 1, 'failed', $byName];
            yield "killed, {$how}" => [$agent, 'go-on', 9, 137, 'running', $byName];
            yield "Ctrl-C, {$how}" => [$agent, 'go-on', 2, 3, 'paused', $byName];
            yield "asked to end, {$how}" => [$agent, 'go-on', 15, 3, 'paused', $byName];
        }
    }

    #[DataProvider('brokenRuns')]
    public function testARunGoesOnWhereItWasBrokenOff(string $stage, string $mends, ?int $signal, int $exit, string $left, bool $byName): void
    {
        // A name in one format, an ID in the other: both name the run in both.
        $format = $byName ? ['--format', 'json'] : [];
        $this->workflow($stage);
        if ($mends === 'go-on') {
            touch($this->home . '/hang');
        }

        [$code, $out, $err] = $this->finish($this->start(['run', 'review', ...$format]), $signal);

        // Standard error has what the launch itself had to say before it.
        self::assertSame(1, preg_match('/' . ($byName ? '^' : '\A') . 'candy-code workflow run: review runs as (review-[0-9a-f]{8})$/m', $byName ? $err : $out, $started), $out . $err);
        $runId = $started[1];
        self::assertSame($exit, $code, $out . $err);
        self::assertSame(['look around'], $this->asked('look around'));
        if ($signal === null) {
            if ($byName) {
                $doc = $this->document($out);
                self::assertSame([$runId, $left, true], [$doc['run_id'], $doc['status'], $doc['resumable']]);
            } else {
                self::assertStringContainsString("review — failed (2 stages, {$runId})", $out);
                self::assertStringEndsWith("\nGo on with this run: candy-code workflow resume {$runId}\n", $out);
            }
        }
        $status = $this->document($this->finish($this->start(['status', $byName ? 'review' : $runId, '--format', 'json']))[1]);
        self::assertSame(['review', $runId], [$status['workflow'], $status['resume_id']]);

        touch($this->home . '/' . $mends);
        [$code, $out, $err] = $this->finish($this->start(['resume', $byName ? 'review' : $runId, ...$format]));

        self::assertSame(0, $code, $out . $err);
        self::assertStringContainsString("candy-code workflow resume: review runs as {$runId}\n", $byName ? $err : $out);
        self::assertSame([['look around'], ['tell of it']], [$this->asked('look around'), $this->asked('tell of it')], 'a finished stage is not run again');
        if ($byName) {
            $doc = $this->document($out);
            self::assertSame(['review', $runId, 'completed', false], [$doc['workflow'], $doc['run_id'], $doc['status'], $doc['resumable']]);
        } else {
            self::assertStringContainsString("candy-code workflow resume: review — completed (3 stages, {$runId})", $out);
            self::assertStringNotContainsString('Go on with this run', $out);
        }

        [$code, $out, $err] = $this->finish($this->start(['resume', $byName ? 'review' : $runId]));

        self::assertSame(1, $code);
        self::assertSame('', $out);
        self::assertFileDoesNotExist($this->home . '/.candy-code/cache/' . ModelMetadata::CACHE_FILE, 'nothing is fetched from outside');
        self::assertStringContainsString("{$runId}", $err);
        self::assertStringContainsString('completed, so there is nothing left to do', $err);
    }

    public function testANameDoesNotTakeUpAnOldFailureAndTheCandidatesAreNamed(): void
    {
        $this->workflow('type: command, command: [test, -f, mended]');
        $failed = $this->document($this->finish($this->start(['run', 'review', '--format', 'json']))[1])['run_id'];
        touch($this->project . '/mended');
        $later = $this->document($this->finish($this->start(['run', 'review', '--format', 'json']))[1])['run_id'];

        [$code, $out, $err] = $this->finish($this->start(['resume', 'review']));

        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString("'review' was not resumed: the last run of it here, {$later}, completed. Name the run to go on with by its ID:\n- {$failed}, started ", $err);
        self::assertStringContainsString('failed after 1 of 3 stages', $err);
        self::assertSame(0, $this->finish($this->start(['resume', $failed]))[0]);
    }

    public function testTheStatusOfARunSaysWhatHasToBePutRightFirst(): void
    {
        $this->workflow('type: command, command: [test, -f, mended]');
        $failed = $this->document($this->finish($this->start(['run', 'review', '--format', 'json']))[1])['run_id'];
        $file = $this->home . '/.candy-code/workflows/review.yaml';
        rename($file, $file . '.old');

        $told = "Workflow run {$failed} cannot go on: its workflow's file was called \"review\", and no workflow has that name here any more.";
        self::assertStringContainsString("\n{$told}", $this->finish($this->start(['status', $failed]))[1]);
        $status = $this->document($this->finish($this->start(['status', $failed, '--format', 'json']))[1]);
        self::assertNull($status['resume_id']);
        self::assertStringStartsWith($told, $status['obstacle']);
        [$code, $out, $err] = $this->finish($this->start(['resume', $failed]));
        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString($told, $err);
    }

    public function testACompletedRunSaysHowAnOptionalStageIsTriedAgain(): void
    {
        $this->workflow('optional: true, type: command, command: [test, -f, mended]');

        [$code, $out] = $this->finish($this->start(['run', 'review']));

        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/^What failed was optional .* edit that stage and resume the run: candy-code workflow resume review-[0-9a-f]{8}$/m', $out);
    }

    public function testOfTwoResumesAtOnceOneGoesOnAndTheOtherSaysSo(): void
    {
        $this->workflow('agent: coder, prompt: check it');
        $failed = $this->document($this->finish($this->start(['run', 'review', '--format', 'json']))[1])['run_id'];
        touch($this->home . '/mended');
        touch($this->home . '/hang');
        $first = $this->start(['resume', $failed]);
        $this->await('hangs', $first);

        [$code, $out, $err] = $this->finish($this->start(['resume', $failed]));

        self::assertSame([1, ''], [$code, $out]);
        self::assertMatchesRegularExpression('/(is running|already running|running in another process)/', $err);
        touch($this->home . '/go-on');
        self::assertSame(0, $this->finish($first)[0]);
        self::assertSame(['tell of it'], $this->asked('tell of it'));
    }

    private function workflow(string $middle): void
    {
        file_put_contents($this->home . '/.candy-code/workflows/review.yaml', <<<YAML
            name: review
            description: three stages, of which the second breaks
            stages:
              - {name: look, agent: coder, prompt: look around}
              - {name: check, {$middle}}
              - {name: tell, agent: coder, prompt: tell of it}

            YAML);
    }

    /**
     * How often a prompt was sent, as a list of it.
     *
     * @return list<string>
     */
    private function asked(string $prompt): array
    {
        $asked = is_file($this->home . '/asked') ? file($this->home . '/asked', FILE_IGNORE_NEW_LINES) : [];

        return array_values(array_filter($asked ?: [], static fn (string $line): bool => $line === $prompt));
    }

    /** @return array<string, mixed> */
    private function document(string $out): array
    {
        self::assertSame(1, substr_count($out, "\n"), 'one document, on one line: ' . $out);
        $doc = json_decode($out, true);
        self::assertIsArray($doc['result'] ?? null, $out);

        return $doc['result'];
    }

    /** @param list<string> $words after `workflow` */
    private function start(array $words): string
    {
        $key = (string) \count($this->children);
        $process = proc_open(
            [PHP_BINARY, ...ChildOpcache::iniArgs(), \dirname(__DIR__, 2) . '/bin/candy-code', 'workflow', ...$words],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->home}/{$key}.out", 'w'], 2 => ['file', "{$this->home}/{$key}.err", 'w']],
            $pipes,
            $this->project,
            ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $this->home, 'TMPDIR' => $this->home, 'CANDY_CODE_MCP_DISABLE' => '1', ModelMetadata::OPT_OUT_ENV => '1'],
        );
        self::assertIsResource($process);
        $this->children[$key] = $process;

        return $key;
    }

    /**
     * Wait for child $key, after sending it $signal once the model hangs.
     *
     * @return array{int, string, string} its exit code, what it printed, what it printed as errors
     */
    private function finish(string $key, ?int $signal = null): array
    {
        if ($signal !== null) {
            $this->await('hangs', $key);
            posix_kill(proc_get_status($this->children[$key])['pid'], $signal);
        }
        $status = [];
        self::assertTrue(self::within(self::BOUND_SECONDS, function () use ($key, &$status): bool {
            return !($status = proc_get_status($this->children[$key]))['running'];
        }), 'the command did not end: ' . $this->printed($key));

        return [$status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'], (string) file_get_contents("{$this->home}/{$key}.out"), (string) file_get_contents("{$this->home}/{$key}.err")];
    }

    private function await(string $file, string $key): void
    {
        self::assertTrue(self::within(self::BOUND_SECONDS, fn (): bool => file_exists($this->home . '/' . $file)), 'never got there: ' . $this->printed($key));
    }

    /** Whether $holds came true in time. */
    private static function within(float $seconds, \Closure $holds): bool
    {
        for ($until = microtime(true) + $seconds; !$holds(); usleep(10_000)) {
            if (microtime(true) > $until) {
                return false;
            }
        }

        return true;
    }

    private function printed(string $key): string
    {
        return file_get_contents("{$this->home}/{$key}.out") . file_get_contents("{$this->home}/{$key}.err");
    }

    /** The stand-in for the model: `check it` fails until `mended` is there, and hangs from `hang` on until `go-on` is. */
    private function serve(): void
    {
        file_put_contents($this->home . '/model.php', <<<'PHP_WRAP'
            <?php
            $said = (string) file_get_contents('php://input');
            foreach (['look around', 'check it', 'tell of it'] as $prompt) {
                if (str_contains($said, $prompt)) {
                    file_put_contents(__DIR__ . '/asked', $prompt . "\n", FILE_APPEND);
                    break;
                }
            }
            if ($prompt === 'check it') {
                if (file_exists(__DIR__ . '/hang')) {
                    touch(__DIR__ . '/hangs');
                    for ($i = 0; $i < 3000 && !file_exists(__DIR__ . '/go-on'); $i++) {
                        clearstatcache();
                        usleep(10000);
                    }
                } elseif (!file_exists(__DIR__ . '/mended')) {
                    http_response_code(400);
                    echo '{"error":{"message":"not today","type":"invalid_request_error"}}';
                    exit;
                }
            }
            echo json_encode(['id' => 'x', 'object' => 'chat.completion', 'created' => 1, 'model' => 'stub-model',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'done'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]]);
            PHP_WRAP);
        // A port that was free may be taken by the time the server binds it.
        for ($try = 0; $try < 3; $try++) {
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($probe);
            $address = (string) stream_socket_get_name($probe, false);
            fclose($probe);
            $process = proc_open(
                [PHP_BINARY, '-S', $address, $this->home . '/model.php'],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->home . '/server.log', 'a'], 2 => ['file', $this->home . '/server.log', 'a']],
                $pipes,
                $this->home,
                ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => $this->home],
            );
            self::assertIsResource($process);
            $this->server = $process;
            $socket = false;
            self::within(10.0, static function () use ($process, $address, &$socket): bool {
                return !proc_get_status($process)['running'] || ($socket = @stream_socket_client('tcp://' . $address, $errno, $error, 0.2)) !== false;
            });
            if ($socket !== false) {
                fclose($socket);
                file_put_contents($this->home . '/.candy-code/config.json', json_encode(['provider' => 'stub', 'providers' => ['stub' => [
                    'type' => 'custom', 'name' => 'stub', 'baseUrl' => "http://{$address}/v1", 'model' => 'stub-model',
                    'supportsStreaming' => false, 'supportsFunctionCalling' => false,
                ]]], JSON_THROW_ON_ERROR));

                return;
            }
            proc_terminate($process, 9);
            proc_close($process);
            $this->server = null;
        }
        self::fail('the stand-in for the model did not start: ' . file_get_contents($this->home . '/server.log'));
    }

    private static function removeWorkflowResumeTree(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            is_dir($path) && !is_link($path) ? self::removeWorkflowResumeTree($path) : @unlink($path);
        }
        @rmdir($directory);
    }
}
