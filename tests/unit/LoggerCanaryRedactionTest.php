<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\LogReplayCommand;
use Siro\Core\Commands\LogTraceCommand;
use Siro\Core\Logger;

/**
 * Canary regression gate (2026-12-11): 27+ unique token-shaped markers,
 * one per position a secret can occupy, must appear NOWHERE in trace
 * files, log files, or CLI trace/replay output.
 *
 * The wave-2 canary run FAILED on: URL path segment, exception message,
 * SQL literal, user agent, X-Custom-Secret header, and a secret echoed
 * under a neutral response key — while Authorization / X-Api-Key /
 * Cookie / nested JSON / form / XML / query string / SQL bindings /
 * outbound query / response password key already passed. Every one of
 * those positions (plus the same family on neighbouring surfaces) is
 * pinned here. Markers are synthetic, generated per position, and only
 * ever counted with substr_count — never printed.
 */
final class LoggerCanaryRedactionTest extends TestCase
{
    private string $basePath;
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_log_canary_' . uniqid();
        $this->logDir = $this->basePath . '/storage/logs';
        mkdir($this->logDir . '/traces', 0777, true);
        putenv('LOG_RETENTION_DAYS=30');
        putenv('LOG_LEVEL=debug');
        Logger::boot($this->basePath);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        $this->removeDir($this->basePath);
        putenv('LOG_RETENTION_DAYS');
        putenv('LOG_LEVEL');
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function canary(string $position): string
    {
        return 'CANARY' . $position . '123456Z9xQ';
    }

    private function allArtifactText(): string
    {
        $text = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->logDir));
        foreach ($it as $file) {
            if ($file->isFile()) {
                $text .= (string) file_get_contents($file->getPathname());
            }
        }
        return $text;
    }

    /** @param array<int, string> $positions */
    private function assertNoCanary(string $haystack, array $positions, string $surface): void
    {
        foreach ($positions as $position) {
            $this->assertSame(
                0,
                substr_count($haystack, $this->canary($position)),
                "canary leaked at {$position} via {$surface}"
            );
        }
    }

    public function testCanaryPositionsNeverReachDisk(): void
    {
        $c = fn (string $p): string => $this->canary($p);

        Logger::trace('canary-trace', [
            'method' => 'POST',
            // FAIL 1: URL path segment (+ query positions that already passed)
            'path' => '/canary/path/' . $c('PATHSEG')
                . '?token=' . $c('QTOKEN') . '&api_key=' . $c('QAPIKEY')
                . '&code=' . $c('QCODE') . '&page=2&note=' . $c('QNOTE'),
            'status' => 500,
            'time_ms' => 12.3,
            'ip' => '1.2.3.4',
            'host' => 'example.com',
            // FAIL 4: user agent
            'user_agent' => 'Agent/' . $c('USERAGENT'),
            'request_headers' => [
                'Authorization' => 'Bearer ' . $c('AUTHHDR'),
                'X-Api-Key' => $c('XAPIKEY'),
                'Cookie' => 'session=' . $c('COOKIE') . '; theme=dark',
                // FAIL 5: custom secret header
                'X-Custom-Secret' => $c('CUSTOMHDR'),
                'User-Agent' => 'Agent/' . $c('UAHDR'),
                'Accept' => 'application/json',
            ],
            // Nested JSON sensitive keys (already passed) + neutral echo
            'request_body' => (string) json_encode(['user' => [
                'password' => $c('JSONPASS'),
                'new_password' => $c('JSONNEW'),
                'password_confirmation' => $c('JSONCONF'),
                'token' => $c('JSONTOKEN'),
                'api_key' => $c('JSONAPIKEY'),
                'note' => $c('JSONNOTE'),
                'email' => 'a@b.com',
            ]]),
            // FAIL 6: neutral response key echo (+ password key that passed)
            'response_body' => (string) json_encode([
                'data' => $c('RESPDATA'),
                'password' => $c('RESPPASS'),
                'id' => '550e8400-e29b-41d4-a716-446655440000',
                'slug' => 'hello-world-2026',
            ]),
            'query_params' => [
                'token' => $c('QPTTOKEN'),
                'api_key' => $c('QPAPIKEY'),
                'code' => $c('QPCODE'),
                'q' => $c('QPNEUTRAL'),
                'page' => 1,
            ],
            // FAIL 2: exception message, bare canary, no key= context
            'exception' => ['class' => 'RuntimeException', 'message' => 'boom ' . $c('EXCMSG') . ' happened'],
            'queries' => [
                // FAIL 3: SQL literal interpolated into the statement
                ['sql' => "SELECT * FROM users WHERE token = '" . $c('SQLLIT') . "'", 'time_ms' => 1.0, 'rows' => 1],
                ['sql' => "SELECT * FROM t WHERE note = '" . $c('SQLNOTE') . "'", 'time_ms' => 1.0, 'rows' => 1],
                // SQL binding (already passed: bindings must not be stored)
                [
                    'sql' => "SELECT * FROM users WHERE status = 'active' AND id = ?",
                    'time_ms' => 1.0,
                    'rows' => 1,
                    'bindings' => [$c('SQLBIND')],
                ],
            ],
            'outbound_http' => [[
                'method' => 'GET',
                'url' => 'https://example.com/hook/' . $c('OUTPATH') . '?api_key=' . $c('OUTBOUND'),
                'status' => 0,
                'duration_ms' => 1.0,
                'error' => 'connect failed ' . $c('OUTERR'),
            ]],
            'auth_header' => 'Bearer ' . $c('AUTHFIELD'),
            'custom_field' => ['echo' => $c('CUSTOMFIELD')],
        ]);

        // Same family on the plain log surfaces.
        Logger::request('GET', '/canary/path/' . $c('REQPATH'), 200, 1.0, '1.2.3.4', 'trace-1', 'Agent/' . $c('REQUA'));
        Logger::slowRequest('GET', '/x/' . $c('SLOWPATH'), 200, 99999);
        Logger::error(new \RuntimeException('kaboom ' . $c('ERRMSG')));
        Logger::error('plain failure ' . $c('ERRSTR'));
        Logger::warning('warn ' . $c('WARNMSG'));
        Logger::debug('dbg', ['note' => $c('DBGCTX'), 'user' => 'bob']);
        Logger::security('auth.failed', ['note' => $c('SECCTX')]);

        $positions = [
            'PATHSEG', 'QTOKEN', 'QAPIKEY', 'QCODE', 'QNOTE', 'USERAGENT',
            'AUTHHDR', 'XAPIKEY', 'COOKIE', 'CUSTOMHDR', 'UAHDR',
            'JSONPASS', 'JSONNEW', 'JSONCONF', 'JSONTOKEN', 'JSONAPIKEY', 'JSONNOTE',
            'RESPDATA', 'RESPPASS', 'QPTTOKEN', 'QPAPIKEY', 'QPCODE', 'QPNEUTRAL',
            'EXCMSG', 'SQLLIT', 'SQLNOTE', 'SQLBIND', 'OUTPATH', 'OUTBOUND', 'OUTERR',
            'AUTHFIELD', 'CUSTOMFIELD', 'REQPATH', 'REQUA', 'SLOWPATH',
            'ERRMSG', 'ERRSTR', 'WARNMSG', 'DBGCTX', 'SECCTX',
        ];
        $this->assertGreaterThanOrEqual(27, count($positions));
        $text = $this->allArtifactText();
        $this->assertNoCanary($text, $positions, 'disk artifacts');

        // DX keeps: debugging data that is not secret-shaped survives.
        foreach (['a@b.com', '550e8400', 'hello-world-2026', 'active', 'application/json', 'theme=dark', 'bob'] as $keep) {
            $this->assertGreaterThan(0, substr_count($text, $keep), "DX keep lost: {$keep}");
        }
    }

    public function testCanaryFormAndXmlBodies(): void
    {
        $c = fn (string $p): string => $this->canary($p);

        $form = Logger::sanitizeJsonBody(
            'user=bob&password=' . $c('FORMPASS') . '&new_password=' . $c('FORMNEW')
            . '&token=' . $c('FORMTOKEN') . '&api_key=' . $c('FORMAPIKEY')
            . '&secret=' . $c('FORMSECRET') . '&note=' . $c('FORMNOTE') . '&plan=free'
        );
        $this->assertNoCanary(
            $form,
            ['FORMPASS', 'FORMNEW', 'FORMTOKEN', 'FORMAPIKEY', 'FORMSECRET', 'FORMNOTE'],
            'form body'
        );
        $this->assertStringContainsString('user=bob', $form);
        $this->assertStringContainsString('plan=free', $form);

        $xml = Logger::sanitizeJsonBody(
            '<root><password>' . $c('XMLPASS') . '</password>'
            . '<new_password>' . $c('XMLNEW') . '</new_password>'
            . '<token>' . $c('XMLTOKEN') . '</token>'
            . '<data>' . $c('XMLDATA') . '</data><name>bob</name></root>'
        );
        $this->assertNoCanary($xml, ['XMLPASS', 'XMLNEW', 'XMLTOKEN', 'XMLDATA'], 'xml body');
        $this->assertStringContainsString('bob', $xml);
    }

    public function testStoredTraceIsReRedactedOnCliOutput(): void
    {
        $c = fn (string $p): string => $this->canary($p);
        // A trace file as written BEFORE the fix: raw canaries everywhere.
        $legacy = [
            'method' => 'GET',
            'path' => '/canary/path/' . $c('LEGACYPATH'),
            'status' => 500,
            'time_ms' => 9.9,
            'ip' => '1.2.3.4',
            'host' => 'example.com',
            'timestamp' => '2026-12-11T00:00:00+00:00',
            'user_agent' => 'Agent/' . $c('LEGACYUA'),
            'request_headers' => ['X-Custom-Secret' => $c('LEGACYHDR'), 'Accept' => 'application/json'],
            'request_body' => (string) json_encode(['note' => $c('LEGACYREQ')]),
            'response_body' => (string) json_encode(['data' => $c('LEGACYRESP')]),
            'exception' => ['class' => 'RuntimeException', 'message' => 'boom ' . $c('LEGACYEXC')],
            'queries' => [['sql' => "SELECT * FROM t WHERE note = '" . $c('LEGACYSQL') . "'", 'time_ms' => 1.0, 'rows' => 1]],
            'outbound_http' => [[
                'method' => 'GET',
                'url' => 'https://example.com/hook/' . $c('LEGACYOUT'),
                'status' => 0,
                'duration_ms' => 1.0,
                'error' => 'fail ' . $c('LEGACYERR'),
            ]],
        ];
        file_put_contents(
            $this->logDir . '/traces/legacy1.json',
            (string) json_encode($legacy, JSON_UNESCAPED_SLASHES)
        );
        $positions = ['LEGACYPATH', 'LEGACYUA', 'LEGACYHDR', 'LEGACYREQ', 'LEGACYRESP', 'LEGACYEXC', 'LEGACYSQL', 'LEGACYOUT', 'LEGACYERR'];

        ob_start();
        $exit = (new LogTraceCommand($this->basePath))->run(['legacy1', '--full']);
        $output = (string) ob_get_clean();
        $this->assertSame(0, $exit);
        $this->assertNoCanary($output, $positions, 'log:trace --full');
        // Diagnosis signal is shown (redacted), not hidden.
        $this->assertStringContainsString('Exception:', $output);
        $this->assertStringContainsString('Outbound HTTP', $output);

        ob_start();
        (new LogReplayCommand($this->basePath))->run(['legacy1', '--dry-run']);
        $replay = (string) ob_get_clean();
        $this->assertNoCanary($replay, $positions, 'log:replay --dry-run');
    }

    public function testDxKeepsAreNotOverRedacted(): void
    {
        $this->assertStringContainsString('hello-world-2026', Logger::sanitizeUrl('/blog/hello-world-2026?page=2'));
        $this->assertStringContainsString(
            '550e8400-e29b-41d4-a716-446655440000',
            Logger::sanitizeUrl('/users/550e8400-e29b-41d4-a716-446655440000')
        );
        $this->assertStringContainsString('/users/12345', Logger::sanitizeUrl('/users/12345'));
        $this->assertStringContainsString(
            "'active'",
            Logger::sanitizeSql("SELECT * FROM users WHERE status = 'active' AND email = 'bob@example.com'")
        );
        $this->assertStringContainsString(
            'LoggerAudit3RedactionTest',
            Logger::sanitize('Class LoggerAudit3RedactionTest not found')
        );
        $this->assertStringContainsString('password is required', Logger::sanitize('password is required'));
        $headers = Logger::sanitizeHeaders([
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'X-Custom' => 'visible',
        ]);
        $this->assertStringContainsString('Mozilla/5.0', $headers['User-Agent']);
        $this->assertSame('visible', $headers['X-Custom']);
        $body = Logger::sanitizeJsonBody('{"monkey":"MARKER","keyboard":"MARKER","email":"a@b.com"}');
        $this->assertStringContainsString('MARKER', $body);
        $this->assertStringContainsString('a@b.com', $body);
    }
}
