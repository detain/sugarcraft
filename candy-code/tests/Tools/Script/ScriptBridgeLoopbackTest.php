<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\Script;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tools\Script\ScriptBridgeSocket;
use SugarCraft\Code\Tools\Script\ScriptRunner;

/**
 * The Windows shape of the Code-mode tool bridge, exercised on every host:
 * the loopback dial-in with its one-time token is forced with the
 * {@see ScriptBridgeSocket::preferLoopback()} seam, so a POSIX run proves the
 * same code a Windows run takes.
 */
final class ScriptBridgeLoopbackTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        ScriptBridgeSocket::preferLoopback(true);
        $this->projectDir = sys_get_temp_dir() . '/c-bridge-loopback-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->projectDir, 0700, true));
    }

    protected function tearDown(): void
    {
        ScriptBridgeSocket::preferLoopback(null);
        foreach (scandir($this->projectDir) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                @unlink($this->projectDir . '/' . $name);
            }
        }
        @rmdir($this->projectDir);
    }

    public function testTheLoopbackShapeAdvertisesALoopbackEndpointAndNoDescriptorThree(): void
    {
        $transport = ScriptBridgeSocket::open();
        self::assertNotNull($transport);
        try {
            self::assertTrue($transport->isLoopback());
            self::assertNull($transport->childDescriptor(), 'no socket reaches the child as a descriptor');
            self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/', $transport->endpoint());
        } finally {
            $transport->close();
        }
    }

    public function testAConnectionWithoutTheTokenIsDroppedAndTheRightOneIsAttached(): void
    {
        $transport = ScriptBridgeSocket::open();
        self::assertNotNull($transport);
        $endpoint = $transport->endpoint();
        $token = (string) (new \ReflectionProperty(ScriptBridgeSocket::class, 'token'))->getValue($transport);

        $stranger = stream_socket_client('tcp://' . $endpoint, $errno, $errstr, 2.0);
        self::assertIsResource($stranger, $errstr);
        fwrite($stranger, "not-the-token\n");

        $child = stream_socket_client('tcp://' . $endpoint, $errno, $errstr, 2.0);
        self::assertIsResource($child, $errstr);
        fwrite($child, $token . "\n");

        $stdin = fopen('php://memory', 'r+');
        self::assertIsResource($stdin);
        $parent = $transport->attach(null, $stdin);
        try {
            self::assertIsResource($parent, 'the token-bearing connection is the bridge');
            fwrite($child, "hello\n");
            self::assertSame("hello\n", fgets($parent, 64));
        } finally {
            fclose($child);
            fclose($stranger);
            if (is_resource($parent)) {
                fclose($parent);
            }
            $transport->close();
        }
    }

    public function testAScriptRunsAndItsCallsAreAnsweredOverTheLoopbackBridge(): void
    {
        $seen = [];
        $run = ScriptRunner::run(
            code: 'foreach (["alpha", "beta"] as $n) { tool($n, ["k" => $n]); } return count(tools());',
            chdir: $this->projectDir,
            dispatch: static function (string $name, array $arguments) use (&$seen): array {
                $seen[] = [$name, $arguments];

                return ['content' => 'ack:' . $name, 'isError' => false];
            },
            catalog: static fn (): array => [['name' => 'Alpha', 'signature' => 'one line']],
            jail: null,
            wallSeconds: 20.0,
        );

        self::assertNull($run->refusal, (string) $run->refusal);
        self::assertSame(0, $run->exitCode, $run->stderr);
        self::assertFalse($run->timedOut);
        self::assertSame([['alpha', ['k' => 'alpha']], ['beta', ['k' => 'beta']]], $seen);
        self::assertSame(['alpha', 'beta'], array_column($run->calls, 'name'));
        self::assertSame(1, $run->return, 'tools() rode the loopback bridge too');
    }

    public function testAChildWritingPastTheCaptureCapIsEndedNotWaitedOutOrAllowedToFillTheDisk(): void
    {
        $startedAt = microtime(true);
        $run = ScriptRunner::run(
            code: 'for ($i = 0; $i < 20; $i++) { echo str_repeat("x", 1_048_576); } return 1;',
            chdir: $this->projectDir,
            dispatch: static fn (): array => ['content' => '', 'isError' => false],
            catalog: static fn (): array => [],
            jail: null,
            wallSeconds: 20.0,
        );

        self::assertNull($run->refusal, (string) $run->refusal);
        self::assertFalse($run->timedOut, 'the cap, not the clock, ended the run');
        self::assertLessThan(15.0, microtime(true) - $startedAt);
        self::assertNotEmpty(array_filter(
            $run->notes,
            static fn (string $note): bool => str_contains($note, 'wrote more than '
                . ScriptRunner::MAX_CAPTURE_BYTES . ' bytes'),
        ), 'the run names the breach');
        self::assertSame(
            str_repeat('x', ScriptRunner::MAX_OUTPUT_BYTES),
            substr($run->stdout, -ScriptRunner::MAX_OUTPUT_BYTES),
            'the tail that was kept is the child\'s own output',
        );
    }
}
