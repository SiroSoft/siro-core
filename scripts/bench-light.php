<?php

/**
 * Lightweight ("how small") cross-framework measurement.
 *
 * Fresh-installs each target app with identical flags
 * (`composer create-project --no-dev --no-interaction`, then
 * `composer install --no-dev --optimize-autoloader` to normalize), and
 * measures, per app:
 *   - direct runtime dependencies (composer.json require, minus php/ext-*)
 *   - total installed packages (vendor/composer/installed.json)
 *   - vendor/ size on disk after --no-dev install
 *   - framework package dist size on Packagist (latest stable, HEAD request)
 *   - server RSS idle and after 50 probe requests (php -S, 1 worker,
 *     OPcache on; probe path per target, default "/")
 *
 *   php scripts/bench-light.php [--workdir=/tmp/bench-light]
 *       [--targets=siro,laravel,slim,symfony,api-platform,yii]
 *       [--composer=/path/to/composer] [--keep] [--log=path|--no-log]
 *   composer bench:light
 *
 * A target that fails to install is recorded with its error tail and the
 * run continues — "not measured" is a result, never silently dropped.
 * Raw JSON log: docs/bench-logs/light-YYYYMMDD-HHMMSS.json
 *
 * Exit code: 0 when every requested target measured, 1 otherwise.
 */

declare(strict_types=1);

/** @return array<string, array{create: string, dist: string, probe: string, note: string}> */
function lightTargets(): array
{
    return [
        'siro' => [
            'create' => 'sirosoft/api',
            'dist' => 'sirosoft/core',
            'probe' => '/',
            'note' => 'SiroPHP skeleton (sirosoft/api) + sirosoft/core',
        ],
        'laravel' => [
            'create' => 'laravel/laravel',
            'dist' => 'laravel/framework',
            'probe' => '/',
            'note' => 'Laravel skeleton; resolved framework version recorded from installed.json',
        ],
        'slim' => [
            'create' => '',
            'dist' => 'slim/slim',
            'probe' => '/',
            'note' => 'slim/slim + slim/psr7 hand-wired (no maintained skeleton); no app code beyond vendor',
        ],
        'symfony' => [
            'create' => 'symfony/skeleton',
            'dist' => 'symfony/framework-bundle',
            'probe' => '/',
            'note' => 'Symfony skeleton (minimal/API-mode base; extra bundles not added)',
        ],
        'api-platform' => [
            // api-platform/api-platform is an installer package, not an app;
            // the documented app path is Symfony skeleton + api-platform/core.
            'create' => 'symfony/skeleton',
            'require' => ['api-platform/core'],
            'dist' => 'api-platform/core',
            'probe' => '/api',
            'note' => 'Symfony skeleton + api-platform/core (documented API Platform app path)',
        ],
        'yii' => [
            'create' => 'yiisoft/app',
            'dist' => 'yiisoft/app',
            'probe' => '/',
            'note' => 'Yii 3 app template (yiisoft/app); no single yii-core package in Yii3',
        ],
    ];
}

/** @param array<int, string> $argv */
function lightArg(array $argv, string $name, string $default): string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--' . $name . '=')) {
            return substr($arg, strlen($name) + 3);
        }
    }
    return $default;
}

/** @param array<int, string> $argv */
function lightFlag(array $argv, string $name): bool
{
    return in_array('--' . $name, $argv, true);
}

/**
 * Run a command, return [exit, output-tail]. Output is also appended to
 * $logFile when given so install failures stay auditable.
 *
 * @param array<int, string> $cmd
 * @return array{0: int, 1: string}
 */
function lightRun(array $cmd, string $cwd, int $timeoutSec, ?string $logFile = null): array
{
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = array_merge($_SERVER, [
        'COMPOSER_NO_INTERACTION' => '1',
        'COMPOSER_DISABLE_NETWORK' => '0',
        // Root containers: without this Composer disables plugins, and
        // Symfony Flex (skeleton recipes) silently never runs.
        'COMPOSER_ALLOW_SUPERUSER' => '1',
    ]);
    // Keep only string env values for proc_open.
    $env = array_filter($env, static fn ($v): bool => is_string($v));
    $pipes = [];
    $process = proc_open($cmd, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) {
        return [1, 'proc_open failed: ' . implode(' ', $cmd)];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $output = '';
    $deadline = microtime(true) + $timeoutSec;
    $exit = null;
    while (true) {
        $output .= (string) stream_get_contents($pipes[1]);
        $output .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit = $status['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($process, 9);
            $exit = 124;
            $output .= "\n[TIMEOUT after {$timeoutSec}s]";
            break;
        }
        usleep(100_000);
    }
    $output .= (string) stream_get_contents($pipes[1]);
    $output .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    if ($logFile !== null) {
        file_put_contents($logFile, '$ ' . implode(' ', $cmd) . "\n" . $output . "\n", FILE_APPEND);
    }
    $lines = array_slice(explode("\n", trim($output)), -15);
    return [$exit ?? 1, implode("\n", $lines)];
}

function lightDirBytes(string $dir): int
{
    if (!is_dir($dir)) {
        return 0;
    }
    $bytes = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $file) {
        if ($file->isFile() && !$file->isLink()) {
            $bytes += $file->getSize();
        }
    }
    return $bytes;
}

/** RSS of a pid in bytes from /proc, or null. */
function lightRss(int $pid): ?int
{
    $status = @file_get_contents("/proc/{$pid}/status");
    if ($status === false || preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m) !== 1) {
        return null;
    }
    return (int) $m[1] * 1024;
}

/** Latest stable dist size (bytes) for a Packagist package, or null. */
function lightDistBytes(string $package): ?array
{
    $url = 'https://repo.packagist.org/p2/' . $package . '.json';
    $json = lightHttpGet($url);
    if ($json === null) {
        return null;
    }
    $data = json_decode($json, true);
    $versions = $data['packages'][$package] ?? null;
    if (!is_array($versions)) {
        return null;
    }
    foreach ($versions as $v) {
        $version = (string) ($v['version'] ?? '');
        if (str_contains($version, 'dev') || str_contains($version, 'alpha')
            || str_contains($version, 'beta') || str_contains($version, 'RC')) {
            continue;
        }
        $distUrl = $v['dist']['url'] ?? null;
        if (!is_string($distUrl)) {
            return null;
        }
        $size = lightHttpHeadSize($distUrl);
        return ['package' => $package, 'version' => $version, 'dist_bytes' => $size, 'dist_url' => $distUrl];
    }
    return null;
}


/** GET via curl when available (honours https_proxy), else PHP streams. */
function lightHttpGet(string $url): ?string
{
    if (trim((string) shell_exec('command -v curl')) !== '') {
        $out = shell_exec('curl -fsSL --max-time 30 -A siro-bench-light '
            . escapeshellarg($url) . ' 2>/dev/null');
        return is_string($out) && $out !== '' ? $out : null;
    }
    $ctx = stream_context_create(['http' => ['timeout' => 30,
        'header' => "User-Agent: siro-bench-light\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    return $body === false ? null : $body;
}

/** Dist size in bytes: download the archive and measure it (HEAD often
 *  has no Content-Length through redirects/chunked encoding). */
function lightHttpHeadSize(string $url): ?int
{
    if (trim((string) shell_exec('command -v curl')) === '') {
        return null;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'siro-dist-');
    if ($tmp === false) {
        return null;
    }
    shell_exec('curl -fsSL --max-time 120 -A siro-bench-light -o '
        . escapeshellarg($tmp) . ' ' . escapeshellarg($url) . ' 2>/dev/null');
    $size = is_file($tmp) ? filesize($tmp) : false;
    @unlink($tmp);
    return $size === false || $size === 0 ? null : $size;
}

/**
 * Boot php -S on the app docroot, measure RSS idle + after probe requests.
 *
 * @return array<string, mixed>
 */
function lightRam(string $appDir, string $probePath): array
{
    $docroot = is_dir($appDir . '/public') ? $appDir . '/public' : $appDir;
    $router = $docroot . '/index.php';
    if (!is_file($router)) {
        return ['error' => 'no public/index.php router'];
    }
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
    $logFile = $appDir . '/.bench-light-server.log';
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['file', $logFile, 'w'], 2 => ['file', $logFile, 'w']];
    $env = array_filter(array_merge($_SERVER, ['PHP_CLI_SERVER_WORKERS' => '1']),
        static fn ($v): bool => is_string($v));
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1',
            '-S', '127.0.0.1:' . $port, '-t', $docroot, $router],
        $descriptors, $pipes, $appDir, $env
    );
    if (!is_resource($process)) {
        return ['error' => 'server start failed'];
    }
    $pid = proc_get_status($process)['pid'];
    try {
        $ready = false;
        $deadline = microtime(true) + 20.0;
        while (microtime(true) < $deadline) {
            $r = @file_get_contents('http://127.0.0.1:' . $port . $probePath);
            if ($r !== false || isset($http_response_header)) {
                $ready = true;
                break;
            }
            usleep(200_000);
        }
        if (!$ready) {
            return ['error' => 'server not ready in 20s', 'server_log_tail' =>
                implode("\n", array_slice(explode("\n", (string) @file_get_contents($logFile)), -10))];
        }
        usleep(300_000);
        $idle = lightRss($pid);
        $statuses = [];
        for ($i = 0; $i < 50; $i++) {
            @file_get_contents('http://127.0.0.1:' . $port . $probePath);
            $line = ($http_response_header[0] ?? 'none');
            $statuses[$line] = ($statuses[$line] ?? 0) + 1;
        }
        usleep(200_000);
        $after = lightRss($pid);
        return [
            'probe_path' => $probePath,
            'probe_statuses' => $statuses,
            'rss_idle_bytes' => $idle,
            'rss_after_50_probe_bytes' => $after,
        ];
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
}

/** @param array<int, string> $argv */
function lightMain(array $argv): int
{
    $targets = lightTargets();
    $wanted = array_filter(array_map('trim', explode(',', lightArg($argv, 'targets', implode(',', array_keys($targets))))));
    $workdir = lightArg($argv, 'workdir', sys_get_temp_dir() . '/siro-bench-light-' . date('Ymd-His'));
    $composer = lightArg($argv, 'composer', 'composer');
    $timeout = max(60, (int) lightArg($argv, 'install-timeout', '900'));
    if (!is_dir($workdir) && !mkdir($workdir, 0777, true)) {
        fwrite(STDERR, "Cannot create workdir {$workdir}\n");
        return 1;
    }
    echo "Light measurement — PHP " . PHP_VERSION . " | workdir {$workdir}\n";
    echo 'Load avg: ' . implode(' ', array_map(static fn ($v): string => number_format((float) $v, 2), sys_getloadavg() ?: [])) . "\n\n";

    $results = [];
    $failed = false;
    foreach ($wanted as $name) {
        if (!isset($targets[$name])) {
            fwrite(STDERR, "Unknown target '{$name}'\n");
            $failed = true;
            continue;
        }
        $spec = $targets[$name];
        $appDir = $workdir . '/' . $name;
        $installLog = $workdir . '/' . $name . '-install.log';
        echo "== {$name} ({$spec['note']})\n";
        $t0 = microtime(true);
        if ($spec['create'] !== '') {
            [$exit, $tail] = lightRun(
                [$composer, 'create-project', $spec['create'], $appDir, '--no-dev', '--no-interaction', '--prefer-dist'],
                $workdir, $timeout, $installLog
            );
        } else {
            // Slim: hand-wired minimal app (no maintained skeleton).
            mkdir($appDir . '/public', 0777, true);
            file_put_contents($appDir . '/composer.json', json_encode([
                'name' => 'bench/slim-app',
                'require' => ['php' => '>=8.2', 'slim/slim' => '^4.0', 'slim/psr7' => '^1.0'],
            ], JSON_PRETTY_PRINT) . "\n");
            file_put_contents($appDir . '/public/index.php', "<?php echo 'ok';\n");
            [$exit, $tail] = lightRun(
                [$composer, 'install', '--no-dev', '--no-interaction', '--prefer-dist'],
                $appDir, $timeout, $installLog
            );
        }
        if ($exit === 0 && !empty($spec['require'])) {
            [$exit, $tail] = lightRun(
                array_merge([$composer, 'require', '--no-interaction', '--prefer-dist'], $spec['require']),
                $appDir, $timeout, $installLog
            );
        }
        $installSec = microtime(true) - $t0;
        if ($exit !== 0 || !is_dir($appDir . '/vendor')) {
            echo "   INSTALL FAILED exit={$exit} ({$installSec}s) — recorded as not measured\n";
            $results[$name] = ['measured' => false, 'install_exit' => $exit,
                'install_seconds' => round($installSec, 1), 'error_tail' => $tail,
                'install_log' => $installLog, 'note' => $spec['note']];
            $failed = true;
            continue;
        }
        // Normalize: same flags for every app.
        lightRun([$composer, 'install', '--no-dev', '--no-interaction', '--optimize-autoloader'],
            $appDir, $timeout, $installLog);

        $composerJson = json_decode((string) @file_get_contents($appDir . '/composer.json'), true);
        $require = is_array($composerJson['require'] ?? null) ? $composerJson['require'] : [];
        $direct = array_filter(array_keys($require),
            static fn (string $p): bool => $p !== 'php' && !str_starts_with($p, 'ext-') && !str_starts_with($p, 'lib-'));
        $installed = json_decode((string) @file_get_contents($appDir . '/vendor/composer/installed.json'), true);
        $packages = $installed['packages'] ?? $installed ?? [];
        $versions = [];
        foreach ((array) $packages as $pkg) {
            if (isset($pkg['name'], $pkg['version'])) {
                $versions[(string) $pkg['name']] = (string) $pkg['version'];
            }
        }
        $vendorBytes = lightDirBytes($appDir . '/vendor');
        $dist = lightDistBytes($spec['dist']);
        $ram = lightRam($appDir, $spec['probe']);
        $row = [
            'measured' => true,
            'note' => $spec['note'],
            'app_dir' => $appDir,
            'install_seconds' => round($installSec, 1),
            'direct_runtime_deps' => count($direct),
            'direct_runtime_dep_names' => array_values($direct),
            'total_packages' => count($versions),
            'vendor_bytes' => $vendorBytes,
            'framework_dist' => $dist,
            'ram' => $ram,
            'package_versions' => $versions,
        ];
        $results[$name] = $row;
        printf("   direct deps %d | total packages %d | vendor %.1f MiB | dist %s | RSS idle %s after-probe %s\n",
            $row['direct_runtime_deps'], $row['total_packages'], $vendorBytes / 1048576,
            $dist !== null && $dist['dist_bytes'] !== null
                ? sprintf('%s %s %.2f MiB', $dist['package'], $dist['version'], $dist['dist_bytes'] / 1048576)
                : 'n/a',
            isset($ram['rss_idle_bytes']) && $ram['rss_idle_bytes'] !== null
                ? sprintf('%.1f MiB', $ram['rss_idle_bytes'] / 1048576) : 'n/a',
            isset($ram['rss_after_50_probe_bytes']) && $ram['rss_after_50_probe_bytes'] !== null
                ? sprintf('%.1f MiB', $ram['rss_after_50_probe_bytes'] / 1048576) : 'n/a');
    }

    $log = [
        'tool' => 'scripts/bench-light.php',
        'date' => date('c'),
        'php' => PHP_VERSION,
        'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
        'method' => 'fresh composer create-project --no-dev --prefer-dist, then install --no-dev '
            . '--optimize-autoloader; vendor bytes = sum of file sizes; dist = Packagist latest '
            . 'stable dist archive downloaded and measured; RAM = php -S single worker RSS idle and after 50 '
            . 'probe requests to the target probe path (default route, not a CRUD workload)',
        'load_avg_end' => sys_getloadavg(),
        'workdir' => $workdir,
        'results' => $results,
    ];
    if (!lightFlag($argv, 'no-log')) {
        $logPath = lightArg($argv, 'log', '');
        $logFile = $logPath !== '' ? $logPath
            : dirname(__DIR__) . '/docs/bench-logs/light-' . date('Ymd-His') . '.json';
        if (!is_dir(dirname($logFile))) {
            mkdir(dirname($logFile), 0777, true);
        }
        file_put_contents($logFile, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo "\nRaw log: {$logFile}\n";
    }
    echo "Apps kept in {$workdir} (delete manually; bench-small-host.php can reuse them).\n";
    return $failed ? 1 : 0;
}

exit(lightMain($argv));
