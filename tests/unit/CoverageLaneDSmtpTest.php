<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Mail\SmtpMailProvider;

/**
 * Coverage for Mail/SmtpMailProvider: real SMTP conversation against a
 * fake SMTP server running in a child process (no live server needed).
 */
final class CoverageLaneDSmtpTest extends TestCase
{
    private const SERVER_CODE = <<<'PHP'
<?php
// Fake SMTP server for CoverageLaneDSmtpTest.
// Args: readyFile logFile mode [certFile]
declare(strict_types=1);
$readyFile = $argv[1];
$logFile = $argv[2];
$mode = $argv[3] ?? 'ok';
$certFile = $argv[4] ?? '';
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if ($server === false) {
    file_put_contents($readyFile, 'ERROR:' . $errstr);
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($readyFile, $name === false ? 'ERROR' : $name);
$conn = @stream_socket_accept($server, 15);
if ($conn === false) {
    exit(0);
}
stream_set_timeout($conn, 20);
$log = [];
fwrite($conn, "220 localhost FakeSMTP\r\n");
$inData = false;
$data = '';
$authStage = 0;
while (!feof($conn)) {
    $line = fgets($conn, 8192);
    if ($line === false) {
        break;
    }
    $trim = rtrim($line, "\r\n");
    if ($inData) {
        if ($trim === '.') {
            $inData = false;
            $log[] = 'DATA:' . base64_encode($data);
            $data = '';
            fwrite($conn, "250 OK queued\r\n");
            continue;
        }
        $data .= $line;
        continue;
    }
    $log[] = 'CMD:' . $trim;
    $upper = strtoupper($trim);
    if (str_starts_with($upper, 'EHLO')) {
        fwrite($conn, "250-localhost\r\n250 AUTH LOGIN\r\n");
    } elseif (str_starts_with($upper, 'STARTTLS')) {
        fwrite($conn, "220 Ready to start TLS\r\n");
        stream_context_set_option($conn, 'ssl', 'local_cert', $certFile);
        stream_context_set_option($conn, 'ssl', 'allow_self_signed', true);
        stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    } elseif (str_starts_with($upper, 'AUTH LOGIN')) {
        $authStage = 1;
        fwrite($conn, "334 VXNlcm5hbWU6\r\n");
    } elseif ($authStage === 1) {
        $authStage = 2;
        fwrite($conn, "334 UGFzc3dvcmQ6\r\n");
    } elseif ($authStage === 2) {
        $authStage = 0;
        fwrite($conn, "235 Authentication successful\r\n");
    } elseif (str_starts_with($upper, 'MAIL FROM:')) {
        fwrite($conn, "250 OK\r\n");
    } elseif (str_starts_with($upper, 'RCPT TO:')) {
        if ($mode === 'fail-rcpt') {
            fwrite($conn, "550 No such user\r\n");
        } else {
            fwrite($conn, "250 OK\r\n");
        }
    } elseif (str_starts_with($upper, 'DATA')) {
        $inData = true;
        fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n");
    } elseif (str_starts_with($upper, 'QUIT')) {
        fwrite($conn, "221 Bye\r\n");
        break;
    } else {
        fwrite($conn, "250 OK\r\n");
    }
}
@fclose($conn);
@fclose($server);
file_put_contents($logFile, implode("\n", $log));
PHP;

    private string $tmpDir = '';

    private string $serverScript = '';

    /** @var resource|null */
    private $serverProc = null;

    private string $readyFile = '';

    private string $logFile = '';

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_smtp_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
        $this->serverScript = $this->tmpDir . DIRECTORY_SEPARATOR . 'fake-smtp.php';
        file_put_contents($this->serverScript, self::SERVER_CODE);
        $this->savedEnv = [];
        foreach (
            ['MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_ENCRYPTION', 'MAIL_DSN',
            'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME', 'MAIL_SSL_VERIFY', 'APP_VERSION'] as $key
        ) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        foreach ($this->savedServerEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    /** @param array<string, string> $vars */
    private function setMailEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    private function startServer(string $mode = 'ok', ?string $certFile = null): int
    {
        $this->readyFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'ready.txt';
        $this->logFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'smtp.log';
        $cmd = [PHP_BINARY, $this->serverScript, $this->readyFile, $this->logFile, $mode];
        if ($certFile !== null) {
            $cmd[] = $certFile;
        }
        $descriptors = [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $this->tmpDir . DIRECTORY_SEPARATOR . 'server.out', 'w'],
            2 => ['file', $this->tmpDir . DIRECTORY_SEPARATOR . 'server.err', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertIsResource($proc, 'Fake SMTP server failed to start');
        $this->serverProc = $proc;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            if (is_file($this->readyFile)) {
                $content = (string) file_get_contents($this->readyFile);
                if ($content !== '' && !str_starts_with($content, 'ERROR')) {
                    $parts = explode(':', $content);
                    return (int) end($parts);
                }
                $this->fail('Fake SMTP server failed to bind: ' . $content);
            }
            usleep(20000);
        }
        $this->fail('Fake SMTP server did not become ready in time');
    }

    private function stopServer(): void
    {
        if ($this->serverProc !== null) {
            $status = proc_get_status($this->serverProc);
            if ($status['running']) {
                // No SIGTERM constant here: it is pcntl-only and undefined
                // on Windows. Default terminate, bounded wait, then kill
                // so proc_close() can never hang the suite.
                proc_terminate($this->serverProc);
                $deadline = microtime(true) + 2.0;
                while (microtime(true) < $deadline) {
                    if (!proc_get_status($this->serverProc)['running']) {
                        break;
                    }
                    usleep(20000);
                }
                if (proc_get_status($this->serverProc)['running']) {
                    proc_terminate($this->serverProc, 9);
                }
            }
            proc_close($this->serverProc);
            $this->serverProc = null;
        }
    }

    /** @return array<int, string> */
    private function serverLog(): array
    {
        // Give the server a moment to flush its log after QUIT.
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            if (is_file($this->logFile)) {
                $content = (string) file_get_contents($this->logFile);
                if ($content !== '') {
                    return explode("\n", $content);
                }
            }
            usleep(20000);
        }
        return [];
    }

    /** @param array<int, string> $lines */
    private function commands(array $lines): array
    {
        $cmds = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, 'CMD:')) {
                $cmds[] = substr($line, 4);
            }
        }
        return $cmds;
    }

    /** @param array<int, string> $lines */
    private function dataSections(array $lines): string
    {
        $out = '';
        foreach ($lines as $line) {
            if (str_starts_with($line, 'DATA:')) {
                $decoded = base64_decode(substr($line, 5), true);
                $out .= is_string($decoded) ? $decoded : '';
            }
        }
        return $out;
    }

    public function testPlainDeliverySucceeds(): void
    {
        $port = $this->startServer();
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $port]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'Hello', 'body' => 'Hi there']);

        $this->assertTrue($sent);
        $log = $this->serverLog();
        $cmds = $this->commands($log);
        $this->assertContains('EHLO localhost', $cmds);
        $this->assertContains('MAIL FROM:<noreply@localhost>', $cmds);
        $this->assertContains('RCPT TO:<rcpt@example.com>', $cmds);
        $this->assertContains('DATA', $cmds);
        $this->assertContains('QUIT', $cmds);
        $data = $this->dataSections($log);
        $this->assertStringContainsString('Subject: Hello', $data);
        $this->assertStringContainsString('Hi there', $data);
        $this->assertStringContainsString('From: Siro API <noreply@localhost>', $data);
    }

    public function testDeliveryWithCcBccAndAttachment(): void
    {
        $port = $this->startServer();
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $port]);
        $attachment = $this->tmpDir . DIRECTORY_SEPARATOR . 'notes.txt';
        file_put_contents($attachment, 'attachment-content-123');

        $provider = new SmtpMailProvider();
        $sent = $provider->send([
            'to' => 'rcpt@example.com',
            'subject' => 'With files',
            'body' => 'See attached',
            'cc' => ['cc@example.com'],
            'bcc' => ['bcc@example.com'],
            'attachments' => [['path' => $attachment, 'name' => 'notes.txt', 'mime' => 'text/plain']],
        ]);

        $this->assertTrue($sent);
        $log = $this->serverLog();
        $cmds = $this->commands($log);
        $this->assertContains('RCPT TO:<cc@example.com>', $cmds);
        $this->assertContains('RCPT TO:<bcc@example.com>', $cmds);
        $data = $this->dataSections($log);
        $this->assertStringContainsString('multipart/mixed; boundary="siro_boundary_', $data);
        $this->assertStringContainsString('Content-Disposition: attachment; filename="notes.txt"', $data);
        $this->assertStringContainsString(base64_encode('attachment-content-123'), $data);
        $this->assertStringContainsString(base64_encode('See attached'), $data);
    }

    public function testAuthLoginFlow(): void
    {
        $port = $this->startServer();
        $this->setMailEnv([
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) $port,
            'MAIL_USERNAME' => 'smtpuser',
            'MAIL_PASSWORD' => 'smtppass',
        ]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'Auth', 'body' => 'x']);

        $this->assertTrue($sent);
        $cmds = $this->commands($this->serverLog());
        $this->assertContains('AUTH LOGIN', $cmds);
        $this->assertContains(base64_encode('smtpuser'), $cmds);
        $this->assertContains(base64_encode('smtppass'), $cmds);
    }

    public function testDsnOverridesHostPortAndCredentials(): void
    {
        $port = $this->startServer();
        // MAIL_HOST points nowhere: only the DSN can make this connect.
        $this->setMailEnv([
            'MAIL_HOST' => '127.0.0.2',
            'MAIL_PORT' => '1',
            'MAIL_USERNAME' => 'wronguser',
            'MAIL_PASSWORD' => 'wrongpass',
            'MAIL_DSN' => 'smtp://dsnuser:dsnpass@127.0.0.1:' . $port,
        ]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'DSN', 'body' => 'x']);

        $this->assertTrue($sent);
        $cmds = $this->commands($this->serverLog());
        $this->assertContains('AUTH LOGIN', $cmds);
        $this->assertContains(base64_encode('dsnuser'), $cmds);
        $this->assertContains(base64_encode('dsnpass'), $cmds);
    }

    public function testDsnWithoutHostIsIgnored(): void
    {
        $port = $this->startServer();
        $this->setMailEnv([
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) $port,
            'MAIL_DSN' => 'not-a-valid-dsn',
        ]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'No host DSN', 'body' => 'x']);

        $this->assertTrue($sent);
        $this->assertContains('RCPT TO:<rcpt@example.com>', $this->commands($this->serverLog()));
    }

    public function testConnectionFailureReturnsFalse(): void
    {
        // Port 1 is closed: the provider must report false, never throw.
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => '1']);

        $provider = new SmtpMailProvider();
        $this->assertFalse($provider->send(['to' => 'rcpt@example.com', 'subject' => 'x', 'body' => 'y']));
    }

    public function testServerErrorResponseReturnsFalse(): void
    {
        $port = $this->startServer('fail-rcpt');
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $port]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rejected@example.com', 'subject' => 'x', 'body' => 'y']);

        $this->assertFalse($sent);
        $this->assertContains('RCPT TO:<rejected@example.com>', $this->commands($this->serverLog()));
    }

    public function testHeaderInjectionInAddressAndSubjectIsSanitized(): void
    {
        $port = $this->startServer();
        $this->setMailEnv([
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) $port,
            'MAIL_FROM_ADDRESS' => "sender@example.com\r\nBcc: evil@example.com",
        ]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send([
            'to' => "victim@example.com\r\nBcc: evil@example.com",
            'subject' => "Hi\r\nInjected: header",
            'body' => 'x',
        ]);

        $this->assertTrue($sent);
        $log = $this->serverLog();
        $cmds = $this->commands($log);
        $this->assertContains('MAIL FROM:<sender@example.comBcc:evil@example.com>', $cmds);
        $this->assertContains('RCPT TO:<victim@example.comBcc:evil@example.com>', $cmds);
        $data = $this->dataSections($log);
        $this->assertStringContainsString('Subject: HiInjected: header', $data);
        $this->assertStringNotContainsString("Bcc: evil@example.com\r\n", $data);
    }

    public function testDotStuffingInBody(): void
    {
        $port = $this->startServer();
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $port]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'Dots', 'body' => "line1\r\n.line2"]);

        $this->assertTrue($sent);
        $data = $this->dataSections($this->serverLog());
        $this->assertStringContainsString("line1\r\n..line2", $data);
    }

    public function testMissingFieldsUseDefaults(): void
    {
        $port = $this->startServer();
        $this->setMailEnv(['MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $port]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send([]);

        $this->assertTrue($sent);
        $cmds = $this->commands($this->serverLog());
        $this->assertContains('RCPT TO:<>', $cmds);
    }

    public function testStarttlsDelivery(): void
    {
        $cert = $this->makeSelfSignedCert();
        if ($cert === null) {
            $this->markTestSkipped('openssl CLI unavailable or cert generation failed');
        }
        $port = $this->startServer('tls', $cert);
        $this->setMailEnv([
            'MAIL_HOST' => '127.0.0.1',
            'MAIL_PORT' => (string) $port,
            'MAIL_ENCRYPTION' => 'starttls',
            'MAIL_SSL_VERIFY' => 'false',
        ]);

        $provider = new SmtpMailProvider();
        $sent = $provider->send(['to' => 'rcpt@example.com', 'subject' => 'TLS', 'body' => 'secure']);

        $this->assertTrue($sent);
        $cmds = $this->commands($this->serverLog());
        $this->assertContains('STARTTLS', $cmds);
        $this->assertSame(2, count(array_filter($cmds, static fn (string $c): bool => $c === 'EHLO localhost')));
        $this->assertContains('RCPT TO:<rcpt@example.com>', $cmds);
    }

    private function makeSelfSignedCert(): ?string
    {
        $keyFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'tls.key';
        $crtFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'tls.crt';
        $pemFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'tls.pem';
        $cmd = sprintf(
            'openssl req -x509 -newkey rsa:2048 -keyout %s -out %s -days 1 -nodes -subj "/CN=localhost" 2>/dev/null',
            escapeshellarg($keyFile),
            escapeshellarg($crtFile)
        );
        exec($cmd, $out, $code);
        if ($code !== 0 || !is_file($keyFile) || !is_file($crtFile)) {
            return null;
        }
        file_put_contents($pemFile, (string) file_get_contents($crtFile) . (string) file_get_contents($keyFile));
        return $pemFile;
    }
}
