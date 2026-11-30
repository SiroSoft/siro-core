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
 *   --- post-v1.6.1 http lane (Post161HttpTest) ---
 *   /echo-headers          200 JSON of the credential headers the server saw
 *                          (authorization, cookie, x-api-key,
 *                          proxy-authorization — lowercased, '' when absent)
 *   /redir-301-cross-port  301 Location: http://127.0.0.1:{?to=PORT}/echo-headers
 *                          (port-only origin change; M2 live test)
 *   /redir-userinfo        301 Location: http://eviluser:evilpass@{host}/echo-headers
 *                          (userinfo in a redirect Location; R3A-N4 live test)
 *   /redir-multi-location  301 with TWO Location headers: first /ok, last
 *                          /canary (R3A-N3: last wins, like curl)
 *   /big                   200 with an 11 MB body (M3 size-cap test)
 *   /file                  200 'DOWNLOAD-OK' (RuntimeManager::download test)
 *   /redir-file            301 Location: /file (download redirect test)
 */

declare(strict_types=1);

$ssrfRedirect = static function (string $location, int $status, string $body = ''): void {
    http_response_code($status);
    header('Location: ' . $location);
    header('Content-Type: text/plain');
    echo $body;
};

$ssrfEchoHeaders = static function (): void {
    $headers = [];
    foreach (['authorization', 'cookie', 'x-api-key', 'proxy-authorization'] as $name) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $headers[$name] = $_SERVER[$key] ?? '';
    }
    header('Content-Type: application/json');
    echo json_encode($headers);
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
    '/echo-headers' => $ssrfEchoHeaders(),
    '/redir-301-cross-port' => (function () use ($ssrfRedirect, $port): void {
        $to = (string) ($_GET['to'] ?? $port);
        $ssrfRedirect('http://127.0.0.1:' . $to . '/echo-headers', 301);
    })(),
    '/redir-userinfo' => (function () use ($ssrfRedirect, $host): void {
        $ssrfRedirect('http://eviluser:evilpass@' . $host . '/echo-headers', 301);
    })(),
    '/redir-multi-location' => (function (): void {
        http_response_code(301);
        header('Location: /ok');
        header('Location: /canary', false);
        header('Content-Type: text/plain');
        echo 'MULTI-LOCATION-REDIRECT-BODY';
    })(),
    '/big' => (function (): void {
        header('Content-Type: text/plain');
        echo str_repeat('x', 11 * 1024 * 1024);
    })(),
    '/file' => (function (): void {
        header('Content-Type: application/octet-stream');
        echo 'DOWNLOAD-OK';
    })(),
    '/redir-file' => $ssrfRedirect('/file', 301),
    default => (function (): void {
        http_response_code(404);
        echo 'not found';
    })(),
};
