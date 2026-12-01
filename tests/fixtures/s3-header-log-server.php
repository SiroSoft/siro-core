<?php

/**
 * Header-logging mock server for Storage S3 tests (Post161HttpTest).
 *
 * Served by `php -S 127.0.0.1:18908` with this file as the router script.
 *
 * Every request appends one JSON line to the log file named by the
 * S3_LOG_FILE env var (default sys_get_temp_dir()/post161-s3-headers.log):
 * {"method": ..., "uri": ..., "headers": {...}} — so the test can prove
 * which headers Storage's S3 methods actually sent (notably the
 * Authorization header s3Exists() used to compute but never send).
 * Always answers 200 'S3-LOG-OK'.
 */

declare(strict_types=1);

$logFile = getenv('S3_LOG_FILE') ?: (sys_get_temp_dir() . '/post161-s3-headers.log');
$headers = [];
if (function_exists('getallheaders')) {
    $headers = getallheaders();
}
$entry = json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
    'uri' => $_SERVER['REQUEST_URI'] ?? '/',
    'headers' => $headers,
]);
if (is_string($entry)) {
    file_put_contents($logFile, $entry . PHP_EOL, FILE_APPEND);
}
header('Content-Type: text/plain');
echo 'S3-LOG-OK';
