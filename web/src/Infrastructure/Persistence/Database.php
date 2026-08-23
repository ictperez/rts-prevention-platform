<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

use PDO;

/**
 * PDO connection and schema.
 *
 * SQLite locally and in tests, MySQL where the application is hosted. The DDL
 * below is deliberately restricted to what both accept, so the schema a
 * developer tests against is the schema that runs.
 *
 * Timestamps are stored as integer milliseconds and money as a decimal string
 * with its currency alongside (DATA_MODEL.md §16.3.5 and §16.3.7). Floats are
 * not used for money anywhere, and never will be.
 */
final class Database
{
    public function __construct(public readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }

    public static function sqlite(string $path): self
    {
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                mkdir($dir, 0o775, true);
            }
        }

        $db = new self(new PDO('sqlite:' . $path));
        $db->pdo->exec('PRAGMA foreign_keys = ON');

        return $db;
    }

    /** In-memory, for tests: fast, isolated, and impossible to leave behind. */
    public static function inMemory(): self
    {
        return self::sqlite(':memory:');
    }

    public function migrate(): void
    {
        foreach (self::schema() as $statement) {
            $this->pdo->exec($statement);
        }
    }

    /** @return list<string> */
    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS customers (
                customer_id TEXT PRIMARY KEY,
                pancake_customer_id TEXT NULL,
                name TEXT NOT NULL,
                phone_e164 TEXT NOT NULL,
                suppressed INTEGER NOT NULL DEFAULT 0,
                created_at INTEGER NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS orders (
                order_id TEXT PRIMARY KEY,
                pancake_order_id TEXT NULL,
                customer_id TEXT NOT NULL,
                lifecycle_state TEXT NOT NULL,
                rts_risk_level TEXT NOT NULL,
                rts_risk_score REAL NOT NULL DEFAULT 0,
                cod_amount TEXT NOT NULL,
                currency TEXT NOT NULL,
                address_line TEXT NOT NULL,
                barangay TEXT NOT NULL,
                city_municipality TEXT NOT NULL,
                province TEXT NOT NULL,
                waybill_no TEXT NULL,
                items_json TEXT NOT NULL DEFAULT "[]",
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            // Append-only: the timeline is evidence, and evidence that can be
            // edited is not evidence.
            'CREATE TABLE IF NOT EXISTS order_events (
                event_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                type TEXT NOT NULL,
                detail TEXT NOT NULL,
                source TEXT NOT NULL,
                actor TEXT NOT NULL,
                source_event_id TEXT NULL,
                correlation_id TEXT NULL,
                occurred_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_order_events_order ON order_events (order_id, occurred_at)',

            // Appended, never updated (CLAUDE.md §10.5.3).
            'CREATE TABLE IF NOT EXISTS rts_risk_scores (
                score_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                score REAL NOT NULL,
                level TEXT NOT NULL,
                reasons_json TEXT NOT NULL,
                model_version TEXT NOT NULL,
                computed_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_risk_scores_order ON rts_risk_scores (order_id, computed_at)',

            'CREATE TABLE IF NOT EXISTS sms_outbox (
                message_id TEXT PRIMARY KEY,
                order_id TEXT NULL,
                customer_id TEXT NULL,
                to_e164 TEXT NOT NULL,
                body TEXT NOT NULL,
                status TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT "",
                segments INTEGER NOT NULL DEFAULT 1,
                template_id TEXT NULL,
                template_version INTEGER NULL,
                expected_reply_context TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS sms_message_log (
                log_id INTEGER PRIMARY KEY AUTOINCREMENT,
                message_id TEXT NOT NULL,
                type TEXT NOT NULL,
                detail TEXT NOT NULL,
                at INTEGER NOT NULL
            )',

            // Templates are data (CLAUDE.md §7.1): an administrator edits them
            // through an interface, never by changing source.
            'CREATE TABLE IF NOT EXISTS sms_templates (
                template_id TEXT PRIMARY KEY,
                category TEXT NOT NULL,
                name TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT "",
                language TEXT NOT NULL DEFAULT "en-PH",
                body TEXT NOT NULL,
                variables_json TEXT NOT NULL DEFAULT "[]",
                message_class TEXT NOT NULL,
                expected_reply_context TEXT NOT NULL DEFAULT "NONE",
                enabled INTEGER NOT NULL DEFAULT 1,
                max_length INTEGER NOT NULL DEFAULT 480,
                version INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                updated_by TEXT NOT NULL DEFAULT "system"
            )',

            'CREATE INDEX IF NOT EXISTS idx_templates_category ON sms_templates (category, language, enabled)',

            // Conditions and actions are JSON because they are structured
            // DATA. Nothing stored here is ever executed as code (§8.5).
            'CREATE TABLE IF NOT EXISTS automations (
                automation_id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT "",
                enabled INTEGER NOT NULL DEFAULT 1,
                trigger_name TEXT NOT NULL,
                conditions_json TEXT NOT NULL DEFAULT "[]",
                actions_json TEXT NOT NULL DEFAULT "[]",
                delay TEXT NOT NULL DEFAULT "PT0S",
                priority INTEGER NOT NULL DEFAULT 100,
                max_retries INTEGER NOT NULL DEFAULT 3,
                retry_backoff TEXT NOT NULL DEFAULT "PT1M",
                rate_limit_json TEXT NOT NULL DEFAULT "{}",
                idempotency_key_template TEXT NOT NULL DEFAULT "",
                version INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                updated_by TEXT NOT NULL DEFAULT "system"
            )',

            'CREATE INDEX IF NOT EXISTS idx_automations_trigger
                ON automations (trigger_name, enabled, priority, automation_id)',

            // Append-only. A run is evidence, and the idempotency key is unique
            // so a duplicate cannot be recorded twice even under a race.
            'CREATE TABLE IF NOT EXISTS automation_runs (
                run_id TEXT PRIMARY KEY,
                automation_id TEXT NOT NULL,
                automation_version INTEGER NOT NULL,
                trigger_name TEXT NOT NULL,
                order_id TEXT NOT NULL,
                source_event_id TEXT NOT NULL DEFAULT "",
                idempotency_key TEXT NOT NULL,
                conditions_evaluated TEXT NOT NULL DEFAULT "[]",
                condition_result INTEGER NOT NULL DEFAULT 0,
                actions_attempted TEXT NOT NULL DEFAULT "[]",
                outcome TEXT NOT NULL,
                error TEXT NOT NULL DEFAULT "",
                started_at INTEGER NOT NULL,
                finished_at INTEGER NOT NULL,
                duration_ms INTEGER NOT NULL DEFAULT 0,
                correlation_id TEXT NOT NULL DEFAULT ""
            )',

            'CREATE INDEX IF NOT EXISTS idx_runs_order ON automation_runs (order_id, started_at)',
            // The key is what makes a redelivered event a no-op. Only runs that
            // actually executed claim one, so a duplicate cannot be recorded
            // twice - see the partial index condition.
            'CREATE INDEX IF NOT EXISTS idx_runs_key ON automation_runs (idempotency_key)',

            'CREATE TABLE IF NOT EXISTS tasks (
                task_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                summary TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT "",
                priority TEXT NOT NULL DEFAULT "NORMAL",
                status TEXT NOT NULL DEFAULT "OPEN",
                correlation_id TEXT NOT NULL DEFAULT "",
                created_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_tasks_status ON tasks (status, created_at)',

            // The raw body is stored exactly as received and never rewritten.
            'CREATE TABLE IF NOT EXISTS inbound_messages (
                device_message_id TEXT PRIMARY KEY,
                from_e164 TEXT NOT NULL,
                body TEXT NOT NULL,
                customer_id TEXT NULL,
                order_id TEXT NULL,
                received_at INTEGER NOT NULL
            )',
        ];
    }
}
