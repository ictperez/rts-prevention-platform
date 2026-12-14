<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Persistence;

/**
 * Removes the platform's stored copy of the orders that came from given
 * Facebook pages/accounts (store sources), for example checkout names that
 * were renamed in WebCake and are no longer used.
 *
 * **Platform data only.** Nothing is read from or written to Pancake: the
 * orders stay in Pancake exactly as they are. Each cleared Pancake order is
 * remembered in `pancake_cleared_orders`, so the sync skips it rather than
 * importing it again the next time it changes in Pancake.
 *
 * **Never cleared, whatever is asked:**
 * - an order with real contact with its customer: a text that reached the
 *   phone gateway, a text from the customer, a chat message, or a correction
 *   request. That is the record of what was said to a real person; it stays
 *   and is listed with the reason;
 * - the append-only audit tables (`order_change_audit`, `staff_audit`) -
 *   CLAUDE.md §16.3.3. They are never edited or deleted;
 * - a customer who opted out, so the suppression keeps working (§9.4).
 *
 * Everything else that belongs to a cleared order goes with it: its timeline,
 * risk scores, unsent texts, automation runs, tasks, cases, review links and
 * its source. A customer left with no order, text or chat is removed too.
 */
final class SourceOrderPurge
{
    /** Outbox statuses that mean the text reached the phone gateway. */
    private const TRANSMITTED = ['SENT', 'DELIVERED', 'DELIVERY_FAILED', 'DELIVERY_UNKNOWN', 'SEND_INDETERMINATE'];

    private const TERMINAL = ['DELIVERED', 'RTS', 'RTS_PREVENTED', 'ORDER_CANCELLED'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The stored source keys that match the given page/account names,
     * ignoring letter case and surrounding spaces.
     *
     * @param list<string> $names
     * @return array<string,list<string>> name as given => matching source keys
     */
    public function keysForNames(array $names): array
    {
        $out = [];
        $stmt = $this->db->pdo->prepare(
            'SELECT DISTINCT source_key FROM order_source_keys WHERE LOWER(TRIM(source_key)) = ? ORDER BY source_key',
        );
        foreach ($names as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            $stmt->execute(['page:' . mb_strtolower($name)]);
            $out[$name] = array_map('strval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        }

        return $out;
    }

    /**
     * What clearing these sources would do. Changes nothing.
     *
     * @param list<string> $sourceKeys
     * @return array{
     *   orders:int,
     *   clear:list<array{orderId:string,pancakeOrderId:?string,state:string,sourceKey:string,createdAt:int}>,
     *   kept:list<array{orderId:string,pancakeOrderId:?string,reason:string}>,
     *   stillMoving:int
     * }
     */
    public function preview(array $sourceKeys): array
    {
        $clear = [];
        $kept = [];
        $stillMoving = 0;
        foreach ($this->ordersFor($sourceKeys) as $row) {
            $reason = $this->keepReason($row['orderId']);
            if ($reason !== null) {
                $kept[] = ['orderId' => $row['orderId'], 'pancakeOrderId' => $row['pancakeOrderId'], 'reason' => $reason];
                continue;
            }
            if (!in_array($row['state'], self::TERMINAL, true)) {
                $stillMoving++;
            }
            $clear[] = $row;
        }

        return ['orders' => count($clear) + count($kept), 'clear' => $clear, 'kept' => $kept, 'stillMoving' => $stillMoving];
    }

    /**
     * Clears what {@see preview()} lists under `clear`, in one transaction.
     *
     * @param list<string> $sourceKeys
     * @return array{cleared:int,kept:int,customersRemoved:int,linksRemoved:int}
     */
    public function purge(array $sourceKeys, string $clearedBy, int $nowMillis): array
    {
        $preview = $this->preview($sourceKeys);
        $pdo = $this->db->pdo;
        $customers = [];
        $linksRemoved = 0;

        $pdo->beginTransaction();
        try {
            $remember = $pdo->prepare(
                'INSERT INTO pancake_cleared_orders (pancake_order_id, order_id, source_key, cleared_at, cleared_by)
                 VALUES (?, ?, ?, ?, ?) ON CONFLICT(pancake_order_id) DO NOTHING',
            );
            $seenIds = $pdo->prepare('SELECT pancake_order_id FROM pancake_orders WHERE order_id = ?');
            $customerOf = $pdo->prepare('SELECT customer_id FROM orders WHERE order_id = ?');
            $deletes = array_map($pdo->prepare(...), [
                'DELETE FROM sms_message_log WHERE message_id IN (SELECT message_id FROM sms_outbox WHERE order_id = ?)',
                'DELETE FROM sms_outbox WHERE order_id = ?',
                'DELETE FROM order_events WHERE order_id = ?',
                'DELETE FROM rts_risk_scores WHERE order_id = ?',
                'DELETE FROM automation_runs WHERE order_id = ?',
                'DELETE FROM tasks WHERE order_id = ?',
                'DELETE FROM rts_interventions WHERE order_id = ?',
                'DELETE FROM order_review_tokens WHERE order_id = ?',
                'DELETE FROM order_review_submissions WHERE order_id = ?',
                'DELETE FROM conversations WHERE order_id = ?',
                'DELETE FROM risk_trigger_fires WHERE order_id = ?',
                'DELETE FROM order_source_keys WHERE order_id = ?',
                'DELETE FROM pancake_orders WHERE order_id = ?',
                'DELETE FROM orders WHERE order_id = ?',
            ]);

            foreach ($preview['clear'] as $o) {
                $customerOf->execute([$o['orderId']]);
                $customerId = $customerOf->fetchColumn();
                if (is_string($customerId)) {
                    $customers[$customerId] = true;
                }

                $seenIds->execute([$o['orderId']]);
                $pancakeIds = array_map('strval', $seenIds->fetchAll(\PDO::FETCH_COLUMN));
                if ($o['pancakeOrderId'] !== null) {
                    $pancakeIds[] = $o['pancakeOrderId'];
                }
                foreach (array_unique($pancakeIds) as $pancakeId) {
                    $remember->execute([$pancakeId, $o['orderId'], $o['sourceKey'], $nowMillis, $clearedBy]);
                }

                foreach ($deletes as $stmt) {
                    $stmt->execute([$o['orderId']]);
                }
            }

            // A store link on a source no order carries any more is left over.
            $unlink = $pdo->prepare(
                'DELETE FROM store_source_keys WHERE source_key = ?
                 AND NOT EXISTS (SELECT 1 FROM order_source_keys WHERE source_key = ?)',
            );
            foreach (array_unique($sourceKeys) as $key) {
                $unlink->execute([$key, $key]);
                $linksRemoved += $unlink->rowCount();
            }

            $customersRemoved = $this->removeOrphanCustomers(array_keys($customers));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return [
            'cleared' => count($preview['clear']),
            'kept' => count($preview['kept']),
            'customersRemoved' => $customersRemoved,
            'linksRemoved' => $linksRemoved,
        ];
    }

    /**
     * @param list<string> $sourceKeys
     * @return list<array{orderId:string,pancakeOrderId:?string,state:string,sourceKey:string,createdAt:int}>
     */
    private function ordersFor(array $sourceKeys): array
    {
        $sourceKeys = array_values(array_unique(array_filter($sourceKeys, static fn ($k): bool => is_string($k) && $k !== '')));
        if ($sourceKeys === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($sourceKeys), '?'));
        $stmt = $this->db->pdo->prepare(
            "SELECT o.order_id, o.pancake_order_id, o.lifecycle_state, o.created_at, MIN(k.source_key) AS source_key
             FROM orders o JOIN order_source_keys k ON k.order_id = o.order_id
             WHERE k.source_key IN ($marks)
             GROUP BY o.order_id, o.pancake_order_id, o.lifecycle_state, o.created_at
             ORDER BY o.created_at DESC",
        );
        $stmt->execute($sourceKeys);

        return array_map(static fn (array $r): array => [
            'orderId' => (string) $r['order_id'],
            'pancakeOrderId' => $r['pancake_order_id'] === null ? null : (string) $r['pancake_order_id'],
            'state' => (string) $r['lifecycle_state'],
            'sourceKey' => (string) $r['source_key'],
            'createdAt' => (int) $r['created_at'],
        ], $stmt->fetchAll());
    }

    /** Why an order must stay, or null when it may be cleared. */
    private function keepReason(string $orderId): ?string
    {
        $transmitted = "'" . implode("','", self::TRANSMITTED) . "'";
        $checks = [
            'the customer texted about it' => 'SELECT 1 FROM inbound_messages WHERE order_id = ? LIMIT 1',
            'it has a chat with the customer' => 'SELECT 1 FROM conversation_messages m
                JOIN conversations c ON c.conversation_id = m.conversation_id WHERE c.order_id = ? LIMIT 1',
            'a text for it reached the phone' => "SELECT 1 FROM sms_outbox WHERE order_id = ? AND status IN ($transmitted) LIMIT 1",
            'a text for it is with the phone' => 'SELECT 1 FROM gateway_outbound_queue q
                JOIN sms_outbox s ON s.message_id = q.outbox_message_id WHERE s.order_id = ? LIMIT 1',
            'it has a correction request' => 'SELECT 1 FROM order_change_requests WHERE order_id = ? LIMIT 1',
        ];
        foreach ($checks as $reason => $sql) {
            $stmt = $this->db->pdo->prepare($sql);
            $stmt->execute([$orderId]);
            if ($stmt->fetchColumn() !== false) {
                return $reason;
            }
        }

        return null;
    }

    /** @param list<string> $customerIds */
    private function removeOrphanCustomers(array $customerIds): int
    {
        $stmt = $this->db->pdo->prepare(
            'DELETE FROM customers WHERE customer_id = ? AND suppressed = 0
             AND NOT EXISTS (SELECT 1 FROM orders WHERE customer_id = ?)
             AND NOT EXISTS (SELECT 1 FROM conversations WHERE customer_id = ?)
             AND NOT EXISTS (SELECT 1 FROM inbound_messages WHERE customer_id = ?)
             AND NOT EXISTS (SELECT 1 FROM sms_outbox WHERE customer_id = ?)
             AND NOT EXISTS (SELECT 1 FROM order_change_requests WHERE customer_id = ?)
             AND NOT EXISTS (SELECT 1 FROM rts_interventions WHERE customer_id = ?)',
        );
        $removed = 0;
        foreach ($customerIds as $id) {
            $stmt->execute(array_fill(0, 7, $id));
            $removed += $stmt->rowCount();
        }

        return $removed;
    }
}
