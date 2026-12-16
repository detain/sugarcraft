<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use ReflectionMethod;
use SugarCraft\Core\WorkerPool;
use Throwable;

/**
 * M08 (sugar-core-003): the worker child script called bare `Lang::t()` from
 * inside its nowdoc. The child is a standalone script, so the name resolved
 * to the global `\Lang`, which never exists — and its own catch(\Throwable)
 * serialised THAT fatal back over the pipe, so a task-encoding rejection
 * surfaced `Class "Lang" not found` instead of its translated worker.*
 * message. These pins drive the real script createWorkerScript() writes and
 * assert the translated text — not the boot fatal — crosses the pipe.
 */
final class WorkerPoolChildLangTest extends TestCase
{
    private StreamSelectLoop $loop;
    private ?string $scriptPath = null;

    protected function setUp(): void
    {
        $this->loop = new StreamSelectLoop();
    }

    protected function tearDown(): void
    {
        if ($this->scriptPath !== null && is_file($this->scriptPath)) {
            @unlink($this->scriptPath);
        }
    }

    public function testTaskEncodingRejectionSurfacesTheTranslatedWorkerMessage(): void
    {
        $error = $this->driveChild([
            'v' => 1,
            'callable' => '!!not-base64!!',
            'allowed' => [],
        ]);

        $this->assertSame($this->englishValue('worker.task_encoding_invalid'), $error->getMessage());
    }

    public function testPayloadNotCallableRejectionSurfacesTheTranslatedWorkerMessage(): void
    {
        $error = $this->driveChild([
            'v' => 1,
            'callable' => base64_encode(serialize(42)),
            'allowed' => [],
        ]);

        $this->assertSame($this->englishValue('worker.payload_not_callable'), $error->getMessage());
    }

    /**
     * Boot the real child script with the same argv contract the parent uses
     * (script path, library autoloader), feed one outer envelope line, and
     * hand back the throwable the child serialised back.
     *
     * @param array{v: int, callable: string, allowed: array<int, string>} $envelope
     */
    private function driveChild(array $envelope): Throwable
    {
        $pool = new WorkerPool($this->loop, 1);
        $write = new ReflectionMethod($pool, 'createWorkerScript');
        $script = $write->invoke($pool);
        $this->assertIsString($script, 'createWorkerScript() must write the child script');
        $this->scriptPath = $script;

        $process = proc_open(
            [PHP_BINARY, $script, dirname(__DIR__) . '/vendor/autoload.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);

        fwrite($pipes[0], base64_encode(serialize($envelope)) . "\n");
        fclose($pipes[0]);
        $response = fgets($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertIsString($response, 'the child must answer one response line (stderr: ' . $stderr . ')');
        $decoded = base64_decode(rtrim($response, "\n"), true);
        $this->assertIsString($decoded, 'the child response must be base64');
        $payload = unserialize($decoded);
        $this->assertIsArray($payload, 'the child response must be the result/error pair');
        $error = $payload['error'] ?? null;
        $this->assertInstanceOf(Throwable::class, $error, 'a rejected task must answer with a throwable');

        return $error;
    }

    /**
     * The shipped English catalog value for the key — what a child (which
     * never calls setLocale, and whose lookup floor is 'en') must print.
     */
    private function englishValue(string $key): string
    {
        $values = require dirname(__DIR__) . '/lang/en.php';
        $this->assertIsArray($values);
        $this->assertArrayHasKey($key, $values);
        $value = $values[$key];
        $this->assertIsString($value);

        return $value;
    }
}
