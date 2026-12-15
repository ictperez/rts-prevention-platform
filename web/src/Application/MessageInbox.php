<?php

declare(strict_types=1);

namespace Rts\Application;

use Rts\Domain\Conversation\Conversation;
use Rts\Domain\Conversation\ConversationState;
use Rts\Domain\Order\Customer;
use Rts\Domain\Order\Order;

/**
 * The Messages screen (owner, 2026-12-15: "Texts sent should have the list and
 * like a conversation like window. so conversations and texts sent i think
 * should only be one"): one row per customer we texted or who texted us, most
 * recent first, and for the chosen customer every text both ways, in order.
 *
 * Read only. Replies and "Mark done" still go through the conversation they
 * belong to, with the same checks as before.
 */
final class MessageInbox
{
    public const TABS = ['all' => 'All', 'attention' => 'Needs reply', 'waiting' => 'Waiting on customer', 'queued' => 'Not sent yet'];

    private const LIMIT = 300;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * @return array{rows: list<array{customer: Customer, lastAt: int, preview: string, fromCustomer: bool, lastStatus: string, bucket: string, queued: int}>, counts: array<string,int>}
     */
    public function list(string $tab, string $search): array
    {
        $pdo = $this->app->db->pdo;
        $ids = $pdo->query(
            "SELECT customer_id, MAX(at) AS last_at FROM (
                 SELECT customer_id, created_at AS at FROM sms_outbox WHERE customer_id IS NOT NULL
                 UNION ALL
                 SELECT c.customer_id, m.created_at FROM conversation_messages m
                   JOIN conversations c ON c.conversation_id = m.conversation_id
             ) GROUP BY customer_id ORDER BY last_at DESC LIMIT " . self::LIMIT,
        )->fetchAll();

        $lastOut = $pdo->prepare('SELECT body, status, created_at FROM sms_outbox WHERE customer_id = ? ORDER BY created_at DESC, rowid DESC LIMIT 1');
        $lastIn = $pdo->prepare(
            "SELECT m.body, m.created_at FROM conversation_messages m JOIN conversations c ON c.conversation_id = m.conversation_id
              WHERE c.customer_id = ? AND m.direction = 'INBOUND' ORDER BY m.created_at DESC, m.rowid DESC LIMIT 1",
        );
        $queued = $pdo->prepare("SELECT COUNT(*) FROM sms_outbox WHERE customer_id = ? AND status = 'QUEUED'");
        $ordered = $pdo->prepare('SELECT 1 FROM orders WHERE customer_id = ? AND (order_id LIKE ? ESCAPE \'\\\' OR pancake_order_id LIKE ? ESCAPE \'\\\') LIMIT 1');

        $needle = mb_strtolower(trim($search));
        $rows = [];
        $counts = array_fill_keys(array_keys(self::TABS), 0);
        foreach ($ids as $r) {
            $customer = $this->app->customers->find((string) $r['customer_id']);
            if ($customer === null || ($needle !== '' && !$this->matches($customer, $needle, $ordered))) {
                continue;
            }
            $lastOut->execute([$customer->customerId]);
            $out = $lastOut->fetch() ?: null;
            $lastIn->execute([$customer->customerId]);
            $in = $lastIn->fetch() ?: null;
            $queued->execute([$customer->customerId]);
            $waiting = (int) $queued->fetchColumn();
            $fromCustomer = $in !== null && ($out === null || (int) $in['created_at'] >= (int) $out['created_at']);
            $latest = $fromCustomer ? $in : $out;
            $bucket = $this->bucket($this->conversationsOf($customer->customerId));

            $row = [
                'customer' => $customer,
                'lastAt' => (int) $r['last_at'],
                'preview' => (string) ($latest['body'] ?? ''),
                'fromCustomer' => $fromCustomer,
                'lastStatus' => $fromCustomer ? '' : (string) ($out['status'] ?? ''),
                'bucket' => $bucket,
                'queued' => $waiting,
            ];
            $counts['all']++;
            $in_tab = ['all' => true, 'attention' => $bucket === 'attention', 'waiting' => $bucket === 'waiting', 'queued' => $waiting > 0];
            foreach ($in_tab as $key => $yes) {
                if ($yes && $key !== 'all') {
                    $counts[$key]++;
                }
            }
            if ($in_tab[$tab] ?? false) {
                $rows[] = $row;
            }
        }

        return ['rows' => $rows, 'counts' => $counts];
    }

    /**
     * Everything for one customer: their texts and ours in time order, the
     * conversation the buttons act on, and the order it is about.
     *
     * @return array{customer: Customer, conversations: list<Conversation>, active: ?Conversation, items: list<array<string,mixed>>, order: ?Order}|null
     */
    public function thread(string $customerId, string $conversationId = ''): ?array
    {
        $customer = $this->app->customers->find($customerId);
        if ($customer === null) {
            return null;
        }
        $conversations = $this->conversationsOf($customerId);
        $active = null;
        foreach ($conversations as $c) {
            if ($c->conversationId === $conversationId) {
                $active = $c;
            }
        }
        if ($active === null) {
            foreach ($conversations as $c) {
                if ($c->state->needsAttention()) {
                    $active = $c;
                    break;
                }
            }
        }
        $active ??= $conversations[0] ?? null;

        $items = [];
        foreach ($conversations as $c) {
            foreach ($this->app->conversations->messages($c->conversationId) as $m) {
                if ($m->isInbound()) {
                    $items[] = ['at' => $m->createdAtMillis, 'in' => true, 'message' => $m];
                }
            }
        }
        $outbound = $this->app->messages->outboxForCustomer($customerId, 300);
        foreach ($outbound as $row) {
            $items[] = ['at' => (int) $row['created_at'], 'in' => false, 'row' => $row];
        }
        usort($items, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        $orderId = $active?->orderId ?? ($outbound[0]['order_id'] ?? null);

        return [
            'customer' => $customer,
            'conversations' => $conversations,
            'active' => $active,
            'items' => $items,
            'order' => $orderId !== null ? $this->app->orders->find((string) $orderId) : null,
        ];
    }

    /** @return list<Conversation> newest first */
    private function conversationsOf(string $customerId): array
    {
        $stmt = $this->app->db->pdo->prepare('SELECT conversation_id FROM conversations WHERE customer_id = ? ORDER BY updated_at DESC');
        $stmt->execute([$customerId]);

        return array_values(array_filter(array_map(
            fn (string $id): ?Conversation => $this->app->conversations->find($id),
            $stmt->fetchAll(\PDO::FETCH_COLUMN),
        )));
    }

    /** @param list<Conversation> $conversations */
    private function bucket(array $conversations): string
    {
        foreach ($conversations as $c) {
            if ($c->state->needsAttention()) {
                return 'attention';
            }
        }
        if ($conversations === []) {
            return 'none';
        }

        return $conversations[0]->state === ConversationState::PENDING_CUSTOMER ? 'waiting' : 'done';
    }

    private function matches(Customer $customer, string $needle, \PDOStatement $ordered): bool
    {
        if (str_contains(mb_strtolower($customer->name), $needle)) {
            return true;
        }
        $digits = preg_replace('/\D/', '', $needle) ?? '';
        if (strlen($digits) >= 4 && strlen($digits) === strlen($needle) && str_ends_with($customer->phoneE164, $digits)) {
            return true;
        }
        $like = '%' . addcslashes($needle, '%_\\') . '%';
        $ordered->execute([$customer->customerId, $like, $like]);

        return $ordered->fetchColumn() !== false;
    }
}
