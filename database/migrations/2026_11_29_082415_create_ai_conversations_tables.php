<?php

declare(strict_types=1);

// Sample migration: AI conversation memory tables (G9 A6).
// The SQLite DDL below is the frozen CONTRACT.md §6 DDL, verbatim.
// Run with: php siro migrate

return new class {
    public function up(\PDO $db): void
    {
        $driver = $db->getAttribute(\PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_conversations ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NULL, user_id TEXT NULL, '
                . 'provider TEXT NULL, model TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)'
            );
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_messages ('
                . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
                . 'conversation_id INTEGER NOT NULL REFERENCES ai_conversations(id), '
                . 'role TEXT NOT NULL, content TEXT NOT NULL, '
                . 'prompt_tokens INTEGER NOT NULL DEFAULT 0, completion_tokens INTEGER NOT NULL DEFAULT 0, '
                . 'created_at TEXT NOT NULL)'
            );
        } elseif ($driver === 'pgsql') {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_conversations ('
                . 'id BIGSERIAL PRIMARY KEY, title TEXT NULL, user_id TEXT NULL, '
                . 'provider TEXT NULL, model TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)'
            );
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_messages ('
                . 'id BIGSERIAL PRIMARY KEY, '
                . 'conversation_id BIGINT NOT NULL REFERENCES ai_conversations(id), '
                . 'role TEXT NOT NULL, content TEXT NOT NULL, '
                . 'prompt_tokens INTEGER NOT NULL DEFAULT 0, completion_tokens INTEGER NOT NULL DEFAULT 0, '
                . 'created_at TEXT NOT NULL)'
            );
        } else {
            // MySQL / MariaDB
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_conversations ('
                . 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, title TEXT NULL, user_id TEXT NULL, '
                . 'provider TEXT NULL, model TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)'
            );
            $db->exec(
                'CREATE TABLE IF NOT EXISTS ai_messages ('
                . 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, '
                . 'conversation_id BIGINT UNSIGNED NOT NULL, role TEXT NOT NULL, content TEXT NOT NULL, '
                . 'prompt_tokens INT NOT NULL DEFAULT 0, completion_tokens INT NOT NULL DEFAULT 0, '
                . 'created_at TEXT NOT NULL, '
                . 'FOREIGN KEY (conversation_id) REFERENCES ai_conversations(id))'
            );
        }
    }

    public function down(\PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS ai_messages');
        $db->exec('DROP TABLE IF EXISTS ai_conversations');
    }
};
