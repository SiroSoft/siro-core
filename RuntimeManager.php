<?php

declare(strict_types=1);

namespace Siro\Core;

final class RuntimeManager
{
    private readonly string $runtimeDir;
    private readonly string $binDir;

    public function __construct()
    {
        $home = getenv('HOME') ?: (getenv('USERPROFILE') ?: sys_get_temp_dir());
        $this->runtimeDir = $home . DIRECTORY_SEPARATOR . '.siro' . DIRECTORY_SEPARATOR . 'runtime';
        $this->binDir = $home . DIRECTORY_SEPARATOR . '.siro' . DIRECTORY_SEPARATOR . 'bin';
    }

    public function runtimeDir(): string
    {
        return $this->runtimeDir;
    }
    public function binDir(): string
    {
        return $this->binDir;
    }

    /** @return array{success: bool, message: string, dir?: string} */
    public function install(string $version): array
    {
        $phpVersion = self::resolveVersion($version);
        $targetDir = $this->runtimeDir . DIRECTORY_SEPARATOR . $phpVersion;

        if (is_dir($targetDir)) {
            return [
                'success' => true,
                'message' => "Siro Runtime {$phpVersion} already installed",
                'dir' => $targetDir
            ];
        }

        $url = self::getDownloadUrl(PHP_OS_FAMILY, $phpVersion);
        if ($url === null) {
            return [
                'success' => false,
                'message' => "Auto-install not yet supported on " . PHP_OS_FAMILY . ". Install PHP {$version} manually."
            ];
        }

        $zipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "siro-php-{$phpVersion}.zip";
        Logger::debug("Downloading PHP {$phpVersion} from {$url}");

        $success = self::download($url, $zipFile);
        if (!$success) {
            @unlink($zipFile);
            return ['success' => false, 'message' => "Download failed from {$url}"];
        }

        $extracted = self::extract($zipFile, $targetDir);
        @unlink($zipFile);
        if (!$extracted) {
            return ['success' => false, 'message' => 'Extraction failed'];
        }

        self::writePhpIni($targetDir);
        $this->setActive($phpVersion);
        $this->linkBinary($targetDir);

        return ['success' => true, 'message' => "Siro Runtime {$phpVersion} installed", 'dir' => $targetDir];
    }

    /** @return array{success: bool, message: string} */
    public function switch(string $version): array
    {
        $phpVersion = self::resolveVersion($version);
        $targetDir = $this->runtimeDir . DIRECTORY_SEPARATOR . $phpVersion;

        if (!is_dir($targetDir)) {
            return [
                'success' => false,
                'message' => "Siro Runtime {$phpVersion} not installed. Run: siro runtime:install {$version}"
            ];
        }

        $this->setActive($phpVersion);
        $this->linkBinary($targetDir);
        return ['success' => true, 'message' => "Switched to Siro Runtime {$phpVersion}"];
    }

    /** @return array<int, array{version: string, active: bool, php_version: string, path: string}> */
    public function listVersions(): array
    {
        if (!is_dir($this->runtimeDir)) {
            return [];
        }

        $active = $this->getActive();
        $versions = [];
        $dirs = glob($this->runtimeDir . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR);
        if ($dirs === false) {
            return [];
        }

        foreach ($dirs as $dir) {
            $dir = (string) $dir;
            $ver = basename($dir);
            $phpBin = $dir . DIRECTORY_SEPARATOR . 'php.exe';
            if (!is_file($phpBin)) {
                $phpBin = $dir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php';
            }
            $actualVer = is_file($phpBin) ? self::getPhpVersion($phpBin) : '?';
            $versions[] = [
                'version' => $ver,
                'active' => $ver === $active,
                'php_version' => $actualVer,
                'path' => $dir,
            ];
        }

        return $versions;
    }

    /** @return array{success: bool, message: string} */
    public function remove(string $version): array
    {
        $phpVersion = self::resolveVersion($version);
        $targetDir = $this->runtimeDir . DIRECTORY_SEPARATOR . $phpVersion;

        if (!is_dir($targetDir)) {
            return ['success' => false, 'message' => "Siro Runtime {$phpVersion} not installed"];
        }

        self::rmdirRecursive($targetDir);
        $active = $this->getActive();
        if ($active === $phpVersion) {
            $versions = $this->listVersions();
            if ($versions !== []) {
                $this->setActive($versions[0]['version']);
            } else {
                @unlink($this->runtimeDir . DIRECTORY_SEPARATOR . 'current');
            }
        }

        return ['success' => true, 'message' => "Siro Runtime {$phpVersion} removed"];
    }

    public function getActive(): string
    {
        $file = $this->runtimeDir . DIRECTORY_SEPARATOR . 'current';
        if (!is_file($file)) {
            return '';
        }
        $content = file_get_contents($file);
        return $content !== false ? trim($content) : '';
    }

    public function currentPhpBinary(): string
    {
        $active = $this->getActive();
        if ($active === '') {
            return PHP_BINARY;
        }

        $candidates = [
            $this->runtimeDir . DIRECTORY_SEPARATOR . $active . DIRECTORY_SEPARATOR . 'php.exe',
            $this
                ->runtimeDir . DIRECTORY_SEPARATOR . $active . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR .
                'php',
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return PHP_BINARY;
    }

    private function setActive(string $version): void
    {
        if (!is_dir($this->runtimeDir)) {
            mkdir($this->runtimeDir, 0755, true);
        }
        file_put_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current', $version);
    }

    private function linkBinary(string $targetDir): void
    {
        if (!is_dir($this->binDir)) {
            mkdir($this->binDir, 0755, true);
        }

        $phpSrc = null;
        $candidates = [
            $targetDir . DIRECTORY_SEPARATOR . 'php.exe',
            $targetDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php',
        ];
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $phpSrc = $c;
                break;
            }
        }
        if ($phpSrc === null) {
            return;
        }

        $this->createSiroWrapper();
        $this->createPhpWrapper($phpSrc);
    }

    private function createSiroWrapper(): void
    {
        $batContent = "@echo off\r\nphp \"%~dp0..\\runtime\\current.bat\" \"%~dp0..\\siro.phar\" %*\r\n";
        file_put_contents($this->binDir . DIRECTORY_SEPARATOR . 'siro.bat', $batContent);

        $shContent =
            "#!/bin/sh\nexec php \"$(dirname \"$0\")/../runtime/current.sh\" \"$(dirname \"$0\")/../siro.phar\" " .
            "\"$@\"\n";
        file_put_contents($this->binDir . DIRECTORY_SEPARATOR . 'siro', $shContent);
        @chmod($this->binDir . DIRECTORY_SEPARATOR . 'siro', 0755);
    }

    private function createPhpWrapper(string $phpSrc): void
    {
        $batContent = "@echo off\r\n\"{$phpSrc}\" %*\r\n";
        file_put_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.bat', $batContent);

        $shContent = "#!/bin/sh\nexec \"{$phpSrc}\" \"$@\"\n";
        file_put_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.sh', $shContent);
        @chmod($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.sh', 0755);
    }

    private static function resolveVersion(string $input): string
    {
        return match ($input) {
            '8.0' => '8.0.30',
            '8.1' => '8.1.31',
            '8.2' => '8.2.31',
            '8.3' => '8.3.17',
            '8.4' => '8.4.5',
            default => $input,
        };
    }

    private static function getDownloadUrl(string $os, string $version): ?string
    {
        return match ($os) {
            'Windows' => sprintf(
                'https://windows.php.net/downloads/releases/php-%s-Win32-vs16-x64.zip',
                $version
            ),
            default => null,
        };
    }

    /**
     * Download $url to $dest. Hardened (M8):
     *  - SSRF validation via the shared Http validator on the initial URL
     *    AND on every redirect hop (redirects are followed manually, so
     *    curl never fetches an unvalidated target).
     *  - HTTP(S) only, at most 5 redirects, no https → http downgrade
     *    on redirect hops, no ambient proxy.
     *  - The validated address is pinned per hop (CURLOPT_RESOLVE), so a
     *    DNS answer changing between validation and connect cannot
     *    rebind the download to a private address.
     *  - Optional SHA-256 check: pass the publisher's hash when the call
     *    site has one; a mismatch deletes the file and fails the
     *    download. Call sites currently pass none — windows.php.net /
     *    dev.mysql.com publish no pinned hash in this codebase — so the
     *    download is authenticated by TLS + the pinned host only. Pin
     *    hashes at the call sites to close that gap.
     *  - No response-size cap here by design: runtime binaries exceed
     *    Http's 10 MB default cap (M3 opt-out for this trusted download
     *    path only).
     *
     * Returns false (never throws) on validation failure, transport
     * failure, non-200 status, or hash mismatch.
     */
    private static function download(string $url, string $dest, ?string $expectedSha256 = null): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        try {
            Http::validateUrl($url);
        } catch (\RuntimeException $e) {
            return false;
        }

        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $ok = self::downloadOnce($url, $dest);
            } catch (\RuntimeException $e) {
                // SSRF validation on a redirect hop: deterministic, do
                // not retry.
                if (str_contains($e->getMessage(), 'SSRF blocked')) {
                    @unlink($dest);
                    return false;
                }
                $ok = false;
            }
            if ($ok) {
                if ($expectedSha256 !== null) {
                    $actual = hash_file('sha256', $dest);
                    if ($actual === false || !hash_equals(strtolower($expectedSha256), strtolower($actual))) {
                        @unlink($dest);
                        return false;
                    }
                }
                return true;
            }

            if ($attempt < $maxAttempts) {
                echo " retry {$attempt}/{$maxAttempts}...";
                sleep(2);
            }
            @unlink($dest);
        }
        return false;
    }

    /**
     * One download attempt: follows up to 5 redirects manually, each
     * hop re-validated through Http::validateUrl() and DNS-pinned.
     *
     * @throws \RuntimeException with 'SSRF blocked' when a redirect hop is rejected.
     */
    private static function downloadOnce(string $url, string $dest): bool
    {
        $currentUrl = $url;
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $fp = fopen($dest, 'w+');
            if ($fp === false) {
                return false;
            }

            $location = null;
            $ch = curl_init($currentUrl);
            if ($ch === false) {
                fclose($fp);
                return false;
            }

            $headerFn = static function (mixed $handle, string $header) use (&$location): int {
                if (str_starts_with(strtolower($header), 'location:')) {
                    $location = trim(substr($header, strlen('location:')));
                }
                return strlen($header);
            };
            $curlOpts = [
                CURLOPT_FILE => $fp,
                CURLOPT_TIMEOUT => 180,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_PROXY => '',
                CURLOPT_HEADERFUNCTION => $headerFn,
            ];
            $resolve = Http::resolveForCurl($currentUrl);
            if ($resolve !== []) {
                $curlOpts[CURLOPT_RESOLVE] = $resolve;
            }
            curl_setopt_array($ch, $curlOpts);
            $success = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            fclose($fp);

            if ($success === false) {
                return false;
            }
            if ($httpCode === 200) {
                return true;
            }
            if (!in_array($httpCode, [301, 302, 303, 307, 308], true) || $location === null || $location === '') {
                return false;
            }
            if ($redirects === 5) {
                return false;
            }
            // Resolve relative redirects against the current URL, then
            // re-validate the hop before fetching it. A redirect must
            // never downgrade https → http.
            $nextUrl = self::resolveRedirectTarget($currentUrl, $location);
            $nextScheme = strtolower((string) parse_url($nextUrl, PHP_URL_SCHEME));
            $currentScheme = strtolower((string) parse_url($currentUrl, PHP_URL_SCHEME));
            if (
                ($nextScheme !== 'http' && $nextScheme !== 'https')
                || ($currentScheme === 'https' && $nextScheme === 'http')
            ) {
                return false;
            }
            Http::validateUrl($nextUrl);
            $currentUrl = $nextUrl;
            @unlink($dest);
        }
        return false;
    }

    /**
     * Resolve a redirect Location against the current URL (absolute,
     * protocol-relative, absolute-path, or relative). Userinfo is
     * stripped (R3A-N4): a redirect must never smuggle credentials into
     * the next hop.
     */
    private static function resolveRedirectTarget(string $currentUrl, string $location): string
    {
        $location = trim($location);
        $parsed = parse_url($location);
        if ($parsed === false) {
            return $location;
        }
        if (isset($parsed['scheme'])) {
            $withoutUserinfo = (string) preg_replace(
                '#^([a-z][a-z0-9+.-]*://)[^/@]*@#i',
                '$1',
                $location
            );
            $stripped = strtok($withoutUserinfo, '#');
            return $stripped === false ? $withoutUserinfo : $stripped;
        }
        $base = parse_url($currentUrl);
        if ($base === false) {
            return $location;
        }
        if (isset($parsed['host'])) {
            $stripped = strtok($location, '#');
            return ($base['scheme'] ?? 'https') . ':' . ($stripped === false ? $location : $stripped);
        }
        $authority = ($base['host'] ?? '');
        if (isset($base['port'])) {
            $authority .= ':' . $base['port'];
        }
        $path = $parsed['path'] ?? '';
        if ($path === '') {
            $merged = $base['path'] ?? '/';
        } elseif (str_starts_with($path, '/')) {
            $merged = $path;
        } else {
            $basePath = $base['path'] ?? '/';
            $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $merged = $dir . $path;
        }
        $url = ($base['scheme'] ?? 'https') . '://' . $authority . $merged;
        if (isset($parsed['query'])) {
            $url .= '?' . $parsed['query'];
        }
        return $url;
    }

    private static function extract(string $zipFile, string $targetDir): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return false;
        }

        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        $zip->extractTo($targetDir);
        $zip->close();
        return true;
    }

    private static function writePhpIni(string $targetDir): void
    {
        $ini = implode("\r\n", [
            '[PHP]',
            'extension_dir = "ext"',
            'extension=openssl',
            'extension=pdo_mysql',
            'extension=mbstring',
            'extension=curl',
            'extension=fileinfo',
            'zend_extension=opcache',
            'opcache.enable=1',
            'opcache.enable_cli=1',
            'date.timezone=UTC',
            'memory_limit=256M',
            'max_execution_time=300',
        ]);
        file_put_contents($targetDir . DIRECTORY_SEPARATOR . 'php.ini', $ini);
    }

    private static function getPhpVersion(string $phpBin): string
    {
        $output = shell_exec("\"{$phpBin}\" -r \"echo PHP_VERSION;\" 2>&1");
        return is_string($output) ? trim($output) : '?';
    }

    private static function rmdirRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        /** @var \RecursiveDirectoryIterator $it */
        $it = new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS);
        /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $files */
        $files = new \RecursiveIteratorIterator($it, \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
        rmdir($dir);
    }

    // ── MySQL Portable ───────────────────────────────

    private const MYSQL_VERSION = '8.4.4';
    private const MYSQL_DIR = 'mysql-8.4';

    private function mysqlDir(): string
    {
        return $this->runtimeDir . DIRECTORY_SEPARATOR . self::MYSQL_DIR;
    }

    /** @return array{success: bool, message: string, port?: string, dir?: string, existing?: bool} */
    public function installMySQL(): array
    {
        $existingPort = $this->detectExistingMySQL();
        if ($existingPort !== null) {
            return [
                'success' => true,
                'message' => 'Existing MySQL/MariaDB detected',
                'port' => (string) $existingPort,
                'existing' => true,
            ];
        }

        $targetDir = $this->mysqlDir();

        if (is_dir($targetDir)) {
            return $this->startMySQL();
        }

        $os = PHP_OS_FAMILY;

        if ($os === 'Windows') {
            $url = sprintf(
                'https://dev.mysql.com/get/Downloads/MySQL-%s/mysql-%s-winx64.zip',
                implode('.', array_slice(explode('.', self::MYSQL_VERSION), 0, 2)),
                self::MYSQL_VERSION
            );
            $zipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mysql.zip';

            echo "  Downloading MySQL...";
            $success = self::download($url, $zipFile);
            if (!$success) {
                @unlink($zipFile);
                return ['success' => false, 'message' => "Download failed. Install MySQL manually."];
            }

            echo " Extracting...";
            $zip = new \ZipArchive();
            if ($zip->open($zipFile) !== true) {
                @unlink($zipFile);
                return ['success' => false, 'message' => 'Extraction failed'];
            }

            // MySQL ZIP has a root folder like mysql-8.4.4-winx64
            $rootInZip = null;
            $entryCount = $zip->count();
            for ($i = 0; $i < $entryCount; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && str_contains($name, '/')) {
                    $rootInZip = explode('/', $name)[0];
                    break;
                }
            }

            if ($rootInZip === null) {
                $zip->close();
                @unlink($zipFile);
                return ['success' => false, 'message' => 'Invalid MySQL archive'];
            }

            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }

            // Extract contents of root folder into target dir
            $entryCount = $zip->count();
            for ($i = 0; $i < $entryCount; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false) {
                    continue;
                }
                $relative = substr($name, strlen($rootInZip) + 1);
                if ($relative === '') {
                    continue;
                }
                $dest = $targetDir . DIRECTORY_SEPARATOR . $relative;
                if (str_ends_with($name, '/')) {
                    if (!is_dir($dest)) {
                        mkdir($dest, 0755, true);
                    }
                } else {
                    copy("zip://{$zipFile}#{$name}", $dest);
                }
            }
            $zip->close();
            @unlink($zipFile);

            // Initialize database
            echo " Initializing...";
            $dataDir = $targetDir . DIRECTORY_SEPARATOR . 'data';
            $binDir = $targetDir . DIRECTORY_SEPARATOR . 'bin';

            $initCmd = escapeshellarg($binDir . DIRECTORY_SEPARATOR . 'mysqld.exe')
                . ' --initialize-insecure --datadir=' . escapeshellarg($dataDir) . ' --console 2>&1';
            shell_exec($initCmd);

            if (!is_dir($dataDir)) {
                return ['success' => false, 'message' => 'MySQL initialization failed'];
            }

            echo " Starting...";
            $port = self::findFreePort();
            $result = $this->startMySQLProcess($targetDir, $dataDir, $port);
            if (!$result['success']) {
                return $result;
            }

            // Create database
            $this->createMySQLDatabase($targetDir, $binDir, $port);

            $this->saveDbActive($port, $dataDir, 'mysql');

            return ['success' => true, 'message' => 'MySQL installed and started', 'port' => (string) $port];
        }

        // macOS / Linux: use package manager
        $installCmd = match ($os) {
            'Darwin' => 'brew list mysql 2>/dev/null || brew install mysql 2>&1',
            default => 'dpkg -l mysql-server 2>/dev/null || apt-get install -y mysql-server 2>&1',
        };

        echo "  Installing MySQL via package manager...";
        shell_exec($installCmd);

        if ($os === 'Darwin') {
            shell_exec('brew services start mysql 2>&1');
        } else {
            shell_exec('service mysql start 2>&1 || systemctl start mysql 2>&1');
        }

        shell_exec('mysql -u root -e "CREATE DATABASE IF NOT EXISTS siro_dev" 2>&1');

        return ['success' => true, 'message' => 'MySQL ready', 'port' => '3306'];
    }

    /** @return array{success: bool, message: string} */
    public function startMySQL(): array
    {
        $active = $this->readDbActive();
        if ($active !== null && $active['type'] === 'mysql' && $this->isPortOpen($active['port'])) {
            return ['success' => true, 'message' => "MySQL already running on port {$active['port']}"];
        }

        $targetDir = $this->mysqlDir();
        if (!is_dir($targetDir)) {
            return ['success' => false, 'message' => 'MySQL not installed. Run: siro db:init --mysql-official'];
        }

        $dataDir = $targetDir . DIRECTORY_SEPARATOR . 'data';
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }

        $port = $active['port'] ?? self::findFreePort();
        $result = $this->startMySQLProcess($targetDir, $dataDir, $port);
        if (!$result['success']) {
            return $result;
        }

        $this->saveDbActive($port, $dataDir, 'mysql');
        return ['success' => true, 'message' => "MySQL started on port {$port}"];
    }

    /** @return array{success: bool, message: string} */
    private function startMySQLProcess(string $targetDir, string $dataDir, int $port): array
    {
        $binDir = $targetDir . DIRECTORY_SEPARATOR . 'bin';
        $mysqldPath = $binDir . DIRECTORY_SEPARATOR . 'mysqld.exe';
        if (!is_file($mysqldPath)) {
            $mysqldPath = $binDir . DIRECTORY_SEPARATOR . 'mysqld';
        }
        if (!is_file($mysqldPath)) {
            return ['success' => false, 'message' => 'mysqld not found'];
        }

        $pidFile = $dataDir . DIRECTORY_SEPARATOR . 'mysql.pid';
        $logFile = $dataDir . DIRECTORY_SEPARATOR . 'mysql.log';

        $cmd = escapeshellarg($mysqldPath) . ' --port=' . escapeshellarg((string) $port)
            . ' --datadir=' . escapeshellarg($dataDir) . ' --pid-file=' . escapeshellarg($pidFile)
            . ' --log-error=' . escapeshellarg($logFile);
        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = "start /B {$cmd}";
        } else {
            $cmd .= " > /dev/null 2>&1 &";
        }

        shell_exec($cmd);
        sleep(2);

        if (!$this->isPortOpen($port)) {
            sleep(3);
        }

        if (!$this->isPortOpen($port)) {
            $log = is_file($logFile) ? file_get_contents($logFile) : 'no log';
            return ['success' => false, 'message' => "MySQL failed to start on port {$port}"];
        }

        return ['success' => true, 'message' => "MySQL running on port {$port}"];
    }

    private function createMySQLDatabase(string $targetDir, string $binDir, int $port): void
    {
        $mysqlCli = $binDir . DIRECTORY_SEPARATOR . 'mysql.exe';
        if (!is_file($mysqlCli)) {
            $mysqlCli = 'mysql';
        }
        $cmd = escapeshellarg($mysqlCli) . ' -u root --port=' . escapeshellarg((string) $port)
            . ' --protocol=tcp -e "CREATE DATABASE IF NOT EXISTS siro_dev" 2>&1';
        shell_exec($cmd);
    }

    // ── MariaDB Portable ─────────────────────────────

    private const MARIA_VERSION = '11.4.2';
    private const MARIA_DIR = 'mariadb-11.4';

    private function mariaDir(): string
    {
        return $this->runtimeDir . DIRECTORY_SEPARATOR . self::MARIA_DIR;
    }

    private function dbActiveFile(): string
    {
        return $this->runtimeDir . DIRECTORY_SEPARATOR . 'db_active.json';
    }

    public function detectExistingMySQL(): ?int
    {
        // Check common MySQL port
        for ($port = 3306; $port <= 3307; $port++) {
            $conn = @fsockopen('127.0.0.1', $port, $_, $_, 0.5);
            if ($conn !== false) {
                fclose($conn);
                // Verify it's really MySQL by reading greeting
                return $port;
            }
        }

        // Try `mysql --version`
        // 'NUL' is a Windows-only device; an unguarded `2>NUL` on Linux
        // creates a literal file named NUL in the working directory (v1.4.2).
        $nullDev = PHP_OS_FAMILY === 'Windows' ? '2>NUL' : '2>/dev/null';
        $ver = shell_exec('mysql --version ' . $nullDev);
        if (is_string($ver) && stripos($ver, 'mysql') !== false) {
            return 3306;
        }

        // Try `mysqld --version`
        $ver = shell_exec('mysqld --version ' . $nullDev);
        if (is_string($ver) && stripos($ver, 'mysql') !== false) {
            return 3306;
        }

        return null;
    }

    /** @return array{success: bool, message: string, port?: string, dir?: string, existing?: bool} */
    public function installMariaDB(): array
    {
        // Check if MySQL already exists on this machine
        $existingPort = $this->detectExistingMySQL();
        if ($existingPort !== null) {
            return [
                'success' => true,
                'message' => 'Existing MySQL/MariaDB detected',
                'port' => (string) $existingPort,
                'existing' => true,
            ];
        }

        $targetDir = $this->mariaDir();

        if (is_dir($targetDir)) {
            return $this->startMariaDB();
        }

        $os = PHP_OS_FAMILY;

        if ($os === 'Windows') {
            $url = sprintf(
                'https://archive.mariadb.org/mariadb-%s/winx64-packages/mariadb-%s-winx64.zip',
                self::MARIA_VERSION,
                self::MARIA_VERSION
            );
            $zipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mariadb.zip';

            echo "  Downloading MariaDB...";
            $success = self::download($url, $zipFile);
            if (!$success) {
                @unlink($zipFile);
                return ['success' => false, 'message' => "Download failed. Install MariaDB manually."];
            }

            echo " Extracting...";
            $extracted = self::extractMariaZip($zipFile, $targetDir);
            @unlink($zipFile);
            if (!$extracted) {
                return ['success' => false, 'message' => 'Extraction failed'];
            }

            // Initialize database
            echo " Initializing...";
            $dataDir = $targetDir . DIRECTORY_SEPARATOR . 'data';
            if (!is_dir($dataDir)) {
                mkdir($dataDir, 0755, true);
            }

            $installCmd = escapeshellarg((string) self::findMariaBin(
                $targetDir,
                'mysql_install_db'
            )) . ' --datadir=' . escapeshellarg($dataDir) . ' 2>&1';
            shell_exec($installCmd);

            echo " Starting...";
            $port = self::findFreePort();
            $result = $this->startProcess($targetDir, $dataDir, $port);
            if (!$result['success']) {
                return $result;
            }

            // Create database
            $this->createDatabase($targetDir, $port);

            $this->saveDbActive($port, $dataDir);

            return ['success' => true, 'message' => 'MariaDB installed and started', 'port' => (string) $port];
        }

        // macOS / Linux
        $installCmd = match ($os) {
            'Darwin' => 'brew list mariadb 2>/dev/null || brew install mariadb 2>&1',
            default => 'dpkg -l mariadb-server 2>/dev/null || apt-get install -y mariadb-server 2>&1',
        };

        echo "  Installing MariaDB via package manager...";
        shell_exec($installCmd);

        if ($os === 'Darwin') {
            shell_exec('brew services start mariadb 2>&1');
        } else {
            shell_exec('service mariadb start 2>&1 || systemctl start mariadb 2>&1');
        }

        // Create database
        shell_exec('mysql -u root -e "CREATE DATABASE IF NOT EXISTS siro_dev" 2>&1');

        return ['success' => true, 'message' => 'MariaDB ready', 'port' => '3306'];
    }

    /** @return array{success: bool, message: string} */
    public function startMariaDB(): array
    {
        $active = $this->readDbActive();
        if ($active !== null && $this->isPortOpen($active['port'])) {
            return ['success' => true, 'message' => "MariaDB already running on port {$active['port']}"];
        }

        $targetDir = $this->mariaDir();
        if (!is_dir($targetDir)) {
            return ['success' => false, 'message' => 'MariaDB not installed. Run: siro db:init --mysql'];
        }

        $dataDir = $targetDir . DIRECTORY_SEPARATOR . 'data';
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }

        $port = $active['port'] ?? self::findFreePort();
        $result = $this->startProcess($targetDir, $dataDir, $port);
        if (!$result['success']) {
            return $result;
        }

        $this->saveDbActive($port, $dataDir);
        return ['success' => true, 'message' => "MariaDB started on port {$port}"];
    }

    /** @return array{success: bool, message: string} */
    public function stopMariaDB(): array
    {
        $active = $this->readDbActive();
        if ($active === null) {
            return ['success' => false, 'message' => 'MariaDB not running'];
        }

        if ($active['pid'] > 0) {
            PHP_OS_FAMILY === 'Windows'
                ? shell_exec("taskkill /PID {$active['pid']} /F 2>NUL")
                : shell_exec("kill {$active['pid']} 2>/dev/null");
        }

        @unlink($this->dbActiveFile());
        return ['success' => true, 'message' => 'MariaDB stopped'];
    }

    /** @return array{installed: bool, running: bool, port: int, pid: int|null, datadir: string} */
    public function dbStatus(): array
    {
        $targetDir = $this->mariaDir();
        $active = $this->readDbActive();

        $installed = is_dir($targetDir);
        $running = $active !== null && $this->isPortOpen($active['port']);

        return [
            'installed' => $installed,
            'running' => $running,
            'port' => $active['port'] ?? 3306,
            'pid' => $active['pid'] ?? null,
            'datadir' => ($active['datadir'] ?? '') ?: ($targetDir . DIRECTORY_SEPARATOR . 'data'),
        ];
    }

    /** @return array{success: bool, message: string} */
    public function removeMariaDB(): array
    {
        $this->stopMariaDB();

        $targetDir = $this->mariaDir();
        if (is_dir($targetDir)) {
            self::rmdirRecursive($targetDir);
        }
        @unlink($this->dbActiveFile());

        return ['success' => true, 'message' => 'MariaDB removed'];
    }

    /** @return array{success: bool, message: string} */
    private function startProcess(string $targetDir, string $dataDir, int $port): array
    {
        $binPath = self::findMariaBin($targetDir, 'mysqld');
        if ($binPath === null) {
            return ['success' => false, 'message' => 'mysqld not found in MariaDB runtime'];
        }

        $iniPath = $targetDir . DIRECTORY_SEPARATOR . 'my.ini';
        $iniContent = "[mysqld]\r\nport={$port}\r\ndatadir={$dataDir}\r\n";
        file_put_contents($iniPath, $iniContent);

        $pidFile = $dataDir . DIRECTORY_SEPARATOR . 'siro.pid';
        $logFile = $dataDir . DIRECTORY_SEPARATOR . 'siro.log';

        $cmd = escapeshellarg($binPath) . ' --defaults-file=' . escapeshellarg($iniPath)
            . ' --pid-file=' . escapeshellarg($pidFile) . ' --log-error=' . escapeshellarg($logFile);
        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = "start /B {$cmd}";
        } else {
            $cmd .= " > /dev/null 2>&1 &";
        }
        shell_exec($cmd);

        // Wait for port
        $maxWait = 15;
        for ($i = 0; $i < $maxWait; $i++) {
            if ($this->isPortOpen($port)) {
                return ['success' => true, 'message' => "Started on port {$port}"];
            }
            sleep(1);
        }

        // Check log for errors
        $log = is_file($logFile) ? file_get_contents($logFile) : '';
        $errorMsg = $log !== false ? substr($log, -500) : 'unknown error';
        return ['success' => false, 'message' => "Failed to start MariaDB: {$errorMsg}"];
    }

    private function createDatabase(string $targetDir, int $port): void
    {
        $bin = self::findMariaBin($targetDir, 'mysql');
        if ($bin === null) {
            return;
        }

        $cmd = escapeshellarg($bin) . ' -h 127.0.0.1 -P ' . escapeshellarg((string) $port) .
            ' -u root -e "CREATE DATABASE IF NOT EXISTS siro_dev" 2>&1';
        shell_exec($cmd);
    }

    private function saveDbActive(int $port, string $datadir, string $type = 'mariadb'): void
    {
        $data = json_encode([
            'port' => $port,
            'datadir' => $datadir,
            'pid' => getmypid(),
            'type' => $type,
            'started_at' => date('c'),
        ]);
        if ($data !== false) {
            file_put_contents($this->dbActiveFile(), $data);
        }
    }

    /** @return array{port: int, datadir: string, pid: int, type: string}|null */
    private function readDbActive(): ?array
    {
        $file = $this->dbActiveFile();
        if (!is_file($file)) {
            return null;
        }

        $content = file_get_contents($file);
        if ($content === false) {
            return null;
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $data */
        $data = $decoded;

        $portVal = is_numeric($data['port'] ?? null) ? (int) $data['port'] : 3306;
        $dirVal = is_string($data['datadir'] ?? null) ? $data['datadir'] : '';
        $pidVal = is_numeric($data['pid'] ?? null) ? (int) $data['pid'] : 0;
        $typeVal = is_string($data['type'] ?? null) ? $data['type'] : 'mariadb';
        return [
            'port' => $portVal,
            'datadir' => $dirVal,
            'pid' => $pidVal,
            'type' => $typeVal,
        ];
    }

    private static function findMariaBin(string $targetDir, string $name): ?string
    {
        $candidates = [
            $targetDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $name . '.exe',
            $targetDir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . $name,
        ];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
        return null;
    }

    private static function extractMariaZip(string $zipFile, string $targetDir): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipFile) !== true) {
            return false;
        }

        // MariaDB ZIP has a top-level dir like "mariadb-11.4.2-winx64/"
        // We extract and rename to our target
        $tmpDir = dirname($targetDir) . DIRECTORY_SEPARATOR . '.mariadb_tmp';
        if (is_dir($tmpDir)) {
            self::rmdirRecursive($tmpDir);
        }
        mkdir($tmpDir, 0755, true);

        $zip->extractTo($tmpDir);
        $zip->close();

        // Find the extracted dir
        $items = scandir($tmpDir);
        if ($items === false) {
            self::rmdirRecursive($tmpDir);
            return false;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $extractedDir = $tmpDir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($extractedDir)) {
                rename($extractedDir, $targetDir);
                self::rmdirRecursive($tmpDir);
                return true;
            }
        }

        self::rmdirRecursive($tmpDir);
        return false;
    }

    private static function findFreePort(): int
    {
        for ($port = 3306; $port <= 3400; $port++) {
            $conn = @fsockopen('127.0.0.1', $port, $_, $_, 0.1);
            if ($conn === false) {
                return $port;
            }
            fclose($conn);
        }
        return 0;
    }

    private static function isPortOpen(int $port): bool
    {
        $conn = @fsockopen('127.0.0.1', $port, $_, $_, 0.5);
        if ($conn !== false) {
            fclose($conn);
            return true;
        }
        return false;
    }
}
