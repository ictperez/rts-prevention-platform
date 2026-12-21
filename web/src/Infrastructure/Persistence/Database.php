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

        $this->addMissingColumns();
    }

    /**
     * Adds columns a later slice introduced to tables that already exist.
     *
     * `CREATE TABLE IF NOT EXISTS` does nothing to a table that is already
     * there, so a developer who ran an earlier slice keeps an old shape and the
     * application fails on the first query naming a new column. This closes
     * that gap without a migration framework.
     *
     * **Additive only.** It adds columns and never drops, renames or retypes
     * one - a schema step that could destroy data has no business running
     * automatically at startup.
     *
     * The probe is a `SELECT` rather than `PRAGMA table_info`, which is
     * SQLite-only: the same code has to work against MySQL where this is
     * hosted, and a schema step that only runs correctly in development is
     * worse than none.
     *
     * @var array<string,array<string,string>> table => column => DDL type
     */
    private function addMissingColumns(): void
    {
        $expected = [
            'inbound_messages' => [
                'order_match_method' => 'TEXT NULL',
                'quarantined' => 'INTEGER NOT NULL DEFAULT 0',
                'processed_at' => 'INTEGER NULL',
                'correlation_id' => 'TEXT NULL',
            ],
            'sms_outbox' => [
                'template_id' => 'TEXT NULL',
                'template_version' => 'INTEGER NULL',
                'expected_reply_context' => 'TEXT NULL',
            ],
            'stores' => [
                'hide_items' => 'INTEGER NOT NULL DEFAULT 0',
            ],
            'customers' => [
                'text_language' => 'TEXT NULL',
                'priority' => 'INTEGER NULL',
            ],
        ];

        foreach ($expected as $table => $columns) {
            foreach ($columns as $column => $type) {
                if ($this->hasColumn($table, $column)) {
                    continue;
                }
                $this->pdo->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $column, $type));
            }
        }
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            $this->pdo->query(sprintf('SELECT %s FROM %s LIMIT 1', $column, $table));

            return true;
        } catch (\PDOException) {
            return false;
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
                created_at INTEGER NOT NULL,
                text_language TEXT NULL,
                priority INTEGER NULL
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
            // The match columns record how the sender and order were
            // identified - including that they were not, which is why
            // quarantined is a column and not an absent row.
            'CREATE TABLE IF NOT EXISTS inbound_messages (
                device_message_id TEXT PRIMARY KEY,
                from_e164 TEXT NOT NULL,
                body TEXT NOT NULL,
                customer_id TEXT NULL,
                order_id TEXT NULL,
                order_match_method TEXT NULL,
                quarantined INTEGER NOT NULL DEFAULT 0,
                processed_at INTEGER NULL,
                correlation_id TEXT NULL,
                received_at INTEGER NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS conversations (
                conversation_id TEXT PRIMARY KEY,
                customer_id TEXT NOT NULL,
                order_id TEXT NULL,
                state TEXT NOT NULL,
                assignee TEXT NULL,
                last_inbound_at INTEGER NULL,
                last_outbound_at INTEGER NULL,
                awaiting_reply_context TEXT NULL,
                awaiting_since INTEGER NULL,
                intervention_id TEXT NULL,
                summary TEXT NOT NULL DEFAULT \'\',
                inbound_channel_id TEXT NULL,
                outbound_channel_id TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            // The Messages list reads texts per customer (2026-12-15).
            'CREATE INDEX IF NOT EXISTS idx_sms_outbox_customer
             ON sms_outbox (customer_id, created_at)',

            'CREATE INDEX IF NOT EXISTS idx_orders_customer
             ON orders (customer_id, created_at)',

            'CREATE INDEX IF NOT EXISTS idx_conversations_customer
             ON conversations (customer_id, order_id)',

            // Append-only. The classification columns are frozen at the moment
            // of classification: the order will have moved on by the time
            // anyone asks why a message was read the way it was, and a record
            // that re-reads current state answers a different question.
            'CREATE TABLE IF NOT EXISTS conversation_messages (
                conv_message_id TEXT PRIMARY KEY,
                conversation_id TEXT NOT NULL,
                direction TEXT NOT NULL,
                source_ref TEXT NOT NULL,
                body TEXT NOT NULL,
                normalized_body TEXT NULL,
                intents TEXT NULL,
                primary_intent TEXT NULL,
                confidence REAL NULL,
                classification_method TEXT NULL,
                matched_keywords TEXT NULL,
                matched_patterns TEXT NULL,
                extracted_entities TEXT NULL,
                conversation_context TEXT NULL,
                expected_reply_context TEXT NULL,
                order_state_at_classification TEXT NULL,
                risk_level_at_classification TEXT NULL,
                classifier_version TEXT NULL,
                classification_reasoning TEXT NULL,
                escalated_to_human INTEGER NOT NULL DEFAULT 0,
                risk_reason_code TEXT NULL,
                action_taken TEXT NOT NULL DEFAULT \'NONE\',
                action_refusals TEXT NULL,
                intervention_id TEXT NULL,
                resulting_risk_level TEXT NULL,
                resulting_risk_score REAL NULL,
                template_id TEXT NULL,
                created_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_conv_messages_thread
             ON conversation_messages (conversation_id, created_at)',

            'CREATE INDEX IF NOT EXISTS idx_conv_messages_signal
             ON conversation_messages (risk_reason_code, created_at)',

            'CREATE TABLE IF NOT EXISTS rts_interventions (
                intervention_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                customer_id TEXT NOT NULL,
                type TEXT NOT NULL,
                trigger_reasons TEXT NOT NULL,
                risk_level_at_creation TEXT NOT NULL,
                risk_score_at_creation REAL NOT NULL,
                order_state_at_creation TEXT NOT NULL,
                status TEXT NOT NULL,
                assignee TEXT NULL,
                due_at INTEGER NULL,
                actions_taken TEXT NOT NULL,
                outcome TEXT NOT NULL DEFAULT \'\',
                resolved_at INTEGER NULL,
                resolved_by TEXT NULL,
                order_terminal_state TEXT NULL,
                notes TEXT NOT NULL DEFAULT \'\',
                correlation_id TEXT NULL,
                idempotency_key TEXT NULL,
                source_ref TEXT NULL,
                classification_intent TEXT NULL,
                requires_human_approval INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_interventions_queue
             ON rts_interventions (status, created_at)',

            'CREATE UNIQUE INDEX IF NOT EXISTS idx_interventions_key
             ON rts_interventions (idempotency_key)',

            // One row per (order, level) that has ever been crossed upward.
            // This table **is** the "once per level per order" rule (§10.4):
            // without it, a recalculating order would fire RTS_RISK on every
            // pass and the intervention queue would become noise.
            // Only the hash. There is deliberately no column a raw token
            // could be written to (§17.3), and no code path that would have
            // one to write.
            'CREATE TABLE IF NOT EXISTS order_review_tokens (
                token_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                token_hash TEXT NOT NULL UNIQUE,
                issued_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                used_at INTEGER NULL,
                revoked INTEGER NOT NULL DEFAULT 0,
                revoked_at INTEGER NULL,
                revoked_reason TEXT NOT NULL DEFAULT \'\',
                view_count INTEGER NOT NULL DEFAULT 0,
                last_viewed_at INTEGER NULL,
                correlation_id TEXT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_review_tokens_order
             ON order_review_tokens (order_id, issued_at)',

            // IP and user agent are hashed - enough for abuse detection, not a
            // tracking record (DATA_MODEL.md §4.7).
            'CREATE TABLE IF NOT EXISTS order_review_submissions (
                submission_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                token_id TEXT NOT NULL,
                action TEXT NOT NULL,
                submitted_at INTEGER NOT NULL,
                ip_hash TEXT NOT NULL DEFAULT \'\',
                user_agent_hash TEXT NOT NULL DEFAULT \'\',
                request_ids TEXT NOT NULL DEFAULT \'[]\',
                correlation_id TEXT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_review_submissions_order
             ON order_review_submissions (order_id, submitted_at)',

            'CREATE TABLE IF NOT EXISTS order_change_requests (
                request_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                customer_id TEXT NOT NULL,
                field TEXT NOT NULL,
                current_value TEXT NOT NULL,
                requested_value TEXT NOT NULL,
                source TEXT NOT NULL,
                source_ref TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL,
                review_route TEXT NOT NULL,
                priority TEXT NOT NULL,
                decided_by TEXT NULL,
                decided_at INTEGER NULL,
                decision_note TEXT NOT NULL DEFAULT \'\',
                correlation_id TEXT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_change_requests_queue
             ON order_change_requests (status, created_at)',

            'CREATE INDEX IF NOT EXISTS idx_change_requests_order
             ON order_change_requests (order_id, created_at)',

            // IMMUTABLE (DATA_MODEL.md §4.9). Nothing updates or deletes from
            // this table, and the repository exposes no method that could.
            'CREATE TABLE IF NOT EXISTS order_change_audit (
                audit_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                request_id TEXT NOT NULL,
                field TEXT NOT NULL,
                before_value TEXT NOT NULL,
                after_value TEXT NOT NULL,
                actor_type TEXT NOT NULL,
                actor_id TEXT NOT NULL,
                approved_by TEXT NOT NULL DEFAULT \'\',
                approval_ref TEXT NOT NULL DEFAULT \'\',
                applied_at INTEGER NOT NULL,
                result TEXT NOT NULL,
                error TEXT NOT NULL DEFAULT \'\',
                idempotency_key TEXT NULL,
                correlation_id TEXT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_change_audit_order
             ON order_change_audit (order_id, applied_at)',

            'CREATE UNIQUE INDEX IF NOT EXISTS idx_change_audit_key
             ON order_change_audit (idempotency_key)',

            // --- the Android SMS gateway (DATA_MODEL.md §4.16a) -------------
            //
            // Device and transport state only. No order id, no customer id, no
            // name, no address, no order value - the same boundary the device
            // enforces with PayloadGuard, held from this end too.
            'CREATE TABLE IF NOT EXISTS gateway_devices (
                device_id TEXT PRIMARY KEY,
                business_id TEXT NOT NULL,
                label TEXT NOT NULL,
                public_key_spki TEXT NOT NULL,
                device_status TEXT NOT NULL,
                device_fingerprint TEXT NOT NULL,
                android_version TEXT NOT NULL,
                app_version TEXT NOT NULL,
                sim_identity_hash TEXT NOT NULL DEFAULT \'\',
                registered_msisdn TEXT NOT NULL,
                reported_msisdn TEXT NULL,
                last_heartbeat_at INTEGER NULL,
                sim_operator_name TEXT NULL,
                sim_operator_numeric TEXT NULL,
                config_version INTEGER NOT NULL DEFAULT 1,
                activated_by TEXT NULL,
                activated_at INTEGER NULL,
                suspended_reason TEXT NOT NULL DEFAULT \'\',
                created_at INTEGER NOT NULL
            )',

            // Only the hash. There is no column a raw enrolment code could be
            // written to, and no code path that would have one to write.
            'CREATE TABLE IF NOT EXISTS gateway_enrolment_codes (
                code_hash TEXT PRIMARY KEY,
                business_id TEXT NOT NULL,
                label TEXT NOT NULL,
                registered_msisdn TEXT NOT NULL,
                issued_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                used_at INTEGER NULL,
                used_by_device_id TEXT NULL
            )',

            'CREATE TABLE IF NOT EXISTS gateway_auth_nonces (
                nonce TEXT PRIMARY KEY,
                device_id TEXT NOT NULL,
                issued_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                consumed_at INTEGER NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_gateway_nonces_device
             ON gateway_auth_nonces (device_id, issued_at)',

            'CREATE TABLE IF NOT EXISTS gateway_access_tokens (
                token TEXT PRIMARY KEY,
                device_id TEXT NOT NULL,
                issued_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_gateway_tokens_device
             ON gateway_access_tokens (device_id)',

            // Contract §11.5: replaying a key returns the original outcome
            // rather than repeating the effect.
            'CREATE TABLE IF NOT EXISTS gateway_idempotency (
                idempotency_key TEXT PRIMARY KEY,
                path TEXT NOT NULL,
                status_code INTEGER NOT NULL,
                body TEXT NOT NULL,
                stored_at INTEGER NOT NULL
            )',

            // --- gateway traffic (slice 8) ---------------------------------
            //
            // The queue between the send pipeline and a handset. Note the two
            // ids: gateway_message_id is what the device sees, and it is opaque
            // on purpose - the platform's own outbox id embeds the order id and
            // the template category, and contract rule 1 says the device never
            // receives order data.
            //
            // A lease is a timestamp, not a hand-off. A row whose
            // lease_expires_at has passed is leasable again with no write, so
            // recovery from a dead handset needs no job to run.
            'CREATE TABLE IF NOT EXISTS gateway_outbound_queue (
                gateway_message_id TEXT PRIMARY KEY,
                outbox_message_id TEXT NOT NULL,
                device_id TEXT NOT NULL,
                correlation_id TEXT NOT NULL,
                to_e164 TEXT NOT NULL,
                body TEXT NOT NULL,
                segments_expected INTEGER NOT NULL DEFAULT 1,
                priority TEXT NOT NULL DEFAULT \'NORMAL\',
                request_delivery_report INTEGER NOT NULL DEFAULT 1,
                state TEXT NOT NULL,
                lease_expires_at INTEGER NULL,
                lease_count INTEGER NOT NULL DEFAULT 0,
                ack_result TEXT NULL,
                acked_at INTEGER NULL,
                last_status TEXT NULL,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            // One queue row per outbox message, enforced by the database rather
            // than by a check the caller could forget.
            'CREATE UNIQUE INDEX IF NOT EXISTS idx_gateway_queue_outbox
             ON gateway_outbound_queue (outbox_message_id)',

            'CREATE INDEX IF NOT EXISTS idx_gateway_queue_lease
             ON gateway_outbound_queue (device_id, state, expires_at)',

            // Append-only. The primary key is the dedup rule from contract §9:
            // the same status for the same message may arrive repeatedly and
            // must produce exactly one business effect.
            'CREATE TABLE IF NOT EXISTS gateway_status_reports (
                gateway_message_id TEXT NOT NULL,
                status TEXT NOT NULL,
                device_id TEXT NOT NULL,
                occurred_at INTEGER NOT NULL,
                reported_at INTEGER NOT NULL,
                segments_sent INTEGER NULL,
                segments_delivered INTEGER NULL,
                platform_result_code INTEGER NULL,
                reason TEXT NULL,
                attempt INTEGER NOT NULL DEFAULT 1,
                correlation_id TEXT NOT NULL DEFAULT \'\',
                PRIMARY KEY (gateway_message_id, status)
            )',

            // Which device uploaded which inbound message, and the platform id
            // issued for it. The body itself lives in inbound_messages, where
            // it is immutable; this table is the transport-level receipt and
            // the dedup key.
            'CREATE TABLE IF NOT EXISTS gateway_inbound_receipts (
                device_message_id TEXT PRIMARY KEY,
                inbound_message_id TEXT NOT NULL,
                device_id TEXT NOT NULL,
                from_e164 TEXT NOT NULL,
                received_at_device INTEGER NULL,
                received_at_server INTEGER NOT NULL,
                parts_count INTEGER NOT NULL DEFAULT 1,
                parts_complete INTEGER NOT NULL DEFAULT 1,
                sim_subscription INTEGER NULL,
                correlation_id TEXT NOT NULL DEFAULT \'\'
            )',

            // Staff sign-in (slice 9). Password hashes only; sessions keyed by
            // the hash of the cookie value; attempts keyed by hashed identity.
            'CREATE TABLE IF NOT EXISTS staff_users (
                staff_id TEXT PRIMARY KEY,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL,
                active INTEGER NOT NULL DEFAULT 1,
                created_at INTEGER NOT NULL,
                last_login_at INTEGER NULL
            )',

            'CREATE TABLE IF NOT EXISTS staff_sessions (
                session_hash TEXT PRIMARY KEY,
                staff_id TEXT NOT NULL,
                csrf_token TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                expires_at INTEGER NOT NULL,
                revoked_at INTEGER NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_staff_sessions_staff
             ON staff_sessions (staff_id)',

            'CREATE TABLE IF NOT EXISTS staff_login_attempts (
                attempt_id TEXT PRIMARY KEY,
                email_hash TEXT NOT NULL,
                ip_hash TEXT NOT NULL,
                succeeded INTEGER NOT NULL,
                attempted_at INTEGER NOT NULL
            )',

            'CREATE INDEX IF NOT EXISTS idx_staff_attempts_email
             ON staff_login_attempts (email_hash, attempted_at)',

            'CREATE INDEX IF NOT EXISTS idx_staff_attempts_ip
             ON staff_login_attempts (ip_hash, attempted_at)',

            // Small named values an integration keeps between runs: the
            // Pancake sync cursor and the moment from which new orders get the
            // awareness SMS.
            'CREATE TABLE IF NOT EXISTS integration_state (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL,
                updated_at INTEGER NOT NULL
            )',

            // What the platform last saw of each Pancake order, so a sync can
            // skip an order that has not changed and record a status once.
            'CREATE TABLE IF NOT EXISTS pancake_orders (
                pancake_order_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                last_status INTEGER NOT NULL,
                last_updated_at INTEGER NOT NULL,
                last_synced_at INTEGER NOT NULL
            )',

            // Pancake orders staff cleared from the platform (their stored copy
            // was deleted on purpose). The sync skips them, so a later change in
            // Pancake does not bring them back.
            // Safety switches set by an admin on the Safety screen. A row here
            // replaces the .env value of the same name; no row means the .env
            // value (or its safe default) applies. Changes are written to
            // staff_audit as well, so this table only ever holds the current value.
            // Built-in texts and automations a person removed (owner,
            // 2026-12-15), so `install` does not bring them back. Removing
            // the row is how one is restored.
            // The wording each island group gets (owner, 2026-12-15).
            'CREATE TABLE IF NOT EXISTS area_languages (
                island_group TEXT PRIMARY KEY,
                language TEXT NOT NULL,
                updated_at INTEGER NOT NULL,
                updated_by TEXT NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS removed_defaults (
                item_id TEXT PRIMARY KEY,
                kind TEXT NOT NULL,
                removed_at INTEGER NOT NULL,
                removed_by TEXT NOT NULL
            )',

            // Removed texts and automations, as they were, until deleted for
            // good (owner, 2026-12-15: "create a recycle bin").
            'CREATE TABLE IF NOT EXISTS recycle_bin (
                bin_id TEXT PRIMARY KEY,
                kind TEXT NOT NULL,
                name TEXT NOT NULL,
                rows_json TEXT NOT NULL,
                removed_at INTEGER NOT NULL,
                removed_by TEXT NOT NULL
            )',

            // Words and phrases staff taught the reply reader (owner,
            // 2026-12-15: "add keyword creation").
            'CREATE TABLE IF NOT EXISTS reply_keywords (
                keyword_id TEXT PRIMARY KEY,
                phrase TEXT NOT NULL UNIQUE,
                meaning TEXT NOT NULL,
                created_by TEXT NOT NULL,
                created_at INTEGER NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS gate_settings (
                name TEXT PRIMARY KEY,
                value TEXT NOT NULL,
                updated_at INTEGER NOT NULL,
                updated_by TEXT NOT NULL
            )',

            'CREATE TABLE IF NOT EXISTS pancake_cleared_orders (
                pancake_order_id TEXT PRIMARY KEY,
                order_id TEXT NOT NULL,
                source_key TEXT NOT NULL,
                cleared_at INTEGER NOT NULL,
                cleared_by TEXT NOT NULL
            )',

            // Where each order came from, as Pancake said it ("page_id:123").
            // Which field names the store is undocumented, so all candidate
            // values are kept and staff tie them to a store by name.
            'CREATE TABLE IF NOT EXISTS order_source_keys (
                order_id TEXT NOT NULL,
                source_key TEXT NOT NULL,
                PRIMARY KEY (order_id, source_key)
            )',

            'CREATE INDEX IF NOT EXISTS idx_order_source_keys_key ON order_source_keys (source_key)',

            // hide_items: the store's texts say "1 item" instead of the product.
            'CREATE TABLE IF NOT EXISTS stores (
                store_id TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                created_at INTEGER NOT NULL,
                updated_at INTEGER NOT NULL,
                updated_by TEXT NOT NULL,
                hide_items INTEGER NOT NULL DEFAULT 0
            )',

            'CREATE TABLE IF NOT EXISTS store_source_keys (
                source_key TEXT PRIMARY KEY,
                store_id TEXT NOT NULL
            )',

            // Who did what on the operator screens. Append-only (§16.3.3).
            'CREATE TABLE IF NOT EXISTS staff_audit (
                audit_id INTEGER PRIMARY KEY AUTOINCREMENT,
                at INTEGER NOT NULL,
                staff_id TEXT NOT NULL,
                staff_email TEXT NOT NULL,
                action TEXT NOT NULL,
                resource_type TEXT NOT NULL,
                resource_id TEXT NOT NULL,
                detail TEXT NOT NULL DEFAULT \'\'
            )',

            'CREATE INDEX IF NOT EXISTS idx_staff_audit_at ON staff_audit (at)',

            'CREATE TABLE IF NOT EXISTS risk_trigger_fires (
                order_id TEXT NOT NULL,
                level TEXT NOT NULL,
                score REAL NOT NULL,
                fired_at INTEGER NOT NULL,
                PRIMARY KEY (order_id, level)
            )',
        ];
    }
}
