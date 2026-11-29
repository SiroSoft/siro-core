<?php

/**
 * Mock SSE server for the A2 streaming tests (AiStreamingTest,
 * AiChatSessionTest). Lives in the repo — NOT in /tmp — so a VM restart
 * cannot wipe it (that is exactly what broke the gate once: the router
 * used to live at /tmp/g9-a2/sse-server.php and vanished on reboot).
 *
 * Routes:
 *   POST /stream — 200, SSE deltas spelling "Hello world", then [DONE].
 *   GET  /error  — 500, body "boom".
 *   anything else — 404.
 */

declare(strict_types=1);

$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if ($path === '/stream') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    echo "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n";
    echo "data: {\"choices\":[{\"delta\":{\"content\":\"world\"}}]}\n\n";
    echo "data: [DONE]\n\n";
    flush();
    return;
}

if ($path === '/error') {
    http_response_code(500);
    echo 'boom';
    return;
}

http_response_code(404);
echo 'not found';
