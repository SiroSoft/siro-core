<?php

/**
 * Bench routes for scripts/bench-http.php (serve mode).
 *
 * Loaded by App::loadRoutes() on every request. The database is pointed at
 * the run's seeded file DB by the serve block in bench-http.php before this
 * file is required. Loaded with $app / $router / $schedule in scope (see
 * App::loadRoutes()).
 *
 * @var \Siro\Core\Router $router
 */

declare(strict_types=1);

use Siro\Core\Database;
use Siro\Core\Request;
use Siro\Core\Response;

$router->get('/bench/hello', fn (Request $req): Response => Response::success(['message' => 'ok']));

$router->get('/bench/products', function (Request $req): Response {
    $rows = Database::select('SELECT id, name, price FROM bench_products ORDER BY id LIMIT 20');
    return Response::success(['data' => $rows, 'total' => count($rows)]);
});

$router->get('/bench/me', function (Request $req): Response {
    $user = $req->user();
    return Response::success([
        'name' => is_array($user) ? ($user['name'] ?? null) : null,
        'plan' => is_array($user) ? ($user['plan'] ?? null) : null,
        'key_id' => is_array($user) ? ($user['key_id'] ?? null) : null,
    ]);
}, ['apikey']);
