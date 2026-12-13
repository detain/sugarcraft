<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Client;

use Closure;
use InvalidArgumentException;
use SugarCraft\Async\Backoff;

/**
 * Tuning knobs for {@see RpcClient}, held as an immutable value object.
 *
 * Every option is deliberately narrow: the client's guarantees (loud
 * protocol errors, monotonic ids, fail-fast reconnect) are laws, not
 * settings. These are the axes where a caller's environment legitimately
 * differs — what cancel method a server speaks, whether a reply budget
 * applies, how much unsent traffic to buffer.
 *
 * Nullable fields distinguish "unset" from "clear to null" with the house
 * KEEP-sentinel mutate pattern (see sugar-toast's Alert/Toast exemplar).
 */
final class ClientOptions
{
    /** Cancel notification method understood by LSP-family servers. */
    public const DEFAULT_CANCEL_METHOD = '$/cancelRequest';

    /** Cap on bytes queued for a congested transport before frames drop loud. */
    public const DEFAULT_MAX_OUTBOX_BYTES = 1048576;

    private const KEEP = '@@keep@@';

    /**
     * @param  mixed  $cancelMethod  string|null or KEEP
     * @param  mixed  $requestTimeout  float|null or KEEP
     * @param  mixed  $backoff  Backoff|null or KEEP
     * @param  mixed  $logger  Closure|null or KEEP
     */
    private function __construct(
        public readonly ?string $cancelMethod,
        public readonly ?float $requestTimeout,
        public readonly int $maxOutboxBytes,
        public readonly ?Backoff $backoff,
        public readonly bool $replyToMalformed,
        public readonly ?Closure $logger,
    ) {
    }

    public static function new(): self
    {
        return new self(
            cancelMethod: self::DEFAULT_CANCEL_METHOD,
            requestTimeout: null,
            maxOutboxBytes: self::DEFAULT_MAX_OUTBOX_BYTES,
            backoff: null,
            replyToMalformed: true,
            logger: static function (string $level, string $message, array $context = []): void {
                error_log(
                    '[ws-rpc ' . $level . '] ' . $message
                    . ($context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES)),
                );
            },
        );
    }

    /**
     * The notification method used to cancel in-flight calls; null keeps
     * cancellation local-only (the promise rejects, nothing rides the wire).
     */
    public function withCancelMethod(?string $method): self
    {
        if ($method === '') {
            throw new InvalidArgumentException('Cancel method must be a non-empty string or null.');
        }

        return $this->mutate(cancelMethod: $method);
    }

    /**
     * Opt-in ceiling for server reply time. Fleet timeout law: no blanket
     * wall-clock timeout is ever imposed by default — pass a number only
     * when the operation is machine-paced and a slow reply is a failure.
     */
    public function withRequestTimeout(?float $seconds): self
    {
        if ($seconds !== null && $seconds <= 0.0) {
            throw new InvalidArgumentException('Request timeout must be positive or null.');
        }

        return $this->mutate(requestTimeout: $seconds);
    }

    public function withMaxOutboxBytes(int $bytes): self
    {
        if ($bytes < 1) {
            throw new InvalidArgumentException('Outbox cap must be at least 1 byte.');
        }

        return $this->mutate(maxOutboxBytes: $bytes);
    }

    /**
     * Reconnect policy for factory-built clients
     * ({@see RpcClient::reconnecting()}); null means no reconnect — the
     * client stays closed when the wire drops.
     */
    public function withBackoff(?Backoff $backoff): self
    {
        return $this->mutate(backoff: $backoff);
    }

    /**
     * Whether to answer unparseable/invalid inbound frames with a JSON-RPC
     * error frame (spec: reply -32700/-32600 with a null id when the id
     * cannot be determined). Turn off only for servers that choke on
     * unsolicited error frames.
     */
    public function withReplyToMalformed(bool $reply): self
    {
        return $this->mutate(replyToMalformed: $reply);
    }

    /**
     * Sink for client-generated diagnostics (dropped outbox frames, unknown
     * response ids, handler failures). null silences them — a conscious
     * caller choice, never the default.
     */
    public function withLogger(?callable $logger): self
    {
        return $this->mutate(
            logger: $logger === null ? null : Closure::fromCallable($logger),
        );
    }

    public function cancelMethod(): ?string
    {
        return $this->cancelMethod;
    }

    public function requestTimeout(): ?float
    {
        return $this->requestTimeout;
    }

    public function maxOutboxBytes(): int
    {
        return $this->maxOutboxBytes;
    }

    public function backoff(): ?Backoff
    {
        return $this->backoff;
    }

    public function replyToMalformed(): bool
    {
        return $this->replyToMalformed;
    }

    /**
     * The effective logger: a null override becomes a no-op sink so call
     * sites never null-check.
     */
    public function logger(): Closure
    {
        return $this->logger ?? static function (string $level, string $message, array $context = []): void {
        };
    }

    private function mutate(
        mixed $cancelMethod = self::KEEP,
        mixed $requestTimeout = self::KEEP,
        ?int $maxOutboxBytes = null,
        mixed $backoff = self::KEEP,
        ?bool $replyToMalformed = null,
        mixed $logger = self::KEEP,
    ): self {
        return new self(
            cancelMethod: $cancelMethod === self::KEEP ? $this->cancelMethod : $cancelMethod,
            requestTimeout: $requestTimeout === self::KEEP ? $this->requestTimeout : $requestTimeout,
            maxOutboxBytes: $maxOutboxBytes ?? $this->maxOutboxBytes,
            backoff: $backoff === self::KEEP ? $this->backoff : $backoff,
            replyToMalformed: $replyToMalformed ?? $this->replyToMalformed,
            logger: $logger === self::KEEP ? $this->logger : $logger,
        );
    }
}
