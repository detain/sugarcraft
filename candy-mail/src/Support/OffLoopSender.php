<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Support;

use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Mail\Attachment;
use SugarCraft\Mail\Email;
use SugarCraft\Mail\Lang;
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
 * CANDY_MAIL_*, RESEND_API_KEY and MAILGUN_API_KEY are forwarded verbatim so
 * buildTransport resolves byte-identically on both sides of the hop (the two
 * bare names mirror the transports' own ctor env-fallbacks, candy-mail-008).
 * No wall-clock timer is
 * armed here (E646): the socket-level --timeout / CANDY_MAIL_SMTP_TIMEOUT
 * configuration already bounds the dial inside the child.
 */
final class OffLoopSender
{
    /** Machine verb handled by bin/candy-mail; never advertised in --help. */
    public const WORKER_VERB = 'mail-send-child';

    /**
     * Machine sentinel the worker writes on STDERR when the envelope fails its
     * shape checks. It rides the parent/child wire only: map() maps it to the
     * localized send.envelope_refused copy before any human surface sees it.
     */
    public const ENVELOPE_REFUSAL = 'BAD-ENVELOPE';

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
                \in_array($key, ['PATH', 'HOME', 'TMP', 'TMPDIR', 'TEMP', 'LANG', 'LC_ALL', 'LC_CTYPE', 'RESEND_API_KEY', 'MAILGUN_API_KEY'], true)
                || \str_starts_with($key, 'CANDY_MAIL_')
            ) {
                $env[$key] = (string) $value;
            }
        }

        $env['PATH'] ??= '/usr/local/bin:/usr/bin:/bin';

        return $env;
    }

    /**
     * Turns one settled child into the transport name, or into the send failure.
     *
     * Every failure copy authored HERE rides `Lang::t` (candy-mail-006): this
     * is the single choke where the machine states (cancelled, timed out, the
     * envelope sentinel) become human text, and both consumers — the CLI's
     * bare print seam and the TUI's `tui.send_failed` relay — inherit the
     * localized result. The text the CHILD writes is already localized in the
     * child's own process: `main()` pins `T::setLocale(T::detect())` before
     * the `mail-send-child` dispatch, and `childEnvironment()` forwards
     * `LANG`/`LC_ALL`/`LC_CTYPE`, so it rides the wire translated.
     */
    private static function map(ChildResult $result): string
    {
        if ($result->succeeded()) {
            return \trim($result->stdout);
        }

        if ($result->cancelled()) {
            throw new \RuntimeException(Lang::t('send.cancelled'));
        }

        if ($result->timedOut()) {
            throw new \RuntimeException(Lang::t('send.timed_out'));
        }

        $message = self::sanitize($result->stderr);

        // The envelope refusal is a machine-to-machine sentinel; it never
        // reaches a human surface — mapped to catalog copy here (the wire
        // between parent and child still carries the raw token).
        if ($message === self::ENVELOPE_REFUSAL) {
            throw new \RuntimeException(Lang::t('send.envelope_refused'));
        }

        throw new \RuntimeException($message !== '' ? $message : Lang::t('send.transport_failed'));
    }

    /** Wire text is never a control stream: sweep every C0/DEL byte to a space. */
    public static function sanitize(string $text): string
    {
        return \trim((string) \preg_replace('/[\x00-\x1f\x7f]/u', ' ', $text));
    }
}
