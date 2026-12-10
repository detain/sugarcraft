<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Support;

use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Mail\Attachment;
use SugarCraft\Mail\Email;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

/**
 * Runs one send in a bounded child process instead of on the UI event loop
 * (D11 A in the concurrency plan): the compose form's blocking SMTP dial used
 * to freeze every frame while the wire conversation ran.
 *
 * The child is this package's own `mail-send-child` verb (argv array, no
 * shell); the final Email and the raw transport flags ride STDIN as JSON, and
 * the outcome crosses back as an exit status plus trimmed STDOUT/STDERR.
 * CANDY_MAIL_* and RESEND_API_KEY are forwarded verbatim so buildTransport
 * resolves byte-identically on both sides of the hop. No wall-clock timer is
 * armed here (E646): the socket-level --timeout / CANDY_MAIL_SMTP_TIMEOUT
 * configuration already bounds the dial inside the child.
 */
final class OffLoopSender
{
    /** Machine verb handled by bin/candy-mail; never advertised in --help. */
    public const WORKER_VERB = 'mail-send-child';

    /**
     * @param array<string, mixed>       $opts parsed transport flags (same shape buildTransport reads)
     * @param \React\EventLoop\LoopInterface|null $loop event loop, defaults to the shared one
     * @param list<string>|null          $argvOverride test seam for hermetic child stubs
     * @return PromiseInterface<string>  resolves with the transport name — map()
     *   trims the child's STDOUT to exactly that string, so the promise carries
     *   no payload type beyond it (every other settle path throws instead).
     */
    public static function send(Email $email, array $opts, ?LoopInterface $loop = null, ?array $argvOverride = null): PromiseInterface
    {
        return ChildRun::new($argvOverride ?? [PHP_BINARY, self::workerPath(), self::WORKER_VERB])
            ->withStdin(self::envelope($email, $opts))
            ->withEnv(self::childEnvironment())
            ->launch($loop ?? Loop::get())
            ->then(static fn (ChildResult $result): string => self::map($result));
    }

    /** Absolute path of the worker script (the package's own bin). */
    public static function workerPath(): string
    {
        $phar = \Phar::running(false);
        if ($phar !== '') {
            return $phar;
        }

        return \realpath(__DIR__ . '/../../bin/candy-mail') ?: __DIR__ . '/../../bin/candy-mail';
    }

    /**
     * @param Email              $email fully-built message (signature already folded)
     * @param array<string, mixed> $opts
     */
    public static function envelope(Email $email, array $opts): string
    {
        $attachments = [];
        foreach ($email->attachments as $attachment) {
            $row = [
                'filename'  => $attachment->filename,
                'mimeType'  => $attachment->mimeType,
                'content'   => \base64_encode($attachment->content()),
            ];
            if ($attachment->cid !== null) {
                $row['cid'] = $attachment->cid;
            }
            $attachments[] = $row;
        }

        return \json_encode([
            'email' => [
                'from'        => $email->from,
                'to'          => $email->to,
                'cc'          => $email->cc,
                'bcc'         => $email->bcc,
                'subject'     => $email->subject,
                'body'        => $email->body,
                'htmlBody'    => $email->htmlBody,
                'replyTo'     => $email->replyTo,
                'signature'   => $email->signature,
                'headers'     => $email->headers,
                'attachments' => $attachments,
            ],
            'transport' => $opts,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string> the whole child environment (ChildRun replaces, never merges)
     */
    public static function childEnvironment(): array
    {
        $env = [];
        foreach (\getenv() ?: [] as $name => $value) {
            $key = (string) $name;
            if (
                \in_array($key, ['PATH', 'HOME', 'TMP', 'TMPDIR', 'TEMP', 'LANG', 'LC_ALL', 'LC_CTYPE', 'RESEND_API_KEY'], true)
                || \str_starts_with($key, 'CANDY_MAIL_')
            ) {
                $env[$key] = (string) $value;
            }
        }

        $env['PATH'] ??= '/usr/local/bin:/usr/bin:/bin';

        return $env;
    }

    /** Turns one settled child into the transport name, or into the send failure. */
    private static function map(ChildResult $result): string
    {
        if ($result->succeeded()) {
            return \trim($result->stdout);
        }

        if ($result->cancelled()) {
            throw new \RuntimeException('send cancelled');
        }

        if ($result->timedOut()) {
            throw new \RuntimeException('send timed out');
        }

        $message = self::sanitize($result->stderr);

        throw new \RuntimeException($message !== '' ? $message : 'mail transport failed');
    }

    /** Wire text is never a control stream: sweep every C0/DEL byte to a space. */
    public static function sanitize(string $text): string
    {
        return \trim((string) \preg_replace('/[\x00-\x1f\x7f]/u', ' ', $text));
    }
}
