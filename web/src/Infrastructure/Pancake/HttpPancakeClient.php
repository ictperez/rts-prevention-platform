<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Pancake;

/**
 * {@see PancakeClient} over HTTPS.
 *
 * The API key travels as the `api_key` query parameter, as Pancake documents.
 * It is held here and handed to the transport; it never appears in an
 * exception, a log line or a return value.
 */
final class HttpPancakeClient implements PancakeClient
{
    public const BASE_URL = 'https://pos.pages.fm/api/v1';
    private const TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly HttpGetter $http,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $shopId,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('PANCAKE_API_KEY is empty');
        }
        if (preg_match('/^\d{1,20}$/', $shopId) !== 1) {
            throw new \InvalidArgumentException('PANCAKE_SHOP_ID must be the numeric shop id');
        }
    }

    public function ordersUpdatedBetween(int $startUnixSeconds, int $endUnixSeconds, int $pageNumber, int $pageSize): array
    {
        $body = $this->get('/shops/' . $this->shopId . '/orders', [
            'updateStatus' => 'updated_at',
            'startDateTime' => (string) $startUnixSeconds,
            'endDateTime' => (string) $endUnixSeconds,
            'page_number' => (string) $pageNumber,
            'page_size' => (string) $pageSize,
            'option_sort' => 'inserted_at_asc',
        ]);

        if (($body['success'] ?? null) !== true || !is_array($body['data'] ?? null)) {
            throw new PancakeApiException('order list response did not have the documented shape', 200);
        }

        $orders = array_values(array_filter($body['data'], 'is_array'));
        $totalPages = is_int($body['total_pages'] ?? null) ? max(0, $body['total_pages']) : 0;

        return ['orders' => $orders, 'totalPages' => $totalPages];
    }

    public function order(string $pancakeOrderId): array
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $pancakeOrderId) !== 1) {
            throw new \InvalidArgumentException('malformed Pancake order id');
        }

        $body = $this->get('/shops/' . $this->shopId . '/orders/' . $pancakeOrderId, []);
        if (($body['success'] ?? null) === false) {
            throw new PancakeApiException('order lookup refused', 200, self::code($body));
        }
        // Documented as the bare order. Tolerate the `{data, success}` wrapper
        // the list endpoint uses, in case the live shop answers that way.
        if (!isset($body['id']) && ($body['success'] ?? null) === true && is_array($body['data'] ?? null)) {
            $body = $body['data'];
        }

        return $body;
    }

    public function shops(): array
    {
        $body = $this->get('/shops', []);
        if (($body['success'] ?? null) !== true || !is_array($body['shops'] ?? null)) {
            throw new PancakeApiException('shop list response did not have the documented shape', 200);
        }

        $shops = [];
        foreach ($body['shops'] as $shop) {
            if (is_array($shop) && (is_int($shop['id'] ?? null) || is_string($shop['id'] ?? null))) {
                $shops[] = [
                    'id' => (string) $shop['id'],
                    'name' => is_string($shop['name'] ?? null) ? mb_substr($shop['name'], 0, 80) : '',
                ];
            }
        }

        return $shops;
    }

    public function orderSources(): array
    {
        $body = $this->get('/shops/' . $this->shopId . '/order_source', []);
        if (($body['success'] ?? null) === false) {
            throw new PancakeApiException('order source list refused', 200, self::code($body));
        }
        $list = array_is_list($body) ? $body : ($body['data'] ?? null);
        if (!is_array($list)) {
            throw new PancakeApiException(
                'order source list had an unexpected shape; top-level keys: ' . implode(', ', array_slice(array_keys($body), 0, 12)),
                200,
            );
        }

        $text = static fn (mixed $v, int $max): string => is_int($v) || is_string($v) ? mb_substr((string) $v, 0, $max) : '';
        $sources = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sources[] = [
                'id' => $text($row['id'] ?? null, 40),
                'name' => $text($row['name'] ?? null, 80),
                'alias_name' => $text($row['alias_name'] ?? null, 80),
                'parent_id' => $text($row['parent_id'] ?? null, 40),
                'link' => $text($row['link'] ?? null, 200),
            ];
        }

        return $sources;
    }

    /**
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function get(string $path, array $query): array
    {
        try {
            $response = $this->http->get(self::BASE_URL . $path, $query + ['api_key' => $this->apiKey], self::TIMEOUT_SECONDS);
        } catch (\RuntimeException $e) {
            throw new PancakeApiException('Pancake did not answer: ' . $e->getMessage());
        }

        $decoded = json_decode($response['body'], true);
        $body = is_array($decoded) ? $decoded : null;

        if ($response['status'] !== 200) {
            $code = $body !== null ? self::code($body) : null;
            throw new PancakeApiException(
                sprintf('Pancake answered HTTP %d%s', $response['status'], $code !== null ? " (error_code {$code})" : ''),
                $response['status'],
                $code,
            );
        }
        if ($body === null) {
            throw new PancakeApiException('Pancake answered with something that is not JSON', 200);
        }

        return $body;
    }

    /** @param array<string,mixed> $body */
    private static function code(array $body): ?int
    {
        return is_int($body['error_code'] ?? null) ? $body['error_code'] : null;
    }
}
