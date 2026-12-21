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
 * should only be one"). The list is a paged table, one row per customer we
 * texted or who texted us, most recent first (owner: "we may have thousands of
 * customers... it should be just like a table and can be clicked to open the
 * conversation"). A customer's texts both ways open on their own page.
 *
 * Read only. Replies and "Mark done" still go through the conversation they
 * belong to, with the same checks as before.
 */
final class MessageInbox
{
    public const TABS = ['all' => 'All', 'attention' => 'Needs reply', 'waiting' => 'Waiting on customer', 'queued' => 'Outbox', 'delivered' => 'Delivered'];

    public const PER_PAGE = 50;

    public function __construct(private readonly App $app)
    {
    }

    /**
     * One page of customers, newest activity first, worked out in the
     * database so thousands of customers stay quick: only the rows shown are
     * read in detail.
     *
     * Filters (owner, 2026-12-21): `words` finds customers with a text, theirs
     * or ours, containing those words; `from`/`to` (milliseconds) keep texts
     * in that time; with either, each row shows the latest matching text.
     * `prio` keeps priority customers only.
     *
     * @param array{words?:string, from?:?int, to?:?int, prio?:bool} $filter
     * @return array{rows: list<array{customer: Customer, lastAt: int, preview: string, fromCustomer: bool, lastStatus: string, bucket: string, queued: int, priority: bool, hits: int, order: ?array{orderId: string, number: string, risk: \Rts\Domain\Order\RiskLevel}}>, counts: array<string,int>, total: int, page: int, pages: int, matching: bool}
     */
    public function list(string $tab, string $search, int $page = 1, array $filter = []): array
    {
        $pdo = $this->app->db->pdo;
        [$searchSql, $searchArgs] = $this->searchFilter($search);
        $words = mb_strtolower(trim((string) ($filter['words'] ?? '')));
        $from = $filter['from'] ?? null;
        $to = $filter['to'] ?? null;
        $matching = $words !== '' || $from !== null || $to !== null;
        $prioSql = !empty($filter['prio']) ? ' AND ' . PriorityCustomers::sql('cu') : '';

        // The texts that count: all of them, or those that match.
        $cond = '';
        $condArgs = [];
        if ($words !== '') {
            $cond .= " AND LOWER(body) LIKE ? ESCAPE '\\'";
            $condArgs[] = '%' . addcslashes($words, '%_\\') . '%';
        }
        if ($from !== null) {
            $cond .= ' AND created_at >= ?';
            $condArgs[] = $from;
        }
        if ($to !== null) {
            $cond .= ' AND created_at < ?';
            $condArgs[] = $to;
        }
        $msgs = $matching
            ? "SELECT customer_id, created_at AS at, body, 0 AS inbound, status FROM sms_outbox WHERE customer_id IS NOT NULL{$cond}
               UNION ALL
               SELECT c.customer_id, m.created_at, m.body, 1, '' FROM conversation_messages m
                 JOIN conversations c ON c.conversation_id = m.conversation_id
                WHERE m.direction = 'INBOUND'" . str_replace(['body', 'created_at'], ['m.body', 'm.created_at'], $cond)
            : "SELECT customer_id, created_at AS at FROM sms_outbox WHERE customer_id IS NOT NULL
               UNION ALL
               SELECT c.customer_id, m.created_at FROM conversation_messages m
                 JOIN conversations c ON c.conversation_id = m.conversation_id";
        $msgArgs = $matching ? array_merge($condArgs, $condArgs) : [];
        $prio = PriorityCustomers::sql('cu');
        $base = "WITH msgs AS ({$msgs}), last AS (
                SELECT customer_id, MAX(at) AS last_at, COUNT(*) AS hits FROM msgs GROUP BY customer_id
            ), base AS (
                SELECT l.customer_id, l.last_at, l.hits, {$prio} AS prio,
                       EXISTS (SELECT 1 FROM conversations c WHERE c.customer_id = l.customer_id AND c.state IN ('OPEN', 'PENDING_STAFF')) AS attention,
                       (SELECT c.state FROM conversations c WHERE c.customer_id = l.customer_id ORDER BY c.updated_at DESC LIMIT 1) AS latest_state,
                       (SELECT COUNT(*) FROM sms_outbox o WHERE o.customer_id = l.customer_id AND o.status = 'QUEUED') AS queued,
                       (SELECT o.status FROM sms_outbox o WHERE o.customer_id = l.customer_id ORDER BY o.created_at DESC, o.rowid DESC LIMIT 1) AS last_out_status
                  FROM last l JOIN customers cu ON cu.customer_id = l.customer_id
                 WHERE {$searchSql}{$prioSql}
            )";
        $args = array_merge($msgArgs, $searchArgs);
        $tabSql = [
            'all' => '1',
            'attention' => 'attention = 1',
            'waiting' => "attention = 0 AND latest_state = 'PENDING_CUSTOMER'",
            'queued' => 'queued > 0',
            // Our latest text reached their phone (owner, 2026-12-15).
            'delivered' => "last_out_status = 'DELIVERED'",
        ];

        $stmt = $pdo->prepare($base . " SELECT COUNT(*) AS n_all, COALESCE(SUM({$tabSql['attention']}), 0) AS n_attention,
                COALESCE(SUM({$tabSql['waiting']}), 0) AS n_waiting, COALESCE(SUM({$tabSql['queued']}), 0) AS n_queued,
                COALESCE(SUM({$tabSql['delivered']}), 0) AS n_delivered FROM base");
        $stmt->execute($args);
        $c = $stmt->fetch();
        $counts = ['all' => (int) $c['n_all'], 'attention' => (int) $c['n_attention'], 'waiting' => (int) $c['n_waiting'], 'queued' => (int) $c['n_queued'], 'delivered' => (int) $c['n_delivered']];

        $total = $counts[$tab] ?? $counts['all'];
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $stmt = $pdo->prepare($base . ' SELECT * FROM base WHERE ' . ($tabSql[$tab] ?? '1')
            . ' ORDER BY last_at DESC, customer_id LIMIT ' . self::PER_PAGE . ' OFFSET ' . (($page - 1) * self::PER_PAGE));
        $stmt->execute($args);

        $lastOut = $pdo->prepare('SELECT body, status, created_at FROM sms_outbox WHERE customer_id = ? ORDER BY created_at DESC, rowid DESC LIMIT 1');
        $lastIn = $pdo->prepare(
            "SELECT m.body, m.created_at FROM conversation_messages m JOIN conversations c ON c.conversation_id = m.conversation_id
              WHERE c.customer_id = ? AND m.direction = 'INBOUND' ORDER BY m.created_at DESC, m.rowid DESC LIMIT 1",
        );
        // With a filter, the latest text that matched it.
        $lastMatch = $matching ? $pdo->prepare("WITH msgs AS ({$msgs}) SELECT body, inbound, status, at FROM msgs WHERE customer_id = ? ORDER BY at DESC LIMIT 1") : null;
        $lastOrder = $pdo->prepare('SELECT order_id, pancake_order_id, rts_risk_level FROM orders WHERE customer_id = ? ORDER BY created_at DESC LIMIT 1');

        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $customer = $this->app->customers->find((string) $r['customer_id']);
            if ($customer === null) {
                continue;
            }
            if ($lastMatch !== null) {
                $lastMatch->execute(array_merge($msgArgs, [$customer->customerId]));
                $hit = $lastMatch->fetch() ?: ['body' => '', 'inbound' => 0, 'status' => ''];
                $fromCustomer = (int) $hit['inbound'] === 1;
                $preview = (string) $hit['body'];
                $lastStatus = $fromCustomer ? '' : (string) $hit['status'];
            } else {
                $lastOut->execute([$customer->customerId]);
                $out = $lastOut->fetch() ?: null;
                $lastIn->execute([$customer->customerId]);
                $in = $lastIn->fetch() ?: null;
                $fromCustomer = $in !== null && ($out === null || (int) $in['created_at'] >= (int) $out['created_at']);
                $latest = $fromCustomer ? $in : $out;
                $preview = (string) ($latest['body'] ?? '');
                $lastStatus = $fromCustomer ? '' : (string) ($out['status'] ?? '');
            }
            $lastOrder->execute([$customer->customerId]);
            $o = $lastOrder->fetch() ?: null;

            $rows[] = [
                'customer' => $customer,
                'lastAt' => (int) $r['last_at'],
                'preview' => $preview,
                'fromCustomer' => $fromCustomer,
                'lastStatus' => $lastStatus,
                'bucket' => (int) $r['attention'] === 1 ? 'attention'
                    : ($r['latest_state'] === null ? 'none' : ($r['latest_state'] === ConversationState::PENDING_CUSTOMER->value ? 'waiting' : 'done')),
                'queued' => (int) $r['queued'],
                'priority' => (int) $r['prio'] === 1,
                'hits' => (int) $r['hits'],
                'order' => $o === null ? null : [
                    'orderId' => (string) $o['order_id'],
                    'number' => (string) ($o['pancake_order_id'] ?? $o['order_id']),
                    'risk' => \Rts\Domain\Order\RiskLevel::tryFrom((string) $o['rts_risk_level']) ?? \Rts\Domain\Order\RiskLevel::NONE,
                ],
            ];
        }

        return ['rows' => $rows, 'counts' => $counts, 'total' => $total, 'page' => $page, 'pages' => $pages, 'matching' => $matching];
    }

    /** @return array{0: string, 1: list<string>} name, order number, or the last digits of the phone */
    private function searchFilter(string $search): array
    {
        $needle = mb_strtolower(trim($search));
        if ($needle === '') {
            return ['1', []];
        }
        $like = '%' . addcslashes($needle, '%_\\') . '%';
        $digits = preg_match('/^\d{4,}$/', $needle) === 1 ? '%' . $needle : '';

        return [
            "(LOWER(cu.name) LIKE ? ESCAPE '\\'
              OR (? <> '' AND cu.phone_e164 LIKE ?)
              OR EXISTS (SELECT 1 FROM orders o WHERE o.customer_id = cu.customer_id
                         AND (LOWER(o.order_id) LIKE ? ESCAPE '\\' OR LOWER(COALESCE(o.pancake_order_id, '')) LIKE ? ESCAPE '\\')))",
            [$like, $digits, $digits, $like, $like],
        ];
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

    /**
     * Both sides of one order's texts, oldest first (owner, 2026-12-21: the
     * order page shows the customer's replies too). Our texts are the ones
     * made for this order; the customer's are those in a conversation about
     * this order, or about no order in particular.
     *
     * @return list<array{at:int, in:bool, message?:\Rts\Domain\Conversation\ConversationMessage, row?:array<string,mixed>}>
     */
    public function forOrder(string $customerId, string $orderId): array
    {
        $items = [];
        foreach ($this->conversationsOf($customerId) as $c) {
            if ($c->orderId !== null && $c->orderId !== $orderId) {
                continue;
            }
            foreach ($this->app->conversations->messages($c->conversationId) as $m) {
                if ($m->isInbound()) {
                    $items[] = ['at' => $m->createdAtMillis, 'in' => true, 'message' => $m];
                }
            }
        }
        foreach ($this->app->messages->outboxForOrder($orderId) as $row) {
            $items[] = ['at' => (int) $row['created_at'], 'in' => false, 'row' => $row];
        }
        usort($items, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $items;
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
}
