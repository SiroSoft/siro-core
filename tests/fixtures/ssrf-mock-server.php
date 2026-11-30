<?php

/**
 * Mock server for Http SSRF redirect tests (HttpSsrfTest).
 *
 * Served by `php -S 127.0.0.1:18905` with this file as the router script.
 *
 * Endpoints:
 *   /ok                    200 'OK-BODY'
 *   /echo-method           200 JSON {"method": ..., "body": ...} (raw request body)
 *   /canary                200 'CANARY-SSRF-HIT' (must never be returned while
 *                          SSRF protection is on)
 *   /redir-301-ok          301 Location: /ok            (relative)
 *   /redir-302-ok          302 Location: /ok
 *   /redir-303-ok          303 Location: /ok
 *   /redir-307-ok          307 Location: /ok
 *   /redir-308-ok          308 Location: /ok
 *   /redir-301-abs         301 Location: absolute http://{host}/ok
 *   /redir-301-post        301 Location: /echo-method
 *   /redir-302-post        302 Location: /echo-method
 *   /redir-303-post        303 Location: /echo-method
 *   /redir-307-post        307 Location: /echo-method
 *   /redir-308-post        308 Location: /echo-method
 *   /redir-chain-ok        301 Location: /redir-301-ok (two-hop chain)
 *   /redir-loop            301 Location: /redir-loop    (exceeds the 5-hop cap)
 *   /redir-301-loopback    301 Location: http://127.0.0.1:{port}/canary
 *   /redir-307-loopback    307 Location: http://127.0.0.1:{port}/canary
 *   /redir-301-meta-ali-hex 301 Location: http://0x646464c8:{port}/canary
 *   /redir-301-meta-ali-dec 301 Location: http://1684301000:{port}/canary
 *   /redir-301-meta-ali-oct 301 Location: http://0144.0144.0144.0310:{port}/canary
 *   /redir-301-meta-aws-hex 301 Location: http://0xa9fea9fe:{port}/canary
 *   /redir-chain-meta      301 Location: /redir-301-meta-ali-hex (two-hop chain
 *                          ending at an encoded metadata IP)
 *   /redir-301-stream      301 Location: /stream-body (with a 301 response body
 *                          that must be discarded, never delivered)
 *   /stream-body           200 'CHUNK-1CHUNK-2'
 */

declare(strict_types=1);

$ssrfRedirect = static function (string $location, int $status, string $body = ''): void {
    http_response_code($status);
    header('Location: ' . $location);
    header('Content-Type: text/plain');
    echo $body;
};

$ssrfEchoMethod = static function (): void {
    header('Content-Type: application/json');
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'body' => file_get_contents('php://input'),
    ]);
};

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:18905';
$port = explode(':', $host)[1] ?? '18905';

match ($uri) {
    '/ok' => (function (): void {
        header('Content-Type: text/plain');
        echo 'OK-BODY';
    })(),
    '/echo-method' => $ssrfEchoMethod(),
    '/canary' => (function (): void {
        header('Content-Type: text/plain');
        echo 'CANARY-SSRF-HIT';
    })(),
    '/redir-301-ok' => $ssrfRedirect('/ok', 301),
    '/redir-302-ok' => $ssrfRedirect('/ok', 302),
    '/redir-303-ok' => $ssrfRedirect('/ok', 303),
    '/redir-307-ok' => $ssrfRedirect('/ok', 307),
    '/redir-308-ok' => $ssrfRedirect('/ok', 308),
    '/redir-301-abs' => $ssrfRedirect('http://' . $host . '/ok', 301),
    '/redir-301-post' => $ssrfRedirect('/echo-method', 301),
    '/redir-302-post' => $ssrfRedirect('/echo-method', 302),
    '/redir-303-post' => $ssrfRedirect('/echo-method', 303),
    '/redir-307-post' => $ssrfRedirect('/echo-method', 307),
    '/redir-308-post' => $ssrfRedirect('/echo-method', 308),
    '/redir-chain-ok' => $ssrfRedirect('/redir-301-ok', 301),
    '/redir-loop' => $ssrfRedirect('/redir-loop', 301),
    '/redir-301-loopback' => $ssrfRedirect('http://' . $host . '/canary', 301),
    '/redir-307-loopback' => $ssrfRedirect('http://' . $host . '/canary', 307),
    '/redir-301-meta-ali-hex' => $ssrfRedirect('http://0x646464c8:' . $port . '/canary', 301),
    '/redir-301-meta-ali-dec' => $ssrfRedirect('http://1684301000:' . $port . '/canary', 301),
    '/redir-301-meta-ali-oct' => $ssrfRedirect('http://0144.0144.0144.0310:' . $port . '/canary', 301),
    '/redir-301-meta-aws-hex' => $ssrfRedirect('http://0xa9fea9fe:' . $port . '/canary', 301),
    '/redir-chain-meta' => $ssrfRedirect('/redir-301-meta-ali-hex', 301),
    '/redir-301-stream' => $ssrfRedirect('/stream-body', 301, 'REDIRECT-BODY-MUST-BE-DISCARDED'),
    '/stream-body' => (function (): void {
        header('Content-Type: text/plain');
        echo 'CHUNK-1CHUNK-2';
    })(),
    default => (function (): void {
        http_response_code(404);
        echo 'not found';
    })(),
};
