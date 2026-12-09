<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * A JSON-RPC 2.0 error object, throwable as an exception.
 *
 * Handlers throw it to answer a server-initiated request with a structured
 * failure; RpcClient converts the throw into an error response frame with
 * this exact code/message/data. Constructed from the wire via fromWire() the
 * shape is already validated by the codec. Codes outside the standard five
 * (including the -32000..-32099 server range) are first-class — standardCode()
 * names the ones the specification pre-defines and returns null for the rest.
 */
final class RpcError extends \RuntimeException
{
    /** @param array<string, mixed> $data */
    public function __construct(
        int $code,
        string $message,
        public readonly array $data = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function code(): int
    {
        return (int) $this->getCode();
    }

    public static function parseError(): self
    {
        return new self(ErrorCode::ParseError->value, ErrorCode::ParseError->defaultMessage());
    }

    public static function invalidRequest(string $why = ''): self
    {
        return new self(
            ErrorCode::InvalidRequest->value,
            $why === '' ? ErrorCode::InvalidRequest->defaultMessage() : $why,
        );
    }

    public static function methodNotFound(string $method): self
    {
        return new self(
            ErrorCode::MethodNotFound->value,
            ErrorCode::MethodNotFound->defaultMessage(),
            ['method' => $method],
        );
    }

    public static function invalidParams(string $why): self
    {
        return new self(ErrorCode::InvalidParams->value, $why);
    }

    public static function internal(string $why, ?\Throwable $previous = null): self
    {
        return new self(ErrorCode::InternalError->value, $why, [], $previous);
    }

    /**
     * Build from an already-shape-checked wire map ({code:int, message:string, data?:map}).
     *
     * @param array<string, mixed> $wire
     *
     * @throws \JsonException when the object is not a legal error shape
     */
    public static function fromWire(array $wire): self
    {
        if (!isset($wire['code'], $wire['message'])
            || !is_int($wire['code'])
            || !is_string($wire['message'])
        ) {
            throw new \JsonException('error object requires int code and string message');
        }

        $data = [];
        if (array_key_exists('data', $wire)) {
            if (!is_array($wire['data'])) {
                throw new \JsonException('error data must be an object or array');
            }
            /** @var array<string, mixed> $data */
            $data = $wire['data'];
        }

        return new self($wire['code'], $wire['message'], $data);
    }

    public function standardCode(): ?ErrorCode
    {
        return ErrorCode::fromInt($this->code());
    }

    /** Wire form of the error object (data omitted when empty). */
    public function wireArray(): array
    {
        $out = ['code' => $this->code(), 'message' => $this->getMessage()];
        if ($this->data !== []) {
            $out['data'] = $this->data;
        }

        return $out;
    }
}
