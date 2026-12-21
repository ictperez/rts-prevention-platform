<?php

declare(strict_types=1);

namespace Rts\Domain\Order;

/**
 * A search of the order book, as the Orders screen asks it.
 *
 * Built from the query string and validated here: every value is one the
 * screen offers, or it is dropped. Nothing from the URL reaches SQL except as
 * a bound parameter.
 */
final readonly class OrderQuery
{
    /**
     * Status tabs, grouped the way Pancake POS shows them.
     *
     * @var array<string,array{label:string,states:list<string>}>
     */
    public const TABS = [
        'new' => ['label' => 'New', 'states' => ['ORDER_CREATED', 'ORDER_REVIEW_REQUIRED', 'ORDER_REVIEWED', 'ORDER_CORRECTION_REQUESTED', 'ORDER_CORRECTION_APPROVED']],
        'confirmed' => ['label' => 'Confirmed', 'states' => ['ORDER_CONFIRMED']],
        'packing' => ['label' => 'Packing', 'states' => ['ORDER_PROCESSING']],
        'pending_shipment' => ['label' => 'Pending shipment', 'states' => ['ORDER_PACKED']],
        'shipped' => ['label' => 'Shipped', 'states' => ['COURIER_HANDOVER', 'IN_TRANSIT', 'OUT_FOR_DELIVERY', 'DELIVERY_ATTEMPT']],
        'failed' => ['label' => 'Delivery failed', 'states' => ['DELIVERY_FAILED']],
        'delivered' => ['label' => 'Delivered', 'states' => ['DELIVERED', 'RTS_PREVENTED']],
        'returned' => ['label' => 'Returned (RTS)', 'states' => ['RTS']],
        'cancelled' => ['label' => 'Cancelled', 'states' => ['ORDER_CANCELLED']],
        'other' => ['label' => 'Other', 'states' => ['UNKNOWN']],
    ];

    /** @var array<string,string> */
    public const SORTS = [
        'newest' => 'Newest first',
        'oldest' => 'Oldest first',
        'risk' => 'Highest risk first',
        'risk_asc' => 'Lowest risk first',
        'order_desc' => 'Order number: high to low',
        'order_asc' => 'Order number: low to high',
        'amount_desc' => 'Amount: high to low',
        'amount_asc' => 'Amount: low to high',
        'store' => 'Store A-Z',
        'updated' => 'Recently updated',
    ];

    /**
     * The table headings that sort when clicked (owner, 2026-12-15): the
     * first sort is what one click gives, the second what a click on the
     * same heading gives next.
     *
     * @var array<string,array{0:string,1:string}>
     */
    public const COLUMN_SORTS = [
        'order' => ['order_desc', 'order_asc'],
        'risk' => ['risk', 'risk_asc'],
        'amount' => ['amount_desc', 'amount_asc'],
        'placed' => ['newest', 'oldest'],
    ];

    public const PER_PAGE = 50;

    /**
     * @param list<string> $risk
     */
    public function __construct(
        public string $search = '',
        public string $tab = '',
        public array $risk = [],
        /** a store id, "none" for orders tied to no store, or "" for all */
        public string $store = '',
        /** Y-m-d, inclusive, Asia/Manila */
        public string $from = '',
        public string $to = '',
        public string $sort = 'newest',
        public int $page = 1,
        public bool $needsAction = false,
        /** priority customers only (owner, 2026-12-21) */
        public bool $priority = false,
    ) {
    }

    /** @param array<string,mixed> $get */
    public static function fromRequest(array $get): self
    {
        $str = static fn (string $k): string => is_string($get[$k] ?? null) ? trim($get[$k]) : '';

        $risk = $get['risk'] ?? [];
        $risk = is_array($risk) ? $risk : [$risk];
        $risk = array_values(array_intersect(
            array_map(static fn (mixed $v): string => is_string($v) ? $v : '', $risk),
            array_map(static fn (RiskLevel $l): string => $l->value, RiskLevel::cases()),
        ));

        $date = static fn (string $v): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : '';
        $store = $str('store');

        return new self(
            search: mb_substr($str('q'), 0, 60),
            tab: array_key_exists($str('tab'), self::TABS) ? $str('tab') : '',
            risk: $risk,
            store: $store === 'none' || preg_match('/^sto_[a-f0-9]{1,32}$/', $store) === 1 ? $store : '',
            from: $date($str('from')),
            to: $date($str('to')),
            sort: array_key_exists($str('sort'), self::SORTS) ? $str('sort') : 'newest',
            page: max(1, min(1000, (int) $str('page'))),
            needsAction: $str('attention') === '1',
            priority: $str('prio') === '1',
        );
    }

    /** The query string for this search with some values changed. */
    public function link(array $changes = []): string
    {
        $values = [
            'q' => $this->search,
            'tab' => $this->tab,
            'risk' => $this->risk,
            'store' => $this->store,
            'from' => $this->from,
            'to' => $this->to,
            'sort' => $this->sort === 'newest' ? '' : $this->sort,
            'attention' => $this->needsAction ? '1' : '',
            'prio' => $this->priority ? '1' : '',
            'page' => '',
        ];
        foreach ($changes as $k => $v) {
            $values[$k] = $v;
        }
        $values = array_filter($values, static fn (mixed $v): bool => $v !== '' && $v !== [] && $v !== null && $v !== 1);

        return '/orders' . ($values === [] ? '' : '?' . http_build_query($values));
    }

    /**
     * Where a click on a column heading goes, and how that column is sorted
     * now: "desc"/"asc" for the first/second sort, or "" when it is not the
     * sort in use.
     *
     * @return array{href: string, state: string}
     */
    public function columnSort(string $column): array
    {
        [$first, $second] = self::COLUMN_SORTS[$column];
        $state = match ($this->sort) {
            $first => 'first',
            $second => 'second',
            default => '',
        };

        return ['href' => $this->link(['sort' => $state === 'first' ? $second : ($first === 'newest' ? '' : $first)]), 'state' => $state];
    }

    public function isFiltered(): bool
    {
        return $this->search !== '' || $this->risk !== [] || $this->store !== '' || $this->from !== '' || $this->to !== '' || $this->needsAction || $this->priority;
    }
}
