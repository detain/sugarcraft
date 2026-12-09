<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * The five error codes JSON-RPC 2.0 reserves for itself.
 *
 * Server-defined codes (-32000..-32099) and everything else ride as plain
 * ints on RpcError — this enum exists to give the standard ones a name and a
 * default message, mirroring the pre-defined errors in the JSON-RPC 2.0
 * specification.
 */
enum ErrorCode: int
{
    case ParseError = -32700;
    case InvalidRequest = -32600;
    case MethodNotFound = -32601;
    case InvalidParams = -32602;
    case InternalError = -32603;

    public static function fromInt(int $code): ?self
    {
        return self::tryFrom($code);
    }

    /** Specification prose for the code; RpcError keeps any wire message. */
    public function defaultMessage(): string
    {
        return match ($this) {
            self::ParseError => 'Invalid JSON was received by the server',
            self::InvalidRequest => 'The JSON sent is not a valid Request object',
            self::MethodNotFound => 'The method does not exist / is not available',
            self::InvalidParams => 'Invalid method parameter(s)',
            self::InternalError => 'Internal JSON-RPC error',
        };
    }
}
