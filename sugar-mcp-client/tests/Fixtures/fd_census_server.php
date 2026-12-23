<?php

declare(strict_types=1);

// Descriptor-inheritance fixture (sugar-mcp-client-008): a stdio MCP server
// whose one tool answers tools/call with a census of the descriptors THIS
// child process actually holds — the readlink target of every entry in
// /proc/self/fd. The trust-boundary docs claim exactly which descriptors
// cross the exec boundary; the child's own table is the ground truth, not a
// mock's memory of the spawn arguments. Stdout stays NDJSON-pure: nothing but
// framed replies is echoed.

$write = static function (array $payload): void {
    echo json_encode($payload), "\n";
    fflush(STDOUT);
};

while (($line = fgets(STDIN)) !== false) {
    $msg = json_decode($line, true);
    if (!is_array($msg) || !isset($msg['method'], $msg['id'])) {
        continue;
    }

    $id = (string) $msg['id'];

    switch ($msg['method']) {
        case 'initialize':
            $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'protocolVersion' => '2024-11-05',
                'capabilities' => new stdClass(),
                'serverInfo' => ['name' => 'fixture-fdcensus', 'version' => '0.0.1'],
            ]]);
            break;

        case 'tools/list':
            $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'tools' => [[
                    'name' => 'fdcensus',
                    'description' => 'Reports the descriptor table this server was spawned with',
                    'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
                ]],
            ]]);
            break;

        case 'tools/call':
            $census = [];
            foreach (glob('/proc/self/fd/*') ?: [] as $fdPath) {
                $target = @readlink($fdPath);
                $census[basename($fdPath)] = $target === false ? null : $target;
            }
            $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
                'content' => [['type' => 'text', 'text' => json_encode($census)]],
                'isError' => false,
            ]]);
            break;

        default:
            $write(['jsonrpc' => '2.0', 'id' => $id,
                'error' => ['code' => -32601, 'message' => 'Method not found']]);
    }
}

exit(0);
