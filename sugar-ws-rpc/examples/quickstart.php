<?php

declare(strict_types=1);

/**
 * sugar-ws-rpc quickstart: a JSON-RPC 2.0 WebSocket client round-trip.
 *
 * The example runs against the in-memory test transport so it is fully
 * hermetic (no sockets, no server process). Swap InMemoryTransport for
 * RpcClient::connect('wss://example.com/rpc') in real code; the API is
 * identical.
 *
 * Run: php examples/quickstart.php
 */

use SugarCraft\WsRpc\Client\RpcClient;
use SugarCraft\WsRpc\Protocol\JsonRpc;
use SugarCraft\WsRpc\Protocol\Request;
use SugarCraft\WsRpc\Transport\InMemoryTransport;

require __DIR__ . '/../vendor/autoload.php';

$transport = new InMemoryTransport('demo.v1');
$client = RpcClient::withTransport($transport);

// The in-memory transport opens when its peer accepts; drive that here.
$client->open();
$transport->openConnection();

// Teach the client to answer server-initiated requests.
$client->handle('echo', static fn (Request $request): array => $request->params());

// 1) Outbound request/response with id correlation.
$pending = $client->request('sum', ['a' => 2, 'b' => 3]);

// Script the server's answer for the id the client just assigned (1).
$transport->pushText(JsonRpc::encodeResult(1, 5));

$pending->then(static function ($call): void {
    printf("request id %s resolved with payload %s\n", (string) $call->id(), json_encode($call->payload()));
});

// 2) Fire-and-forget notification.
$sent = $client->notify('progress', ['pct' => 100]);
printf("notification flushed straight through: %s\n", $sent ? 'yes' : 'no');

// 3) The server pokes us; the registered handler answers automatically.
$transport->pushText(JsonRpc::encodeRequest('echo', ['hello' => 'world'], 'srv-1'));
$reply = json_decode($transport->sentTexts()[2] ?? '', true);
printf(
    "server-initiated request answered as id %s with %s\n",
    (string) ($reply['id'] ?? '?'),
    json_encode($reply['result'] ?? null)
);

// 4) Clean shutdown.
$client->close();
printf("client open after close(): %s\n", $client->isOpen() ? 'yes' : 'no');
