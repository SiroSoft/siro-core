<?php

declare(strict_types=1);

namespace Siro\Core\Queue;

use Siro\Core\Cache\CacheInstance;

final class RedisQueueDriver
{
    private const KEY_PREFIX = 'siro:queue:';
    private const DEFAULT_TIMEOUT = 2;

    private ?\Redis $redis = null;
    private int $ownerPid;

    public function __construct()
    {
        $this->redis = CacheInstance::getRedisConnection();
        $this->ownerPid = (int) getmypid();
    }

    /**
     * The connection to use for this operation. The \Redis socket is
     * process-wide and shared, so a forked child (e.g. Queue::workAll())
     * inherits the parent's socket and reads its replies. On a PID change
     * this re-fetches the connection — CacheInstance detects the fork and
     * hands out a fresh socket — instead of using the inherited one.
     */
    private function connection(): ?\Redis
    {
        if ($this->redis !== null && $this->ownerPid === getmypid()) {
            return $this->redis;
        }
        $fresh = CacheInstance::getRedisConnection();
        if ($fresh !== null) {
            $this->redis = $fresh;
            $this->ownerPid = (int) getmypid();
            return $fresh;
        }
        return $this->redis;
    }

    public function isAvailable(): bool
    {
        return $this->connection() !== null;
    }

    public function push(string $queue, string $payload): void
    {
        $redis = $this->connection();
        if ($redis === null) {
            return;
        }
        $redis->lPush(self::KEY_PREFIX . $queue, $payload);
    }

    public function pop(string $queue, int $timeout = self::DEFAULT_TIMEOUT): ?string
    {
        $redis = $this->connection();
        if ($redis === null) {
            return null;
        }
        $result = $redis->brPop(self::KEY_PREFIX . $queue, $timeout);
        if (!is_array($result) || count($result) < 2) {
            return null;
        }
        $val = $result[1];
        return is_string($val) ? $val : null;
    }

    public function release(string $queue, string $payload, int $delay): void
    {
        $redis = $this->connection();
        if ($redis === null) {
            return;
        }
        $redis->zAdd(self::KEY_PREFIX . $queue . ':delayed', time() + $delay, $payload);
    }

    public function delete(string $queue, string $payload): void
    {
        $redis = $this->connection();
        if ($redis === null) {
            return;
        }
        $redis->lRem(self::KEY_PREFIX . $queue, $payload, 0);
    }

    /**
     * Move a payload that can never be processed (e.g. malformed JSON) to a
     * dead-letter list instead of dropping it: `siro:queue:{queue}:dead`.
     */
    public function deadLetter(string $queue, string $payload): void
    {
        $redis = $this->connection();
        if ($redis === null) {
            return;
        }
        $redis->lPush(self::KEY_PREFIX . $queue . ':dead', $payload);
    }

    public function count(string $queue): int
    {
        $redis = $this->connection();
        if ($redis === null) {
            return 0;
        }
        return $redis->lLen(self::KEY_PREFIX . $queue);
    }

    public function migrateDelayed(string $queue): int
    {
        $redis = $this->connection();
        if ($redis === null) {
            return 0;
        }
        $now = time();
        $key = self::KEY_PREFIX . $queue . ':delayed';
        $jobs = $redis->zRangeByScore($key, '0', (string) $now);
        if (!is_array($jobs) || $jobs === []) {
            return 0;
        }

        $count = count($jobs);
        foreach ($jobs as $job) {
            $redis->rPush(self::KEY_PREFIX . $queue, $job);
        }
        $redis->zRemRangeByScore($key, '0', (string) $now);
        return $count;
    }
}
