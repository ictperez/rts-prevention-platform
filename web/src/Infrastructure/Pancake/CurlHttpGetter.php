<?php

declare(strict_types=1);

namespace Rts\Infrastructure\Pancake;

/**
 * GET over curl, HTTPS only, certificate verified.
 *
 * The query string can carry the API key (Pancake takes it as `api_key`), so a
 * failure here reports the host and the curl error only - never the URL.
 */
final class CurlHttpGetter implements HttpGetter
{
    public function get(string $url, array $query, int $timeoutSeconds): array
    {
        if (!str_starts_with($url, 'https://')) {
            throw new \RuntimeException('refused: only https URLs may be fetched');
        }
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('the PHP curl extension is not available');
        }

        $handle = curl_init($url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'rts-platform/1 (read-only)',
        ]);

        $body = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            $host = (string) parse_url($url, PHP_URL_HOST);
            throw new \RuntimeException("no response from {$host}: {$error}");
        }

        return ['status' => $status, 'body' => (string) $body];
    }
}
