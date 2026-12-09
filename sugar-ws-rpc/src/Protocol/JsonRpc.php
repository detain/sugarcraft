<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Protocol;

/**
 * JSON-RPC 2.0 codec: encode outbound frames, classify inbound messages.
 *
 * The boundary philosophy is strict here. Encoding throws \JsonException the
 * moment a payload cannot be serialized — a half-sent frame is worse than a
 * loud local failure. Decoding never throws for malformed input: it returns
 * an Inbound::error() carrying the JSON-RPC error the peer should receive,
 * with the request id echoed back where one was readable. Nesting is capped
 * (MAX_DEPTH) so a hostile document cannot exhaust the stack before PHP's
 * own limits engage, and unescaped slashes/unicode keep wire bytes cheap.
 *
 * A response missing its "jsonrpc" member is tolerated (the field is
 * required by the spec but common enough in the wild); a present-but-wrong
 * version is refused as an InvalidRequest.
 */
final class JsonRpc
{
    public const VERSION = '2.0';
    public const MAX_DEPTH = 64;
    public const FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_THROW_ON_ERROR;

    /**
     * @param array<array-key, mixed>|\stdClass $params
     *
     * @throws \JsonException when the frame cannot be serialized
     */
    public static function encodeRequest(string $method, array|\stdClass $params, int|string $id): string
    {
        self::assertUsableId($id);

        return self::encode([
            'jsonrpc' => self::VERSION,
            'id' => $id,
            'method' => $method,
            'params' => self::normalizeParams($params),
        ]);
    }

    /**
     * @param array<array-key, mixed>|\stdClass $params
     *
     * @throws \JsonException when the frame cannot be serialized
     */
    public static function encodeNotification(string $method, array|\stdClass $params = []): string
    {
        return self::encode([
            'jsonrpc' => self::VERSION,
            'method' => $method,
            'params' => self::normalizeParams($params),
        ]);
    }

    /** @throws \JsonException when the result cannot be serialized */
    public static function encodeResult(int|string $id, mixed $result): string
    {
        self::assertUsableId($id);

        return self::encode([
            'jsonrpc' => self::VERSION,
            'id' => $id,
            'result' => $result,
        ]);
    }

    /**
     * Error response frame. The id is nullable only for frames the codec
     * could not attribute to a request (parse errors, id-less garbage).
     *
     * @throws \JsonException when the error object cannot be serialized
     */
    public static function encodeError(int|string|null $id, RpcError $error): string
    {
        return self::encode([
            'jsonrpc' => self::VERSION,
            'id' => $id,
            'error' => $error->wireArray(),
        ]);
    }

    /**
     * One JSON array of already-encoded frames — the batch wire form.
     *
     * @param list<string> $frames
     *
     * @throws \JsonException on an empty batch (JSON-RPC forbids it)
     */
    public static function encodeBatch(array $frames): string
    {
        if ($frames === []) {
            throw new \JsonException('a batch must contain at least one frame');
        }

        return '[' . implode(',', $frames) . ']';
    }

    /** @throws \JsonException when the document cannot be serialized */
    private static function encode(mixed $value): string
    {
        // json_encode with JSON_THROW_ON_ERROR raises JsonException for depth,
        // cycles and invalid UTF-8 in keys; INVALID_UTF8_SUBSTITUTE repairs
        // lone surrogates in string VALUES so a hostile echo cannot poison
        // our own outbound traffic (see CWPD-12 for the twin rationale).
        return json_encode($value, self::FLAGS, self::MAX_DEPTH);
    }

    private static function normalizeParams(array|\stdClass $params): array|\stdClass
    {
        return $params === [] ? new \stdClass() : $params;
    }

    private static function assertUsableId(int|string $id): void
    {
        if ($id === '') {
            throw new \JsonException('JSON-RPC ids must not be the empty string');
        }
    }

    /**
     * Decode one inbound text message into its classified form.
     *
     * @throws \JsonException never — malformed input arrives as Inbound::error()
     */
    public static function decode(string $text): Inbound
    {
        try {
            $decoded = json_decode($text, true, self::MAX_DEPTH, self::FLAGS);
        } catch (\JsonException) {
            return Inbound::error(RpcError::parseError());
        }

        if (!is_array($decoded)) {
            return Inbound::error(RpcError::invalidRequest('a JSON-RPC message must be an object or batch'));
        }

        if (array_is_list($decoded)) {
            return self::decodeBatch($decoded);
        }

        return self::decodeFrame($decoded, false);
    }

    /**
     * @param list<mixed> $batch
     */
    private static function decodeBatch(array $batch): Inbound
    {
        if ($batch === []) {
            return Inbound::error(RpcError::invalidRequest('empty batches are not valid JSON-RPC'));
        }

        $responses = [];
        $requests = [];
        foreach ($batch as $element) {
            if (!is_array($element) || array_is_list($element)) {
                return Inbound::error(RpcError::invalidRequest('a batch element must be an object; nested batches are not valid'));
            }
            $inbound = self::decodeFrame($element, true);
            if ($inbound->isError()) {
                return Inbound::error($inbound->protocolError(), $inbound->echoId);
            }
            if ($inbound->isResponses()) {
                if ($requests !== []) {
                    return Inbound::error(RpcError::invalidRequest('batches must not mix requests and responses'));
                }
                $responses[] = $inbound->responseList()[0];
            } else {
                if ($responses !== []) {
                    return Inbound::error(RpcError::invalidRequest('batches must not mix requests and responses'));
                }
                $requests[] = $inbound->requestList()[0];
            }
        }

        return $responses !== []
            ? Inbound::responses($responses, true)
            : Inbound::requests($requests, true);
    }

    /**
     * @param array<array-key, mixed> $frame
     */
    private static function decodeFrame(array $frame, bool $inBatch): Inbound
    {
        if (array_key_exists('jsonrpc', $frame) && $frame['jsonrpc'] !== self::VERSION) {
            return Inbound::error(RpcError::invalidRequest('jsonrpc version must be "2.0"'), self::readId($frame));
        }

        $hasId = array_key_exists('id', $frame);
        $id = self::readId($frame);

        $isRequest = array_key_exists('method', $frame);
        $isResponse = array_key_exists('result', $frame) || array_key_exists('error', $frame);

        if ($isRequest && $isResponse) {
            return Inbound::error(RpcError::invalidRequest('a frame cannot be both request and response'), $id);
        }

        if ($isRequest) {
            return self::decodeRequest($frame, $hasId, $id);
        }

        if ($isResponse) {
            return self::decodeResponse($frame, $hasId, $id);
        }

        return Inbound::error(RpcError::invalidRequest('the JSON sent is neither a request nor a response'), $id);
    }

    /** @param array<array-key, mixed> $frame */
    private static function decodeRequest(array $frame, bool $hasId, int|string|null $id): Inbound
    {
        if (!is_string($frame['method']) || $frame['method'] === '') {
            return Inbound::error(RpcError::invalidRequest('method must be a non-empty string'), $id);
        }

        if ($hasId && !self::isUsableId($frame['id'])) {
            // The spec reserves null for error responses; bools/floats/objects
            // are not ids. An unusable id cannot be echoed, hence the null.
            return Inbound::error(RpcError::invalidRequest('request ids must be non-empty strings or numbers'), null);
        }

        $params = $frame['params'] ?? [];
        if (!is_array($params)) {
            return Inbound::error(RpcError::invalidRequest('params must be an object or array'), $id);
        }
        /** @var array<array-key, mixed> $params */

        return Inbound::requests([new Request($frame['method'], $params, $id, $hasId)], false);
    }

    /** @param array<array-key, mixed> $frame */
    private static function decodeResponse(array $frame, bool $hasId, int|string|null $id): Inbound
    {
        $hasResult = array_key_exists('result', $frame);
        $hasError = array_key_exists('error', $frame);

        if ($hasResult && $hasError) {
            return Inbound::error(RpcError::invalidRequest('a response must carry result or error, not both'), $id);
        }
        if (!$hasId) {
            return Inbound::error(RpcError::invalidRequest('responses must carry an id'), null);
        }
        if (!self::isUsableId($frame['id'])) {
            return Inbound::error(RpcError::invalidRequest('response ids must be non-empty strings or numbers'), null);
        }

        if ($hasResult) {
            return Inbound::responses([RpcResponse::ok($id, $frame['result'])], false);
        }

        $error = $frame['error'];
        if (!is_array($error)) {
            return Inbound::error(RpcError::invalidRequest('the error member must be an object'), $id);
        }
        try {
            /** @var array<string, mixed> $error */
            $rpcError = RpcError::fromWire($error);
        } catch (\JsonException $why) {
            return Inbound::error(RpcError::invalidRequest('malformed error object: ' . $why->getMessage()), $id);
        }

        return Inbound::responses([RpcResponse::failure($id, $rpcError)], false);
    }

    /**
     * Read the id in usable form: int|string ride on, everything else
     * (booleans, floats with fraction, objects, null, empty string) reads as
     * "unattributable" so the error reply carries id:null.
     *
     * @param array<array-key, mixed> $frame
     */
    private static function readId(array $frame): int|string|null
    {
        if (!array_key_exists('id', $frame)) {
            return null;
        }
        $id = $frame['id'];
        if (is_int($id)) {
            return $id;
        }
        if (is_string($id) && $id !== '') {
            return $id;
        }

        return null;
    }

    private static function isUsableId(mixed $id): bool
    {
        return (is_int($id) || is_string($id)) && $id !== '';
    }
}
