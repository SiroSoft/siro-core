<?php

declare(strict_types=1);

namespace Siro\Core\Cache\Drivers;

use Siro\Core\Cache\CacheInstance;

/**
 * Redis cache driver.
 *
 * Uses the \Redis extension with SETEX for atomic set-with-expiry
 * and SCAN for prefix-based cache invalidation.
 *
 * Fork-safe: a \Redis socket inherited across pcntl_fork() is shared
 * with the parent, so two processes read each other's replies. Every
 * operation goes through connection(), which detects a PID change and
 * swaps in a fresh connection (see CacheInstance::getRedisConnection()).
 *
 * @package Siro\Core\Cache\Drivers
 */
final class RedisDriver
{
    private int $ownerPid;
    private bool $usesSharedConnection;

    public function __construct(private \Redis $redis)
    {
        $this->ownerPid = (int) getmypid();
        $this->usesSharedConnection = CacheInstance::sharedRedis() === $redis;
    }

    /**
     * The connection to use for this operation. After a fork the inherited
     * socket is unusable (shared with the parent), so a forked child swaps
     * in a fresh connection and drops any lock state inherited from the
     * parent — a child must never unlock a lock its parent holds.
     */
    private function connection(): \Redis
    {
        if ($this->ownerPid !== getmypid()) {
            $this->lockToken = null;
            $this->lockKey = null;
            if ($this->usesSharedConnection) {
                $fresh = CacheInstance::getRedisConnection();
                if ($fresh !== null) {
                    $this->redis = $fresh;
                }
            }
            $this->ownerPid = (int) getmypid();
        }
        return $this->redis;
    }

    public function get(string $key): mixed
    {
        $value = $this->connection()->get($key);
        if ($value === false || $value === null) {
            return null;
        }

        $decoded = json_decode(is_string($value) ? $value : '', true);
        if (!is_array($decoded)) {
            return null;
        }

        return $decoded['value'] ?? null;
    }

    public function set(string $key, mixed $value, int $ttl): bool
    {
        $payload = json_encode([
            'value' => $value,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            return false;
        }

        return (bool) $this->connection()->setex($key, max(1, $ttl), $payload);
    }

    public function forget(string $key): bool
    {
        return $this->connection()->del($key) > 0;
    }

    public function has(string $key): bool
    {
        return $this->connection()->exists($key) > 0;
    }

    public function flush(string $prefix = ''): int
    {
        if ($prefix === '') {
            $size = (int) $this->connection()->dbSize();
            $this->connection()->flushDB();
            return $size;
        }

        $deleted = 0;
        $iterator = null;

        do {
            $keys = $this->connection()->scan($iterator, $prefix . '*', 1000);
            if ($keys === false || $keys === []) {
                continue;
            }

            foreach ($keys as $key) {
                $deleted += $this->connection()->del((string) $key);
            }
        } while ($iterator !== 0);

        return $deleted;
    }

    /**
     * Acquire a lock for a cache key using SETNX + expiry.
     *
     * Uses a unique token to prevent one process from releasing another's lock.
     */
    public function lock(string $key, int $timeoutMs = 5000): bool
    {
        $lockKey = 'lock:' . $key;
        $token = bin2hex(random_bytes(16));
        $ttlSec = max(1, (int) ceil($timeoutMs / 1000));

        $deadline = microtime(true) + ($timeoutMs / 1000);

        while (microtime(true) < $deadline) {
            try {
                // SETNX: atomic set-if-not-exists
                if ($this->connection()->setnx($lockKey, $token)) {
                    $this->connection()->expire($lockKey, $ttlSec);
                    $this->lockToken = $token;
                    $this->lockKey = $lockKey;
                    return true;
                }
            } catch (\Throwable) {
                // A broken socket (e.g. inherited across a fork) must not
                // kill the caller with an uncaught RedisException. Best
                // effort: remove the key if we created it without an expiry,
                // then report "lock not acquired" — the caller degrades.
                try {
                    $this->connection()->del($lockKey);
                } catch (\Throwable) {
                }
                return false;
            }
            usleep(2000); // 2ms backoff
        }

        return false;
    }

    /**
     * Release lock only if we own the token.
     */
    public function unlock(string $key): void
    {
        $lockKey = 'lock:' . $key;
        $token = $this->lockToken;

        if ($token === null || $this->lockKey !== $lockKey) {
            return;
        }

        // Lua script: atomic check-and-delete
        $script = <<<LUA
if redis.call('get', KEYS[1]) == ARGV[1] then
    return redis.call('del', KEYS[1])
end
return 0
LUA;

        try {
            $this->connection()->eval($script, [$lockKey, $token], 1);
        } catch (\Throwable) {
            // Lock will expire via TTL
        }

        $this->lockToken = null;
        $this->lockKey = null;
    }

    private ?string $lockToken = null;
    private ?string $lockKey = null;
}
