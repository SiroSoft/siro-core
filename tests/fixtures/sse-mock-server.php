<?php

/**
 * Mock SSE server for the A2 streaming tests (AiStreamingTest,
 * AiChatSessionTest). Lives in the repo — NOT in /tmp — so a VM restart
 * cannot wipe it (that is exactly what broke the gate once: the router
 * used to live at /tmp/g9-a2/sse-server.php and vanished on reboot).
 *
 * Routes:
 *   POST /stream — 200, SSE deltas spelling "Hello world", then [DONE].
 *   POST /stream-usage — 200, same deltas plus a final chunk carrying
 *     OpenAI-style usage {prompt_tokens: 7, completion_tokens: 3,
 *     total_tokens: 10}.
 *   POST /stream-error — 200, an `event: error` with message
 *     "upstream exploded", then [DONE].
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

if ($path === '/stream-usage') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    echo "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n";
    echo "data: {\"choices\":[{\"delta\":{\"content\":\"world\"}}]}\n\n";
    echo "data: {\"choices\":[],\"usage\":{\"prompt_tokens\":7,\"completion_tokens\":3,\"total_tokens\":10}}\n\n";
    echo "data: [DONE]\n\n";
    flush();
    return;
}

if ($path === '/stream-error') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    echo "event: error\ndata: {\"error\":{\"message\":\"upstream exploded\"}}\n\n";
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
