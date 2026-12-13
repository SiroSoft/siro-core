<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\LogReplayCommand;

/**
 * UAT 2026-12-13 replay gaps: no way to override a header (expired
 * token could not be replaced), redacted placeholders were replayed
 * as real credentials, --dry-run hid side-effect risks, and --diff
 * stripped meta.errors so validation fixes diffed as "no changes".
 */
final class LogReplayHeaderDiffTest extends TestCase
{
    private string $basePath;
    private string $tracesDir;
    private string $routerFile;
    private int $port = 18199;
    /** @var resource|null */
    private $serverProc = null;
    /** @var array<int, resource> */
    private array $serverPipes = [];

    protected function setUp(): void
    {
        parent::setUp();
        putenv('APP_ENV=local');
        $this->basePath = sys_get_temp_dir() . '/siro_replay_hdr_' . uniqid('', true);
        $this->tracesDir = $this->basePath . '/storage/logs/traces';
        mkdir($this->tracesDir, 0777, true);
        $this->routerFile = sys_get_temp_dir() . '/siro_replay_hdr_router_' . uniqid('', true) . '.php';
        file_put_contents($this->routerFile, <<<'PHP'
<?php
header('Content-Type: application/json');
$body = json_decode((string) file_get_contents('php://input'), true);
$errors = [];
if (is_array($body)) {
    if (($body['name'] ?? '') === 'x') {
        $errors['name'] = ['Name must be at least 2'];
    }
    if (($body['qty'] ?? 1) === 0) {
        $errors['qty'] = ['Qty must be at least 1'];
    }
}
if ($errors !== []) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Validation failed',
        'meta' => ['timestamp' => date('c'), 'errors' => $errors]]);
    return;
}
echo json_encode(['success' => true, 'data' => [
    'x_uat' => $_SERVER['HTTP_X_UAT_MODE'] ?? '',
    'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'api_key' => $_SERVER['HTTP_X_API_KEY'] ?? '',
], 'meta' => ['timestamp' => date('c')]]);
PHP);
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $this->routerFile];
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $this->serverProc = $proc;
        $this->serverPipes = $pipes;
        for ($i = 0; $i < 50; $i++) {
            $fp = @fsockopen('127.0.0.1', $this->port, $errno, $errstr, 0.2);
            if ($fp !== false) {
                fclose($fp);
                break;
            }
            usleep(100000);
        }
    }

    protected function tearDown(): void
    {
        if ($this->serverProc !== null) {
            proc_terminate($this->serverProc);
            foreach ($this->serverPipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
        @unlink($this->routerFile);
        foreach (glob($this->tracesDir . '/*.json') ?: [] as $f) {
            unlink($f);
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $data */
    private function writeTrace(string $id, array $data): void
    {
        $data += ['host' => '127.0.0.1:' . $this->port, 'status' => 200, 'time_ms' => 1.0];
        file_put_contents($this->tracesDir . '/' . $id . '.json', (string) json_encode($data));
    }

    /** @param array<int, string> $args */
    private function replay(array $args): string
    {
        ob_start();
        try {
            (new LogReplayCommand($this->basePath))->run($args);
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public function testHeaderOverrideBothForms(): void
    {
        $this->writeTrace('siro_hdr1', [
            'method' => 'GET', 'path' => '/api/echo-header',
            'request_headers' => ['X-Uat-Mode' => 'original'],
        ]);
        $out = $this->replay(['siro_hdr1', '--header', 'X-Uat-Mode: overridden']);
        self::assertStringContainsString('overridden', $out);
        $out = $this->replay(['siro_hdr1', '--header=X-Uat-Mode: overridden2']);
        self::assertStringContainsString('overridden2', $out);
    }

    public function testRedactedPlaceholdersNotSentAsCredentials(): void
    {
        $this->writeTrace('siro_hdr2', [
            'method' => 'GET', 'path' => '/api/protected',
            'request_headers' => ['Authorization' => '[REDACTED]', 'X-Api-Key' => '[REDACTED]'],
            'auth_header' => '***REDACTED***',
        ]);
        $out = $this->replay(['siro_hdr2', '--dry-run']);
        self::assertStringNotContainsString('REDACTED', $out);
        self::assertStringContainsString('none — trace credential was redacted', $out);
        // Executing must not send the placeholder either.
        $out = $this->replay(['siro_hdr2']);
        self::assertStringNotContainsString('[REDACTED]', $out);
    }

    public function testHeaderOverrideSuppliesFreshToken(): void
    {
        $this->writeTrace('siro_hdr3', [
            'method' => 'GET', 'path' => '/api/protected',
            'auth_header' => '***REDACTED***',
        ]);
        $out = $this->replay(['siro_hdr3', '--header', 'Authorization: Bearer fresh-token-123']);
        self::assertStringContainsString('fresh-token-123', $out);
    }

    public function testDryRunWarnsSideEffectsIncludingMail(): void
    {
        $this->writeTrace('siro_hdr4', [
            'method' => 'POST', 'path' => '/api/side-effect', 'request_body' => '{"x":1}',
            'queries' => [['sql' => 'INSERT INTO orders (name) VALUES (?)', 'time_ms' => 1.0, 'rows' => 1]],
            'outbound_http' => [['method' => 'POST', 'url' => 'http://127.0.0.1/hook', 'status' => 200]],
            'queue_jobs' => [['job' => 'App\\Jobs\\PingJob']],
            'mail_sent' => [['to' => 'u***@example.com', 'subject' => 'hi']],
        ]);
        $out = $this->replay(['siro_hdr4', '--dry-run']);
        self::assertStringContainsString('Potential replay side effects', $out);
        self::assertStringContainsString('Database writes:', $out);
        self::assertStringContainsString('Outbound HTTP:', $out);
        self::assertStringContainsString('Queue dispatches:', $out);
        self::assertStringContainsString('Mail sent:', $out);
    }

    public function testDiffDetectsValidationErrorChange(): void
    {
        $this->writeTrace('siro_hdr5', [
            'method' => 'POST', 'path' => '/api/orders', 'status' => 422,
            'request_body' => '{"name":"x","qty":0}',
            'response_body' => '{"success":false,"message":"Validation failed","meta":{"timestamp":"t",'
                . '"errors":{"name":["Name must be at least 2"],"qty":["Qty must be at least 1"]}}}',
        ]);
        $out = $this->replay(['siro_hdr5', '--diff']);
        self::assertStringContainsString('No changes detected', $out);
        $out = $this->replay(['siro_hdr5', '--diff', '--set', 'name=FixedName']);
        self::assertStringContainsString('response body changed', $out);
        self::assertStringContainsString('Qty must be at least 1', $out);
    }
}
