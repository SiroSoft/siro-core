<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Logger;

/**
 * Regression tests for audit #3 (R1B-C1–C4, all MEDIUM): logger redaction gaps.
 *
 * Verdicts are established with bare-integer substr_count() over log files on
 * disk (the tool-output layer masks api_key=<value> substrings in displayed
 * output, so log text is never eyeballed). Markers are long uppercase+digit
 * tokens, i.e. shaped like real secrets.
 *
 * These tests FAIL on base 6c9cb12 and PASS after the fix.
 */
final class LoggerAudit3RedactionTest extends TestCase
{
    private string $basePath;
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_log_a3_' . uniqid();
        $this->logDir = $this->basePath . '/storage/logs';
        mkdir($this->logDir, 0777, true);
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

    private function allLogText(): string
    {
        $text = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->logDir));
        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getPathname(), '.log')) {
                $text .= (string) file_get_contents($file->getPathname());
            }
        }
        return $text;
    }

    private function readTrace(string $traceId): string
    {
        $files = glob($this->logDir . '/traces/*/*/*/*/' . $traceId . '.json') ?: [];
        $this->assertNotEmpty($files, 'trace file for ' . $traceId . ' was not written');
        return (string) file_get_contents($files[0]);
    }

    /** C1: query redaction list must cover pass/auth/session_id/otp/pin (R2-N9: otp/auth). */
    public function testC1QueryRedactsPassAuthSessionIdOtpPin(): void
    {
        $markers = [
            'pass' => 'C1PASSMARKER01',
            'auth' => 'C1AUTHMARKER01',
            'session_id' => 'C1SESSMARKER01',
            'otp' => 'C1OTPMARKER01',
            'pin' => 'C1PINMARKER01',
        ];
        $query = http_build_query(array_merge($markers, ['page' => 'KEEPME']));
        Logger::request('GET', '/api/data?' . $query, 200, 12.3);
        Logger::slowRequest('GET', '/api/data?' . $query, 200, 99999);

        $text = $this->allLogText();
        foreach ($markers as $key => $marker) {
            $this->assertSame(0, substr_count($text, $marker), "C1: ?{$key}= leaked");
        }
        $this->assertGreaterThan(0, substr_count($text, 'KEEPME'), 'C1: non-sensitive param lost');
        $this->assertStringContainsString('pass=[REDACTED]', $text);
    }

    /** C2: free-text redaction must cover Basic/Digest auth, Cookie session, space-separated secrets. */
    public function testC2FreeTextRedactsBasicDigestCookieAndSpaceSeparated(): void
    {
        $cases = [
            'Authorization: Basic C2BASICMARKER01',
            'Authorization: Digest username="bob", realm="r1", nonce="n1", uri="/api", response="C2DIGESTMARKER01"',
            'Cookie: theme=dark; session=C2COOKIEMARKER01',
            'secret C2SECRETMARKER01',
            'api_key C2APIKEYMARKER01',
            'password is C2PASSMARKER01',
            'my api key is C2MYKEYMARKER01',
            'x-api-key C2XKEYMARKER01',
            'Bearer: C2BEARERMARKER01',
        ];
        foreach ($cases as $i => $msg) {
            Logger::debug("case{$i} {$msg} end");
        }
        // security() writes daily + main; one Basic row there too.
        Logger::security('auth.check', ['note' => 'Authorization: Basic C2SECBASICMARKER01']);

        $text = $this->allLogText();
        foreach (
            [
            'C2BASICMARKER01', 'C2DIGESTMARKER01', 'C2COOKIEMARKER01', 'C2SECRETMARKER01',
            'C2APIKEYMARKER01', 'C2PASSMARKER01', 'C2MYKEYMARKER01', 'C2XKEYMARKER01',
            'C2BEARERMARKER01', 'C2SECBASICMARKER01',
            ] as $marker
        ) {
            $this->assertSame(0, substr_count($text, $marker), "C2: leaked {$marker}");
        }
        $this->assertGreaterThan(0, substr_count($text, 'theme=dark'), 'C2: non-sensitive cookie lost');
        $this->assertStringContainsString('Authorization: Basic [REDACTED]', $text);
    }

    /** C3: plural sensitive keys must be recognised (JSON bodies + trace query_params). */
    public function testC3PluralKeysAreRedacted(): void
    {
        $clean = Logger::sanitizeJsonBody(
            '{"tokens":["C3TOKENSMARKER01"],"apiKeys":["C3APIKEYSMARKER01"],'
            . '"monkey":"C3MONKEYKEEP01","email":"a@b.com"}'
        );
        $this->assertSame(0, substr_count($clean, 'C3TOKENSMARKER01'), 'C3: tokens leaked');
        $this->assertSame(0, substr_count($clean, 'C3APIKEYSMARKER01'), 'C3: apiKeys leaked');
        $this->assertSame(1, substr_count($clean, 'C3MONKEYKEEP01'), 'C3: lookalike monkey over-redacted');
        $this->assertStringContainsString('a@b.com', $clean);

        Logger::trace('trace-a3-c3', [
            'query_params' => [
                'api_keys' => 'C3QAPIKEYSMARKER01',
                'tokens' => 'C3QTOKENSMARKER01',
                'passwords' => 'C3QPASSMARKER01',
                'session_ids' => 'C3QSESSMARKER01',
                'api_key' => 'C3QAPIKEYMARKER01',
                'page' => 1,
            ],
            'request_body' => '{"tokens":["C3BODYTOKENSMARKER01"]}',
        ]);
        $trace = $this->readTrace('trace-a3-c3');
        foreach (
            [
            'C3QAPIKEYSMARKER01', 'C3QTOKENSMARKER01', 'C3QPASSMARKER01',
            'C3QSESSMARKER01', 'C3QAPIKEYMARKER01', 'C3BODYTOKENSMARKER01',
            ] as $marker
        ) {
            $this->assertSame(0, substr_count($trace, $marker), "C3: trace leaked {$marker}");
        }
    }

    /** C4: request() ip/traceId/userAgent sanitized; fragments + ;-separated params redacted. */
    public function testC4RequestFieldsAndUrlFragmentsAndSemicolons(): void
    {
        Logger::request(
            'GET',
            '/api/data',
            200,
            1.0,
            'api_key=C4IPMARKER01',
            'api_key=C4TRACEMARKER01',
            'Mozilla/5.0 api_key=C4UAMARKER01'
        );
        Logger::request('GET', '/api/data', 200, 1.0, '', '', 'Bearer C4UABEARERMARKER01');
        Logger::request('GET', '/api/data?ok=KEEPME1#x?api_key=C4FRAGMARKER01', 200, 1.0);
        Logger::request('GET', '/api/data#api_key=C4FRAG2MARKER01', 200, 1.0);
        Logger::request('GET', '/api/data?ok=KEEPME2;api_key=C4SEMIMARKER01', 200, 1.0);

        $text = $this->allLogText();
        foreach (
            [
            'C4IPMARKER01', 'C4TRACEMARKER01', 'C4UAMARKER01', 'C4UABEARERMARKER01',
            'C4FRAGMARKER01', 'C4FRAG2MARKER01', 'C4SEMIMARKER01',
            ] as $marker
        ) {
            $this->assertSame(0, substr_count($text, $marker), "C4: leaked {$marker}");
        }
        $this->assertGreaterThan(0, substr_count($text, 'KEEPME1'), 'C4: fragment non-sensitive param lost');
        $this->assertGreaterThan(0, substr_count($text, 'KEEPME2'), 'C4: ;-param non-sensitive value lost');
        $this->assertGreaterThan(0, substr_count($text, 'Mozilla/5.0'), 'C4: UA prefix lost');
    }
}
