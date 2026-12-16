<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Pins for candy-mail-STEP-03: the html-email example's live leg must carry
 * the inline (cid:) part it teaches. The example previously armed its live
 * leg on RESEND_API_KEY while attaching a cid: image - a combination
 * ResendTransport refuses outright (resend.cid_unsupported), so the leg
 * failed 100% of the time whenever the key was set. It now arms on
 * Mailgun credentials, which speak multipart inlines.
 */
final class HtmlEmailExampleTest extends TestCase
{
    private const EXAMPLE = __DIR__ . '/../examples/html-email.php';

    /**
     * Environment variables the child must never inherit from the runner:
     * the offline pins require the example to take its preview branch.
     */
    private const NEUTRAL_ENV = ['RESEND_API_KEY', 'RESEND_API_KEY_BASE', 'RESEND_WEBHOOK_PUBLIC_KEY', 'MAILGUN_API_KEY', 'MAILGUN_DOMAIN'];

    /**
     * @param array<string, string> $overrides extra env for the child process
     * @return array{status: int, out: string, err: string}
     */
    private function runExample(array $overrides = []): array
    {
        $childEnv = ['PATH' => (string) (\getenv('PATH') ?: '/usr/bin:/bin')];
        foreach (self::NEUTRAL_ENV as $name) {
            if (\array_key_exists($name, $overrides)) {
                $childEnv[$name] = $overrides[$name];
            }
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = \proc_open(
            [(string) PHP_BINARY, '-d', 'display_errors=stderr', self::EXAMPLE],
            $descriptors,
            $pipes,
            \dirname(self::EXAMPLE),
            $childEnv
        );
        $this->assertIsResource($process, 'unable to launch the example');

        \fwrite($pipes[0], '');
        \fclose($pipes[0]);
        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        // Reap first: a single-shot proc_get_status after pipe EOF is racy.
        $status = \proc_close($process);

        return ['status' => $status, 'out' => $out, 'err' => $err];
    }

    public function testOfflineRunPrintsTheMimePreviewAndExitsZero(): void
    {
        $result = $this->runExample();

        $this->assertSame(0, $result['status'], 'offline example must exit 0, stderr: ' . $result['err']);
        $this->assertStringContainsString('[offline preview]', $result['out']);
        $this->assertStringContainsString('multipart/', $result['out'], 'the preview must be a real MIME build');
        $this->assertStringContainsString('cid:company-logo', $result['out'], 'the html body must reference the inline part');
        $this->assertStringContainsString('Content-ID', $result['out'], 'the inline attachment must be present in the preview');
    }

    public function testResendKeyAloneStillTakesTheOfflinePreviewAndNeverHitsTheCidRefusal(): void
    {
        $result = $this->runExample(['RESEND_API_KEY' => 'dummy-key-for-the-pin']);

        // The shipped example must not construct ResendTransport at all, so
        // a set RESEND_API_KEY can no longer arm a live leg doomed by the
        // resend.cid_unsupported refusal.
        $this->assertSame(0, $result['status'], 'live-leg failure path returned: ' . $result['out'] . $result['err']);
        $this->assertStringNotContainsString('Failed', $result['out']);
        $this->assertStringNotContainsString('resend', \strtolower($result['out']));
        $this->assertStringContainsString('[offline preview]', $result['out']);
    }

    public function testTheLiveLegIsBuiltOnATransportThatCarriesCidParts(): void
    {
        $source = \file_get_contents(self::EXAMPLE);
        $this->assertIsString($source, 'unable to read the example');

        // Structural pin: the live leg must construct MailgunTransport (which
        // sends inline parts) and must never construct ResendTransport (which
        // throws resend.cid_unsupported src/ResendTransport.php before any
        // HTTP call when a cid: part is present).
        // (The narrative comment may name ResendTransport to explain the
        // refusal; what must never appear is a construction of it.)
        $this->assertStringContainsString('new MailgunTransport(', $source);
        $this->assertStringNotContainsString('new ResendTransport', $source);
    }
}
