<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

final class ApiWhyCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;
    use WhyTraceDisplay;

    public function __construct(private readonly string $basePath)
    {
    }

    private const RESET = "\033[0m";
    private const RED = "\033[31m";
    private const YELLOW = "\033[33m";
    private const GRAY = "\033[90m";

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $method = strtoupper(trim((string) ($args[0] ?? '')));
        $path = trim((string) ($args[1] ?? ''));

        if ($method === '' || $path === '') {
            $this->write('  ' . self::YELLOW . 'Usage: php siro api:why <METHOD> <path>' . self::RESET);
            $this->write('  ' . self::GRAY . '  php siro api:why POST /api/orders' . self::RESET);
            $this->write('  ' . self::GRAY . '  php siro api:why GET /api/products/10' . self::RESET);
            return 1;
        }

        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'HEAD'], true)) {
            $this->write('  ' . self::RED . 'Invalid method: ' . $method . self::RESET);
            return 1;
        }

        $normalizedPath = '/' . ltrim($path, '/');

        $tracesDir = $this->getTracesDir($this->basePath);
        $rawFiles = $this->findTraceFiles($tracesDir);
        if ($rawFiles === []) {
            $this
                ->write('  ' . self::YELLOW . 'No traces found. Enable APP_DEBUG=true to capture traces.' .
                self::RESET);
            return 1;
        }

        $files = $this->sortTracesNewestFirst($rawFiles);

        $matchedData = null;
        $matchedTrace = '';

        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            /** @var array<string, mixed> $data */
            $data = $this->sanitizeTrace($data);

            $traceMethod = strtoupper($this->safeStr($data['method'] ?? ''));
            $tracePath = $this->safeStr($data['path'] ?? '');

            if ($traceMethod === $method && $tracePath === $normalizedPath) {
                $matchedTrace = basename($file, '.json');
                $matchedData = $data;
                break;
            }
        }

        if ($matchedData === null) {
            $this->write('  ' . self::YELLOW . 'No trace found for ' . $method . ' ' . $normalizedPath . self::RESET);
            $this
                ->write('  ' . self::GRAY . 'Available methods: try php siro log:trace --method=' . $method .
                self::RESET);
            return 1;
        }

        /** @var array<string, mixed> $matchedData */
        $this->displayWhyTrace($method, $normalizedPath, $matchedData, $matchedTrace);

        return 0;
    }

    private function safeStr(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (string) $value;
        }
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        return '';
    }
}
