<?php

declare(strict_types=1);

namespace Siro\Core;

use Throwable;
use Siro\Core\Logger\LoggerInterface;
use Siro\Core\Logger\LoggerInstance;

final class Logger
{
    private static ?LoggerInterface $instance = null;

    public static function getInstance(): LoggerInterface
    {
        if (self::$instance === null) {
            $container = Container::getInstance();
            if ($container->has(LoggerInterface::class)) {
                $instance = $container->make(LoggerInterface::class);
                self::$instance = $instance instanceof LoggerInterface ? $instance : new LoggerInstance();
            } else {
                self::$instance = new LoggerInstance();
            }
        }
        return self::$instance;
    }

    public static function setInstance(?LoggerInterface $instance): void
    {
        self::$instance = $instance;
    }

    public static function boot(string $basePath): void
    {
        self::getInstance()->boot($basePath);
    }
    public static function reset(): void
    {
        self::getInstance()->reset();
    }
    /** @param array{headers?: array<int, string>, body?: array<int, string>, query?: array<int, string>} $config */
    public static function setSanitizeConfig(array $config): void
    {
        self::getInstance()->setSanitizeConfig($config);
    }
    public static function request(
        string $method,
        string $path,
        int $status,
        float $timeMs,
        string $ip = '',
        string $traceId = '',
        string $userAgent = ''
    ): void {
        self::getInstance()->request($method, $path, $status, $timeMs, $ip, $traceId, $userAgent);
    }
    public static function slowRequest(string $method, string $path, int $status, float $timeMs): void
    {
        self::getInstance()->slowRequest($method, $path, $status, $timeMs);
    }
    public static function error(Throwable|string $error): void
    {
        self::getInstance()->error($error);
    }
    public static function warning(string $message): void
    {
        self::getInstance()->warning($message);
    }
    /** @param array<string, mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        self::getInstance()->debug($message, $context);
    }
    /** @param array<string, mixed> $context */
    public static function security(string $event, array $context = []): void
    {
        self::getInstance()->security($event, $context);
    }
    /** @param array<string, mixed> $data */
    public static function trace(string $traceId, array $data): void
    {
        self::getInstance()->trace($traceId, $data);
    }
    public static function sanitize(string $message): string
    {
        return self::getInstance()->sanitize($message);
    }
    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public static function sanitizeHeaders(array $headers): array
    {
        return self::getInstance()->sanitizeHeaders($headers);
    }
    public static function sanitizeJsonBody(string $json): string
    {
        return self::getInstance()->sanitizeJsonBody($json);
    }
    /**
     * Field-aware redaction of a whole trace payload. Used by trace()
     * before writing and by CLI readers before displaying a stored
     * trace, so old trace files do not re-leak on output. Not part of
     * LoggerInterface (adding interface methods would break custom
     * implementations in a patch release); custom loggers without it
     * get the payload back unchanged.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function sanitizeTraceData(array $data): array
    {
        $instance = self::getInstance();
        return $instance instanceof LoggerInstance ? $instance->sanitizeTraceData($data) : $data;
    }
    public static function sanitizeSql(string $sql): string
    {
        $instance = self::getInstance();
        return $instance instanceof LoggerInstance ? $instance->sanitizeSql($sql) : $sql;
    }
    public static function sanitizeUrl(string $url): string
    {
        $instance = self::getInstance();
        return $instance instanceof LoggerInstance ? $instance->sanitizeUrl($url) : $url;
    }
    public static function escapeLog(string $message): string
    {
        return self::getInstance()->escapeLog($message);
    }
    public static function getLogDir(): string
    {
        return self::getInstance()->getLogDir();
    }
}
