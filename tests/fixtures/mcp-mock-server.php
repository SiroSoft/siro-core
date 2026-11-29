<?php

/**
 * Mock MCP server for AiMcpE2eTest (G9 A4).
 *
 * Served by `php -S 127.0.0.1:18903` with this file as the router script.
 * Speaks JSON-RPC 2.0 over HTTP POST only; every response is canned, no
 * real MCP server or network is involved.
 *
 * Methods:
 * - initialize → protocolVersion / capabilities / serverInfo
 * - notifications/initialized → 200, empty result
 * - tools/list → two tools: `echo`, `list_routes`
 * - tools/call `echo` → echoes the arguments back as text, plus whether
 *   an Authorization header was received (lets the e2e test prove the
 *   client sends the bearer token)
 * - tools/call anything else → JSON-RPC error -32602
 * - any other method → JSON-RPC error -32601
 */

declare(strict_types=1);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'method not allowed']);
    return;
}

$raw = (string) file_get_contents('php://input');
$request = json_decode($raw, true);
if (!is_array($request)) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
    return;
}

$method = (string) ($request['method'] ?? '');
$id = $request['id'] ?? null;
$params = is_array($request['params'] ?? null) ? $request['params'] : [];

header('Content-Type: application/json');

$result = static function (mixed $value) use ($id): void {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $value]);
};

$error = static function (int $code, string $message) use ($id): void {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
};

match ($method) {
    'initialize' => $result([
        'protocolVersion' => '2024-11-05',
        'capabilities' => ['tools' => []],
        'serverInfo' => ['name' => 'siro-mcp-mock', 'version' => '0.0.1'],
    ]),
    'notifications/initialized' => $result([]),
    'tools/list' => $result(['tools' => [
        ['name' => 'echo', 'description' => 'Echoes the arguments back.'],
        ['name' => 'list_routes', 'description' => 'Lists routes.'],
    ]]),
    'tools/call' => (static function () use ($params, $result, $error): void {
        $name = (string) ($params['name'] ?? '');
        if ($name === 'echo') {
            $result([
                'content' => [[
                    'type' => 'text',
                    'text' => (string) json_encode($params['arguments'] ?? []),
                ]],
                'isError' => false,
                'auth_header_present' => isset($_SERVER['HTTP_AUTHORIZATION'])
                    && $_SERVER['HTTP_AUTHORIZATION'] !== '',
            ]);
            return;
        }
        $error(-32602, 'Unknown tool: ' . $name);
    })(),
    default => $error(-32601, 'Method not found'),
};
