<?php

declare(strict_types=1);

namespace Rts\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Rts\Infrastructure\Pancake\HttpGetter;
use Rts\Infrastructure\Pancake\HttpPancakeClient;
use Rts\Infrastructure\Pancake\PancakeApiException;

final class HttpPancakeClientTest extends TestCase
{
    private const KEY = 'synthetic-key-not-real-0001';

    /** @param list<array{status:int,body:string}|\RuntimeException> $responses */
    private static function getter(array $responses): HttpGetter
    {
        return new class ($responses) implements HttpGetter {
            /** @var list<array{url:string,query:array<string,string>}> */
            public array $calls = [];

            public function __construct(private array $responses)
            {
            }

            public function get(string $url, array $query, int $timeoutSeconds): array
            {
                $this->calls[] = ['url' => $url, 'query' => $query];
                $next = array_shift($this->responses);
                if ($next instanceof \RuntimeException) {
                    throw $next;
                }
                return $next;
            }
        };
    }

    #[Test]
    public function the_order_list_is_read_by_update_time_with_the_key_as_a_query_parameter(): void
    {
        $http = self::getter([['status' => 200, 'body' => json_encode([
            'success' => true, 'data' => [['id' => 5, 'status' => 0, 'updated_at' => '2026-12-14T00:00:00']],
            'total_pages' => 3, 'page_number' => 1, 'page_size' => 50, 'total_entries' => 120,
        ])]]);
        $client = new HttpPancakeClient($http, self::KEY, '123456');

        $page = $client->ordersUpdatedBetween(100, 200, 1, 50);

        self::assertSame(3, $page['totalPages']);
        self::assertCount(1, $page['orders']);
        self::assertSame('https://pos.pages.fm/api/v1/shops/123456/orders', $http->calls[0]['url']);
        self::assertSame(self::KEY, $http->calls[0]['query']['api_key']);
        self::assertSame('updated_at', $http->calls[0]['query']['updateStatus']);
        self::assertSame('100', $http->calls[0]['query']['startDateTime']);
        self::assertSame('200', $http->calls[0]['query']['endDateTime']);
    }

    #[Test]
    public function an_error_carries_the_pancake_code_and_never_the_key(): void
    {
        $client = new HttpPancakeClient(self::getter([
            ['status' => 403, 'body' => '{"success":false,"message":"Invalid api_key","error_code":105}'],
        ]), self::KEY, '1');

        try {
            $client->shops();
            self::fail('expected an exception');
        } catch (PancakeApiException $e) {
            self::assertSame(105, $e->pancakeErrorCode);
            self::assertSame(403, $e->httpStatus);
            self::assertFalse($e->isRetryable());
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString(self::KEY, (string) $e);
        }
    }

    #[Test]
    public function a_rate_limit_and_a_network_failure_are_retryable(): void
    {
        $client = new HttpPancakeClient(self::getter([
            ['status' => 429, 'body' => '{"success":false,"error_code":106}'],
            new \RuntimeException('could not reach pos.pages.fm'),
        ]), self::KEY, '1');

        foreach ([1, 2] as $_) {
            try {
                $client->shops();
                self::fail('expected an exception');
            } catch (PancakeApiException $e) {
                self::assertTrue($e->isRetryable());
            }
        }
    }

    #[Test]
    public function a_single_order_is_accepted_bare_or_wrapped(): void
    {
        $client = new HttpPancakeClient(self::getter([
            ['status' => 200, 'body' => '{"id":9,"status":1}'],
            ['status' => 200, 'body' => '{"success":true,"data":{"id":9,"status":1}}'],
        ]), self::KEY, '1');

        self::assertSame(9, $client->order('9')['id']);
        self::assertSame(9, $client->order('9')['id']);
    }

    #[Test]
    public function shops_return_only_id_and_name(): void
    {
        $client = new HttpPancakeClient(self::getter([['status' => 200, 'body' => json_encode([
            'success' => true, 'shops' => [['id' => 42, 'name' => 'Synthetic Shop', 'settings' => ['x' => 1]]],
        ])]]), self::KEY, '1');

        self::assertSame([['id' => '42', 'name' => 'Synthetic Shop']], $client->shops());
    }

    #[Test]
    public function a_non_numeric_shop_id_or_a_malformed_order_id_is_refused_before_any_request(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HttpPancakeClient(self::getter([]), self::KEY, '../orders');
    }

    #[Test]
    public function a_path_injecting_order_id_is_refused(): void
    {
        $client = new HttpPancakeClient(self::getter([]), self::KEY, '1');
        $this->expectException(\InvalidArgumentException::class);
        $client->order('1/../../shops');
    }

    #[Test]
    public function order_sources_are_read_bare_or_wrapped_and_trimmed_to_the_documented_fields(): void
    {
        $row = ['id' => 314, 'name' => 'Landing ABC', 'alias_name' => null, 'parent_id' => -1, 'shop_id' => 1,
            'link' => 'https://landing.example.com/source-abc', 'secret_extra' => 'not kept'];
        foreach ([[$row], ['success' => true, 'data' => [$row]]] as $body) {
            $client = new HttpPancakeClient(self::getter([['status' => 200, 'body' => json_encode($body)]]), self::KEY, '1');

            self::assertSame([[
                'id' => '314', 'name' => 'Landing ABC', 'alias_name' => '', 'parent_id' => '-1',
                'link' => 'https://landing.example.com/source-abc',
            ]], $client->orderSources());
        }
    }

    #[Test]
    public function an_unexpected_order_source_shape_names_its_keys_not_its_values(): void
    {
        $client = new HttpPancakeClient(self::getter([['status' => 200, 'body' => json_encode(['sources' => 'x', 'total' => 3])]]), self::KEY, '1');

        try {
            $client->orderSources();
            self::fail('expected a shape error');
        } catch (\Rts\Infrastructure\Pancake\PancakeApiException $e) {
            self::assertStringContainsString('sources, total', $e->getMessage());
        }
    }
}
