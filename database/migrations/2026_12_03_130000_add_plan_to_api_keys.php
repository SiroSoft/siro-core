<?php

declare(strict_types=1);

// P0-6 (O4): add the `plan` column to api_keys so rate-limit plan tiering
// persists in the database instead of living only in ThrottleMiddleware's
// in-memory definePlan() registry. Existing keys get plan 'free'.
// Run with: php siro migrate
// (Fresh installs get the column from Auth\ApiKey::createTable(), which also
// adds it to a pre-existing table; this migration is the upgrade path for
// installs whose api_keys table predates the column.)

return new class {
    public function up(\PDO $db): void
    {
        $driver = $this->driverName($db);

        if (!$this->tableExists($db, $driver)) {
            return;
        }
        if ($this->columnExists($db, $driver)) {
            return;
        }

        $db->exec("ALTER TABLE api_keys ADD COLUMN plan VARCHAR(50) NOT NULL DEFAULT 'free'");
    }

    public function down(\PDO $db): void
    {
        $driver = $this->driverName($db);

        if (!$this->tableExists($db, $driver)) {
            return;
        }
        if (!$this->columnExists($db, $driver)) {
            return;
        }

        // DROP COLUMN is supported by MySQL 8.0, PostgreSQL 9.6+ and
        // SQLite 3.35.0+ (2021-03-12).
        $db->exec('ALTER TABLE api_keys DROP COLUMN plan');
    }

    private function driverName(\PDO $db): string
    {
        $driver = $db->getAttribute(\PDO::ATTR_DRIVER_NAME);
        if (!is_string($driver) || $driver === '') {
            throw new \RuntimeException('Could not determine PDO driver name.');
        }
        return $driver;
    }

    private function tableExists(\PDO $db, string $driver): bool
    {
        if ($driver === 'sqlite') {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'api_keys'"
            );
        } elseif ($driver === 'mysql') {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.TABLES "
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_keys'"
            );
        } else {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.tables "
                . "WHERE table_schema = current_schema() AND table_name = 'api_keys'"
            );
        }

        if ($stmt === false) {
            return false;
        }
        return (int) $stmt->fetchColumn() > 0;
    }

    private function columnExists(\PDO $db, string $driver): bool
    {
        if ($driver === 'sqlite') {
            $stmt = $db->query('PRAGMA table_info(api_keys)');
            if ($stmt === false) {
                return false;
            }
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $column) {
                if (is_array($column) && ($column['name'] ?? null) === 'plan') {
                    return true;
                }
            }
            return false;
        }

        if ($driver === 'mysql') {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS "
                . "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_keys' AND COLUMN_NAME = 'plan'"
            );
        } else {
            $stmt = $db->query(
                "SELECT COUNT(*) FROM information_schema.columns "
                . "WHERE table_schema = current_schema() AND table_name = 'api_keys' AND column_name = 'plan'"
            );
        }

        if ($stmt === false) {
            return false;
        }
        return (int) $stmt->fetchColumn() > 0;
    }
};
